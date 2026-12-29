# SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

Feature: deliver the codes to the services
  The services are fake, but everything else is real: the requests of the
  gateways leave Nextcloud by HTTP and the user logs in through the web pages.

  Background:
    Given user "alice" exists

  Scenario Outline: enable <gateway> and log in with <service>
    Given a fake "<service>" service is running
    And the gateway "<gateway>" is configured with "<config>"
    When user "alice" asks for a code of "<gateway>" to "<identifier>"
    Then the response should have a status code 200
    And the service receives a code by "<method>" on "<path>" with:
      | <recipient field> | <recipient> |
    When user "alice" confirms "<gateway>" with the received code
    Then the response should have a status code 200
    When user "alice" logs in with the password
    Then the user is not logged in
    When the user opens the "<gateway>" challenge
    Then the service receives a code by "<method>" on "<path>" with:
      | <recipient field> | <recipient> |
    When the user answers the "<gateway>" challenge with the received code
    Then the user is logged in as "alice"

    Examples:
      | service             | gateway  | config                                                        | identifier   | method | path          | recipient field  | recipient                  |
      | signal-cli REST API | signal   | url=<FAKE_SERVICE>&account=%2B14155550100                     | +14155550123 | POST   | /v2/send      | recipients.0     | +14155550123               |
      | signal-cli JSON-RPC | signal   | url=<FAKE_SERVICE>&account=%2B14155550100                     | +14155550123 | POST   | /api/v1/rpc   | params.recipient | +14155550123               |
      | GoWhatsApp          | whatsapp | provider=gowhatsapp&base_url=<FAKE_SERVICE>&phone=14155550100 | +14155550123 | POST   | /send/message | phone            | 14155550123@s.whatsapp.net |

    @sms
    Examples:
      | service | gateway | config                                                                                              | identifier   | method | path              | recipient field | recipient    |
      | SMS     | sms     | provider=generic_http&url=<FAKE_SERVICE>/sms&format=json&number_parameter=to&message_parameter=text | +14155550123 | POST   | /sms              | to              | +14155550123 |
      | SMS     | sms     | provider=generic_http&url=<FAKE_SERVICE>/sms&format=get&number_parameter=to&message_parameter=text  | +14155550123 | GET    | /sms              | to              | +14155550123 |
      | SMS     | sms     | provider=playsms&url=<FAKE_SERVICE>/sms&user=nextcloud&password=secret                              | +14155550123 | GET    | /sms              | to              | +14155550123 |
      | textbee | sms     | provider=textbee&base_url=<FAKE_SERVICE>&api_key=secret                                             | +14155550123 | POST   | /gateway/send-sms | recipients.0    | +14155550123 |

  Scenario: enable xmpp and log in with XMPP
    Given a fake "XMPP" service is running
    And the gateway "xmpp" is configured with "sender=nextcloud@example.com&password=secret&server=<FAKE_SERVICE>/msg/&username=nextcloud&method=1"
    When user "alice" asks for a code of "xmpp" to "user@example.com"
    Then the response should have a status code 200
    And the service receives a code by "POST" on "/msg/user@example.com"
    When user "alice" confirms "xmpp" with the received code
    Then the response should have a status code 200
    When user "alice" logs in with the password
    And the user opens the "xmpp" challenge
    Then the service receives a code by "POST" on "/msg/user@example.com"
    When the user answers the "xmpp" challenge with the received code
    Then the user is logged in as "alice"

  Scenario: a wrong code does not enable the gateway
    Given a fake "signal-cli REST API" service is running
    And the gateway "signal" is configured with "url=<FAKE_SERVICE>&account=%2B14155550100"
    When user "alice" asks for a code of "signal" to "+14155550123"
    And the service receives a code by "POST" on "/v2/send"
    And user "alice" confirms "signal" with a wrong code
    Then the response should have a status code 400
    When user "alice" logs in with the password
    Then the user is logged in as "alice"

  Scenario: a wrong code does not log in
    Given a fake "signal-cli REST API" service is running
    And the gateway "signal" is configured with "url=<FAKE_SERVICE>&account=%2B14155550100"
    And user "alice" asks for a code of "signal" to "+14155550123"
    And the service receives a code by "POST" on "/v2/send"
    And user "alice" confirms "signal" with the received code
    And the response should have a status code 200
    When user "alice" logs in with the password
    And the user opens the "signal" challenge
    And the service receives a code by "POST" on "/v2/send"
    And the user answers the "signal" challenge with a wrong code
    Then the user is not logged in

  Scenario: the login page tells when the service rejects the code
    Given a fake "signal-cli REST API" service is running
    And the gateway "signal" is configured with "url=<FAKE_SERVICE>&account=%2B14155550100"
    And user "alice" asks for a code of "signal" to "+14155550123"
    And the service receives a code by "POST" on "/v2/send"
    And user "alice" confirms "signal" with the received code
    And the response should have a status code 200
    And the fake service starts to behave as "rejecting signal-cli REST API"
    When user "alice" logs in with the password
    And the user opens the "signal" challenge
    Then the page contains "Error while sending the Message"
    And the user is not logged in

  Scenario Outline: report that <service> did not accept the code
    Given a fake "<service>" service is running
    And the gateway "<gateway>" is configured with "<config>"
    When user "alice" asks for a code of "<gateway>" to "<identifier>"
    Then the response should have a status code 400

    Examples:
      | service                          | gateway  | config                                                                                              | identifier       |
      | rejecting signal-cli REST API    | signal   | url=<FAKE_SERVICE>&account=%2B14155550100                                                           | +14155550123     |
      | GoWhatsApp without the recipient | whatsapp | provider=gowhatsapp&base_url=<FAKE_SERVICE>&phone=14155550100                                       | +14155550123     |
      | rejecting XMPP                   | xmpp     | sender=nextcloud@example.com&password=secret&server=<FAKE_SERVICE>/msg/&username=nextcloud&method=1 | user@example.com |

    @sms
    Examples:
      | service       | gateway | config                                                                                              | identifier   |
      | rejecting SMS | sms     | provider=generic_http&url=<FAKE_SERVICE>/sms&format=json&number_parameter=to&message_parameter=text | +14155550123 |
      | rejecting SMS | sms     | provider=playsms&url=<FAKE_SERVICE>/sms&user=nextcloud&password=secret                              | +14155550123 |

  Scenario Outline: report that <gateway> cannot reach its service
    Given the gateway "<gateway>" is configured with "<config>"
    When user "alice" asks for a code of "<gateway>" to "<identifier>"
    Then the response should have a status code 400

    Examples:
      | gateway | config                                                                                                  | identifier       |
      | signal  | url=http://127.0.0.1:1&account=%2B14155550100                                                           | +14155550123     |
      | xmpp    | sender=nextcloud@example.com&password=secret&server=http://127.0.0.1:1/msg/&username=nextcloud&method=1 | user@example.com |
