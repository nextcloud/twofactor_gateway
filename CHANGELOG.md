<!--
 - SPDX-FileCopyrightText: 2020-2024 LibreCode coop and contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and follows the requirements of the [Nextcloud Appstore Metadata specification](https://nextcloudappstore.readthedocs.io/en/latest/developer.html#changelog).

Types of changes:
- *Added* for new features.
- *Changed* for changes in existing functionality.
- *Deprecated* for soon-to-be removed features.
- *Removed* for now removed features.
- *Fixed* for any bug fixes.
- *Security* in case of vulnerabilities. 

## 5.1.6 - 2026-12-29
### Changed
- Show the current interface in the screenshots of the app store and the README [#1506](https://github.com/nextcloud/twofactor_gateway/pull/1506).

## 5.1.5 - 2026-12-29
### Fixed
- ClickSend: send the authentication codes. The API key was never found, so no message was sent [#1480](https://github.com/nextcloud/twofactor_gateway/pull/1480).
- Puzzel: accept phone numbers that start with a plus sign. SMSAPI and SerwerSMS: no longer cause a PHP warning when the service answers with an error [#1480](https://github.com/nextcloud/twofactor_gateway/pull/1480).
- Signal: show that the code was not sent when the gateway cannot be reached, instead of an internal server error, and no longer treat phone numbers as groups with the native JSON-RPC API [#1487](https://github.com/nextcloud/twofactor_gateway/pull/1487).
- XMPP: report when the server cannot be reached or does not accept the message, instead of showing the code as sent [#1487](https://github.com/nextcloud/twofactor_gateway/pull/1487).
- Show each field of the gateway in its own line in the administration settings, so that long names no longer push the content out of the card [#1500](https://github.com/nextcloud/twofactor_gateway/pull/1500).

## 5.1.4 - 2026-12-29
### Changed
- Updated translations from Transifex.

### Fixed
- Send SMS with the configuration of the selected gateway instance. Values saved in the administration settings were ignored, and only those set with `occ` were used. Clickatell (SMS Platform) also works without a sender number [#1458](https://github.com/nextcloud/twofactor_gateway/pull/1458).
- websms: support accounts on the LINK Mobility platform with a new API host setting, and report messages that the API rejects instead of showing them as sent [#1471](https://github.com/nextcloud/twofactor_gateway/pull/1471).
- Send the origin-bound one-time code line only by SMS, so that other channels no longer show the code twice [#1455](https://github.com/nextcloud/twofactor_gateway/pull/1455).
- WhatsApp Business: only templates that fit authentication codes can be selected to send them, and the setup wizard explains why a template does not fit. Instances used only by other applications can be configured without one [#1445](https://github.com/nextcloud/twofactor_gateway/pull/1445).

## 5.1.3 - 2026-12-28
### Security
- Require the second factor before the verified identifier of a gateway can be changed or a gateway can be enabled. Setup during login remains available only to users without a two-factor provider. Reported by nursoda.

### Changed
- Updated translations from Transifex.

## 5.1.2 - 2026-12-05
### Added
- Include the instance name and an origin-bound one-time code line in authentication messages [#1399](https://github.com/nextcloud/twofactor_gateway/pull/1399).
- Allow full administrators to remove a gateway together with its instances and users' two-factor data, with explicit confirmation [#1396](https://github.com/nextcloud/twofactor_gateway/pull/1396) (original [#1373](https://github.com/nextcloud/twofactor_gateway/pull/1373)).

### Changed
- Removing the last gateway instance requires confirmation and removes the associated second factor for affected users. Delegated administrators can no longer delete the last instance or modify instance registries directly. Non-interactive gateway removal requires `--force` when instances or user data exist [#1396](https://github.com/nextcloud/twofactor_gateway/pull/1396).
- Updated translations from Transifex.

### Fixed
- Hide unconfigured gateways from two-factor setup and personal security settings, and reject setup requests when a gateway is unavailable. On upgrade, restore complete legacy configurations as instances and report users whose enabled gateway is no longer configured [#1396](https://github.com/nextcloud/twofactor_gateway/pull/1396).
- Serialize gateway configuration mutations and setup confirmation to avoid races with instance removal, and normalize default instances without writing during reads [#1396](https://github.com/nextcloud/twofactor_gateway/pull/1396) (original [#1374](https://github.com/nextcloud/twofactor_gateway/pull/1374)).
- Correct Telegram and WhatsApp CLI configuration, store Telegram drivers by ID, and migrate previously stored driver names [#1384](https://github.com/nextcloud/twofactor_gateway/pull/1384).
- Return HTTP 400 for invalid gateway setup requests instead of HTTP 500, prevent sending unusable setup codes, and display verification errors [#1380](https://github.com/nextcloud/twofactor_gateway/pull/1380).

## 5.1.0 - 2026-11-09
### Added
- Add kwtSMS SMS provider [#1319](https://github.com/nextcloud/twofactor_gateway/pull/1319)

### Changed
- Updated translations from Transifex

### Fixed
- Signal: accept list-wrapped send receipts from signal-cli-rest-api (issue #1311)
- GoWhatsApp: authenticate session health checks to avoid false instability warnings (issue #1312)

## 5.0.4 - 2026-10-28
### Added
- [stable35] support ordered WhatsApp Business template body parameters [#1284](https://github.com/nextcloud/twofactor_gateway/pull/1284)

### Changed
- Updated translations from Transifex

## 4.0.4 - 2026-10-28
### Changed
- Updated translations from Transifex

## 3.4.4 - 2026-10-28
### Changed
- Updated translations from Transifex

## 5.0.3 - 2026-10-12
### Fixed
- [stable35] fix: skip legacy catalog drivers in gateway instance routing [#1260](https://github.com/nextcloud/twofactor_gateway/pull/1260)

## 4.0.3 - 2026-10-12
### Fixed
- [stable34] fix: skip legacy catalog drivers in gateway instance routing [#1259](https://github.com/nextcloud/twofactor_gateway/pull/1259)

## 3.4.3 - 2026-10-12
### Fixed
- [stable33] fix: skip legacy catalog drivers in gateway instance routing [#1258](https://github.com/nextcloud/twofactor_gateway/pull/1258)

## 5.0.2 - 2026-10-09
### Fixed
- [stable35] fix: WhatsApp Business OTP test, guided setup, secure logging and 2FA instance routing [#1250](https://github.com/nextcloud/twofactor_gateway/pull/1250)

## 4.0.2 - 2026-10-09
### Fixed
- [stable34] fix: WhatsApp Business OTP test, guided setup, secure logging and 2FA instance routing [#1251](https://github.com/nextcloud/twofactor_gateway/pull/1251)

## 3.4.2 - 2026-10-09
### Fixed
- [stable33] fix: WhatsApp Business OTP test, guided setup, secure logging and 2FA instance routing [#1252](https://github.com/nextcloud/twofactor_gateway/pull/1252)

## 5.0.1 - 2026-10-01
### Fixed
- persist the selected SMS provider during CLI configuration [#1213](https://github.com/nextcloud/twofactor_gateway/pull/1213)
- reject provider drivers in admin gateway routes [#1216](https://github.com/nextcloud/twofactor_gateway/pull/1216)

## 4.0.1 - 2026-10-01
### Fixed
- persist the selected SMS provider during CLI configuration [#1214](https://github.com/nextcloud/twofactor_gateway/pull/1214)
- reject provider drivers in admin gateway routes [#1217](https://github.com/nextcloud/twofactor_gateway/pull/1217)

## 3.4.1 - 2026-09-30
### Fixed
- persist the selected SMS provider during CLI configuration [#1215](https://github.com/nextcloud/twofactor_gateway/pull/1215)
- reject provider drivers in admin gateway routes [#1218](https://github.com/nextcloud/twofactor_gateway/pull/1218)

## 5.0.0 - 2026-09-18
### Changed
- Updated translations
- Updated dependencies

## 3.3.0 - 2026-05-11
### Added
- implement WhatsApp Business setup and UX [#1055](https://github.com/nextcloud/twofactor_gateway/pull/1055)

### Changed
- isolate GoWhatsApp driver internals [#1011](https://github.com/nextcloud/twofactor_gateway/pull/1011)
- bump dependencies [#1018](https://github.com/nextcloud/twofactor_gateway/pull/1018) [#1028](https://github.com/nextcloud/twofactor_gateway/pull/1028) [#1027](https://github.com/nextcloud/twofactor_gateway/pull/1027) [#1016](https://github.com/nextcloud/twofactor_gateway/pull/1016) [#1015](https://github.com/nextcloud/twofactor_gateway/pull/1015) [#1014](https://github.com/nextcloud/twofactor_gateway/pull/1014) [#1024](https://github.com/nextcloud/twofactor_gateway/pull/1024) [#1037](https://github.com/nextcloud/twofactor_gateway/pull/1037) [#1026](https://github.com/nextcloud/twofactor_gateway/pull/1026) [#1017](https://github.com/nextcloud/twofactor_gateway/pull/1017)

### Fixed
- modernize sms77io driver to use seven.io endpoint and validate delivery [#1022](https://github.com/nextcloud/twofactor_gateway/pull/1022)
- use server container instance of AdminNotificationFormatterRegistry [#1052](https://github.com/nextcloud/twofactor_gateway/pull/1052)

## 2.5.0 - 2026-05-11
### Added
- implement WhatsApp Business setup and UX [#1055](https://github.com/nextcloud/twofactor_gateway/pull/1055)

### Changed
- isolate GoWhatsApp driver internals [#1011](https://github.com/nextcloud/twofactor_gateway/pull/1011)
- bump dependencies [#1018](https://github.com/nextcloud/twofactor_gateway/pull/1018) [#1028](https://github.com/nextcloud/twofactor_gateway/pull/1028) [#1027](https://github.com/nextcloud/twofactor_gateway/pull/1027) [#1016](https://github.com/nextcloud/twofactor_gateway/pull/1016) [#1015](https://github.com/nextcloud/twofactor_gateway/pull/1015) [#1014](https://github.com/nextcloud/twofactor_gateway/pull/1014) [#1024](https://github.com/nextcloud/twofactor_gateway/pull/1024) [#1037](https://github.com/nextcloud/twofactor_gateway/pull/1037) [#1026](https://github.com/nextcloud/twofactor_gateway/pull/1026) [#1017](https://github.com/nextcloud/twofactor_gateway/pull/1017)

### Fixed
- modernize sms77io driver to use seven.io endpoint and validate delivery [#1022](https://github.com/nextcloud/twofactor_gateway/pull/1022)
- use server container instance of AdminNotificationFormatterRegistry [#1052](https://github.com/nextcloud/twofactor_gateway/pull/1052)

## 3.2.0 - 2026-04-22
### Added
- #994 add command descriptions
- #1002 add admin settings ui for gateway multi-instance configuration

### Changed
- #1003 #1004 #1006 bump dependencies

## 2.4.0 - 2026-04-22
### Added
- #993 add command descriptions
- #1001 add admin settings ui for gateway multi-instance configuration

### Changed
- #1005 #1007 bump dependencies

## 3.1.0 - 2026-04-14
### Added
- #968 add Cegedim Vortext SMS gateway

### Changed
- #983 add heuristic session health monitor for early logout detection
- #938 #936 #934 #932 #939 #962 #948 #942 #945 #950 #949 #951 #946 #956 #961 #930 #955 #958 #959 #979 #980 #981 bump dependencies

### Fixed
- #966 fix lazy appconfig iscomplete regression

## 2.3.0 - 2026-04-14
### Added
- #967 add Cegedim Vortext SMS gateway

### Changed
- #982 add heuristic session health monitor for early logout detection
- #937 #935 #933 #941 #940 #964 #947 #943 #944 #954 #957 #952 #931 #960 #963 #953 #978 bump dependencies

### Fixed
- #965 fix lazy appconfig iscomplete regression

## 3.0.1 - 2026-02-10
### Changed
- Make compatible with Go WhatsApp v8
- Improve output of test command

## 2.1.1 - 2026-02-10
### Changed
- Make compatible with Go WhatsApp v8
- Improve output of test command

## 1.1.1 - 2026-02-10
### Changed
- Make compatible with Go WhatsApp v8
- Improve output of test command

## 3.0.0 - 2026-01-28
### Added
- Say hello to Nextcloud 33!

## 2.1.0 - 2025-12-18
### Added
- New gateway support for WhatsApp Web

### Changed
- Added support for verbose mode at status checks

### Fixed
- Test messages not being sent

## 1.1.0 - 2025-12-18
### Added
- New gateway support for WhatsApp Web

### Changed
- Added support for verbose mode at status checks

### Fixed
- Test messages not being sent

## 2.0.0 - 2025-10-13
### Changed
- Was made a very big refactor

## 1.0.0 - 2025-10-13
### Changed
- Was made a very big refactor

## 0.20.0 - 2020-08-26
(no code changes, just version bump)
### Added
- Nextcloud 24 support
- PHP 8.1 support
### Removed
- Nextcloud 18-20 support

## (0.18.0 / 0.19.0 missing data)
### Added
- Nextcloud 23 support
- PHP 8.0 support
### Removed
- PHP 7.2 support

## 0.17.0 - 2020-08-26
### Added
- Nextcloud 20 support
- Ability to remove gateways via the CLI
- ClickSend.com SMS gateway
### Removed
- Nextcloud 16 support
- Nextcloud 17 support

## 0.16.0 - 2020-04-17
### Added
- Nextcloud 19 support
- Clickatell.com gateway support
- OVH SMS gateway support
### Changed
- New and updated translations
- Updated dependencies
### Fixed
- Problems with sms77

## 0.15.1 – 2020-01-07
### Changed
- New and updated translations
- Updated dependencies

## 0.15.0 – 2019-12-10
### Added
- Spryng gateway support
- Sms77io gateway support
- Nextcloud 18 support
- php7.4 support
### Changed
- ecall API updated to new version
- New and updated translations
### Removed
- php7.1 support

## 0.14.1 – 2019-08-28
### Changed
- New and updated translations
### Fixed
- Vulnerabilities in npm dependencies

## 0.14.0 – 2019-05-14
### Added
- Nextcloud 16 support
### Fixed
- Use Telegram user/chat ID as entered by user to fix many edge cases
### Removed
- Nextcloud 15 support
- php7.0 support

## 0.13.0 – 2019-04-05
### Added
- Huawei E3531 3G stick support
- New and updated translations
- Move the personal settings to the general 2FA section

## 0.12.0 – 2019-02-13
### Added
- PHP 7.3 support
- Nextcloud 16 support
- ecall support
- voip.ms support
- New and updated translations
- User documentation
- CLI setup command parameter description
### Changed
- Better Telegram setup description
### Removed
- Nextcloud 14 support

## 0.11.0 – 2018-11-16
### Added
- PuzzelSMS support
- New and updated translations

## 0.10.1 – 2018-11-12
### Fixed
- Software dependencies updated

## 0.10.0 – 2018-10-08
### Added
- Support for ClockworkSMS
- Admin documentation reference in info.xml (also rendered on apps.nextcloud.com)
### Fixed
- Loading animation after provider state has been loaded
- Caching of Telegram chat id (provider stopped working after a few days)
- Removed dead code

## 0.9.0 – 2018-08-30
### Added
- Setup instructions for users directly in the settings UI
- Updated admin documentation
- New and updated translations
### Fixed
- Undefined variable warnings in the AProvider class
- Hide gateway settings if it's not configured by the admin

## 0.8.0 – 2018-08-24
### Added
- Ability to enable all three gateways (Signal, SMS, Telegram) at the same time
- An occ command to get the configuration status
- An occ command to interactively configure the gateways
- Ability to set a custom URL for the Signal gateway
### Fixed
- Fatal errors if no provider has been configured

## 0.7.0
### Added
- First working implementation
- Stable gateways: websms.de
- Unstable/experimental gateways: PlaySMS, Signal, Telegram
- UI to enter gateway identifier (e.g. phone number)
- Support for Nextcloud 14
