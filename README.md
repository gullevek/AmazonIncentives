# Amazon Incentives - Gift Codes on Demand stand alone class

Amazon Gift Codes On Demand (AGCOD) client for the Amazon Incentives API: buy and cancel gift cards and check
the available funds.

Based on [kamerk22/AmazonGiftCode](https://github.com/kamerk22/AmazonGiftCode), without the dependency on Laravel.

[General Amazon Incentives Documentation](https://developer.amazon.com/docs/incentives-api/digital-gift-cards.html)

## Requirements

* PHP 8.2 or newer (tested with PHP 8.2 to 8.5, PHP 8.6 experimental)
* PHP curl extension
* Amazon Incentives API account: partner ID, access key and secret key (sandbox credentials for testing)

## How to install

`composer require gullevek/amazon-incentives`

Upgrading from 1.x: see [UPGRADE-2.0.md](UPGRADE-2.0.md), all changes are in the [CHANGELOG](CHANGELOG.md).

## Configuration

### _ENV variables

The settings are read from `$_ENV`. The library does not load `.env` files itself, use a loader for that
(eg [gullevek/dotenv](https://packagist.org/packages/gullevek/dotenv)) or pass the values in code, see below.

| Variable | Required | Description |
| --- | --- | --- |
| AWS_GIFT_CARD_KEY | yes | Access key |
| AWS_GIFT_CARD_SECRET | yes | Secret key |
| AWS_GIFT_CARD_PARTNER_ID | yes | Partner ID, also the prefix of the creation request ids |
| AWS_GIFT_CARD_ENDPOINT | yes | Endpoint URL, see [Endpoints and currencies](#endpoints-and-currencies) |
| AWS_GIFT_CARD_CURRENCY | to buy | Currency, eg USD, EUR, JPY, must be valid for the endpoint region |
| AWS_GIFT_CARD_TIMEOUT | no | Total request timeout in seconds, default 30 |
| AWS_GIFT_CARD_CONNECT_TIMEOUT | no | Connect timeout in seconds, default 5 |
| AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT | no | 1/0, allow endpoint hosts that are not Amazon Incentives API hosts, eg https mock servers or proxies |
| AWS_GIFT_CARD_ALLOW_INSECURE | no | 1/0, allow `http://` endpoints for local mock servers, never used for amazon.com hosts |
| AWS_DEBUG | no | 1/0, debug log, default off, see [Debugging](#debugging) |

### Settings in code

The settings can also be passed to `make()` (or the constructor). Parameters with a value override `$_ENV`,
`null`, empty strings and `false` fall back to the `$_ENV` value (so `false` for debug does not turn off
`AWS_DEBUG=1`):

```php
use gullevek\AmazonIncentives\AmazonIncentives;

$agcod = AmazonIncentives::make(
    'access key',
    'secret key',
    'partner id',
    'https://agcod-v2-gamma.amazon.com',
    'USD',
    false, // debug, optional
    false  // allow insecure http endpoints, optional
);
```

Optional settings, they override `$_ENV`:

```php
$agcod
    // total 10 seconds, connect 2 seconds (connect timeout is optional)
    ->setTimeout(10.0, 2.0)
    // allow a host that is not an Amazon Incentives API host
    ->setAllowCustomEndpoint(true)
    // use an own client instead of the curl client, see "Testing your integration"
    ->setClient($client);
```

Timeouts must be larger than 0, else an `InvalidArgumentException` is thrown (also for invalid _ENV values).

### Endpoints and currencies

Before a request is sent the endpoint and currency are checked, on error a `C003` exception is thrown.
The endpoint must be one of the Amazon Incentives API hosts, the currency must be valid for its region
(only checked when buying a gift card):

| Region | Live endpoint | Sandbox endpoint | Currencies |
| --- | --- | --- | --- |
| North America (us-east-1) | `https://agcod-v2.amazon.com` | `https://agcod-v2-gamma.amazon.com` | USD, CAD, MXN |
| Europe and Asia (eu-west-1) | `https://agcod-v2-eu.amazon.com` | `https://agcod-v2-eu-gamma.amazon.com` | EUR, GBP, TRY, AED, SAR, PLN, SEK |
| Far East (us-west-2) | `https://agcod-v2-fe.amazon.com` | `https://agcod-v2-fe-gamma.amazon.com` | JPY, AUD, SGD |

Other hosts need `AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT=1` or `setAllowCustomEndpoint(true)`,
`http://` endpoints with `AWS_GIFT_CARD_ALLOW_INSECURE` are allowed automatically.
For custom hosts the currency must be 3 upper case letters, the region check is skipped.

## How to use

### Buy a gift card

```php
use gullevek\AmazonIncentives\AmazonIncentives;
use gullevek\AmazonIncentives\Response\ResponseValue;

// buy a gift card with a value
$value = 500;
$aws_gc = AmazonIncentives::make()->buyGiftCard((float)$value);
// the two below are needed to cancel the card
// gift card id (gcId)
$aws_gc->getId();
// creation request id (creationRequestId), <partner id>_<unique id>
$aws_gc->getCreationRequestId();
// the claim code must be shown to the user
$aws_gc->getClaimCode();
// SUCCESS, RESEND or FAILURE: ResponseValue::STATUS_SUCCESS, STATUS_RESEND, STATUS_FAILURE
$aws_gc->getStatus();
// others:
// getValue (amount), getCurrency, getExpirationDate (empty if not set),
// getCardStatus (eg Fulfilled, RefundedToPurchaser), getRawJson, getLog
```

A creation request id can be given as second parameter, buying again with the same id returns the same gift
card (or its current state) instead of a new one:

```php
$aws_gc = AmazonIncentives::make()->buyGiftCard((float)$value, $creation_request_id);
```

#### Retries

Errors with status `RESEND` (`T001` throttling, `T002` timeout, `F400` temporarily unavailable) can be retried
automatically, this is off by default:

```php
// up to 3 attempts, wait 10 seconds before the first retry, then 20 (wait * backoff)
$aws_gc = AmazonIncentives::make()->setRetry(3)->buyGiftCard((float)$value);
// same with all parameters: attempts, wait in seconds, backoff factor
$aws_gc = AmazonIncentives::make()->setRetry(3, 10.0, 2.0)->buyGiftCard((float)$value);
```

* Buying and cancelling are retried with the **same** creation request id: a retry returns the gift card of
  the first attempt instead of creating a second one. Without a given id one is created before the first attempt
* Other errors are thrown at once, after the last attempt the last error is thrown
* The waits block the PHP process (`usleep`), an own wait function can be given as fourth parameter
* Retries are written to the debug log

#### Throttle rates

Only 10 requests per second can be sent. On a throttle exception (`T001`) wait about 10 seconds before the
next request (`setRetry()` does this with its default wait).

Recommended to pool requests, or check when the last requests were sent and then process them.

#### On F400 errors

1) try again (`setRetry()` does this)
2) if it failed, cancel the gift card
3) if the cancel was ok, create it again with a different request id
4) if 2) failed, wait a few seconds and try again
5) if 10 seconds have passed, wait a full day
6) if more than 24 hours have passed, contact Amazon

