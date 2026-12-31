<?php

declare(strict_types=1);

namespace EmailValidation\Internal;

use EmailValidation\Client;
use EmailValidation\Exception\AuthenticationException;
use EmailValidation\Exception\ConflictException;
use EmailValidation\Exception\ConnectionException;
use EmailValidation\Exception\EmailValidationException;
use EmailValidation\Exception\InsufficientCreditsException;
use EmailValidation\Exception\InvalidRequestException;
use EmailValidation\Exception\NotFoundException;
use EmailValidation\Exception\PermissionDeniedException;
use EmailValidation\Exception\RateLimitException;
use EmailValidation\Exception\ServerException;
use EmailValidation\Exception\ServiceUnavailableException;
use EmailValidation\Http\Request;
use EmailValidation\Http\Response;
use EmailValidation\Http\TransportException;
use EmailValidation\Http\TransportInterface;
use EmailValidation\Vocabulary;

/**
 * Request building, the retry loop and error mapping shared by {@see Client} and {@see \EmailValidation\BulkJobs}.
 *
 * @internal
 */
final class Engine
{
    private const RETRY_STATUSES = [429, 503];
    /** 429 codes where waiting a few seconds cannot help. */
    private const NO_RETRY_CODES = ['key_daily_cap'];
    /** The header of `bulk->create()` that makes its POST safe to send again. */
    public const IDEMPOTENCY_KEY = 'idempotency-key';
    private const CSV = 'text/csv';
    private const JOB_ID = '/^job_[0-9A-Za-z]{22}\z/';
    private const KINDS = [
        400 => InvalidRequestException::class,
        401 => AuthenticationException::class,
        402 => InsufficientCreditsException::class,
        403 => PermissionDeniedException::class,
        404 => NotFoundException::class,
        409 => ConflictException::class,
        411 => InvalidRequestException::class,
        413 => InvalidRequestException::class,
        429 => RateLimitException::class,
        503 => ServiceUnavailableException::class,
    ];

    private readonly \Closure $sleep;
    private readonly \Closure $clock;

    /**
     * @param callable(float): void $sleep waits that many seconds
     * @param callable(): float     $clock current Unix time in seconds (for `Retry-After` dates)
     */
    public function __construct(
        #[\SensitiveParameter] private readonly Secret $apiKey,
        #[\SensitiveParameter] public readonly string $baseUrl,
        public readonly float $timeout,
        public readonly int $maxRetries,
        public readonly float $maxRetryWait,
        #[\SensitiveParameter] private readonly TransportInterface $transport,
        callable $sleep,
        callable $clock,
    ) {
        $this->sleep = \Closure::fromCallable($sleep);
        $this->clock = \Closure::fromCallable($clock);
    }

    public function sleep(float $seconds): void
    {
        ($this->sleep)($seconds);
    }

    /** A copy with another per-attempt timeout, sharing the key, base URL, retry settings, transport, sleep and clock. */
    public function withTimeout(float $timeout): self
    {
        return new self($this->apiKey, $this->baseUrl, $timeout, $this->maxRetries, $this->maxRetryWait, $this->transport, $this->sleep, $this->clock);
    }

