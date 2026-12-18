# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
the project uses [Semantic Versioning](https://semver.org/).

For releases before 1.3.4 see the git tags.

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
