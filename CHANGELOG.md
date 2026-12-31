# Changelog

All notable changes to the PHP SDK. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
the SDK follows [Semantic Versioning](https://semver.org/): a new vocabulary value, option or operation is a minor
release; a removed or renamed public symbol is a major one.

## [1.3.1] - 2026-12-31

### Changed

- `Response` objects refuse `serialize()`, like `Request` objects: store the status and the body instead.
- `getPrevious()` of a connection error gives the class and the message of a transport's exception, not that exception.

### Fixed

- Security fixes. Please update to 1.3.1.

## [1.3.0] - 2026-12-29

### Added

- The reason `unspecified` (`Reason::UNSPECIFIED`): an `invalid` address whose exact cause is not known. Its action is
  `remove`, as for every other `invalid`.

## [1.2.1] - 2026-12-26

### Fixed

- A results download that moved could end as a `timeout` up to a second too early: libcurl's own check of the speed cut
  it. That check now has a second more than the SDK's own bound, which decides.

## [1.2.0] - 2026-12-23

### Added

- `bulk->create()` sends an `Idempotency-Key`, the same on every attempt of one call, so a list sent again after a lost
  answer makes one job and is charged once. It is now retried after a network failure or a timeout, and after a `409`
  with `Retry-After` (the first upload is still being stored). `idempotencyKey` sets your own key, for a program that
  may run twice.

### Fixed

- Security fixes. Please update to 1.2.0.
- `validate()`, `bulk->start()` and `bulk->cancel()` are sent again after a `429` or `503` only when the answer is the
  API's own. The error page of a proxy or gateway in between does not say whether the API got the request, and a check
  sent twice is charged twice: the call now ends with the error. Reads, and `bulk->create()` with its key, are sent
  again as before.
- Results are taken only from an answer that says `text/csv`. When something in between answers with a web page (a
  company proxy, the sign-in page of a hotel network), the call ends with an error that names the status and the type.
  Before, that page was handed over as the results, and a download replaced an older file with it. If you put an HTTP
  client of your own into the SDK, it has to pass the answer's `Content-Type` on: without it, results are refused.

## [1.1.1] - not released separately (included in 1.2.0)

Bug fixes, and one stricter check: the base URL must be `https://` (plain `http://` only to `localhost`, `127.0.0.1` or
`[::1]`) and must name a host, so a mistyped one fails when the client is created.

### Changed

- `baseUrl` must be an `https://` URL; plain `http://` is accepted only for `localhost`, `127.0.0.1` and `[::1]` (local
  testing). Any other `http://` base URL is now refused when the client is created.
- `composer.json` no longer has `autoload-dev` and `scripts`: they named `tests/` and PHPUnit, which the package does
  not hold. Nothing changes for code that uses the package.
- Docs: the README and the doc comment give the validate `timeout` argument as 5 to 15 seconds with a service default of
  10 (since 2026-11-10); the 1.1.0 README still said 15. Nothing changes in the code: the SDK sends no `timeout` unless
  you pass one.
- Docs: a `bulk->create()` that ends in a `timeout` or `connection_error` may still have created the job (and, unless
  `start` was off, charged it). The README says to look for it under **Bulk lists** in the dashboard before uploading
  the list again. A webhook reaches only the job's own `webhookEndpointId` endpoint, and only when the job ends.
- A list of addresses may take up to 32 seconds longer than `timeout`.
- `download()` writes a `.part` file beside the path and moves it onto the path when complete. A second call downloads
  again.

### Fixed

- Reliability fixes for list runs. Please update.
- Fixes for list downloads. Please update to 1.2.0.
- Docs: the README says that the results have readonly properties. The 1.1.0 README said readonly classes; they are final
  classes with readonly properties.
- A `baseUrl` that names no host is now refused with `InvalidArgumentException` when the client is created, instead of
  creating a client whose every call fails. That covers `https:///v1` (`v1` is a path, not a host; `https://` and
  `https:///` were already refused). It also covers an authority with only a user info, a port or empty brackets
  (`https://user@/v1`, `https://:8443`, `https://[]`), `https://[::]`, a host of only dots, a bad percent escape, and a
  percent-encoded dot or space. A host with an ASCII space or control character is refused the same way, so a base URL
  read from an env file with a trailing newline now fails at construction.
- Transfers (`bulk->create(file: …)`, `results()`, `resultsStream()`, `download()`) work on PHP 8.1 again: the built-in
  cURL transport used `CURLOPT_XFERINFOFUNCTION`, which PHP has only from 8.2, and now falls back to
  `CURLOPT_PROGRESSFUNCTION` where it is missing.
- A `Retry-After` HTTP date whose day name does not match its date is now read as written. PHP's date parser moved it to
  the next day of that name (`Mon, 06 Nov 1994 08:49:37 GMT`, a Sunday, became 7 November).
- Docs: the README says a webhook without `type` or `timestamp` reads them as `''`, as the code always did (it said
  null).

### Security

- Security fixes. Please update to 1.2.0.

## [1.1.0] - 2026-11-06

### Fixed

- Reliability fixes for list runs. Please update.
- Transfers (a file upload, `results()`, `resultsStream()`) use `timeout` as an idle timeout (no byte sent or
  received for that long) instead of a cap on the whole transfer, so a slow but progressing large file is no longer
  cut and retried from the start. JSON calls keep the whole-attempt bound. Until the answer starts, an upload may
  wait `timeout + min(size, 4 MiB) ÷ 128 KiB/s` without visible progress (bytes still draining from the system's
  send buffer), so an upload is not cut at its end after the service received it.
- A `range` request (`results(range:)`, a `download()` resume) answered with the whole file is refused as soon as
  the answer starts, without reading the file first.
- Uploads over 1 MiB are streamed from the request body instead of copied into cURL, so a 100 MB list is held once.
- A bulk job's `counts` keeps statuses this version does not know (`toArray()` gives back every key received).
- `filter: []`, `all` inside a list and status names retired before 1.0 throw `\InvalidArgumentException` before
  anything is sent (an empty list used to send `filter=`).
- `Webhook::verify()` returns any signed JSON object as the event (a missing or non-string `type` or `timestamp`
  reads as `''`; both stay `string`); a body that is not a JSON object throws `The webhook body is not JSON.` (the
  extra message "not a webhook event" is gone). Signatures joined with `, ` verify too, and header names that differ
  only in case are joined (not only the first).
### Added

- `Client::withTimeout(float $timeout)`: a copy of the client with another per-attempt timeout (the per-call
  timeout), sharing its key, base URL, retry settings and transport.
- `bulk->download(string $jobId, string|SplFileInfo $path, bool $resume = true, …): int` writes the result CSV
  straight into a file and resumes a partial one (`Range: bytes=<size>-`).
- `bulk->create(file: new SplFileInfo('list.csv'))` uploads a file by path.
- `StatusCounts::get(string $status)`; `Request::$transfer` and `Request::$sink` for custom transports.

### Security

- Security fixes. Please update to 1.1.0 or later.

## [1.0.0] - 2026-11-04

### Added

- `Client` for the email-validation.org REST API v1: `validate()`, `credits()`, `usage()`, `status()`.
- Bulk jobs on `$client->bulk`: `create()` (from a list or a CSV / plain-text file or stream), `get()`, `start()`,
  `cancel()`, `results()`, `resultsStream()` (spooled to `php://temp`) and `wait()` (with `onProgress`).
- Typed readonly models (`ValidationResult`, `Credits`, `UsageResponse`, `BulkJob`, `ServiceStatus`,
  `WebhookEvent` …) with `fromArray()` / `toArray()` and `json_encode()` support; unknown fields are ignored and
  unknown enum values are kept as strings.
- Exceptions under `EmailValidation\Exception\` extending `EmailValidationException`, with `status`, `errorCode`,
  `requestId` and `retryAfter`.
- Automatic retries of 429 and 503 answers (honouring `Retry-After`, capped by `maxRetryWait`) and of failed reads;
  per-attempt `timeout`.
- `Webhook::verify()` and `Webhook::sign()` (Standard Webhooks scheme, constant-time comparison).
- `Vocabulary` lists and predicates, named constants (`Status`, `Reason`, `Action`, `SmtpProvider`,
  `BulkJobStatus`, `ErrorCode`, `WebhookEventType`), `Vocabulary::sandboxAddress()`.
- `TransportInterface` with the built-in `CurlTransport` (redirects never followed).
