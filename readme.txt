=== Moksa for LINE ===
Contributors: moksa0923
Tags: line, line login, line pay, chatbot, woocommerce
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

LINE Login, a Messaging API bot, Flex Messages, tabbed rich menus, a customer-service inbox, AI replies and LINE Pay.

== Description ==

Connects a WordPress site to the LINE platform.

* **LINE Login** — OAuth 2.0 and OpenID Connect with PKCE. Identity comes from a verified ID token, not an unauthenticated profile read. Visitors can register automatically or link LINE to an existing account from their profile.
* **Bot** — keyword rules matched by exact text, prefix, substring, regular expression or catch-all, ranked by match strength and priority. Replies can be text, a Flex template, a quick reply set, a sticker, an image or raw message JSON.
* **Conversation flows** — multi-step scenarios that collect answers for bookings, enquiries or sign-ups, with per-step validation, choices as quick reply buttons, a cancel path, stored submissions and optional email notification.
* **AI replies** — answers whatever the rules did not, using the AI Engine plugin's chatbot and its knowledge base. Protected by a daily cap, a length limit and a hand-off keyword that passes the conversation to a person.
* **Customer-service inbox** — conversations captured from the webhook, with unread counts, bot/human/closed status, and replies sent from wp-admin.
* **Rich menus** — including tabbed menus, built from rich menu aliases so tabs switch instantly inside LINE.
* **Flex messages** — an editor with live preview, structural validation, LINE's own validation endpoint and a test send.
* **LINE Pay** — a WooCommerce gateway with full and partial refunds, plus standalone payment links you can send straight into a chat.
* **LIFF** — profile and chat pages that run inside LINE, with every request's ID token verified against LINE before it is trusted.
* **Broadcast** — to every follower or to the friends this site has recorded, with a typed confirmation and the remaining monthly quota shown.

= Two things to know first =

The Messaging API provides no way to read past conversations, so the inbox starts from the moment the webhook is switched on. And answering an inbound message within a minute is free, while anything sent afterwards — inbox replies, broadcasts, receipts — is a push message and is billed by LINE.

= Privacy =

The plugin stores LINE user ids, display names, profile picture URLs and, where the channel is approved for it, email addresses. Messages exchanged with the bot are stored so the inbox can show them, and are deleted after the retention period set in the settings. Credentials are encrypted at rest using keys derived from the site's WordPress salts.