Steps 2 to 6 are not automated: they create a new gift card with a new id.

### Cancel a gift card

```php
// use getCreationRequestId() and getId() from the buy request
$aws_gc = AmazonIncentives::make()->cancelGiftCard($creation_request_id, $gift_card_id);
// getStatus, getId, getCreationRequestId, getRawJson, getLog
```

### Check the available funds

```php
$aws_gc = AmazonIncentives::make()->getAvailableFunds();
// getStatus, getAmount, getCurrency, getTimestamp, getRawJson, getLog
```

## Exceptions

All errors from Amazon, curl, invalid responses and invalid configuration throw a
`gullevek\AmazonIncentives\Exceptions\AmazonErrors` exception (a `RuntimeException`), Amazon HTTP status codes
other than 200 included.

* `getCode()` is the curl error number, 0 if there was no curl error
* `getMessage()` is a json encoded array, decode it with:

```php
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

try {
    $aws_gc = AmazonIncentives::make()->buyGiftCard((float)$value);
} catch (AmazonErrors $e) {
    $error = AmazonErrors::decodeExceptionMessage($e->getMessage());
}
```

The decoded array:

```php
[
    'status' => 'FAILURE or RESEND',
    'code' => 'Amazon error code Fnnn or one of the codes below',
    'type' => 'Error type, eg InsufficientFunds',
    'message' => 'Long error message',
    'log_id' => 'If debug is on the current log id',
    'log' => 'The complete debug log collected over all calls',
]
```

