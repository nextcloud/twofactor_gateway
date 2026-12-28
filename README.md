<!--
 - SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Two Factor Gateway

A set of Nextcloud two-factor providers to send authentication codes via Signal, SMS, Telegram, WhatsApp and XMPP.

[![PHPUnit SQLite](https://github.com/nextcloud/twofactor_gateway/actions/workflows/phpunit-mysql.yml/badge.svg)](https://github.com/nextcloud/twofactor_gateway/actions/workflows/phpunit-mysql.yml)
[![Code Coverage](https://scrutinizer-ci.com/g/nextcloud/twofactor_gateway/badges/coverage.png?b=master)](https://scrutinizer-ci.com/g/nextcloud/twofactor_gateway/?branch=master)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/nextcloud/twofactor_gateway/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/nextcloud/twofactor_gateway/?branch=master)
[![Read the Docs](https://img.shields.io/readthedocs/nextcloud-twofactor-gateway.svg)](https://nextcloud-twofactor-gateway.readthedocs.io/en/latest/)

![](https://raw.githubusercontent.com/ChristophWurst/twofactor_gateway/ae08ce30abfa866c7c7a486d850d4be07b83d82d/screenshots/challenge.png)

## Supported Messaging Gateways
This app uses external messaging gateway services for sending the code. See the
[admin documentation] on how to configure the specific providers.

## Audit log
With the Auditing / Logging app (`admin_audit`) enabled, these actions are written to the audit log:

| Operation | Logged when |
| --- | --- |
| `twofactor_gateway.provider.enabled` | A user verifies their identifier and enables a gateway as second factor (the identifier is masked) |
| `twofactor_gateway.provider.disabled` | A user disables a gateway as second factor, or an admin disables it for a user (`occ twofactorauth:disable`) |
| `twofactor_gateway.provider.identifier_changed` | A user with the gateway enabled as second factor changes their identifier, logged before the new one is verified (the identifier is masked) |
| `twofactor_gateway.instance.created` | A gateway instance is created in the admin settings or with `occ twofactorauth:gateway:configure` (configuration values are not logged) |
| `twofactor_gateway.instance.updated` | A gateway instance is changed in the admin settings or with `occ twofactorauth:gateway:configure` or `occ twofactorauth:gateway:routing` (configuration values are not logged) |
| `twofactor_gateway.instance.deleted` | A gateway instance is deleted |
| `twofactor_gateway.instance.default_set` | A gateway instance becomes the default of its gateway |
| `twofactor_gateway.gateway.removed` | A gateway is removed with all its instances and user data, by deleting its last instance or with `occ twofactorauth:gateway:remove` (the number of users who lost it as second factor is logged) |
| `twofactor_gateway.interactive_setup.completed` | An admin completes the interactive setup of a gateway, which links the messenger account that sends the codes |

## Login with external apps
All modern applications communicating with Nextcloud now use Login flow so you
will be able to log in just like you would on the web, including, but not
limited to SMS-based authentication.

Absent support for the Login flow, after enabling Two Factor SMS, your legacy
applications will accept device passwords. Read more on [managing devices].

[admin documentation]: https://nextcloud-twofactor-gateway.readthedocs.io/en/latest/Admin%20Documentation/
[managing devices]: https://docs.nextcloud.com/server/stable/user_manual/session_management.html#managing-devices
