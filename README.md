# email-validation.org PHP SDK

Official PHP client for the [email-validation.org](https://email-validation.org) API: validate single addresses,
read credits, usage and service status, run bulk jobs and verify webhook signatures. Typed results (readonly
properties), typed exceptions, automatic retries. PHP 8.1+, no dependencies beyond ext-curl and ext-json (tested on
PHP 8.5).

Documentation: https://email-validation.org/docs/sdks/php/

## Install

In a terminal (on Windows: PowerShell), make a project folder, then add the SDK with
[Composer](https://getcomposer.org/), which creates the project's `composer.json`:

```bash
mkdir ev-quickstart
cd ev-quickstart
composer require email-validation/sdk
```

Requires PHP 8.1 or later with the `curl` and `json` extensions (both are part of most PHP builds).

On Windows, PHP from windows.php.net ships with the `curl` extension turned off and no list of trusted certificates.
In PHP's `php.ini` (copy `php.ini-development` to `php.ini` in PHP's folder if there is none), remove the `;` before
`extension=curl` and `extension=openssl`, save [cacert.pem](https://curl.se/docs/caextract.html) in PHP's folder and
point `curl.cainfo` at it, for example `curl.cainfo = "C:\php\cacert.pem"`. Without the first, Composer stops
with `requires ext-curl`; without the second, every call fails with `The API could not be reached.`, and the cause behind
it is `cURL error 60` (`$e->getPrevious()?->getPrevious()?->getMessage()` shows it). To mend it, set `curl.cainfo` as
above and start the program again: `php --ini` names the `php.ini` that PHP reads. Check with `php -m`: the list
shows `curl`.

## Quick start

Save this as `index.php` in the folder:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use EmailValidation\Client;

$client = new Client(apiKey: (string) getenv('EV_API_KEY'));

$result = $client->validate('accepted@sandbox.email-validation.org'); // free test address
echo $result->status, ' ', $result->reason, ' ', $result->action, PHP_EOL; // valid accepted send
```

Create a key under [API keys](https://email-validation.org/app/api-keys/)
([quickstart step 1](https://email-validation.org/docs/quickstart/#key)). The code reads it from the `EV_API_KEY`
environment variable. In the same terminal, run the line for your system, paste the key and press Enter (the key does
not show). In Command Prompt (cmd.exe), run `set /p EV_API_KEY=` instead and paste the key: Command Prompt shows it as
you paste, so run `cls` afterwards to clear the screen.

```bash
# bash or zsh
read -rs EV_API_KEY && export EV_API_KEY
```

```powershell
# Windows PowerShell 5.1 and PowerShell 7 (this window only)
$env:EV_API_KEY = [Net.NetworkCredential]::new('', (Read-Host -AsSecureString)).Password
```

Then run it in the same terminal:
```bash
php index.php
```

Every result has one of five statuses: `valid`, `invalid`, `catch_all`, `unknown` or `disposable`. Keep the key on the
server. Construct the client once and reuse it.

## Client options

```php
<?php

use EmailValidation\Client;
use EmailValidation\Vocabulary;

$client = new Client(
    apiKey: (string) getenv('EV_API_KEY'),
    baseUrl: Vocabulary::EU_BASE_URL, // validated and stored in the EU
    timeout: 20.0,
    maxRetries: 3,
    maxRetryWait: 5.0,
);

$patient = $client->withTimeout(120.0); // the same client with another timeout, for some calls
```

| Option | Default | Meaning |
|---|---|---|
| `apiKey` | required | your API key (`ev_live_…`), visible ASCII characters only (no whitespace) |
| `baseUrl` | `https://api.email-validation.org` | `Vocabulary::EU_BASE_URL` (`https://api-eu.email-validation.org`) for EU data residency: the same API, validated and stored in the EU (https://email-validation.org/docs/eu-data-residency/) |
| `timeout` | `30.0` | seconds per attempt, positive. For JSON calls it bounds the whole attempt (connect, send, the full answer); a `bulk->create(emails: …)` list gets the time to send up to 4 MiB of it at 128 KiB/s on top (at most 32 s more). For transfers (a file upload, `results()`, `resultsStream()`, `download()`) it is an idle timeout: the attempt fails when connecting takes longer, or when no byte is sent or received for that long; there is no total cap, so a slow but progressing 100 MB transfer is never cut |
| `maxRetries` | `2` | retries after the first attempt (negative values count as 0) |
| `maxRetryWait` | `10.0` | the longest single wait before a retry that the client accepts, in seconds |
| `transport` | `CurlTransport` | the HTTP client (see "Bring your own HTTP client") |

`withTimeout(float $timeout): Client` is the per-call timeout (`request_timeout` in the other SDKs): a cheap copy of
the client with another `timeout`, sharing the key, base URL, retry settings and transport; the original keeps its
own. Use it for one call (`$client->withTimeout(5.0)->credits()`) or keep it for a group of calls (every poll of
`bulk->wait()` made through it uses it).

## Validate an address

`validate(string $email, ?string $ipAddress = null, ?int $timeout = null, ?bool $fresh = null): ValidationResult`

| Argument | Meaning |
|---|---|
| `email` | the address, sent as is |
| `ipAddress` | the sign-up IP address, for fraud signals |
| `timeout` | seconds the service may spend on the check, 5 to 15 (server default 10); keep the client `timeout` a few seconds above it |
| `fresh` | `true` checks again even when the address was checked in the last 12 months (by default such a check's definite result may be returned; `processedAt` is when the answer was produced) |

```php
<?php

use EmailValidation\Action;
use EmailValidation\Client;

$client = new Client(apiKey: (string) getenv('EV_API_KEY'));
$result = $client->validate('accepted@sandbox.email-validation.org', ipAddress: '203.0.113.7', timeout: 10);

if ($result->action === Action::REMOVE) {
    // do not send to this address
} elseif ($result->didYouMean !== null) {
    echo 'Did you mean ', $result->didYouMean, '?', PHP_EOL;
}
```

The `ValidationResult` has the API's fields as camelCase readonly properties: `email`, `status`, `reason`,
`action`, `account`, `domain`, `didYouMean`, `freeEmail`, `roleAccount`, `disposable`, `catchAllDomain`, `mxFound`,
`mxRecord`, `smtpProvider`, `domainAgeDays`, `processedAt`, `creditsUsed`, `requestId`. `toArray()` (and
`json_encode()`) give back the API's snake_case JSON.

- `action` is `send`, `send_with_caution`, `remove` or `retry_later`. Spam traps and frequent complainers are
  `valid` with the action `remove` (reason `spamtrap` / `complainer`). Compare them with the constants of `Status`,
  `Reason`, `Action` and `SmtpProvider`.
- A check costs 1 credit (`creditsUsed`); `unknown` results, malformed addresses and sandbox addresses are free.
- Sandbox addresses `<reason>@sandbox.email-validation.org` return that reason and cost no credits:
  `Vocabulary::sandboxAddress(Reason::CATCH_ALL)`.
- Values the API adds after this SDK was released (a new reason, provider, job status or count) are kept as plain
  strings: decoding never fails on them.

## Credits, usage and status

```php
<?php

use EmailValidation\Client;

$client = new Client(apiKey: (string) getenv('EV_API_KEY'));

$credits = $client->credits();
echo $credits->balance, PHP_EOL;
foreach ($credits->lots as $lot) {
    echo $lot->remaining, ' expire at ', $lot->expiresAt, PHP_EOL; // soonest-expiring first
}

$usage = $client->usage(from: '2026-12-01', to: '2026-12-20'); // by day (default), in the last 90 days
foreach ($usage->days() as $day) {
    echo $day->date, ': ', $day->creditsUsed, PHP_EOL;
}
$byKey = $client->usage(from: '2026-12-01', to: '2026-12-20', groupBy: 'key');
foreach ($byKey->keys() as $key) {
    echo $key->name ?? '(deleted key)', ': ', $key->creditsUsed, PHP_EOL;
}

$status = $client->status();
echo $status->status, ' ', $status->components->api, PHP_EOL; // operational | degraded | outage
```

- `credits(): Credits`: `balance`, `debt`, `pending`, `lots` (`CreditLot`: `remaining`, `expiresAt`).
- `usage(?string $from = null, ?string $to = null, ?string $groupBy = null): UsageResponse`: dates are `YYYY-MM-DD`
  (UTC); `groupBy` is `day` (default) or `key`. `from`, `to`, `groupBy`, `totals` (`creditsUsed`, `byStatus`) and
  `items`; `days()` returns the `UsageDay` items (`date`, `creditsUsed`, `byStatus`), `keys()` the `UsageByKey` items
  (`keyId`, `name`, `last4`, `creditsUsed`).
- `status(): ServiceStatus`: `status`, `components` (`website`, `api`, `bulk`, `signIn`, `payments`, `support`),
  `updatedAt`.

## Bulk jobs

Bulk jobs need a key with the `bulk` scope.

Each example below creates exactly one job and follows that job's id: copy one of them, not several (every `create`
is a new job, and a job that starts uses credits).

```php
<?php

use EmailValidation\Client;
use EmailValidation\Model\BulkJob;

$client = new Client(apiKey: (string) getenv('EV_API_KEY'));

// from a list (sent as JSON, up to 100,000 addresses)
$job = $client->bulk->create(emails: [
    'accepted@sandbox.email-validation.org',
    'no_mailbox@sandbox.email-validation.org',
]);

$job = $client->bulk->wait($job->id, onProgress: function (BulkJob $job): void {
    echo $job->status, ' ', $job->processed, '/', $job->uniqueEmails ?? '?', PHP_EOL;
});

if ($job->status === 'completed') {
    $bytes = $client->bulk->download($job->id, "results-{$job->id}.csv"); // into a file, resumed if interrupted
    $csv = $client->bulk->results($job->id, filter: ['valid', 'catch_all']); // or the whole CSV as a string
    $part = $client->bulk->results($job->id, range: 'bytes=0-1048575'); // or one part of it
} else {
    // failed, cancelled or expired; or still ready: it could not start, e.g. insufficient_credits (buy credits, then
    // $client->bulk->start($job->id))
    throw new RuntimeException("job {$job->id}: {$job->status} (" . ($job->errorCode ?? '-') . ')');
}
```

Or from a file (CSV, or one address per line; up to 100 MB): a path (`SplFileInfo`), a stream (`fopen(…, 'rb')`) or
the contents as a string; then fetch the results as above:

```php
<?php

use EmailValidation\Client;

$client = new Client(apiKey: (string) getenv('EV_API_KEY'));

$job = $client->bulk->create(file: new SplFileInfo('list.csv'), column: 'email', hasHeader: true);
$job = $client->bulk->wait($job->id);
echo $job->status, PHP_EOL;
```

This is your own list: the job starts by itself and spends credits, at most one for each address.

Created with `start: false`, a job is analyzed first and then waits in `ready` until you start it: call `start()` once
it is `ready` (a start while it is still `analyzing` answers `409`), then `wait()`. First see how many addresses it has:

```php
<?php

use EmailValidation\Client;

$client = new Client(apiKey: (string) getenv('EV_API_KEY'));

$draft = $client->bulk->create(emails: ['accepted@sandbox.email-validation.org'], start: false);

// start: false: the job is analyzed first, and a start before it is ready answers 409. Poll until it is ready.
$deadline = time() + 600;
while ($draft->status === 'analyzing' && time() < $deadline) {
    sleep(5);
    $draft = $client->bulk->get($draft->id);
}
if ($draft->status !== 'ready') {
    throw new RuntimeException("not ready: {$draft->status}"); // still analyzing at the deadline, or failed
}

echo $draft->id, ': ', $draft->uniqueEmails, ' addresses to check', PHP_EOL;
```

Stop here and look at the number: nothing has started, and nothing is charged yet. Starting a list of your own spends
credits, at most one for each address counted. To start it, use the id printed above:

```php
<?php

use EmailValidation\Client;

$client = new Client(apiKey: (string) getenv('EV_API_KEY'));

$jobId = 'job_3Fv8QpL2xM7nC1rT9kW4yB'; // the id printed above
$client->bulk->start($jobId);
$job = $client->bulk->wait($jobId);
echo $job->status, PHP_EOL;
```

| Method | Request |
|---|---|
| `create(?array $emails = null, $file = null, string $contentType = 'text/csv', int\|string\|null $column = null, ?bool $hasHeader = null, ?bool $start = null, ?string $webhookEndpointId = null, ?string $idempotencyKey = null): BulkJob` | `POST /v1/bulk` |
| `get(string $jobId): BulkJob` | `GET /v1/bulk/{id}` |
| `start(string $jobId): BulkJob` | `POST /v1/bulk/{id}/start` (credits are held now) |
| `cancel(string $jobId): BulkJob` | `DELETE /v1/bulk/{id}` (unused credits are returned) |
| `wait(string $jobId, float $interval = 5.0, ?float $timeout = null, ?callable $onProgress = null): BulkJob` | polls `get()` |
| `results(string $jobId, string\|array\|null $filter = null, ?string $columns = null, ?bool $escapeFormulas = null, ?string $range = null): string` | `GET /v1/bulk/{id}/results`, the whole CSV |
| `resultsStream(…same arguments…)`: a stream resource | the same download as a readable stream |
| `download(string $jobId, string\|SplFileInfo $path, bool $resume = true, string\|array\|null $filter = null, ?string $columns = null, ?bool $escapeFormulas = null): int` | the same download written into a file (through its partial file, then moved onto `path`); returns its size |

- `create()`: pass exactly one of `emails` (a list of strings; one address as a plain string is a `TypeError`) and
  `file`: a path as `new SplFileInfo('list.csv')`, a readable stream, or the file's contents as a string (a string is
  always content, never a path). A stream is read to its end because the API needs a known length and a retry sends
  the same bytes; the upload is sent with `Content-Length`. `contentType` is `text/csv` or `text/plain`. `column` is
  the address column (1 to 512, or a header name). `start: false` creates the job in `ready` without starting it.
  `webhookEndpointId` notifies a webhook endpoint when the job ends. `idempotencyKey` keeps a list from being checked
  twice (see [Retries, timeouts and cancellation](#retries-timeouts-and-cancellation)).
- `wait()` returns once the job is `completed`, `failed`, `cancelled` or `expired`, or once it is `ready` with an
  `errorCode` (its start was refused, for example `insufficient_credits`: buy credits, then call `start()`). Check
  `$job->status` before downloading results. `interval` is at least 1 second. With `timeout`, a
  `ConnectionException` (`timeout`, "Bulk job job_… is still running.") is thrown when the next poll would pass the
  deadline. A job created with `start: false` waits in `ready` until you call `start()`, so call `start()` before
  `wait()`.
- `results()`: `filter` is `all` (default), one status, or a non-empty list of statuses (`all` never inside a list;
  a name that is not one of the five statuses is refused; for example `['catch_all', 'disposable']` gives both).
  `columns` is `original` (default) or `email_only`; `escapeFormulas` (server default true) prefixes cells starting with
  `= + - @` with `'`. The CSV bytes come back unchanged. A bad `filter` throws
  `\InvalidArgumentException` before anything is sent.
- `resultsStream()` returns the CSV as a readable stream positioned at its start (spooled to `php://temp`: memory up
  to 2 MB, then a temporary file). Copy it and close it:

  ```php
  <?php

  $out = fopen('results.csv', 'wb');
  $in = $client->bulk->resultsStream($job->id);
  stream_copy_to_stream($in, $out);
  fclose($in);
  fclose($out);
  ```

- `range` (for example `bytes=0-1048575`) fetches one part of the file. It needs filter `all` (or `valid`, `invalid` or
  `unknown` alone with `escapeFormulas: false`) and columns `original`; any other shape throws `InvalidRequestException` instead of
  returning the whole file, so appended parts never duplicate data. The built-in transport refuses such an answer as
  soon as it starts, without reading the file it would have sent.
- `download()` streams the CSV (never held in memory) into the job's own partial file beside `path`,
  `<path>.<job id>.<shape>.part` (the shape is `<filter>-<columns>-<escaping>`, so `results.csv` becomes
  `results.csv.job_….all-original-escaped.part`), and moves it onto `path` once it is complete. A file already at
  `path` is replaced only then, and left exactly as it was if the call fails: it is never read, resumed or returned,
  so the same path can be reused for every job. With `resume` (the default) the call continues that job's partial
  file of the same shape (`Range: bytes=<size>-`), never the file at `path`; resuming needs the same shapes as
  `range`, and any other shape (or `resume: false`) starts from byte 0. A failure while downloading keeps the partial
  file (a shape that cannot be resumed deletes it): call `download()` again to resume. A second call after success
  downloads the file again. A partial answer that does not continue the partial file throws
  `EmailValidationException` (`unexpected_response`, "The partial download does not match the result file."); call
  again with `resume: false` to start over. Run one download per path at a time: two downloads of the same job
  to the same `path` share one partial file. A symbolic link at `path` is followed (its target is replaced), and the
  file keeps its permissions (not on Windows). A directory or other non-file at `path` is refused before any request
  (`\RuntimeException`). The partial file is readable only by its owner (so is a new file at `path`), and a symbolic
  link or other non-file at its name is refused before any request (`\RuntimeException`). Leftover `*.part` files of
  other jobs or options beside `path` can be deleted.
- Job ids are checked before anything is sent: a value that is not `job_` followed by 22 letters and digits throws
  `InvalidRequestException` (status 0).
- `BulkJob` has the API's fields as camelCase readonly properties (`id`, `status`, `filename`, `totalRows`,
  `uniqueEmails`, `duplicates`, `syntaxInvalid`, `localAnswered`, `processed`, `creditsReserved`, `creditsCharged`,
  `counts`, `errorCode`, `webhookEndpointId`, `createdAt`, `startedAt`, `finishedAt`, `expiresAt`) plus
  `isTerminal()` and `isStuckReady()`. `counts->get('catch_all')` also reads a status added after this SDK version.

## Handle errors

Every API or network failure throws an exception extending `EmailValidation\Exception\EmailValidationException`.
Branch on the class or on `errorCode`, never on the message (it is for people and may change).

| Property / getter | Meaning |
|---|---|
| `status` / `getStatus()` | HTTP status, or `0` when no answer arrived (or the call was refused before sending) |
| `errorCode` / `getErrorCode()` | an API error code (`insufficient_credits`, `rate_limited` …) or a client code: `connection_error`, `timeout`, `unexpected_response` |
| `getMessage()` | the API's message, or the SDK's text |
| `requestId` / `getRequestId()` | our id for the request: quote it to support |
| `retryAfter` / `getRetryAfter()` | whole seconds from `Retry-After`, or null |
| `getPrevious()` | the text of the underlying transport error, when there is one |

`getCode()` (PHP's integer code) holds the HTTP status too.

| Exception (`EmailValidation\Exception\…`) | When |
|---|---|
| `InvalidRequestException` | 400 `invalid_request`, 411 `length_required`, 413 `payload_too_large`, any other 4xx, a malformed job id (status 0), a range download answered without 206 |
| `AuthenticationException` | 401 `unauthorized` |
| `InsufficientCreditsException` | 402 `insufficient_credits` (nothing was charged) |
| `PermissionDeniedException` | 403 `forbidden`, `forbidden_origin` |
| `NotFoundException` | 404 `not_found` |
| `ConflictException` | 409 `conflict` |
| `RateLimitException` | 429 `rate_limited`, `abuse_throttled`, `key_daily_cap` |
| `ServiceUnavailableException` | 503 `service_unavailable`, `upstream_capacity` |
| `ServerException` | 500 `internal_error`, any other 5xx, and any other unexpected status (such as a redirect, which is never followed) |
| `ConnectionException` | no answer: network failure (`connection_error`), attempt timeout or `bulk->wait()` deadline (`timeout`) |
| `EmailValidationException` itself | a 2xx answer that is not JSON (or not the expected shape): `unexpected_response` |

Mistakes in the arguments (an empty key, a base URL that is not https (plain http only to `localhost`, `127.0.0.1` or `[::1]`), both `emails` and `file`, a bad `filter` …)
throw PHP's `\InvalidArgumentException` before anything is sent. Webhook checks throw
`WebhookVerificationException`, which is not part of this family.

```php
<?php

use EmailValidation\Client;
use EmailValidation\Exception\AuthenticationException;
use EmailValidation\Exception\ConnectionException;
use EmailValidation\Exception\EmailValidationException;
use EmailValidation\Exception\InsufficientCreditsException;
use EmailValidation\Exception\RateLimitException;

$client = new Client(apiKey: (string) getenv('EV_API_KEY'));

try {
    $result = $client->validate('accepted@sandbox.email-validation.org');
} catch (InsufficientCreditsException $e) {
    // buy a credit pack; nothing was charged
} catch (RateLimitException $e) {
    $wait = $e->retryAfter; // seconds, or null
} catch (AuthenticationException $e) {
    // check the key
} catch (ConnectionException $e) {
    // no answer: $e->errorCode is "connection_error" or "timeout"
} catch (EmailValidationException $e) {
    error_log(sprintf('email-validation: %s (%d, request %s)', $e->errorCode, $e->status, $e->requestId ?? '-'));
}
```

An exception's string form shows its class, status, code, request id and message. It never contains the API key,
the request body or the checked address.

## Retries, timeouts and cancellation

- The API's answers `429` and `503` are never charged, so they are retried for every request, POST included, waiting
  `Retry-After` seconds when the answer has one (otherwise exponential backoff with jitter: 0.25 to 0.5 s, then 0.5 to 1
  s, 1 to 2 s, up to 4 to 8 s), up to `maxRetries` times. If the wait would be longer than `maxRetryWait`, the error is
  thrown at once.
- A `429` or `503` of something in between (a proxy, a gateway) does not say whether the API got the request: after it
  only a read, and a list with its `Idempotency-Key`, are sent again. A check sent twice could be charged twice.
  Starting a list again yourself is safe: a list that has begun is returned as it is and charged once, so do not cancel
  it because of such an answer.
- Results are taken only from an answer that says `text/csv`. A web page in its place (a company proxy, the sign-in page
  of a hotel network) is an error that names the status and the type, and an older results file stays as it was. If you
  put an HTTP client of your own into the SDK, it has to pass the answer's `Content-Type` on: without it, results are
  refused.
- `key_daily_cap` (429) is not retried: the key's daily cap resets the next day.
- A network failure or timeout is retried only for reads (GET) and `bulk->create()`. A validation, a bulk start or
  cancel that reached the service may already have been charged or applied, so it is never sent again after no answer.
  The built-in transport sends every request on a fresh connection that is closed afterwards, so cURL cannot resend it
  by itself either (version 1.0.0 reused connections, and cURL could send such a request a second time when a reused
  connection broke before the answer). Each request therefore opens its own connection (one TCP and TLS handshake, also
  in a long-lived worker).
- `bulk->create()` sends an `Idempotency-Key`, the same on every attempt of one call, so a list whose answer was lost
  is sent again and still makes one job, charged once. That key is random and ends with the call. **If your program
  may run twice** (a cron job, a queue, a restart), pass your own `idempotencyKey`, the same for the same list, such
  as the SHA-256 of the file: within 24 hours the API answers with the first job, also when that one failed or was
  canceled. The API does not compare the content: another list of the same size under the same key gets the first job.
  The same key with another size, type or option is a `ConflictException`. A conflict with a `Retry-After` means the
  first upload is still being stored: look for its job before you send the list without that key.
- A `bulk->create()` that still ends in a `timeout` or `connection_error` may have created the job: the service can
  receive the whole list after the SDK stopped waiting, and unless you passed `start: false` that job runs and is
  charged. Call it again with the same key of your own. Without one, before you upload the list again, look for the
  job under **Bulk lists** in the dashboard (jobs created through the API are listed there too, as "Untitled list"
  with their upload time). A webhook cannot tell you: a job created through the API sends `bulk.completed` /
  `bulk.failed` only to the endpoint you passed as `webhookEndpointId`, and only when the job ends.
- A download that already wrote bytes into its partial file is not retried: call `download()` again to resume.
- Nothing else is retried (400 to 428, 500, 502, 504 …).
- `timeout` bounds each attempt, not the whole call: the whole attempt for JSON calls, an idle timeout (no byte for
  that long) for uploads and results downloads. cURL counts an upload's bytes when the system takes them, not when
  they leave the machine, so until the answer starts an upload may wait `timeout` plus the time its first 4 MiB take
  at 128 KiB/s (at most `timeout` + 32 s) without visible progress. `withTimeout()` changes it for some calls. The `validate()`
  `timeout` argument (5 to 15 s) is the time the service may spend; keep the client `timeout` a few seconds above it.
- Cancellation is not available in this language (PHP has none for synchronous calls); bound calls with `timeout`,
  `withTimeout()` and `maxRetries`.

## Verify webhooks

Deliveries are signed with the Standard Webhooks scheme. Verify them with the raw request body, before parsing it:

```php
<?php

use EmailValidation\Exception\WebhookVerificationException;
use EmailValidation\Webhook;

$payload = file_get_contents('php://input');

try {
    $event = Webhook::verify($payload, getallheaders(), (string) getenv('EV_WEBHOOK_SECRET'));
} catch (WebhookVerificationException $e) {
    http_response_code(400);
    exit;
}

// deduplicate on the webhook-id header: retries reuse it
switch ($event->type) {
    case 'bulk.completed':
    case 'bulk.failed':
        $jobId = $event->data['job_id'];
        break;
    case 'credits.low':
        $balance = $event->data['balance'];
        break;
    case 'webhook.test': // sent by "Send test" in the dashboard
        break;
}
http_response_code(204); // answer 2xx quickly; do slow work later
```

- `Webhook::verify(string $payload, array $headers, string $secret, int $tolerance = 300, ?int $now = null): WebhookEvent`.
  Headers can be `getallheaders()`, a PSR-7 `getHeaders()` array or `$_SERVER`; names are matched in any case, and
  a header with several values is joined with spaces (signatures joined with `, ` verify too). The timestamp must be
  within `tolerance` seconds of now (`Vocabulary::DEFAULT_WEBHOOK_TOLERANCE`, 300).
- It throws `WebhookVerificationException` with one of these messages: `Missing webhook headers.`,
  `Invalid webhook timestamp.`, `Webhook timestamp is outside the allowed tolerance.`, `Missing webhook secret.`,
  `The webhook secret is not valid (expected whsec_ followed by base64).`, `No webhook signature matched.`,
  `The webhook body is not JSON.` (also for a JSON value that is not an object).
- `WebhookEvent`: `type` (`bulk.completed`, `bulk.failed`, `credits.low`, `credits.expiring`, `webhook.test`, or a
  newer one), `timestamp` and `data` (an array with the API's field names). Any signed JSON object is returned: a
  missing `type` or `timestamp` reads as `''` (an empty string, never null).
- `Webhook::sign(string $msgId, int $timestamp, string $payload, string $secret): string` returns the
  `webhook-signature` value (`v1,<base64>`), to test your endpoint locally.

## Constants

```php
<?php

use EmailValidation\BulkJobStatus;
use EmailValidation\Reason;
use EmailValidation\Status;
use EmailValidation\Vocabulary;

Vocabulary::STATUSES;                 // ['valid', 'invalid', 'catch_all', 'unknown', 'disposable']
Vocabulary::REASONS_BY_STATUS[Status::CATCH_ALL]; // ['catch_all', 'role_catch_all', 'forwarding_domain']
Vocabulary::REASON_INFO[Reason::CATCH_ALL]; // ['status' => 'catch_all', 'action' => 'send_with_caution']
Vocabulary::isReason('catch_all');    // true
Vocabulary::sandboxAddress(Reason::NO_MAILBOX); // 'no_mailbox@sandbox.email-validation.org'
in_array(BulkJobStatus::COMPLETED, Vocabulary::TERMINAL_BULK_JOB_STATUSES, true); // true
```

`Vocabulary` holds `DEFAULT_BASE_URL`, `EU_BASE_URL`, `SANDBOX_DOMAIN`, `DEFAULT_WEBHOOK_TOLERANCE` (300), `STATUSES`,
`REASONS`, `REASONS_BY_STATUS`, `REASON_INFO`, `ACTIONS`, `SMTP_PROVIDERS`, `BULK_JOB_STATUSES`,
`TERMINAL_BULK_JOB_STATUSES`, `BULK_JOB_ERROR_CODES`, `ERROR_CODES`, `AUTO_RETRY_ERROR_CODES`,
`CLIENT_ERROR_CODES`, `WEBHOOK_EVENTS`, and `isStatus()`, `isReason()`, `isTerminalBulkJobStatus()`,
`sandboxAddress()`. Named constants: `Status`, `Reason`, `Action`, `SmtpProvider`, `BulkJobStatus`, `ErrorCode`,
`WebhookEventType`. `Client::SDK_VERSION` is the SDK version (sent in the `User-Agent`).

## Bring your own HTTP client

The client talks to the network through `EmailValidation\Http\TransportInterface`: one `Request` in, one `Response`
out. The built-in `CurlTransport` never follows redirects, never sends the request headers to a proxy, sends every
request other than a GET on a fresh connection, and applies the timeouts above (`$request->transfer` says whether
`$request->timeout` is a whole-attempt or an idle bound). Pass cURL options (a proxy, a CA bundle) to it, or replace
it entirely (tests, another HTTP client). Options the transport manages itself (method, URL, headers, body, ranges,
redirects, timeouts, callbacks) and `CURLOPT_VERBOSE` (it would print the API key to stderr) are refused with an
`InvalidArgumentException` when the transport is made, and so is an option that this server's cURL does not accept; where it sets an option on a request (header routing, connection reuse, a transfer's
idle timers), its value wins over yours:

```php
<?php

use EmailValidation\Client;
use EmailValidation\Http\CurlTransport;
use EmailValidation\Http\Request;
use EmailValidation\Http\Response;
use EmailValidation\Http\TransportException;
use EmailValidation\Http\TransportInterface;

$client = new Client(
    apiKey: (string) getenv('EV_API_KEY'),
    transport: new CurlTransport([CURLOPT_PROXY => 'http://proxy.internal:3128']),
);

final class MyTransport implements TransportInterface
{
    public function send(Request $request): Response
    {
        // $request->method, $request->url, $request->headers(), $request->body(), $request->timeout, $request->transfer
        // Do not follow redirects, never resend a request yourself (the client's retry rules decide), and send every
        // request other than a GET on a fresh connection that is not reused (see below).
        // Throw new TransportException($message, timeout: true|false) when no answer arrived.
        return new Response(200, ['content-type' => 'application/json'], '{"balance":0,"debt":0,"pending":0,"lots":[]}');
    }
}

$test = new Client(apiKey: 'test-key', transport: new MyTransport());
```

A transport returns every answer (any status) and throws `TransportException` only when no HTTP answer arrived
(flagged as a timeout when the attempt timed out); the client applies the retry rules and error mapping. It may
write a 2xx body (for a range request, only a 206 whose `Content-Range` starts where the range starts) to
`$request->sink` when one is set and then return an empty body, as the built-in transport does for `download()`;
otherwise the client copies the returned body. A `Request` keeps its
headers (they carry the key) and body (it carries the address) out of `var_dump()`, `print_r()`, `var_export()` and
`json_encode()`; read them with `headers()` and `body()`.

A transport must send every request other than a GET (a validation, a bulk upload, start, cancel) on a fresh
connection that is closed afterwards, never on a reused one. HTTP clients built on cURL (Guzzle's default handler,
Symfony's `CurlHttpClient`, …) keep connections alive, and cURL resends a request by itself when a reused connection
breaks before the answer, even after the service read it: one validation or bulk list charged twice. With cURL that
means `CURLOPT_FRESH_CONNECT` and `CURLOPT_FORBID_REUSE` on those requests (with another client, its equivalent), and
no retry middleware. With Guzzle:

```php
<?php

use EmailValidation\Http\Request;
use EmailValidation\Http\Response;
use EmailValidation\Http\TransportException;
use EmailValidation\Http\TransportInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

final class GuzzleTransport implements TransportInterface
{
    public function __construct(private readonly ClientInterface $http)
    {
    }

    public function send(#[\SensitiveParameter] Request $request): Response
    {
        $curl = $request->method === 'GET' ? [] : [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true];
        if ($request->transfer) { // an idle bound instead of a total one (see Retries, timeouts and cancellation)
            $curl += [CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => (int) ceil($request->timeout) + 32];
        }
        try {
            $answer = $this->http->request($request->method, $request->url, [
                'headers' => $request->headers(),
                'body' => $request->body() ?? '',
                'allow_redirects' => false,
                'http_errors' => false,
                'connect_timeout' => $request->timeout,
                // a JSON body (a bulk list) gets the time to send up to 4 MiB of it at 128 KiB/s on top
                'timeout' => $request->transfer ? 0 : $request->timeout + min(strlen($request->body() ?? ''), 4_194_304) / 131_072,
                'curl' => $curl,
            ]);
        } catch (GuzzleException $e) {
            throw new TransportException('The API could not be reached.', str_contains($e->getMessage(), 'timed out'), $e);
        }
        $headers = array_map(static fn (array $values): string => implode(', ', $values), $answer->getHeaders());

        return new Response($answer->getStatusCode(), array_change_key_case($headers), (string) $answer->getBody());
    }
}
```

Pass the Guzzle client without retry middleware: `new GuzzleTransport(new \GuzzleHttp\Client())`. Of an exception given as
`previous`, the SDK keeps only the class and the message.

## Privacy

The API key travels only in the `Authorization` header. It never appears in a URL, in the message of an exception, or in
the `var_dump()` / `print_r()` / `var_export()` / `json_encode()` output of the client, a request or an answer; none of
the three can be serialized.

PHP can keep the arguments of each call in the trace of an exception (`zend.exception_ignore_args`, off unless your
`php.ini` turns it on). From PHP 8.2 the SDK's own functions hide the key, addresses, lists, requests and answers there
(`#[\SensitiveParameter]`). PHP 8.1 does not know that attribute: on it, set `zend.exception_ignore_args = On` where
traces are logged or sent to an error tracker. Functions of your own, a transport for example, need the attribute too.

The SDK writes nothing to output and has no telemetry.

## Licence

MIT, see [LICENSE](https://github.com/email-validation-dev/email-validation-php/blob/main/LICENSE).