    /**
     * Sends a request with the retry rules; returns the 2xx answer or throws a typed error.
     *
     * @param array<string, string|int|bool|null> $query    unset (null) parameters are left out
     * @param array<string, mixed>|null           $json     JSON body (compact; unset options already left out)
     * @param array<string, string>               $headers  extra headers
     * @param bool                                $transfer an upload or a results download: the timeout is an idle one
     * @param resource|null                       $sink     where a transport may write the 2xx body (see {@see Request})
     * @param list<int>                           $pass     non-2xx statuses returned as they are instead of thrown
     */
    public function send(
        string $method,
        string $path,
        #[\SensitiveParameter] array $query = [],
        #[\SensitiveParameter] ?array $json = null,
        #[\SensitiveParameter] ?string $body = null,
        ?string $contentType = null,
        string $accept = 'application/json',
        #[\SensitiveParameter] array $headers = [],
        bool $transfer = false,
        mixed $sink = null,
        array $pass = [],
    ): Response {
        $request = $this->buildRequest($method, $path, $query, $json, $body, $contentType, $accept, $headers, $transfer, $sink);
        $sinkSize = $sink === null ? 0 : self::size($sink);
        $keyed = isset($headers[self::IDEMPOTENCY_KEY]);
        for ($attempt = 0; ; ++$attempt) {
            try {
                $response = $this->transport->send($request);
            } catch (TransportException $e) {
                // only a read, or a list with its key, is sent again: another call may already have been applied;
                // a download that already wrote bytes to its file is never retried (the next call resumes)
                $wrote = $sink !== null && self::size($sink) !== $sinkSize;
                if (($method === 'GET' || $keyed) && $attempt < $this->maxRetries && !$wrote) {
                    $this->sleep($this->backoff($attempt));
                    continue;
                }
                $cause = $this->cause($e);
                throw $e->isTimeout()
                    ? new ConnectionException('The request timed out.', 0, 'timeout', null, null, $cause)
                    : new ConnectionException('The API could not be reached.', 0, 'connection_error', null, null, $cause);
            }
            if ($response->status >= 200 && $response->status < 300) {
                if ($accept === self::CSV && !self::isCsv($response->header('content-type'))) {
                    if ($sink !== null) {
                        ftruncate($sink, $sinkSize); // a transport of your own may have written the page there
                    }
                    $response->close();
                    throw $this->notCsv($response);
                }

                return $response;
            }
            if (in_array($response->status, $pass, true)) {
                return $response;
            }
            $error = $this->errorFrom($response);
            // a 409 with Retry-After: the first upload with this key is still being stored
            $arriving = $keyed && $response->status === 409 && $error->retryAfter !== null;
            // a 429 or 503 of a proxy or gateway does not say whether the API got the request: like no answer
            $ours = $error->errorCode !== 'unexpected_response' && str_starts_with((string) $error->requestId, 'req_');
            $retryable = in_array($response->status, self::RETRY_STATUSES, true)
                && !in_array($error->errorCode, self::NO_RETRY_CODES, true)
                && ($ours || $method === 'GET' || $keyed);
            if (($arriving || $retryable) && $attempt < $this->maxRetries) {
                $wait = $error->retryAfter ?? $this->backoff($attempt);
                if ($wait <= $this->maxRetryWait) {
                    $this->sleep((float) $wait);
                    continue;
                }
            }
            throw $error;
        }
    }

