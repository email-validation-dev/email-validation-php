<?php

declare(strict_types=1);

namespace EmailValidation;

use EmailValidation\Exception\EmailValidationException;
use EmailValidation\Http\CurlTransport;
use EmailValidation\Http\TransportInterface;
use EmailValidation\Internal\Engine;
use EmailValidation\Internal\Secret;
use EmailValidation\Model\Credits;
use EmailValidation\Model\ServiceStatus;
use EmailValidation\Model\UsageResponse;
use EmailValidation\Model\ValidationResult;

/**
 * Client for the email-validation.org REST API.
 *
 *     $client = new Client(apiKey: getenv('EV_API_KEY'));
 *     $result = $client->validate('accepted@sandbox.email-validation.org');
 *
 * Retries: our answers 429 (rate limited) and 503 (temporarily unavailable) are never charged, so they are retried with
 * backoff (honouring `Retry-After`) up to `maxRetries` times, unless the requested wait is longer than
 * `maxRetryWait` seconds. Network failures and timeouts are retried only for reads (GET) and for `bulk->create()`, whose
 * `Idempotency-Key` makes a second upload the first job: another call that reached the service may already have been
 * charged.
 *
 * Construct it once and reuse it. The API key never appears in `var_dump()`, `print_r()`, `var_export()`,
 * `json_encode()` output or in the message of an exception. PHP can keep the arguments of a call in an exception's trace
 * (`zend.exception_ignore_args=0`): from PHP 8.2 the key and addresses are hidden there; PHP 8.1 cannot hide them.
 */
final class Client
{
    public const SDK_VERSION = '1.3.1';

    /** Bulk jobs: `create`, `get`, `start`, `cancel`, `results`, `resultsStream`, `download`, `wait`. */
    public readonly BulkJobs $bulk;

    private readonly Engine $engine;

    /**
     * @param string                     $apiKey       your API key (`ev_live_…`); keep it on the server
     * @param string|null                $baseUrl      default `https://api.email-validation.org`
     * @param float                      $timeout      seconds per attempt (default 30; a check may take up to 15 s on our
     *                                                 side): for JSON calls a bound on the whole attempt (connect and
     *                                                 full answer); for file uploads and results downloads an idle
     *                                                 timeout (no byte sent or received for that long), never a total cap
     * @param int                        $maxRetries   retries after the first attempt (default 2; negative = 0)
     * @param float                      $maxRetryWait longest single wait before a retry the client accepts, in seconds
     *                                                 (default 10; negative = 0)
     * @param TransportInterface|null    $transport    replaces the built-in cURL transport (tests, proxies, PSR-18 adapters)
     * @param (callable(float): void)|null $sleep      replaces the real wait between retries and polls (tests)
     * @param (callable(): float)|null   $clock        replaces the current Unix time, used for `Retry-After` dates (tests)
     *
     * @throws \InvalidArgumentException when the key is empty or holds anything but visible ASCII characters, the base
     *                                   URL is not http(s) or the timeout is not positive
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        #[\SensitiveParameter] ?string $baseUrl = null,
        float $timeout = 30.0,
        int $maxRetries = 2,
        float $maxRetryWait = 10.0,
        #[\SensitiveParameter] ?TransportInterface $transport = null,
        ?callable $sleep = null,
        ?callable $clock = null,
    ) {
        if (preg_match('/^[!-~]+\z/', $apiKey) !== 1) {
            throw new \InvalidArgumentException('apiKey is required (visible ASCII characters, without whitespace).');
        }
        $raw = $baseUrl ?? Vocabulary::DEFAULT_BASE_URL;
        $url = rtrim($raw, '/');
        // plain http only to this machine: anywhere else the key would cross the network in clear; and the URL must
        // name a host (https:///v1 would otherwise give every call the host v1)
        if (
            preg_match('#^(?:https://|http://(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]+)?(?:/|\z))#', $url) !== 1
            || !self::namesHost($raw)
            || str_contains($raw, "\0")
        ) {
            throw new \InvalidArgumentException('baseUrl must be an https:// URL (plain http:// only to localhost).');
        }
        self::checkTimeout($timeout);
        $this->engine = new Engine(
            new Secret($apiKey),
            $url,
            $timeout,
            max(0, $maxRetries),
            is_nan($maxRetryWait) ? 0.0 : max(0.0, $maxRetryWait),
            $transport ?? new CurlTransport(),
            $sleep ?? static function (float $seconds): void {
                if ($seconds > 0) {
                    usleep((int) round($seconds * 1_000_000));
                }
            },
            $clock ?? static fn (): float => microtime(true),
        );
        $this->bulk = new BulkJobs($this->engine);
    }

    /**
     * A client with another per-attempt `timeout`, for the calls made through it (every poll of `bulk->wait()`
     * included): `$client->withTimeout(120.0)->bulk->results($id)`. It shares this client's key, base URL, retry
     * settings, transport, sleep and clock and is cheap to make; this client keeps its own timeout.
     *
     * @throws \InvalidArgumentException when the timeout is not a positive, finite number of seconds
     */
    public function withTimeout(float $timeout): self
    {
        self::checkTimeout($timeout);
        $copy = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $copy->adopt($this->engine->withTimeout($timeout));

        return $copy;
    }

