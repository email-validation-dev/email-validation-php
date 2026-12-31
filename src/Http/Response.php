<?php

declare(strict_types=1);

namespace EmailValidation\Http;

use EmailValidation\Internal\Secret;

/**
 * An HTTP answer, as a {@see TransportInterface} returns it. The body is either a string or a readable stream
 * resource (the built-in transport spools bodies to `php://temp`, so large result files never sit in memory).
 *
 * Like a {@see Request}, it keeps its headers and body out of `var_dump()`, `print_r()`, `var_export()` and
 * `json_encode()` output and cannot be serialized.
 */
final class Response
{
    /** @var Secret holds `array<string, string>` */
    private readonly Secret $headers;

    /** @var Secret holds `string|resource` */
    private Secret $body;

    /**
     * @param array<string, string|list<string>> $headers header names in any case; several values are joined with ", "
     * @param string|resource                    $body
     */
    public function __construct(
        public readonly int $status,
        #[\SensitiveParameter] array $headers = [],
        #[\SensitiveParameter] mixed $body = '',
    ) {
        if (!is_string($body) && !is_resource($body)) {
            throw new \InvalidArgumentException('Response body must be a string or a stream resource.');
        }
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : $value;
        }
        $this->headers = new Secret($lower);
        $this->body = new Secret($body);
    }

    /** @return array<string, string> header names in lower case */
    public function headers(): array
    {
        /** @var array<string, string> $headers */
        $headers = $this->headers->reveal();

        return $headers;
    }

    public function header(string $name): ?string
    {
        return $this->headers()[strtolower($name)] ?? null;
    }

    /** The whole body as a string (reads the stream to its end and closes it). */
    public function body(): string
    {
        $body = $this->body->reveal();
        if (is_string($body)) {
            return $body;
        }
        if (!is_resource($body)) {
            return '';
        }
        rewind($body);
        $text = stream_get_contents($body);
        fclose($body);
        $text = $text === false ? '' : $text;
        $this->body = new Secret($text);

        return $text;
    }

    /**
     * The body as a readable stream positioned at its start. The caller owns it and should `fclose()` it.
     *
     * @return resource
     */
    public function stream()
    {
        $body = $this->body->reveal();
        if (is_resource($body)) {
            rewind($body);

            return $body;
        }
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Could not open a temporary stream.');
        }
        // quiet: an error handler that throws would keep the body in the arguments of its trace
        $text = is_string($body) ? $body : '';
        if (@fwrite($stream, $text) !== strlen($text)) {
            throw new \RuntimeException('Could not write a temporary stream.');
        }
        rewind($stream);

        return $stream;
    }

    /** Closes the body stream, if any (used when a body is discarded). */
    public function close(): void
    {
        $body = $this->body->reveal();
        if (is_resource($body)) {
            fclose($body);
        }
        $this->body = new Secret('');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['status' => $this->status, 'headers' => '[hidden]', 'body' => '[hidden]'];
    }
}
