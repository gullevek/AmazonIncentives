# Amazon Incentives - Gift Codes on Demand stand alone class

This is a abastract from [https://github.com/kamerk22/AmazonGiftCod](https://github.com/kamerk22/AmazonGiftCode) to be not dependend on Laravel base code.

Amazon Gift Codes On Demand (AGCOD). Integration for Amazon Incentive API.

[General Amazon Incentives Documentation](https://developer.amazon.com/docs/incentives-api/digital-gift-cards.html)

## How to install

`composer require gullevek/amazon-incentives`

## _ENV variables needed

Uses .env file to load configuration data

The below keys are searched in the _ENV file for loading

* AWS_GIFT_CARD_KEY
* AWS_GIFT_CARD_SECRET
* AWS_GIFT_CARD_PARTNER_ID
* AWS_GIFT_CARD_ENDPOINT
* AWS_GIFT_CARD_CURRENCY
* AWS_GIFT_CARD_ALLOW_INSECURE (1/0, optional, allow `http://` endpoints for local mock servers, never used for amazon.com hosts)
* AWS_GIFT_CARD_TIMEOUT (seconds, optional, total request timeout, default 30)
* AWS_GIFT_CARD_CONNECT_TIMEOUT (seconds, optional, connect timeout, default 5)
* AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT (1/0, optional, allow endpoint hosts that are not Amazon Incentives API hosts, eg https mock servers or proxies)
* AWS_DEBUG (1/0)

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

Timeouts can also be set in code, this overrides the _ENV values:

```php
// total 10 seconds, connect 2 seconds; connect timeout is optional
$aws_gc = AmazonIncentives::make()->setTimeout(10.0, 2.0)->buyGiftCard((float)$value);
```

Timeouts must be larger than 0, else an `InvalidArgumentException` is thrown.

## How to use

The above _ENV variables must be set (Except AWS_DEBUG, defaults to off).

### create gift card

```php
use gullevek\AmazonIncentives\AmazonIncentives;
// buy a gift card with a value
$value = 500;
$aws_gc = AmazonIncentives::make()->buyGiftCard((float)$value);
// the two below are need if we want to cancel the card
// get gift card id (gcID)
$aws_gc->getId();
// get creation request id (creationRequestId)
$aws_gc->getCreationRequestId();
// the one below must be printed to the user
$aws_gc->getClaimCode();
// check status (SUCCESS/RESEND/FAILURE)
// constants: ResponseValue::STATUS_SUCCESS, STATUS_RESEND, STATUS_FAILURE
$aws_gc->getStatus();
// others:
// getAmount, getCurrency
```

#### Throttle Rates

Note that you can only send 10 requests per second. On a Throttle Excepion you need to wait about 10s to create another request.

Recommended to pool requests. Or check when last requests where sent and then process them.

#### On F400 errors

1) try again
2) if failed run cancel gift card
3) if cance ok try create again with different request id
4) if 2) failed, wait a view seconds and try again
5) if 10s elapse, we need to wait a full day
6) if >24h call Amazon

### cancel gift card

```php
// use getCreationRequestId() and getId() from request
$aws_gc = gullevek\AmazonIncentives\AmazonIncentives::make()->cancelGiftCard($creation_request_id, $gift_card_id);
// return is as above
```

### check balance

```php
$aws_gc = gullevek\AmazonIncentives\AmazonIncentives::make()->getAvailableFunds();
```

## Exceptions

If the HTTPS request does not return 220 OK it will throw an exception.

The error code is the curl handler error code.
The error message is json encoded array with the layout

Use

```php
$exception_array = gullevek\AmazonIncentives\AmazonIncentives::decodeExceptionMessage($exception_message);
```

to extract the below array from the thrown exception

```php
[
    'status' => 'AWS Status FAILURE or RESEND',
    'code' => 'AWS Error Code Fnnn',
    'type' => 'AWS Error info',
    'message' => 'AWS long error message',
    'log_id' => 'If logging is on the current log id',
    'log' => 'The complete log collected over all calls',
]
```

`status`, `code` and `type` must be checked on a failure.

## Other Errors from exceptions

### T001

if code is T001 then this is a request flood error:
In this case the request has to be resend after a certain waiting period.

### T002

if code is T002 (status RESEND, type Timeout) the request timed out.
Amazon might have processed it anyway: resend with the **same** creation request id,
the API returns the already created gift card instead of creating a new one.

### E999

if code is E999 some other critical error has happened

### E001

