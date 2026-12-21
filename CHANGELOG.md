# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
the project uses [Semantic Versioning](https://semver.org/).

For releases before 1.3.4 see the git tags.

## [2.0.0] - unreleased

Breaking release, see [UPGRADE-2.0.md](UPGRADE-2.0.md) for the steps to upgrade from 1.x.

### Security

- The debug log (`AWS_DEBUG`) contained derived SigV4 signing keys (date, region and service key). The debug
  log is also part of every exception message when debug is on. The keys are no longer calculated or logged;
  the request signature is unchanged (also released in 1.3.4)

### Fixed

- Request signing used the current time in several places: when a second boundary was crossed while a request
  was built, the signature was invalid. One fixed timestamp is used per request (also released in 1.3.4)
- Requests could wait forever: curl had no timeout (default now 30 seconds total, 5 seconds connect)
- `CreateResponse::getExpirationDate()` threw a `TypeError` when Amazon returned no expiration date
  (eg sandbox code `F0000`), it returns an empty string now
- Malformed responses caused PHP warnings or `TypeError`s, they throw an `E001` error now
- A response body `{"message": true}` was treated as throttling (`T001`) because of a loose comparison
- Debug log timestamp of the AWS class showed the month instead of the minutes and no microseconds
  (also released in 1.3.4)
- Endpoint URLs with a port lost the port (the URL was always `https://` plus the host name)

### Added

- Automatic retries for errors with status `RESEND` (`T001`, `T002`, `F400`): `AmazonIncentives::setRetry()`,
  off by default; buying and cancelling retry with the same creation request id, waits 10 seconds and then
  longer (backoff 2) by default
- Request timeouts: `AWS_GIFT_CARD_TIMEOUT`, `AWS_GIFT_CARD_CONNECT_TIMEOUT` and
  `AmazonIncentives::setTimeout()`, a timeout throws `T002` with status `RESEND`
- Endpoint and currency check before every request, invalid configuration throws `C003` (`InvalidConfig`)
  without contacting Amazon; region and currency tables in `Config::HOST_REGIONS` and
  `Config::REGION_CURRENCIES`
- Custom endpoint hosts (mock servers, proxies): `AWS_GIFT_CARD_ALLOW_CUSTOM_ENDPOINT` and
  `AmazonIncentives::setAllowCustomEndpoint()`
- `http://` endpoints for local mock servers: `AWS_GIFT_CARD_ALLOW_INSECURE` and the `$allow_insecure`
  parameter of `AmazonIncentives::make()`, never used for amazon.com hosts
- Own client instead of curl: `AmazonIncentives::setClient(ClientInterface)`, eg for tests
- `Response\ResponseValue`: typed access to response data and the status constants `STATUS_SUCCESS`,
  `STATUS_FAILURE`, `STATUS_RESEND`
- Response `status` is validated: only `SUCCESS`, `FAILURE` and `RESEND` are accepted
- `Config`: `getEndpointUrl()`, `getEndpointHost()`, `getRegion()`, `isAmazonEndpoint()`, `validate()`, timeout and
  allow insecure/custom endpoint getters and setters
- `Client`: timeouts in the constructor, `getTimeout()`, `getConnectTimeout()`

### Changed

- `AmazonIncentives::checkMe()` is marked `@internal`: a debug helper that returns the secret key and `$_ENV`
- Minimum PHP version 8.2 (was 7.4), the curl extension is required in `composer.json`
- Error code `E001` means malformed response data (missing field, wrong type, invalid status), the message names
  the field, eg `Invalid response: 'cardInfo.value.amount' is missing`
- A curl timeout throws `T002`/`RESEND` instead of `C002`/`FAILURE`
- Only the exact message `Rate exceeded` is treated as throttling (`T001`)
- `AWS::newClient()` returns `ClientInterface` instead of `Client`

### Removed

- Public internal helpers of `AWS` are private: `makeRequest()`, `buildHeaders()`, `buildStringToSign()`,
  `buildAuthSignature()`, `buildDerivedKey()`, `buildCanonicalHeaders()`, `getCanonicalRequest()`,
  `getGiftCardPayload()`, `getCancelGiftCardPayload()`, `getAvailableFundsPayload()`, `hmac()`,
  `getTimestamp()`, `getDateString()`, `getContentType()`; `buildHash()` is protected
- `parseJsonResponse()` of `CreateResponse`, `CreateBalanceResponse` and `CancelResponse` is private, it is called
  by the constructor
- `AmazonIncentives::decodeExceptionMessage()` (deprecated since 1.x), use
  `Exceptions\AmazonErrors::decodeExceptionMessage()`

### Development

- Tests: 100% line and branch coverage, 100% mutation score (Infection), local AGCOD mock server with SigV4
  signature check, live AWS sandbox tests in their own group (`composer test-sandbox`)
- PHPUnit 11.5, 12.5 and 13; PHPStan level 10 for PHP 8.2 to 8.6
- CI: PHP 8.2 to 8.5 matrix with PHP 8.6 experimental, coverage gate, mutation tests, sandbox tests

## [1.3.4] - 2026-12-18

Maintenance release for PHP 7.4 to 8.1, the 2.x versions need PHP 8.2 or newer.

### Security

- The debug log (`AWS_DEBUG`) contained derived SigV4 signing keys (date, region and service key). The debug
  log is also part of every exception message when debug is on. The keys are no longer calculated or logged;
  the request signature is unchanged. Treat debug logs and exception messages from older versions with debug on
  as sensitive

### Fixed

- Request signing used the current time in several places: when a second boundary was crossed while a request
  was built, the signature was invalid. One fixed timestamp is used per request
- Debug log timestamp of the AWS class showed the month instead of the minutes and no microseconds

### Development

- Tests: signing, debug log and debug timestamp tests (`SigningTest`), tests that need `test/.env` are skipped
  instead of failing when it cannot be read