The conversation id given to an AI provider is a salted hash of the LINE user id, so the provider can keep context per person without ever receiving the LINE user id itself.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` and activate it.
2. Create a LINE Login channel and a Messaging API channel in the LINE Developers Console, both under the same provider.
3. Go to **LINE > Settings** and paste the Channel IDs and secrets. Copy the Callback URL and Webhook URL shown there into the LINE Console.
4. In the Console, enable "Use webhook" and press Verify.
5. The Dashboard checklist shows anything still outstanding.

== Frequently Asked Questions ==

= Can it show conversations from before I installed it? =

No. LINE does not provide an endpoint for reading chat history. Everything the inbox shows arrived by webhook after the plugin was set up.

= Do I need the LINE Login and Messaging API channels under the same provider? =

Yes, if you want the same person to be recognised in both. LINE user ids are issued per provider, so channels under different providers report different ids for the same human.

= Which LINE Pay API version does this use? =

Online API v3. Its signature construction is publicly documented and widely used in production. v4 exists, but its string-to-sign is not published in the same detail.

= Does uninstalling delete my data? =

No, unless you define `MOFOLINE_REMOVE_DATA` as `true` in `wp-config.php`. Payment records and conversation history are the kind of thing a shop may need to keep.

= Why are only subscriber and customer offered as the role for new accounts? =

Somebody arriving through LINE has proven only that they hold a LINE account. The account created for them can carry no more than the right to read the site, so the choice is limited to roles that can do nothing else -- subscriber, and WooCommerce's customer. Anything that can write, upload or manage has to be granted by an administrator afterwards. Account creation itself is a setting (**New visitors**) you can switch off, in which case only existing accounts can sign in with LINE.

= Does signing in with LINE go through my two-factor plugin? =

That depends on the two-factor plugin. Once LINE has confirmed who the visitor is, WordPress completes the sign-in the usual way, so a plugin that asks for its second step after any WordPress sign-in asks for it here too. One that only covers the password form may not, and one that expects its code together with the password may refuse the LINE sign-in. Try it with a test account first. If your administrator accounts rely on two-factor authentication and your plugin does not ask after a LINE sign-in, do not link them to LINE: sign them in with a password instead.

= I already use the Moksa LINE Login plugin. What happens to my data? =

It is imported automatically. Activating this one copies your channel settings, LINE users, WordPress account bindings and reply rules across from the older plugin's tables and options, leaving the originals in place. Credentials that were stored as plain text are re-stored encrypted, and reply rules are moved to the column the code actually reads, so some may work for the first time.

Deactivate and delete the older plugin once you have confirmed this one works. Leaving both active means two webhook handlers competing for the same events.

= Do I have to reconfigure anything after switching? =

One thing. The webhook keeps answering at the old address, so messages keep arriving. The LINE Login callback address is new: copy the Callback URL from **LINE > Settings** into your LINE Login channel in the Developers Console (add it alongside the old one). Everything else -- settings, LINE users, account links, reply rules -- is imported for you.

= Where are the inbox, broadcast and other screens? =

Each one is a feature you can switch on or off under **LINE > Settings > Features**. A new install starts with only LINE Login and the LINE member list on. Switching a feature off removes its menu entries and settings and stops it working; its data is kept, and switching it back on brings everything back. If you open a switched-off screen from an old bookmark, you see a "switched off" notice with a button to turn it on; nothing is deleted. On sites that use a menu editor plugin (such as Admin Menu Editor), screens of switched-off features are still hidden, but the menu names and order are the ones set in the menu editor.

= How does an outside system such as an ERP read LINE bindings? =

Switch on **Connectors** under **LINE > Settings > Features**, then add one under **LINE > Settings > Connectors**. The screen shows an API key once; the outside system sends it as `Authorization: Bearer <key>` (or in an `X-Moksa-Key` header if your host drops the Authorization header) on calls to `/wp-json/mofoline/v1/links/...` and `/health`, over HTTPS only. The key opens these endpoints and nothing else, and no WordPress account is needed. Only a hash of the key is stored. Each connector can have two keys at once, so a replacement can overlap the old key for a day. If your site sits behind a proxy that ends HTTPS, make sure WordPress sees the request as HTTPS. Nothing is reachable until the feature is on and you add a connector.

== External services ==

This plugin connects your site to the LINE platform, which is operated by LY Corporation. It cannot work without doing so. Each service below is listed with what is sent, and when.

**LINE Messaging API** — `api.line.me` and `api-data.line.me`
Used to send and receive messages, issue channel access tokens, read the profile of someone who messages your bot, and create rich menus. Sent: your channel id and secret (to obtain a token), the LINE user id of the recipient, and the message content you or the bot compose. Called whenever a message is sent, a webhook event is processed, or a rich menu is published.

**LINE Login** — `access.line.me` and `api.line.me`
Used to sign visitors in and to verify the resulting ID token. Sent: your channel id and secret, and the authorization code returned by LINE. Received: the visitor's LINE user id, display name, profile picture URL, and email address when your channel is approved for it. Called when a visitor uses a LINE login button.

**LIFF SDK** — `static.line-scdn.net`, and `api.line.me` for verification
A JavaScript file loaded in the visitor's browser on pages using the LIFF shortcodes. It must be served from LINE's own CDN; a bundled copy is not supported. Loaded only on pages containing `[mofoline_liff_profile]` or `[mofoline_chat]`. When the visitor opens such a page inside LINE, the ID token LIFF issues is sent from your site to `api.line.me` to be verified before the visitor's LINE user id, display name and picture are used.

**Images served by LINE** — `profile.line-scdn.net`, `stickershop.line-scdn.net`
Profile pictures and sticker images are not copied to your site; they are loaded by the browser directly from LINE's CDN wherever they are shown — the inbox and user list in wp-admin, and the visitor's own picture on the My Account page and the LIFF profile. A browser loading them discloses its IP address and user agent to LINE, as with any image hosted elsewhere. Sent by the plugin: nothing; the URLs come from LINE's own profile data.

**LINE Pay** — `api-pay.line.me`, or `sandbox-api-pay.line.me` in sandbox mode
Only contacted when LINE Pay is enabled. Sent: your LINE Pay channel id, a signature derived from your channel secret, the order reference, the amount and currency, and the names and quantities of the items being purchased. Called when a payment is reserved, confirmed, refunded, voided or queried.

Terms of use: https://terms.line.me/LINE_Developers_Agreement — Privacy policy: https://line.me/en/terms/policy/

**Optional, off unless you configure it:**

*Webhook forwarding* — if you set a forwarding URL in the settings, every webhook delivery from LINE is relayed to that URL unchanged, including the message content and the sender's LINE user id. The destination is entirely your choice; nothing is sent anywhere until you enter one. The relay uses WordPress's safe HTTP request, which refuses private and loopback addresses; a receiver on your own network (an n8n on the same machine, say) needs its host allowed through the core `http_request_host_is_external` filter.

*Connector webhooks* — if you add a connector under **LINE > Settings > Connectors** and give it a webhook address, the site sends that address a short notice whenever a LINE account is linked to or unlinked from a WordPress account, and a test notice when you ask for one. Sent: the WordPress user id, the LINE user id, why a link ended (the user, an administrator, the account was deleted, or the person's data was erased), an event id, the time and your site's address, signed with the connector's secret. No email address, name or message content is sent. Only https addresses are accepted, and private and loopback addresses are refused. The destination is entirely your choice; nothing is sent until you enter one.

*AI replies* — if you enable AI replies, the visitor's message text and a pseudonymous conversation id are passed to the AI Engine plugin, which sends them onward to whichever AI provider you have configured in that plugin. This plugin does not contact any AI provider directly. Review AI Engine's own disclosures for where that data goes.

This plugin is not affiliated with, endorsed by, or sponsored by LY Corporation.
LINE and the LINE logo are trademarks of LY Corporation. The plugin integrates
with LINE's published APIs; you supply your own channel credentials.

== Screenshots ==

1. The dashboard: what is connected, what is still missing, and how much of this month's push quota is gone.
2. The inbox. Conversations arrive by webhook and are marked bot, human or closed; replies are sent from wp-admin and are billed as push messages.
3. LINE Login settings. The callback URL to paste into the LINE Developers Console, and what happens to a visitor signing in for the first time.
4. Keyword auto replies. Rules are ranked by how strongly they match, then by priority, so the most specific answer wins.
5. The Flex message editor, with the bubble drawn as the customer will receive it and the chat-list line they see before opening it.
6. Order notifications: which order statuses send a message, the conditions that must hold, and the message itself as Flex JSON.

== Upgrade Notice ==

= 1.7.1 =
Fixes admin links, filters and search that opened a missing page, and shows the order notification history in your site language. No settings change when you update.

= 1.7.0 =
Shorter menu and a Features tab. Features your site uses stay on; a one-time notice lists any that were switched off and can restore them. Broadcast appears once the Messaging API is set up; nothing is sent automatically.

= 1.6.0 =
When someone signs in with LINE and their LINE email address already has an account, LINE is now linked to that account and they are signed in. Sites that switched Match by email off keep it off. To keep some roles on passwords only, tick them under "No LINE sign-in for".

= 1.5.0 =
Accounts created through LINE without an email address are asked to add one, and cannot unlink LINE until they do. No settings change when you update.

= 1.4.1 =
The settings screen is now one page: search finds a setting on any tab, and each section shows whether it is set up. No settings change when you update.

= 1.4.0 =
Settings save without reloading and only the settings you changed are sent. Stored values are kept exactly as they are when you update.

= 1.3.0 =
Now requires WordPress 7.0 and PHP 8.2. Sites below either will not be offered this update. Admin screens load only the scripts they use.

= 1.2.0 =
Adds developer hooks for when a LINE account is linked or unlinked, and a filter to find the WordPress user for a LINE id. Nothing changes for shoppers.

= 1.1.0 =
Tested with WordPress 7.2. LINE Pay records keep only the fields needed to audit a payment; older records are trimmed once when you update.

= 1.0.1 =
Fixes LINE Pay payments that could be marked paid without being captured, or charged twice. The "Capture immediately" setting is removed. After updating, check the notice on the LINE screens for orders to compare with the LINE Pay merchant centre.

= 1.0.0 =
First release. If you previously ran the Moksa LINE Login plugin, this imports its settings and data automatically on activation; deactivate that plugin afterwards so the two are not both answering the same webhook.

== Changelog ==

= 1.7.1 =

* Links on the Order notifications, Payments and WooCommerce LINE Pay screens open the right settings tab.
* Filters and search on the Inbox, LINE users, Order notifications and Logs screens work again, and so do the page links on Logs and the inbox link on Auto replies.
* The unread count in the menu updates while the inbox is open.
* The order notification history shows order statuses and results in your site language.
* FAQ: whether a LINE sign-in asks for a second step depends on your two-factor plugin.

= 1.7.0 =

* A shorter menu: at most five entries (Dashboard, Inbox, Messages, Orders, Settings). Related screens open as tabs of their entry, and every screen keeps its address, so bookmarks and links still work.
* Sites that arrange their admin menu with a menu editor (such as Admin Menu Editor) keep their own names and order; screens of switched-off features are still taken out of the menu. A switched-off screen opened from an old link shows a notice with a button to switch it on.
* New Settings › Features tab: switch the inbox, auto replies, AI replies, broadcast, rich menus, order notifications, LINE Pay, membership card, LIFF and connectors on or off. A switched-off feature leaves the menu and its settings; its data is kept.
* New installs start with only LINE Login and the member list on. On an upgrade, every feature the site shows signs of using stays on and what customers see does not change; a one-time notice lists what was switched off and can put it all back.
* Connectors are under Settings › Connectors.
* Connectors: an outside system such as an ERP can read LINE bindings over REST with an API key made by the plugin. Keys are shown once, stored only as a hash, and can be replaced with a one-day overlap or at once.
* New endpoints for connectors: every binding a page at a time, binding changes since a given point, and a health check. They exist only while the Connectors feature is on and a connector has been added.
* Binding changes are kept in a table of their own (the last 1000, up to 30 days), made when the first connector is added.
* Broadcast switches on by itself the first time the Messaging API settings are complete, unless it was already switched on or off by hand. This only adds the Broadcast screen to the menu; nothing is sent until you send a broadcast yourself.
* A connector's call log shows a successful call right away when it follows a failed one, so a recovered connector no longer looks failed for up to a minute.
* Fewer database reads: the settings read on every page load are loaded together in one query, shared with other Moksa plugins on the site.

= 1.6.0 =

* Signing in with LINE when the LINE email address already has an account on the site links LINE to that account and signs in, for every role. "Match by email" is now on by default; a site that switched it off keeps it off. When LINE is linked this way, every other sign-in to that account is signed out. On a multisite network only members of the current site are matched, and super admins never are.
* If that account is already linked to a different LINE account, the message says so and asks the customer to use that LINE account or their password.
* New setting "No LINE sign-in for": accounts with a ticked role cannot sign in through LINE and must use their password. Nothing is ticked by default.
* Login button: new "Size" setting (small, medium, large) next to the background and text colours. The checkout prompt stays small.
* Settings screen: the list of sections beside the settings is gone. It moved the page sideways when it appeared.

= 1.5.0 =

* Accounts created through LINE without an email address see a reminder on every My Account page to add one, with a link to the account details form. The form starts with an empty email field instead of the stand-in address. Sites without WooCommerce show the reminder on the profile screen.
* Such accounts cannot unlink LINE until a real email address is on the account: LINE is their only way to sign in. An administrator can still unlink them, after a warning that says so.
* When unlinking is refused, the reason is shown instead of a general error.
* The stand-in address is no longer offered as the billing email at checkout, and WordPress no longer mails it when the address is replaced.
* New action `mofoline_email_completed( $user_id, $email )`: fires once, when an account linked to LINE replaces its stand-in address with a real one. The address is what the customer typed and has not been confirmed by mail.
* On a WooCommerce shop, the "Role for new accounts" setting recommends Customer.
* Settings screen: a tab with a single section no longer shows the section list, and the save bar lines up with the sections.
* Script translations: a language pack whose file is empty or unreadable falls back to the bundled translation, and files that key their strings by the text domain are filled in as well.

= 1.4.1 =

* The settings tabs are one page. A search box finds a setting on any tab, and a list beside the settings jumps to each section.
* Settings are grouped into sections that can be folded away. Each section says whether it is set up, how many of its switches are on, or how many settings differ from the defaults.
* Switches replace the tick boxes, and every help text sits under the setting it explains. On a phone, long choices no longer run past the edge.
* The tab you are on is kept after saving and after a reload.
* If the save route is blocked (by a security plugin or a server rule), the screen saves through the classic form instead, and returns to the same tab.
* A settings page left open while WooCommerce is switched on, or one opened before this update, no longer switches off settings it did not show when saved.

= 1.4.0 =

* The settings screen saves without reloading and sends only the settings you changed. A setting someone else changed after you opened the page is not overwritten: you are shown both values and choose.
* If a changed value is not accepted, nothing is saved and the setting is marked with the reason. A stored value that no longer fits the rules is left as it is and does not stop other settings from saving.
* A LINE channel ID must be a number of 7 to 15 digits when it is changed. Browsers that fill an email address into the field no longer get it saved.
* Stored keys and tokens show as "Stored" with their last four characters, and each has a "Clear" box that says what stops working without it.
* The settings screen still works without JavaScript, with the same checks.
* Flex messages: a blank editor shows a hint instead of a JSON error.

= 1.3.0 =

* Minimum requirements are now WordPress 7.0 and PHP 8.2. Sites running an older WordPress or PHP will not be offered this update.
* Each admin screen loads only the scripts it uses: the rich menu, flow, card and template editors load on their own screens, and the media library only where an image is picked.
* The profile screen loads just the small unlink script and its confirmation dialog, which now asks to unlink rather than to delete.

= 1.2.0 =

* New action `mofoline_user_linked( $user_id, $line_user_id )`: fires when an account is linked to a LINE account. Signing in again with the same link does not fire it.
* New action `mofoline_user_unlinked( $user_id, $line_user_id )`: fires when the link ends, whether the user or an administrator unlinked it, the account was deleted, or the person's data was erased.
* New filter `mofoline_user_by_line_id`: `apply_filters( 'mofoline_user_by_line_id', 0, $line_user_id )` returns the linked WordPress user id, or 0.

= 1.1.0 =

* Tested with WordPress 7.2.
* LINE Pay: payment records now keep only the transaction id, order reference, status, dates, payment method and amount. Records saved by earlier versions are trimmed once when you update.
* LINE Login and LIFF: a sign-in or LIFF session is refused when the LINE Login channel id is not set, and a login token without an expiry time is refused.
* The admin screens no longer use jQuery functions that WordPress 7.2 reports as deprecated, ready for jQuery 4.
* FAQ: signing in with LINE does not go through two-factor authentication plugins.

= 1.0.1 =

Security and payment-handling fixes. Two changes shops will notice:

* **LINE Pay always captures.** The "Capture immediately" setting is gone. With it off, 1.0.0 marked orders paid while the money was only held, and gave no way to capture it. Payments left authorised by 1.0.0 now put the order on hold, and a new order action, "Capture LINE Pay payment", takes the money. If the authorisation has expired, the order note says so: collect payment again.
* **Money for a closed order is returned automatically.** If a LINE Pay payment completes for an order that is no longer waiting for payment (for example, cancelled because the stock hold ran out), the order is left as it is, the payment is refunded, and a note is added. If the refund fails, the note says to refund it by hand.

LINE Pay

* An order that is already paid is never confirmed again, so a second browser tab cannot charge twice. Confirmation runs under a per-order lock, and older open payment pages for the same order are retired when a new one starts.
* Refunds go to the captured payment, not to a later abandoned attempt.
* LINE Pay code 1165 means "already refunded"; 1.0.0 read it as "already captured" and could mark a refunded order paid. Fixed, along with the wording for codes 1170 and 1177.
* A payment the customer approved but never returned from is now confirmed by the hourly check instead of being expired.
* The cancel link no longer cancels a payment that is part-way through confirmation.
* LINE Pay is refused for an order in a different currency from the LINE Pay currency.
* On the LINE screens, a notice lists orders 1.0.0 may have marked paid wrongly, for checking against the LINE Pay merchant centre. Nothing is changed automatically.

Accounts and privacy

* "Link by email" only links ordinary customer accounts that are not already linked to another LINE account. Administrators and other privileged accounts must sign in with their password and link from their profile.
* An account already linked to one LINE account cannot be linked to a second.
* WordPress's personal data export and erasure tools now cover this plugin's data, and suggested privacy policy text is provided.

Other fixes

* The broadcast form sends each broadcast once: a double click or a retry after a timeout is recognised by LINE and not sent or billed again.
* Webhook events whose handler was cut off are closed out instead of staying "running" forever.
* Only users who can manage WooCommerce can edit order notification templates. Saving a template with invalid JSON no longer loses it.
* Rich menu editor: values containing quotes are escaped correctly.
* All requests to LINE use WordPress's safe HTTP functions.
* Membership cards are looked up through an index; cards issued before 1.0.1 are indexed in the background, and a card scanned before that finishes shows "being updated" rather than "not valid".
* Imagemap images are served at the quality their 1 MB check used.
* Translations are no longer bundled; they come from translate.wordpress.org.

= 1.0.0 =

Initial release.

* LINE Login using OAuth 2.0 and OpenID Connect with PKCE, with identity taken from a verified ID token.
* Messaging API bot: keyword rules ranked by match strength and priority, replying with text, Flex, quick replies, stickers, images or raw JSON.
* Conversation flows that collect answers over several messages, with validation, a cancel path, stored submissions and optional email notification.
* AI replies through the AI Engine plugin, with a daily cap, a length limit and a hand-off keyword.
* Customer-service inbox with unread counts, bot/human/closed status and replies sent from wp-admin.
* Rich menus, including tabbed menus built from rich menu aliases.
* Flex message editor with live preview, local validation and LINE's own validation endpoint.
* LINE Pay: a WooCommerce gateway with refunds and voids, plus standalone payment links.
* WooCommerce order notifications: templates with conditions on payment method, shipping method and order total; tracking numbers read from ECPay, RY Tools, Advanced Shipment Tracking and WooCommerce Shipment Tracking; a wait-and-retry so shipping notices carry the tracking number; and a delivery history of what was sent to whom.
* Account linking from My Account, and a configurable login button.
* LIFF profile and chat shortcodes, with every request's ID token verified server-side.
* Broadcasting, a logs screen, and a setup checklist.

Replacing Moksa LINE Login:

* This is a separate plugin, not an update. Both can be installed at once, but only one should be active, or two webhook handlers will compete for the same events.
* The older plugin's settings, LINE users, account bindings and reply rules are copied across on first load; its own tables and options are left untouched.
* Credentials that were stored as plain text are re-stored encrypted.
* Auto-reply rules are moved to the column the code actually reads, so some rules may work for the first time.
* The import runs once, is safe to repeat, and neither double-encrypts credentials nor duplicates conversations.
