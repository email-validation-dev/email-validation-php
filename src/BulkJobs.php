<?php

declare(strict_types=1);

namespace EmailValidation;

use EmailValidation\Exception\ConnectionException;
use EmailValidation\Exception\EmailValidationException;
use EmailValidation\Exception\InvalidRequestException;
use EmailValidation\Http\Response;
use EmailValidation\Internal\Engine;
use EmailValidation\Internal\PartFile;
use EmailValidation\Model\BulkJob;

/** Bulk jobs, as `$client->bulk`. Needs a key with the `bulk` scope. */
final class BulkJobs
{
    private const CONTENT_TYPES = ['text/csv', 'text/plain'];

    /** @internal created by {@see Client} */
    public function __construct(#[\SensitiveParameter] private readonly Engine $engine)
    {
    }

    /**
     * Creates a job from a list of addresses (sent as JSON, up to 100,000) or from a file (a CSV, or one address per
     * line, up to 100 MB). Pass exactly one of `emails` and `file`.
     *
     * Sent with an `Idempotency-Key`, the same on every attempt of this call, so a retry after a lost answer makes no
     * second job. To be safe across two runs of your program, pass your own `idempotencyKey`.
     *
     * @param list<string>|null                 $emails the addresses (a list: one address as a plain string is a
     *                                                  \TypeError)
     * @param string|resource|\SplFileInfo|null $file   the file's contents as a string (never a path), a readable
     *                                                  stream (read to its end and buffered: the API needs a known
     *                                                  length and retries resend it), or a path as
     *                                                  `new \SplFileInfo('list.csv')`
     * @param string               $contentType       `text/csv` (default) or `text/plain`, for `file`
     * @param int|string|null      $column            the address column: 1–512, or a header name
     * @param bool|null            $hasHeader         whether the first row is a header
     * @param bool|null            $start             false creates the job without starting it (server default
     *                                                true): it is analyzed, then waits in `ready` for {@see start()}
     * @param string|null          $webhookEndpointId a webhook endpoint to notify when the job ends
     * @param string|null          $idempotencyKey    your own `Idempotency-Key` (1 to 255 visible ASCII characters, no
     *                                                personal data), the same each time you send the same list, such as
     *                                                the SHA-256 of the file: within 24 hours the API answers with the
     *                                                first job and charges nothing again. Without it every call sends a
     *                                                new random key, which protects only that call's own retries
     *
     * @throws \InvalidArgumentException when both or neither of `emails` and `file` are given, `emails` is not a
     *                                   list of strings, `file` is not a string, stream or readable \SplFileInfo, or
     *                                   `contentType` or `idempotencyKey` is not allowed
     * @throws EmailValidationException
     */
    public function create(
        #[\SensitiveParameter] ?array $emails = null,
        #[\SensitiveParameter] mixed $file = null,
        string $contentType = 'text/csv',
        int|string|null $column = null,
        ?bool $hasHeader = null,
        ?bool $start = null,
        ?string $webhookEndpointId = null,
        #[\SensitiveParameter] ?string $idempotencyKey = null,
    ): BulkJob {
        if (($emails === null) === ($file === null)) {
            throw new \InvalidArgumentException('Pass exactly one of emails or file.');
        }
        if (!in_array($contentType, self::CONTENT_TYPES, true)) {
            throw new \InvalidArgumentException('contentType must be "text/csv" or "text/plain".');
        }
        $query = [
            'column' => $column,
            'has_header' => $hasHeader,
            'start' => $start,
            'webhook_endpoint_id' => $webhookEndpointId,
        ];
        $headers = [Engine::IDEMPOTENCY_KEY => self::listKey($idempotencyKey)];
        if ($emails !== null) {
            if (!array_is_list($emails)) {
                throw new \InvalidArgumentException('emails must be a list of strings.');
            }
            foreach ($emails as $email) {
                if (!is_string($email)) {
                    throw new \InvalidArgumentException('emails must be a list of strings.');
                }
            }
            $response = $this->engine->send('POST', '/v1/bulk', $query, json: ['emails' => $emails], headers: $headers);
        } else {
            $response = $this->engine->send('POST', '/v1/bulk', $query, body: self::fileBody($file), contentType: $contentType, headers: $headers, transfer: true);
        }

        return $this->engine->decode($response, BulkJob::fromArray(...));
    }

    /**
     * @throws InvalidRequestException when the id is not a bulk job id (nothing is sent)
     * @throws EmailValidationException
     */
    public function get(string $jobId): BulkJob
    {
        $response = $this->engine->send('GET', '/v1/bulk/' . Engine::checkJobId($jobId));

        return $this->engine->decode($response, BulkJob::fromArray(...));
    }

    /**
     * Starts a job in `ready`; credits are held now.
     *
     * @throws EmailValidationException
     */
    public function start(string $jobId): BulkJob
    {
        $response = $this->engine->send('POST', '/v1/bulk/' . Engine::checkJobId($jobId) . '/start');

        return $this->engine->decode($response, BulkJob::fromArray(...));
    }

    /**
     * Cancels a job; unused credits are returned.
     *
     * @throws EmailValidationException
     */
    public function cancel(string $jobId): BulkJob
    {
        $response = $this->engine->send('DELETE', '/v1/bulk/' . Engine::checkJobId($jobId));

        return $this->engine->decode($response, BulkJob::fromArray(...));
    }

    /**
     * The result CSV (UTF-8 bytes, unchanged). For large files prefer {@see resultsStream()}.
     *
     * @param string|list<string>|null $filter         `all` (default), one status, or a list of statuses
     * @param string|null              $columns        `original` (default) or `email_only`
     * @param bool|null                $escapeFormulas server default true: cells starting with = + - @ are prefixed with '
     * @param string|null              $range          one part of the file, e.g. `bytes=0-1048575`, to resume a
     *                                                 download; needs filter `all` (or `valid`, `invalid` or
     *                                                 `unknown` alone with escapeFormulas false) and columns
     *                                                 `original`
     *
     * @throws InvalidRequestException when a range is asked for a shape that cannot be served in parts
     * @throws EmailValidationException
     */
    public function results(
        string $jobId,
        string|array|null $filter = null,
        ?string $columns = null,
        ?bool $escapeFormulas = null,
        #[\SensitiveParameter] ?string $range = null,
    ): string {
        return $this->fetchResults($jobId, $filter, $columns, $escapeFormulas, $range)->body();
    }

    /**
     * The result CSV as a readable stream positioned at its start (spooled to `php://temp`: memory up to 2 MB, then
     * a temporary file). Copy it with `stream_copy_to_stream()` and `fclose()` it. Same arguments as {@see results()}.
     *
     * @param string|list<string>|null $filter
     *
     * @return resource
     *
     * @throws EmailValidationException
     */
    public function resultsStream(
        string $jobId,
        string|array|null $filter = null,
        ?string $columns = null,
        ?bool $escapeFormulas = null,
        #[\SensitiveParameter] ?string $range = null,
    ) {
        return $this->fetchResults($jobId, $filter, $columns, $escapeFormulas, $range)->stream();
    }

    /**
     * Downloads the result CSV into a file (streamed, never held in memory) and returns the file's size in bytes.
     *
     * The bytes go into this job's own partial file beside `path`, `<path>.<job id>.<shape>.part` (shape
     * `<filter>-<columns>-<escaping>`, e.g. `results.csv.job_….all-original-escaped.part`), which is moved onto
     * `path` once the download is complete and checked. A file already at `path` is replaced only then; it is never
     * read, resumed or returned, so the same path can be reused for several jobs, and a failed call leaves it as it
     * was. With `resume` (the default) the call continues this job's partial file of the same shape (`Range:
     * bytes=<size>-`) when the shape can be served in parts (filter `all`, or `valid`, `invalid` or `unknown`
     * alone with `escapeFormulas: false`, and columns `original`); any other shape, or `resume: false`, starts from byte 0 (with `resume: false`
     * this job's partial file is replaced only once a 2xx answer brings bytes: a call that gets none leaves it as it
     * was). A failure while downloading keeps the partial file (for a shape that cannot be resumed it is deleted), so
     * the next call resumes;
     * a download that already wrote bytes is not retried. A second call after success downloads the file again. Run
     * one download per destination at a time. A symbolic link at `path` is followed (its target is replaced, the
     * partial file sits beside it), and a file at `path` keeps its permissions (not on Windows). The partial file is
     * readable only by its owner (so is a new file at `path`) and is never written through a link: a symbolic link or
     * other non-file at its name is refused before any request. After an
     * `unexpected_response` (the partial file does not match the result file) the same call fails the same way again:
     * call again with `resume: false` to start over.
     *
     * @param string|\SplFileInfo      $path   the file to write (replaced when the download is complete)
     * @param string|list<string>|null $filter `all` (default), one status, or a list of statuses
     *
     * @throws \InvalidArgumentException when the arguments are not valid (nothing is sent)
     * @throws \RuntimeException         when `path` is a directory, FIFO or device or a link that does not resolve
     *                                   or the partial file's name holds a link or other non-file (nothing is sent),
     *                                   or the partial file cannot be opened, written or moved onto `path`, or was
     *                                   replaced during the download
     * @throws InvalidRequestException   on a 416 that does not mark the partial file as complete (the partial file is
     *                                   deleted)
     * @throws EmailValidationException  `unexpected_response` when a partial answer does not continue the partial file
     *                                   or does not complete it
     */
    public function download(
        string $jobId,
        string|\SplFileInfo $path,
        bool $resume = true,
        string|array|null $filter = null,
        ?string $columns = null,
        ?bool $escapeFormulas = null,
    ): int {
        $resultsPath = '/v1/bulk/' . Engine::checkJobId($jobId) . '/results';
        $query = ['filter' => self::filter($filter), 'columns' => $columns, 'escape_formulas' => $escapeFormulas];
        $file = $path instanceof \SplFileInfo ? $path->getPathname() : $path;
        if ($file === '') {
            throw new \InvalidArgumentException('path must name a file.');
        }
        clearstatcache(true, $file);
        if (is_link($file)) {
            // followed to the real file, so the part sits beside it and the move replaces the target, never the link
            $resolved = realpath($file);
            if ($resolved === false) {
                throw new \RuntimeException('The download path is a symbolic link that does not resolve.');
            }
            $file = $resolved;
            clearstatcache(true, $file);
        }
        if (is_dir($file)) {
            throw new \RuntimeException('The download path is a directory.');
        }
        if (file_exists($file) && !is_file($file)) {
            throw new \RuntimeException('The download path is not a regular file.'); // a FIFO or a device
        }
        $original = $columns === null || $columns === 'original';
        $whole = $filter === null || $filter === 'all';
        $one = is_string($filter) ? $filter : ($filter !== null && count($filter) === 1 ? $filter[0] : null);
        // of the single statuses the API serves only these in parts: catch_all and disposable share one stored file,
        // so either alone is answered with the whole file, built on the fly
        $ranged = in_array($one, ['valid', 'invalid', 'unknown'], true);
        $resumable = $original && ($whole || ($ranged && $escapeFormulas === false));
        $shape = ($whole ? 'all' : (is_string($filter) ? $filter : implode('+', $filter)))
            . '-' . ($original ? 'original' : 'email_only')
            . '-' . ($escapeFormulas === false ? 'raw' : 'escaped');
        $part = $file . '.' . $jobId . '.' . $shape . '.part';
        $found = PartFile::found($part); // before any request: a link or other non-file there is refused
        $size = $found !== null && $found['size'] > 0 && $resume && $resumable && PartFile::continuable($found)
            ? $found['size']
            : 0;
        // `resume: false` (or a part that may not be continued) beside a partial file that could be resumed: the new
        // bytes go into a file of their own, so an answer that is not a 2xx (or none) leaves that partial file as it
        // was, as in the other SDKs
        $sinkPath = $size === 0 && $resumable && $found !== null && $found['size'] > 0
            ? $file . '.' . $jobId . '.' . $shape . '.new.part' // still a `*.part` file if a crash leaves it behind
            : $part;
        [$out, $ident] = $found !== null && $size > 0 ? PartFile::append($part, $found) : PartFile::create($sinkPath);
        $moved = false;
        try {
            if ($size === 0) {
                $response = $this->engine->send('GET', $resultsPath, $query, accept: 'text/csv', transfer: true, sink: $out);
                $length = self::append($response, $out);
            } else {
                $response = $this->engine->send(
                    'GET',
                    $resultsPath,
                    $query,
                    accept: 'text/csv',
                    headers: ['range' => 'bytes=' . $size . '-'],
                    transfer: true,
                    sink: $out,
                    pass: [416],
                );
                if ($response->status === 416) {
                    if (trim((string) $response->header('content-range')) !== 'bytes */' . $size) {
                        // the part is longer than the result file: not a prefix of it
                        $error = $this->engine->errorFrom($response);
                        fclose($out);
                        $out = null;
                        @unlink($part);
                        throw $error;
                    }
                    $response->close(); // the part is already complete
                    $length = $size;
                } elseif ($response->status === 206) {
                    $total = self::continuedTotal($response->header('content-range'), $size);
                    if ($total === null) {
                        $response->close();
                        throw $this->mismatch($response);
                    }
                    $length = self::append($response, $out);
                    if ($length !== $total) {
                        throw $this->mismatch($response);
                    }
                } else {
                    // the whole file (the API cannot serve this one in parts): written from byte 0, nothing appended
                    if (!ftruncate($out, 0) || !rewind($out)) {
                        $response->close();
                        throw new \RuntimeException('The download file could not be written.');
                    }
                    $length = self::append($response, $out);
                }
            }
            fclose($out);
            $out = null;
            PartFile::check($sinkPath, $ident); // still the file written: never a link put there meanwhile
            self::keepPermissions($file, $sinkPath);
            PartFile::check($sinkPath, $ident);
            if (!@rename($sinkPath, $file)) {
                throw new \RuntimeException('The download could not be moved onto the path.');
            }
            $moved = true;
            if ($sinkPath !== $part) {
                @unlink($part); // the old partial file: this call downloaded the whole file
            }

            return $length;
        } finally {
            if ($out !== null) {
                fclose($out);
            }
            if (!$moved) {
                $written = PartFile::sizeOf($sinkPath, $ident); // null: not the file written (never followed)
                if ($sinkPath !== $part) {
                    if ($written !== null && $written > 0) {
                        @rename($sinkPath, $part); // a 2xx began: its bytes replace the old partial file
                    } else {
                        @unlink($sinkPath); // no 2xx body: the old partial file stays for the next call
                    }
                } elseif (!$resumable || $written === 0) {
                    @unlink($part); // a part that cannot be continued (or holds nothing) is useless
                }
            }
        }
    }

    /**
     * Copies the permission bits of a regular file at `file` onto the part just before the move, so a file the caller
     * restricted (e.g. `0600`) stays restricted. Skipped on Windows (no POSIX permissions).
     */
    private static function keepPermissions(string $file, string $part): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        clearstatcache(true, $file);
        $perms = is_file($file) ? @fileperms($file) : false;
        if ($perms !== false && !@chmod($part, $perms & 07777)) {
            throw new \RuntimeException('The download file\'s permissions could not be set.');
        }
    }

