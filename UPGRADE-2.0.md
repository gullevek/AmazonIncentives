# Upgrade from 1.x to 2.0

All changes are listed in the [CHANGELOG](CHANGELOG.md). This guide lists what to check or change, ordered by
how likely it affects you.

## 1. Requirements

* PHP 8.2 or newer (was 7.4), on older PHP versions composer keeps installing 1.x
* The PHP curl extension (was needed before as well, now it is checked when installing)

```sh
composer require gullevek/amazon-incentives:^2.0
```

## 2. Endpoint and currency are checked before every request

Invalid settings throw an `AmazonErrors` exception with code `C003` (type `InvalidConfig`) before anything is
sent to Amazon. Before, the request was sent and failed on the Amazon side (or the endpoint was not reached).

* `AWS_GIFT_CARD_ENDPOINT` must be one of the Amazon Incentives API hosts, see the table in the
  [README](README.md#endpoints-and-currencies)
* Other hosts (proxy, mock server) need `AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT=1` or
  `->setAllowCustomEndpoint(true)`
* `http://` endpoints (local mock servers only) need `AWS_GIFT_CARD_ALLOW_INSECURE=1`, before they were silently
  called with `https://`
* When buying a gift card the currency must be set and valid for the region of the endpoint,
  eg `JPY` only for the Far East endpoints

## 3. Timeouts

Requests time out now: 30 seconds in total and 5 seconds to connect (before: no timeout). Change them with
`AWS_GIFT_CARD_TIMEOUT` / `AWS_GIFT_CARD_CONNECT_TIMEOUT` (seconds) or `->setTimeout($total, $connect)`.

A timeout throws code `T002` with status `RESEND` (before: `C002`/`FAILURE`, if curl had a timeout at all).
The gift card might have been created anyway: resend with the **same** creation request id, Amazon returns
the existing gift card instead of creating a second one.

## 4. Error handling

Check your code for these error codes:

| Code | Change |
| --- | --- |
| `T002` | new: timeout, status `RESEND`, resend with the same creation request id |
| `C003` | new: invalid configuration, see section 2 |
| `E001` | new meaning: malformed response from Amazon (missing field, wrong type, unknown `status`), before: response was not an array |
| `T001` | only for the exact Amazon message `Rate exceeded` |
| `C002` | no longer used for timeouts |

```php
use gullevek\AmazonIncentives\AmazonIncentives;
use gullevek\AmazonIncentives\Exceptions\AmazonErrors;

$creation_request_id = 'PartnerId_' . uniqid();
try {
    $gift_card = AmazonIncentives::make()->buyGiftCard(500.0, $creation_request_id);
} catch (AmazonErrors $e) {
    $error = AmazonErrors::decodeExceptionMessage($e->getMessage());
    if ($error['status'] === 'RESEND') {
        // T001 throttling, T002 timeout, F400 temporarily unavailable:
        // retry later with the same $creation_request_id, or let setRetry() do it
        // (AmazonIncentives::make()->setRetry(3)->buyGiftCard(...), see README "Retries")
    }
    if ($error['code'] === 'C003') {
        // configuration problem, fix the settings, nothing was sent
    }
}
```

Use `AmazonErrors::decodeExceptionMessage()`, `AmazonIncentives::decodeExceptionMessage()` is deprecated and
will be removed in a future major version.

## 5. Removed public methods

Only relevant if you called internal methods directly or extended the classes:

* `AWS`: `makeRequest()`, `buildHeaders()`, `buildStringToSign()`, `buildAuthSignature()`, `buildDerivedKey()`,
  `buildCanonicalHeaders()`, `getCanonicalRequest()`, `getGiftCardPayload()`, `getCancelGiftCardPayload()`,
  `getAvailableFundsPayload()`, `hmac()`, `getTimestamp()`, `getDateString()` and `getContentType()` are
  private, `buildHash()` is protected. Use `AmazonIncentives` (`buyGiftCard()`, `cancelGiftCard()`,
  `getAvailableFunds()`); to change how requests are sent implement `ClientInterface` and use `setClient()`
* `CreateResponse`, `CreateBalanceResponse`, `CancelResponse`: `parseJsonResponse()` is private, create a new
  response object instead
* `AWS::newClient()` returns `ClientInterface` (a subclass that returns `Client` still works)

## 6. Own ConfigInterface implementations

`ConfigInterface` has new methods: `getEndpointHost()`, `getEndpointUrl()`, `getAllowInsecure()`,
`setAllowInsecure()`, `getAllowCustomEndpoint()`, `setAllowCustomEndpoint()`, `isAmazonEndpoint()`,
`getRegion()`, `getTimeout()`, `getConnectTimeout()`, `setTimeout()` and `validate()`.
`Config` implements all of them.

## 7. Smaller changes

* `CreateResponse::getExpirationDate()` returns an empty string if Amazon sends no expiration date
  (before: `TypeError`)
* The debug log no longer contains signing keys. If you kept debug logs or exception messages from 1.x with
  debug on, treat them as sensitive: they contain keys that allow signing requests for that day
