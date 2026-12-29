<!--
 - SPDX-FileCopyrightText: 2025 LibreCode coop and contributors
 - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# User Documentation

Here you can find the activation instructions for the currently supported gateways.

## Messaging platforms

Some installations deliver verification codes through messaging platform services such as playSMS.
These services are configured by administrators, but the user-side activation flow is still the
standard verification flow:

1. Log in to Nextcloud and open **Settings -> Personal -> Security**.
2. Press the `Enable` button under the label provided by your administrator.
3. Enter your phone number with the country code (e.g. `+491701234567`) and press `Verify`. The phone
   number of your profile is filled in if you have set one.
4. Enter the confirmation code you receive to finish the activation.

If you are not sure which gateway label to use, ask your administrator which configured instance
you should enable.

## Signal

URL: https://www.signal.org/
Stability: Experimental

This gateway allows you to send messages via the Signal protocol.

## WhatsApp

The WhatsApp channel may be presented with different provider labels in **Settings -> Personal -> Security**, depending on which provider your administrator configured.

### WhatsApp Business
URL: https://developers.facebook.com/docs/whatsapp/cloud-api/
Stability: Experimental

Once an administrator has configured a WhatsApp Business instance, follow these steps to activate it for your account:

1. Log in to Nextcloud and open **Settings -> Personal -> Security**.
2. Press the `Enable` button under the WhatsApp Business label, or the custom label provided by your administrator.
3. Enter the requested WhatsApp phone number and press `Verify`.
4. Enter the verification code received via WhatsApp to complete the setup.

### WhatsApp Web (GoWhatsApp)
URL: https://github.com/aldinokemal/go-whatsapp-web-multidevice
Stability: Experimental

This gateway allows you to send messages via WhatsApp.

1. Log in to Nextcloud and open **Settings -> Personal -> Security**.
2. Press the `Enable` button under the WhatsApp Web label, or the custom label provided by your administrator.
3. Enter your WhatsApp phone number with country code (e.g., `5511999998888`) and press `Verify`.
4. Approve the incoming WhatsApp message with the verification code and enter it in Nextcloud.

## Telegram

### Telegram bot API
URL: https://www.telegram.org/
Stability: Unstable

This gateway allows you to send messages via the Telegram protocol. Once the administrator
has finished the general Telegram authentication gateway setup (Check out the
[Administrator Documentation](<Admin Documentation.md>) for further details), you need to follow these instructions to activate the
use of the gateway for a user:

1. Find out your own Telegram user id

   Open your Telegram client, search for `@my_id_bot` and start a conversation.

   In reply **@my_id_bot** provides your personal id to you, e.g. `998877665`.

   **Remember:** Keep your personal id private unless you trust a person!

2. Contact the newly created bot

   * Open your Telegram client, search for `@my_nc_bot` (The administrator provides the
     bot name to you) and start a new conversation.
   * Send e.g. `Hello`.

3. Activate the authentication gateway for a user

   * Log in to Nextcloud with the user you want to enable the twofactor gateway for.
   * Open **Settings -> Personal -> Security** and navigate to the `Message gateway
     second-factor auth` configuration.
   * Press the `Enable` button under the Telegram label.
   * Enter the previously evaluated personal user id, e.g. `998877665` and press the
     `Verify` button.
   * Now you should receive a Telegram message with your Nextcloud authentication code,
     e.g. `123456`.
   * Enter the received Nextcloud authentication code and press the `Confirm` button.

   Finally the system should state `Your account was successfully configured to receive
   messages via Telegram.`

   **Remember:** As a next step you should immediately generate Two-Factor Authentication
   backup codes to be able to login, in case the Telegram service fails.

### Telegram client API
URL: https://www.telegram.org/
Stability: Experimental

This gateway allows you to send messages via the Telegram protocol using the Telegram
client API. Once the administrator has finished the general Telegram authentication gateway
setup in the native Nextcloud administration wizard (Check out the [Administrator Documentation](<Admin Documentation.md>)
for further details), you need to follow these instructions to activate the use of the gateway
for a user:

1. Use your full phone number including country code (e.g. +491751234567) as
   identifier or your Telegram user name preceded by an `@` (e.g. `@myusername`).

## XMPP

URL: https://xmpp.org/
Stability: Unstable

This gateway allows you to send messages via the XMPP over HTTP protocol. Once the administrator
has finished the general XMPP authentication gateway setup (Check out the
[Administrator Documentation](<Admin Documentation.md>) for further details), you need to follow these instructions to activate the
use of the gateway for a user:

Activate the authentication gateway for a user

   * Log in to Nextcloud with the user you want to enable the twofactor gateway for.
   * Open **Settings -> Personal -> Security** and navigate to the `Message gateway
     second-factor auth` configuration.
   * Press the `Enable` button under the XMPP label.
   * Enter the JID (XMPP Address) you wish to get your authentication code to and press the
     `Verify` button.
   * Now you should receive a XMPP message with your Nextcloud authentication code,
     e.g. `123456`.
   * Enter the received Nextcloud authentication code and press the `Confirm` button.

   Finally the system should state `Your account was successfully configured to receive
   messages via XMPP.`

   **Remember:** As a next step you should immediately generate Two-Factor Authentication
   backup codes to be able to login, in case the XMPP service fails.

## SMS and telephony gateways

SMS and telephony providers such as SMSGlobal, websms.de, VoIP.ms, ClickSend, and similar
backends are selected by administrators. For end users, the activation steps are the same
regardless of the provider behind the scenes:

1. Log in to Nextcloud and open **Settings -> Personal -> Security**.
2. Press the `Enable` button under the SMS or telephony gateway label provided by your administrator.
3. Enter your phone number with the country code (e.g. `+491701234567`) and press `Verify`. The phone
   number of your profile is filled in if you have set one.
4. Enter the confirmation code you receive to complete the setup.

If your organization uses a custom label for the gateway instance, follow the label communicated
by your administrator.