    /**
     * The total of a `Content-Range: bytes <size>-<last>/<total>` that continues a partial file of `size` bytes, or
     * null when the header is missing, malformed or starts elsewhere.
     */
    private static function continuedTotal(#[\SensitiveParameter] ?string $contentRange, int $size): ?int
    {
        if (preg_match('/^bytes ([0-9]+)-([0-9]+)\/([0-9]+)\z/', trim((string) $contentRange), $m) !== 1) {
            return null;
        }

        return $m[1] === (string) $size && (int) $m[2] >= $size && (int) $m[3] > (int) $m[2] ? (int) $m[3] : null;
    }

    /** The error for an answer that does not continue, or does not complete, the partial file. */
    private function mismatch(#[\SensitiveParameter] Response $response): EmailValidationException
    {
        return new EmailValidationException(
            'The partial download does not match the result file.',
            $response->status,
            'unexpected_response',
            $this->engine->headerRequestId($response),
        );
    }

    /**
     * Polls a job and returns it once it is completed, failed, cancelled or expired, or once it is `ready` with an
     * `errorCode` (its start was refused, e.g. `insufficient_credits`: buy credits, then call {@see start()}).
     * Check `$job->status` before downloading results. A job created with `start: false` is analyzed first and then
     * waits in `ready` until you call {@see start()}: call `start()` once it is `ready` (a start while it is still
     * `analyzing` answers 409), then `wait()`.
     *
     * @param float                         $interval   seconds between polls (default 5, at least 1)
     * @param float|null                    $timeout    give up after this many seconds (default: never)
     * @param (callable(BulkJob): void)|null $onProgress called with each polled job
     *
     * @throws ConnectionException when the deadline passes (`timeout`)
     * @throws EmailValidationException
     */
    public function wait(string $jobId, float $interval = 5.0, ?float $timeout = null, ?callable $onProgress = null): BulkJob
    {
        Engine::checkJobId($jobId);
        $interval = is_nan($interval) ? 5.0 : max(1.0, $interval); // NAN would otherwise poll without pausing
        $deadline = $timeout === null ? null : self::monotonic() + $timeout;
        while (true) {
            $job = $this->get($jobId);
            if ($onProgress !== null) {
                $onProgress($job);
            }
            if ($job->isTerminal() || $job->isStuckReady()) {
                return $job;
            }
            if ($deadline !== null && self::monotonic() + $interval > $deadline) {
                // the id asked for, and the status only when it is one of ours: the answer could quote the key
                $state = in_array($job->status, Vocabulary::BULK_JOB_STATUSES, true) ? $job->status : 'in an unknown state';
                throw new ConnectionException(sprintf('Bulk job %s is still %s.', $jobId, $state), 0, 'timeout');
            }
            $this->engine->sleep($interval);
        }
    }

    /** @param string|list<string>|null $filter */
    private function fetchResults(
        string $jobId,
        string|array|null $filter,
        ?string $columns,
        ?bool $escapeFormulas,
        #[\SensitiveParameter] ?string $range,
    ): Response {
        $path = '/v1/bulk/' . Engine::checkJobId($jobId) . '/results';
        $query = ['filter' => self::filter($filter), 'columns' => $columns, 'escape_formulas' => $escapeFormulas];
        $ranged = $range !== null && $range !== '';
        $response = $this->engine->send('GET', $path, $query, accept: 'text/csv', headers: $ranged ? ['range' => $range] : [], transfer: true);
        if ($ranged && $response->status !== 206) {
            $response->close();
            throw $this->rangeRefused($response);
        }

        return $response;
    }

    private function rangeRefused(#[\SensitiveParameter] Response $response): InvalidRequestException
    {
        return new InvalidRequestException(
            'This download cannot be fetched in parts: use filter "all" (or valid, invalid or unknown alone with escapeFormulas false) and columns "original" with a range.',
            $response->status,
            'invalid_request',
            $this->engine->headerRequestId($response),
        );
    }

    /**
     * Appends a body the transport did not already write to the file (the built-in transport writes 2xx bodies there
     * directly and returns an empty one); returns the file's size.
     *
     * @param resource $out
     */
    private static function append(#[\SensitiveParameter] Response $response, $out): int
    {
        $in = $response->stream();
        try {
            if (stream_copy_to_stream($in, $out) === false) {
                throw new \RuntimeException('The download file could not be written.');
            }
        } finally {
            fclose($in);
        }
        fflush($out);
        $stat = fstat($out);

        return $stat === false ? 0 : $stat['size'];
    }

    /**
     * `all`, one status, or a non-empty list of statuses joined with `,`. Anything else (an empty list, `all` inside
     * a list, a status name retired before 1.0, an unknown value) is refused before any request.
     *
     * @param string|list<string>|null $filter
     */
    private static function filter(string|array|null $filter): ?string
    {
        if ($filter === null) {
            return null;
        }
        $message = 'filter must be "all", a status, or a non-empty list of statuses.';
        if (is_string($filter)) {
            if ($filter !== 'all' && !Vocabulary::isStatus($filter)) {
                throw new \InvalidArgumentException($message);
            }

            return $filter;
        }
        if ($filter === []) {
            throw new \InvalidArgumentException($message);
        }
        foreach ($filter as $part) {
            if (!is_string($part) || !Vocabulary::isStatus($part)) { // `all` is not a status: never inside a list
                throw new \InvalidArgumentException($message);
            }
        }

        return implode(',', $filter);
    }

    /** The caller's `Idempotency-Key`, checked, or a new random one for this call. */
    private static function listKey(#[\SensitiveParameter] ?string $given): string
    {
        if ($given === null) {
            return bin2hex(random_bytes(16));
        }
        if (preg_match('/^[\x21-\x7e]{1,255}\z/', $given) !== 1) {
            throw new \InvalidArgumentException('idempotencyKey must be 1 to 255 visible ASCII characters without spaces.');
        }

        return $given;
    }

    private static function fileBody(#[\SensitiveParameter] mixed $file): string
    {
        if (is_string($file)) {
            return $file;
        }
        if ($file instanceof \SplFileInfo) {
            $path = $file->getPathname();
            $contents = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
            if ($contents === false) {
                throw new \InvalidArgumentException('file could not be read.');
            }

            return $contents;
        }
        if (is_resource($file) && get_resource_type($file) === 'stream') {
            $contents = stream_get_contents($file);
            if ($contents === false) {
                throw new \InvalidArgumentException('file could not be read.');
            }

            return $contents;
        }
        throw new \InvalidArgumentException('file must be a string, a readable stream or an \SplFileInfo.');
    }

    private static function monotonic(): float
    {
        return hrtime(true) / 1e9;
    }
}