    private function adopt(#[\SensitiveParameter] Engine $engine): void
    {
        // a copy made without the constructor, so its readonly properties are still unset: PHP allows this once
        $this->engine = $engine; // @phpstan-ignore property.readOnlyAssignNotInConstructor
        $this->bulk = new BulkJobs($engine); // @phpstan-ignore property.readOnlyAssignNotInConstructor
    }

    /**
     * Whether a base URL names a host: the authority (after `://`, up to the first `/`, `\`, `?` or `#`)
     * without its user info and port, or the inside of its `[...]`, percent-decoded, must hold a byte other than `.`
     * and `:`, and no space or control character.
     */
    private static function namesHost(#[\SensitiveParameter] string $url): bool
    {
        $rest = substr($url, (int) strpos($url, '://') + 3);
        $authority = substr($rest, 0, strcspn($rest, '/\\?#'));
        $at = strrpos($authority, '@');
        $host = $at === false ? $authority : substr($authority, $at + 1);
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            if ($end === false) {
                return false;
            }
            $host = substr($host, 1, $end - 1);
        } else {
            $host = explode(':', $host, 2)[0];
        }
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $host) === 1) {
            return false;
        }
        $bytes = rawurldecode($host);

        return trim($bytes, '.:') !== '' && preg_match('/[\x00-\x20\x7f]/', $bytes) !== 1;
    }

    private static function checkTimeout(float $timeout): void
    {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('timeout must be a positive number of seconds.');
        }
    }

    /**
     * Checks one address. Costs 1 credit unless the result is `unknown` or the answer is local (malformed and
     * sandbox addresses are free).
     *
     * @param string      $email     sent as is
     * @param string|null $ipAddress the sign-up IP address, for fraud signals
     * @param int|null    $timeout   seconds the service may spend (5–15, server default 10); keep the client
     *                               `timeout` a few seconds above it
     * @param bool|null   $fresh     true checks again even when the address was checked in the last 12 months
     *
     * @throws EmailValidationException
     */
    public function validate(
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] ?string $ipAddress = null,
        ?int $timeout = null,
        ?bool $fresh = null,
    ): ValidationResult {
        $body = ['email' => $email];
        if ($ipAddress !== null) {
            $body['ip_address'] = $ipAddress;
        }
        if ($timeout !== null) {
            $body['timeout'] = $timeout;
        }
        if ($fresh !== null) {
            $body['fresh'] = $fresh;
        }

        return $this->engine->decode(
            $this->engine->send('POST', '/v1/validate', json: $body),
            ValidationResult::fromArray(...),
        );
    }

    /**
     * Balance, debt, pending credits and credit lots (soonest-expiring first).
     *
     * @throws EmailValidationException
     */
    public function credits(): Credits
    {
        return $this->engine->decode($this->engine->send('GET', '/v1/credits'), Credits::fromArray(...));
    }

    /**
     * Credit usage by day (default) or by API key.
     *
     * @param string|null $from    `YYYY-MM-DD` (UTC)
     * @param string|null $to      `YYYY-MM-DD` (UTC)
     * @param string|null $groupBy `day` (default) or `key`
     *
     * @throws EmailValidationException
     */
    public function usage(?string $from = null, ?string $to = null, ?string $groupBy = null): UsageResponse
    {
        $response = $this->engine->send('GET', '/v1/usage', ['from' => $from, 'to' => $to, 'group_by' => $groupBy]);

        return $this->engine->decode($response, UsageResponse::fromArray(...));
    }

    /**
     * Public service status (no credits).
     *
     * @throws EmailValidationException
     */
    public function status(): ServiceStatus
    {
        return $this->engine->decode($this->engine->send('GET', '/v1/status'), ServiceStatus::fromArray(...));
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['config' => $this->engine->__debugInfo()];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('The client cannot be serialized.');
    }

    /** @param array<mixed> $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        throw new \LogicException('The client cannot be unserialized.');
    }
}