`status`, `code` and `type` must be checked on a failure.

Invalid timeouts throw an `InvalidArgumentException` instead, see [Settings in code](#settings-in-code).

## Error codes

Amazon error codes (`F100` to `F500`) are passed on as they are, the library adds these:

| Code | Status | Meaning |
| --- | --- | --- |
| T001 | RESEND | Throttled (`Rate exceeded`), resend after a waiting period |
| T002 | RESEND | Timeout. Amazon might have processed the request anyway: resend with the **same** creation request id, the API returns the already created gift card instead of creating a new one |
| E001 | FAILURE | Malformed response from Amazon: a required field is missing, has the wrong type or `status` is not one of SUCCESS, FAILURE, RESEND. Type `InvalidResponse`, the message names the field, eg `Invalid response: 'cardInfo.value.amount' is missing` |
| E999 | FAILURE | Other error response without Amazon error code |
| C001 | FAILURE | curl could not be initialized |
| C002 | FAILURE | curl error, eg could not connect or resolve the host |
| C003 | FAILURE | Invalid configuration, nothing was sent to Amazon: endpoint not set or not an Amazon Incentives API host, currency not set, not a currency code or not valid for the endpoint region. Type `InvalidConfig`, the message names the problem |
| J-number | FAILURE | JSON decode error, the number is the json error code |

Exception messages that are not json (eg from other exceptions) decode to an array with only `message` set.

## Debugging

With `AWS_DEBUG=1` (or debug set in code) a debug log is collected, handled by
`gullevek\AmazonIncentives\Debug\AmazonDebug`. Each `AmazonIncentives` instance sets a new log id.

* After a successful request the log is returned by `getLog()` of the response object
* On an exception the log is part of the exception message (`log_id`, `log`)
* Own entries can be written with `AmazonDebug::writeLog(['foo' => 'bar']);`

> [!WARNING]
> The debug log contains the request payloads (partner id, creation request ids, amounts) and error
> responses. It does not contain the secret key or signing keys. Do not show exception messages or debug logs to
> end users, and do not keep debug on in production.

`AmazonIncentives::checkMe()` returns `$_ENV`, the configuration and the access key: for debugging only,
it contains the secret key. Never log or output the result. It is marked `@internal`, editors like PhpStorm
mark calls of it.

## Testing your integration

* Use the sandbox (gamma) endpoints with sandbox credentials. The sandbox returns fixed results for special
  creation request ids, eg `F0000` (success) or `F3003` (insufficient funds), see the Amazon Incentives API
  documentation
* Without network: implement `gullevek\AmazonIncentives\Client\ClientInterface` and set it with `setClient()`,
  it gets the signed request (url, headers, payload) and returns the response json:

```php
use gullevek\AmazonIncentives\Client\ClientInterface;

final class FixedResponseClient implements ClientInterface
{
    public function request(string $url, array $headers, $params): string
    {
        return '{"availableFunds":{"amount":100,"currencyCode":"USD"},"status":"SUCCESS","timestamp":"20260101T000000Z"}';
    }
}

$funds = AmazonIncentives::make() // endpoint, keys etc from $_ENV as usual
    ->setClient(new FixedResponseClient())
    ->getAvailableFunds();
```

## Development

Run `composer install` to set up the tools, `phive install` is only needed for Infection (mutation testing).

phpcs config is stored in `phpcs.xml` and should be picked up by the standard tools

* we use tabs instead of spaces for indents, the rest is standard PSR1+PSR12
* built-in functions are called fully qualified (`\strlen()`, `\in_array()`, Slevomat
  `FullyQualifiedGlobalFunctions`): in a namespace, PHP 8.4+ compiles unqualified calls of some functions
  with an extra runtime check that tests can never reach. `composer format` adds the `\` automatically
* `composer format-check` checks, `composer format` fixes; run phpcs from the repository root, the Slevomat
  standard is registered with a path relative to it (`installed_paths` in `phpcs.xml`)

### Static analysis

* Phan: `composer phan`
* PHPStan: `composer phpstan`, level 10

PHPStan analyses for all supported PHP versions (`phpVersion` in `phpstan.neon`, PHP 8.2 to 8.6), not only the
running one: this reports eg functions that do not exist in PHP 8.2. Keep it in sync with the PHP version in
`composer.json`.

### PHPUnit

Run from the base folder via composer (or the same named `make` targets):

| Command | What |
| --- | --- |
| `composer test` | all tests except the live AWS sandbox tests, no network needed, fast |
| `composer test-sandbox` | only the live AWS sandbox tests (group `sandbox`), needs `test/.env` with sandbox credentials, slow |
| `composer coverage` | all tests with line coverage, fails below 100% |
| `composer coverage-report` | line coverage HTML report in `build/coverage-report` |
| `composer coverage-branch` | branch and path coverage HTML in `build/coverage-branch` (Xdebug only), fails below 100% branch coverage |
| `composer mutation` | mutation testing with Infection, fails below 100% MSI, report in `build/infection` |
| `make test-all` | tests (without sandbox) on all supported PHP versions, see below |
| `make lint-all` | PHP syntax check of `src` and `test` (php-parallel-lint) on all supported PHP versions |
| `make php-versions` | list the PHP versions for `test-all`/`lint-all` and how they run |

Sandbox tests are skipped if `test/.env` cannot be read, see `test/.env.example`.
Direct call: `vendor/bin/phpunit --exclude-group sandbox` or `vendor/bin/phpunit --group sandbox`

Supported are PHP 8.2 to 8.5, PHP 8.6 is tested as experimental. `make test-all` and `make lint-all`
(`test/php-versions.sh`) run on every PHP version that matches `require.php` in `composer.json`:

* a local `php<major>.<minor>` binary (eg `/usr/bin/php8.2`) is used if it exists, else the docker image
  `php:<major>.<minor>-cli` if docker is available, else the version is skipped
* the dependencies are resolved per version in `build/php-<version>` (eg PHPUnit 11 for PHP 8.2), `vendor/` and
  `composer.lock` of the project are not changed; the copy contains the tracked and the new (not ignored) files
* `lint-all` runs php-parallel-lint with each PHP version, it checks with the PHP version that runs it
* versions without the PHP extensions the tests need (eg `mbstring` is missing in the `php:8.6-cli` image) are skipped
* settings: `PHP_MAX=8.4` (highest version), `PHP_VERSIONS="8.2 8.5"` (own list),
  `PHP_RUNNER=docker` (only docker, `local`: only local binaries), eg `make test-all PHP_MAX=8.4`

PHPUnit 11.5, 12.5 and 13 are supported (composer picks the newest one for the PHP version), so the tests
can only use what all three have.

### Browser tests

Two scripts in `test/` run requests against the AWS sandbox and show the results as an HTML page, for checking
by eye (the PHPUnit sandbox tests check the same with assertions):

* `test/aws_read_env_tests.php`: shows `$_ENV` and `checkMe()`
* `test/aws_gift_card_tests.php`: runs the tests given as `_GET` parameters, without parameters it only shows
  a hint; the parameters can be combined:
  * `info`: show `checkMe()` (same as `aws_read_env_tests.php`)
  * `fund`: get the available funds
  * `gift`: buy a gift card, cancel it, buy again with the same creation request id (refunded card), buy a new
    one and buy again with its creation request id (same card)
  * `mocks`: buy with the AWS sandbox codes `F0000` to `F5000` and compare status and error code with the
    expected ones (`MOCK OK` / `MOCK FAILURE`)
  * `debug`: also show the response objects and the debug log of errors
  * `debug_mock`: also show the response objects and debug logs of the `mocks` tests

They need `test/.env` with sandbox credentials (see `test/.env.example`) and write a log to
`test/log/debug.<date time>.log` (the folder must exist and be writable, the logs are ignored by git).
There are waits of 2 seconds between the requests (AWS throttling), `mocks` takes about 40 seconds.

Run them with a web server that has `test/` as document root, eg the PHP built-in server:

```sh
cd test && php -S 127.0.0.1:8000
```

Then open eg `http://127.0.0.1:8000/aws_gift_card_tests.php?fund=1&gift=1`.

> [!WARNING]
> `aws_read_env_tests.php` and `info` show `$_ENV` with the secret key: only use them locally,
> never on a web server that others can reach. `gift` buys (and cancels) gift cards in the sandbox account.

### Mutation testing

[Infection](https://infection.github.io/) changes the code in `src/` in small ways (eg `===` to `!==`, removed calls)
and runs the tests that cover the changed line. A mutant that no test detects shows code that is executed,
but not verified by any assertion.

* Install: `phive install` (Infection is a phar in `tools/`, not a composer dependency: it needs PHP 8.3+)
* Run: `composer mutation` or `make mutation`, needs Xdebug or PCOV
* Configuration: `infection.json5`, the sandbox tests are never run, the minimum MSI is 100%
* Mutations without observable behaviour (debug log calls, some curl options) are ignored in the configuration,
  each with a reason

### Local AGCOD mock

AWS emulators like LocalStack, floci or fakecloud do not implement AGCOD, it is not an AWS service.
A local mock is in `test/mock-server/` (only in the repository, not in the composer package):

* `AgcodMockServer.php`: GetAvailableFunds, CreateGiftCard, CancelGiftCard with SigV4 signature check.
  creationRequestId `F0000`-`F5000` return the same results as the AWS gamma sandbox mock codes,
  `T0001` returns a throttle error (`Rate exceeded`), `M0001` returns a malformed success response,
  every other id returns a deterministic gift card
* `router.php`: run it as HTTP server

```sh
php -S 127.0.0.1:8080 test/mock-server/router.php
```

or with Docker (`php:8.5-cli` image, no local PHP needed, `test/mock-server/compose.yaml`):

```sh
docker compose -f test/mock-server/compose.yaml up -d --wait
docker compose -f test/mock-server/compose.yaml down
```

The host port is 8080, change it with `AGCOD_MOCK_PORT`. Then use the mock with:

```sh
AWS_GIFT_CARD_ENDPOINT=http://127.0.0.1:8080
AWS_GIFT_CARD_ALLOW_INSECURE=1
AWS_GIFT_CARD_KEY=mock-key
AWS_GIFT_CARD_SECRET=mock-secret
```

Server settings via env (also for docker compose): `AGCOD_MOCK_KEY`, `AGCOD_MOCK_SECRET`, `AGCOD_MOCK_CURRENCY`,
`AGCOD_MOCK_FUNDS` (default 10000), `AGCOD_MOCK_VERIFY_SIGNATURE` (0 to turn off).

In the tests, without network, the mock is used in process through `test\phpUnit\Support\FakeClient`:

```php
use test\phpUnit\Support\FakeClient;
$agcod = AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', 'https://agcod-v2-gamma.amazon.com', 'USD')
    ->setClient(new FakeClient());
```

For an `https://` mock server (custom host) set `AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT=1` or call
`setAllowCustomEndpoint(true)`, `http://` mock servers only need `AWS_GIFT_CARD_ALLOW_INSECURE=1`.

Tests: `test/phpUnit/AgcodFakeClientTest.php` (in process) and `test/phpUnit/AgcodMockHttpServerTest.php`
(starts `php -S` itself, or uses `AGCOD_MOCK_URL` if set, eg for the docker compose server:
`AGCOD_MOCK_URL=http://127.0.0.1:8080 vendor/bin/phpunit test/phpUnit/AgcodMockHttpServerTest.php`;
if the server has other funds than the default, set the same `AGCOD_MOCK_FUNDS` for the test).

### CI

GitHub Actions (`.github/workflows/ci.yml`):

* PHP checks and tests: phpcs, phan, phpstan, composer audit and the tests (without the sandbox group) on
  PHP 8.2 to 8.5, PHP 8.6 experimental (not blocking); line coverage must be at least
  `extra.ci.coverage-minimum` in `composer.json`, branch coverage at least `extra.ci.branch-coverage-minimum`
  (the tests then run with path coverage, slower); a minimum can be turned off with `off` (in `composer.json`
  or as input of the shared workflow)
* Mutation tests: Infection on PHP 8.5
* AWS sandbox tests: once, after the checks, skipped if the sandbox secrets are not set
