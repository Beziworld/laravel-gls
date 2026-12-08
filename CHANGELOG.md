# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-12-08

### Added

- `Gls::fake()` with `assertSent()`, `assertNotSent()`, `assertSentCount()`, `assertNothingSent()`,
  `assertShipmentCreated()`, `assertLabelRequested()` and `assertPickupOrdered()` for application tests, covering
  the endpoints of every configured connection.
- Retries of connection errors, HTTP 429 and 5xx responses without a SOAP fault for logins, reads, labels and
  dictionaries with an exponential delay (`gls.retry`); operations that create, delete or order something are never
  retried.
- Optional request logging to a log channel without bodies, sessions or credentials (`gls.log.channel`).
- `gls:ping` command and a GLS section in `php artisan about`.

## [1.0.0] - 2026-11-04

### Added

- ADE-Plus WebAPI 2 client over the Laravel HTTP client (SOAP without ext-soap).
- Session handling: in-memory or cached session, transparent re-login on expired sessions, logout.
- Preparing box: typed consignment builder, insert, read, list, delete.
- Labels in every ADE mode, per consignment, per parcel and in bulk.
- Pickup confirmations: create, read, receipt, labels, identifier mapping; courier orders.
- ParcelShop search, postal code checks, allowed and guaranteed services, account limits.
- Tracking link, TrackID and proof of delivery.
- Multiple accounts through named connections and runtime credentials.
