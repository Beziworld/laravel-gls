# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- ADE-Plus WebAPI 2 client over the Laravel HTTP client (SOAP without ext-soap).
- Session handling: in-memory or cached session, transparent re-login on expired sessions, logout.
- Preparing box: typed consignment builder, insert, read, list, delete.
- Labels in every ADE mode, per consignment, per parcel and in bulk.
- Pickup confirmations: create, read, receipt, labels, identifier mapping; courier orders.
- ParcelShop search, postal code checks, allowed and guaranteed services, account limits.
- Tracking link, TrackID and proof of delivery.
- Multiple accounts through named connections and runtime credentials.