    /** Whether a `Content-Type` says CSV (parameters and case do not count). */
    public static function isCsv(#[\SensitiveParameter] ?string $contentType): bool
    {
        return self::mediaType($contentType) === self::CSV;
    }

    private static function mediaType(#[\SensitiveParameter] ?string $contentType): string
    {
        return strtolower(trim(explode(';', (string) $contentType)[0]));
    }

    /** A 2xx that is not CSV: a proxy's web page must never be taken for the result file. */
    private function notCsv(#[\SensitiveParameter] Response $response): EmailValidationException
    {
        $type = self::mediaType($response->header('content-type'));
        // any other header text is a stranger's and is not quoted
        $named = in_array($type, ['text/html', 'text/plain', 'application/json'], true);
        $said = $named ? $type : ($type === '' ? 'no content type' : 'another type');

        return new EmailValidationException(
            sprintf('The API answered with something other than CSV (HTTP %d, %s).', $response->status, $said),
            $response->status,
            'unexpected_response',
            $this->headerRequestId($response),
        );
    }

    /**
     * Decodes a 2xx JSON answer into a model.
     *
     * @template T
     *
     * @param callable(array<mixed>): T $factory
     *
     * @return T
     */
    public function decode(#[\SensitiveParameter] Response $response, callable $factory): mixed
    {
        $requestId = $this->headerRequestId($response);
        // the error is made here: no other exception is chained
        $data = json_decode($response->body(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new EmailValidationException(
                'The API answered with something other than JSON.',
                $response->status,
                'unexpected_response',
                $requestId,
            );
        }
        try {
            if (!is_array($data)) {
                throw new \UnexpectedValueException('The answer is not a JSON object.');
            }

            return $factory($this->keyFree($data));
        } catch (\UnexpectedValueException $e) {
            throw new EmailValidationException(
                'The API answered with JSON in an unexpected shape.',
                $response->status,
                'unexpected_response',
                $requestId,
                null,
                new \UnexpectedValueException($e->getMessage()), // the message alone
            );
        }
    }

    public static function checkJobId(string $jobId): string
    {
        if (preg_match(self::JOB_ID, $jobId) !== 1) {
            throw new InvalidRequestException(
                'Not a bulk job id (expected job_ followed by 22 letters and digits).',
                0,
                'invalid_request',
            );
        }

        return $jobId;
    }

    /** Whole seconds from a `Retry-After` value (digits, or an HTTP date), else null. */
    public function parseRetryAfter(#[\SensitiveParameter] ?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^[0-9]+\z/', $value) === 1) {
            return (int) $value;
        }
        $when = self::parseHttpDate($value);
        if ($when === null) {
            return null;
        }

        return max(0, (int) ceil($when - ($this->clock)()));
    }

    /** Exponential backoff with jitter: 0.25–0.5 s, 0.5–1 s, 1–2 s … capped at 4–8 s. */
    public function backoff(int $attempt): float
    {
        $base = min(8.0, 0.5 * 2 ** min($attempt, 16));

        return $base / 2 + (mt_rand() / mt_getrandmax()) * $base / 2;
    }

    /**
     * @param array<string, string|int|bool|null> $query
     * @param array<string, mixed>|null           $json
     * @param array<string, string>               $extra
     * @param resource|null                       $sink
     */
    private function buildRequest(
        string $method,
        string $path,
        #[\SensitiveParameter] array $query,
        #[\SensitiveParameter] ?array $json,
        #[\SensitiveParameter] ?string $body,
        ?string $contentType,
        string $accept,
        #[\SensitiveParameter] array $extra,
        bool $transfer,
        mixed $sink,
    ): Request {
        $params = [];
        foreach ($query as $name => $value) {
            if ($value === null) {
                continue;
            }
            $params[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }
        $url = $this->baseUrl . $path;
        if ($params !== []) {
            $url .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [
            'authorization' => 'Bearer ' . self::string($this->apiKey->reveal()),
            'accept' => $accept,
            'user-agent' => 'email-validation-php/' . Client::SDK_VERSION . ' (PHP ' . PHP_VERSION . ')',
        ];
        if ($json !== null) {
            // the error is made here: no other exception is chained
            $encoded = json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                throw new \InvalidArgumentException('The request cannot be encoded as JSON (strings must be UTF-8).');
            }
            $body = $encoded;
            $headers['content-type'] = 'application/json';
        } elseif ($contentType !== null) {
            $headers['content-type'] = $contentType;
        }
        foreach ($extra as $name => $value) {
            if (preg_match('/[\r\n\0]/', $value) === 1) {
                throw new \InvalidArgumentException(sprintf('%s must be one line of text.', $name));
            }
            $headers[strtolower($name)] = $value;
        }

        return new Request($method, $url, $headers, $body, $this->timeout, $transfer, $sink);
    }

    /**
     * @param resource $stream
     *
     * @return int<0, max>
     */
    private static function size($stream): int
    {
        fflush($stream);
        $stat = fstat($stream);

        return $stat === false ? 0 : max(0, $stat['size']);
    }

    /**
     * The typed error for a non-2xx answer (its body is read and closed). Only our own shapes pass from an answer: a
     * known code, a request id of ours, a message that holds neither a run of the key nor an address (a broken or
     * hostile proxy in front of our API could quote back the request it saw).
     */
    public function errorFrom(#[\SensitiveParameter] Response $response): EmailValidationException
    {
        $status = $response->status;
        $requestId = $this->headerRequestId($response);
        $retryAfter = $this->parseRetryAfter($response->header('retry-after'));
        $text = $response->body();
        $kind = self::KINDS[$status] ?? ($status >= 400 && $status < 500 ? InvalidRequestException::class : ServerException::class);

        try {
            $envelope = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $envelope = null;
        }
        $error = is_array($envelope) && is_array($envelope['error'] ?? null) ? $envelope['error'] : null;
        $code = $error['code'] ?? null;
        if (is_string($code) && in_array($code, Vocabulary::ERROR_CODES, true)) {
            $message = is_string($error['message'] ?? null) ? $error['message'] : $code;
            if ($this->quotes($message)) {
                $message = $code;
            }
            $rid = $this->requestIdOf($error['request_id'] ?? null) ?? $requestId;

            return new $kind($message, $status, $code, $rid, $retryAfter);
        }

        return new $kind(sprintf('Unexpected HTTP %d from the API.', $status), $status, 'unexpected_response', $requestId, $retryAfter);
    }

    /**
     * What an error of ours keeps of a transport's exception: a new one with the same text for each of its chain, never
     * the exception itself. That of another HTTP client can hold the request, and its trace the arguments of a transport
     * that does not hide them. A text with a run of the key or an address is left out.
     */
    private function cause(#[\SensitiveParameter] TransportException $e): TransportException
    {
        $texts = [];
        for ($p = $e->getPrevious(); $p !== null && count($texts) < 8; $p = $p->getPrevious()) {
            $text = $p->getMessage();
            $texts[] = $this->quotes($text) ? get_debug_type($p) : ($p::class === \RuntimeException::class ? $text : get_debug_type($p) . ': ' . $text);
        }
        $previous = null;
        foreach (array_reverse($texts) as $text) {
            $previous = new \RuntimeException($text, 0, $previous);
        }

        return new TransportException($this->quotes($e->getMessage()) ? 'The transport failed.' : $e->getMessage(), $e->isTimeout(), $previous);
    }

    /** True when `$text` quotes the key or an address: a proxy, or an error of another HTTP client, can hold both. */
    private function quotes(#[\SensitiveParameter] string $text): bool
    {
        return $this->sharesKey($text) || str_contains($text, '@') || str_contains($text, '%40');
    }

    /** The `X-Request-Id` of an answer when it is a request id of ours, else null. */
    public function headerRequestId(#[\SensitiveParameter] Response $response): ?string
    {
        return $this->requestIdOf($response->header('x-request-id'));
    }

    /** True when `$text` holds 12 or more characters of the key in a row: such a value is never kept. */
    private function sharesKey(#[\SensitiveParameter] string $text): bool
    {
        $key = self::string($this->apiKey->reveal());
        $run = 12;
        if (strlen($key) < $run) {
            return $key !== '' && str_contains($text, $key);
        }
        for ($i = 0; $i + $run <= strlen($key); ++$i) {
            if (str_contains($text, substr($key, $i, $run))) {
                return true;
            }
        }

        return false;
    }

    /** A request id of our shape (`req_` and letters or digits) that holds no run of the key, else null. */
    private function requestIdOf(#[\SensitiveParameter] mixed $value): ?string
    {
        return is_string($value) && preg_match('/\Areq_[A-Za-z0-9]{1,60}\z/', $value) === 1 && !$this->sharesKey($value) ? $value : null;
    }

    /** A copy of a value without any string that holds a run of the key (dropped from arrays, lists renumbered). */
    private function withoutKey(#[\SensitiveParameter] mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->sharesKey($value) ? null : $value;
        }
        if (!is_array($value)) {
            return $value;
        }
        $copy = [];
        foreach ($value as $name => $item) {
            if (is_string($name) && $this->sharesKey($name)) {
                continue;
            }
            $kept = $this->withoutKey($item);
            if ($kept === null && $item !== null) {
                continue;
            }
            $copy[$name] = $kept;
        }

        return array_is_list($value) ? array_values($copy) : $copy;
    }

    /**
     * A 2xx answer without anything that quotes the key: such a field is dropped, the request id kept only as ours. A
     * dropped field reads as missing, so the model refuses the answer as `unexpected_response` where the field is
     * required and reads null where it is optional. The one exception is the reason: one that holds a run of the key
     * reads `''`, so a check already paid for still gives its result; any other reason is kept as it came, a new one
     * included (forward compatibility: a new reason never fails a call).
     *
     * @param array<mixed> $answer
     *
     * @return array<mixed>
     */
    private function keyFree(#[\SensitiveParameter] array $answer): array
    {
        /** @var array<mixed> $copy */
        $copy = $this->withoutKey($answer);
        if (is_string($answer['reason'] ?? null) && !array_key_exists('reason', $copy)) {
            $copy['reason'] = '';
        }
        if (isset($copy['request_id']) && $this->requestIdOf($copy['request_id']) === null) {
            unset($copy['request_id']);
        }

        return $copy;
    }

    /**
     * IMF-fixdate, RFC 850 or asctime (RFC 9110 §5.6.7), always GMT. Returns a Unix time or null. The day name must be
     * one, but it is not compared with the date: the date as written is the answer (PHP's own parser would move a
     * date whose day name is wrong to the next day of that name).
     */
    private static function parseHttpDate(#[\SensitiveParameter] string $value): ?float
    {
        $value = (string) preg_replace('/\s+/', ' ', $value);
        $day = '(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun|Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)';
        if (preg_match('/^' . $day . ', (.+)$/i', $value, $m) === 1) {
            $formats = ['!d M Y H:i:s \G\M\T', '!d-M-y H:i:s \G\M\T'];
        } elseif (preg_match('/^' . $day . ' (.+)$/i', $value, $m) === 1) {
            $formats = ['!M j H:i:s Y'];
        } else {
            return null;
        }
        if (str_contains($m[1], "\0")) {
            return null; // createFromFormat() would throw, with the header in its trace
        }
        $utc = new \DateTimeZone('UTC');
        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $m[1], $utc);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return (float) $date->getTimestamp();
            }
        }

        return null;
    }

    private static function string(#[\SensitiveParameter] mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => '[redacted]',
            'baseUrl' => preg_replace('~//[^/?#]*@~', '//[redacted]@', $this->baseUrl),
            'timeout' => $this->timeout,
            'maxRetries' => $this->maxRetries,
            'maxRetryWait' => $this->maxRetryWait,
        ];
    }
}