if code is E001 the response data from Amazon is malformed: a required field is missing, has the wrong type
or `status` is not one of SUCCESS, FAILURE, RESEND.
Type is `InvalidResponse`, the message names the field, eg `Invalid response: 'cardInfo.value.amount' is missing`

### C001

fif code is C001 curl failed to init

### C002

if code is C002 a curl error has happened

### C003

if code is C003 (type InvalidConfig) the configuration is invalid, nothing was sent to Amazon:
endpoint not set or not an Amazon Incentives API host, currency not set, not a currency code
or not valid for the endpoint region. The message names the problem.

### J-number

if a JSON error was encountered during some encoding this error will be found.
The number is the json error code.

### empty error code

any other NON amazon error will have only 'message' set if run through decode

## Debugging

If AWS_DEBUG is set to 1 and internal array will be written with debug info.

The gulleek\AmazonIncentives\Debug\AmazonDebug class handles all this.

In the gulleek\AmazonIncentives\AmazonIncentives main class the debugger gets set

* setDebug that turns debugger on/off and if on sets unique id (getId to check)

New entries can be written with

`AmazonDebug::writeLog(['foo' => 'bar']);`

On sucessful run the log data is accessable with `$aws->getLog()`
On exception the log data is in the error message json (see exceptions)

## Development

Run `composer install` or `phive install` to setup the tools

phpcs config is stored in `phpcs.xml` and should be picked up by the standard tools

* we use tabs instead of spaces for indents, the rest is standard PSR1+PSR12

### Phan

`vendor/bin/phan --analyze-twice` or `tools/phan --analyze-twice`

### PHPstan

`vendor/bin/phpstan` or `tools/phpstan`

> [!notice] Level 9 is set as we have various mixed values that cannot be easily changed into a direct value type

### PHPUnit

Run from the base folder via composer (or the same named `make` targets):

| Command | What |
| --- | --- |
| `composer test` | all tests except the live AWS sandbox tests, no network needed, fast |
| `composer test-sandbox` | only the live AWS sandbox tests (group `sandbox`), needs `test/.env` with sandbox credentials, slow |
| `composer coverage` | all tests with line coverage, fails below 100% |
| `composer coverage-report` | line coverage HTML report in `build/coverage-report` |
| `composer coverage-branch` | branch and path coverage HTML in `build/coverage-branch` (Xdebug only) |
| `composer mutation` | mutation testing with Infection, fails below 100% MSI, report in `build/infection` |

Sandbox tests are skipped if `test/.env` cannot be read, see `test/.env.example`.
Direct call: `vendor/bin/phpunit --exclude-group sandbox` or `vendor/bin/phpunit --group sandbox`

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
A local mock is in `test/mock-server/`:

* `AgcodMockServer.php`: GetAvailableFunds, CreateGiftCard, CancelGiftCard with SigV4 signature check.
  creationRequestId `F0000`-`F5000` return the same results as the AWS gamma sandbox mock codes,
  `T0001` returns a throttle error (`Rate exceeded`), `M0001` returns a malformed success response,
  every other id returns a deterministic gift card
* `router.php`: run it as HTTP server

```sh
php -S 127.0.0.1:8080 test/mock-server/router.php
```

```sh
AWS_GIFT_CARD_ENDPOINT=http://127.0.0.1:8080
AWS_GIFT_CARD_ALLOW_INSECURE=1
AWS_GIFT_CARD_KEY=mock-key
AWS_GIFT_CARD_SECRET=mock-secret
```

Server settings via env: `AGCOD_MOCK_KEY`, `AGCOD_MOCK_SECRET`, `AGCOD_MOCK_CURRENCY`, `AGCOD_MOCK_FUNDS`,
`AGCOD_MOCK_VERIFY_SIGNATURE` (0 to turn off).

Without network, inject a client:

```php
use test\phpUnit\Support\FakeClient;
$agcod = AmazonIncentives::make('mock-key', 'mock-secret', 'Partner', 'https://agcod-v2-gamma.amazon.com', 'JPY')
    ->setClient(new FakeClient());
```

Any `ClientInterface` implementation can be set with `setClient()`.

For an `https://` mock server (custom host) set `AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT=1` or call
`setAllowCustomEndpoint(true)`, `http://` mock servers only need `AWS_GIFT_CARD_ALLOW_INSECURE=1`.

Tests: `test/phpUnit/AgcodFakeClientTest.php` (in process) and `test/phpUnit/AgcodMockHttpServerTest.php`
(starts `php -S` itself, or uses `AGCOD_MOCK_URL` if set).
