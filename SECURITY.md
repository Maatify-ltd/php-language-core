# Security Policy

[![Maatify PHP Language Core](https://img.shields.io/badge/Maatify-PHP_Language_Core-blue?style=for-the-badge)](https://github.com/Maatify-ltd/php-language-core)
[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-9C27B0?style=for-the-badge)](https://github.com/Maatify-ltd)

## Supported versions

There is currently no supported Stable release line of `maatify/php-language-core`: no Stable release has been published. A release candidate is never a supported Stable line. This section names supported Stable lines only; the release candidate below is not one.

## Release artifact lifecycle

`1.0.0-rc.1`, the first release candidate of the intended `1.0.0`, has been published (2026-12-16; [GitHub release](https://github.com/Maatify-ltd/php-language-core/releases/tag/v1.0.0-rc.1)). Its lifecycle identity is separate from the support lines above: it is an immutable pre-release identified by its exact version, publishing it did not create a supported Stable line, and this policy makes no support guarantee for it beyond reporting vulnerabilities as described below.

## Reporting a vulnerability

Report suspected vulnerabilities privately to [support@maatify.dev](mailto:support@maatify.dev). Keep vulnerability details out of public issues and pull requests. Include the affected commit, the affected capability, and enough information to reproduce the behavior with synthetic data. Remove credentials and private data before sending a report. Coordinate disclosure with the maintainers.

## Scope

This policy covers the package code and schema in this repository. The [Package Reference](LANGUAGE_CORE_PACKAGE_REFERENCE.md) describes what the Host is responsible for, notably authorization, transactions and who may reach the management operations. Report issues specific to a dependency through that dependency's security policy.
