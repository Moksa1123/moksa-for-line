# Changelog

## 1.4.0

* Settings screen on moksa-kit 1.2.1 (`lib/moksa-kit`, bundled; newest copy on the site runs). REST `GET/POST /mofoline/v1/settings/{tab}` (manage_options, X-WP-Nonce); the classic admin-post form stays and goes through the same `Screen::save()`.
* `Admin\SettingsFields` describes the seven tabs to the kit from `Options::schema()` and reads/writes through `Options` (store_get / store_set), so option names, stored format ('1'/'0', JSON lists, encrypted credentials) and autoload=false are unchanged. Not on the screen and not writable through it: db_version, ai_fallback_only, pay_capture.
* Only changed settings are checked and written (REST and form); any refused value stops the whole save (422, or `refused=` on the form) and is marked; versions per setting give 409 instead of overwriting. Stored values the rules refuse are kept and flagged.
* Form field names are the option names (`mofoline_channel_id`), toggles post `yes`; `mofoline_booleans[]` and `mofoline_woo_statuses[]` are gone.
* Channel IDs: 7-15 digits when changed (replaces the after-save warning transient). ai_max_chars 1-5000, other numbers >= 0, colours hex.
* Credentials: empty box keeps, `<id>__clear` clears (also version-checked); version tokens `mofoline_<key>_rev` (autoload=false, removed on uninstall).
* `.moksa-screen--line` sets the kit accent to LINE green (#037a35 where text sits on it).
* Flex editor: blank JSON shows a hint, not "Unexpected end of JSON input" (tests/flex-empty-preview.mjs).

## 1.3.0

* Minimum requirements: WordPress 7.0 and PHP 8.2 (readme, main file header, phpcs minimum_supported_wp_version 7.0; testVersion was already 8.2-). Sites below either are not offered this update.
* Admin asset diet: AdminModule::enqueue() loads editor scripts per page (flows: flow-editor; flex: renderer + card-editor; richmenus/imagemaps: richmenu-editor + media; templates: template-editor; broadcast and the notification template editor: renderer). wp_enqueue_media() only on rich menus and imagemaps; heartbeat is an admin.js dependency only on the inbox.
* Profile screens load account.js + confirm.js/css from ShortcodeModule instead of the admin bundle (~13 KB instead of ~210 KB). The confirmation reads "Unlink this LINE account?" instead of "Delete this permanently?"; the account page uses the same sentence.

## 1.2.0

* Identity hooks for other plugins (moksa points links LINE members through them): actions `mofoline_user_linked` / `mofoline_user_unlinked` (`$user_id`, `$line_user_id`) and filter `mofoline_user_by_line_id`. Contract: platform-plan/integration-contract.md §3.
* `linked` fires only when the binding changes; `unlinked` fires on user or admin unlink, account deletion and personal data erasure.

## 1.1.0

* Tested with WordPress 7.2 (RC3 on PHP 8.5 and 8.6).
* LINE Pay: payment records keep only transaction id, order reference, status, dates, payment method and amount. Rows saved by earlier versions are trimmed once on upgrade (flag option `mofoline_pay_raw_slim`).
* LINE Login and LIFF: a sign-in or LIFF session is refused when the LINE Login channel id is empty, and an ID token without `exp` is refused.
* Admin JS: `jQuery.trim`, `jQuery.isArray` and `.hover()` replaced, so jQuery Migrate 3.6.0 logs nothing and the screens are ready for jQuery 4.
* readme FAQ: LINE sign-in does not go through two-factor authentication plugins.
* Code comments describe current behaviour only.

## 1.0.1

Security and payment-handling fixes. Two changes shops will notice:

* **LINE Pay always captures.** The "Capture immediately" setting is gone. With it off, 1.0.0 marked orders paid while the money was only held, and gave no way to capture it. Payments left authorised by 1.0.0 now put the order on hold, and a new order action, "Capture LINE Pay payment", takes the money. If the authorisation has expired, the order note says so: collect payment again.
* **Money for a closed order is returned automatically.** If a LINE Pay payment completes for an order that is no longer waiting for payment (for example, cancelled because the stock hold ran out), the order is left as it is, the payment is refunded, and a note is added. If the refund fails, the note says to refund it by hand.

### LINE Pay

* An order that is already paid is never confirmed again, so a second browser tab cannot charge twice. Confirmation runs under a per-order lock, and older open payment pages for the same order are retired when a new one starts.
* Refunds go to the captured payment, not to a later abandoned attempt.
* LINE Pay code 1165 means "already refunded"; 1.0.0 read it as "already captured" and could mark a refunded order paid. Fixed, along with the wording for codes 1170 and 1177.
* A payment the customer approved but never returned from is now confirmed by the hourly check instead of being expired.
* The cancel link no longer cancels a payment that is part-way through confirmation.
* LINE Pay is refused for an order in a different currency from the LINE Pay currency.
* On the LINE screens, a notice lists orders 1.0.0 may have marked paid wrongly, for checking against the LINE Pay merchant centre. Nothing is changed automatically.

### Accounts and privacy

* "Link by email" only links ordinary customer accounts that are not already linked to another LINE account. Administrators and other privileged accounts must sign in with their password and link from their profile.
* An account already linked to one LINE account cannot be linked to a second.
* WordPress's personal data export and erasure tools now cover this plugin's data, and suggested privacy policy text is provided.

### Other fixes

* The broadcast form sends each broadcast once: a double click or a retry after a timeout is recognised by LINE and not sent or billed again.
* Webhook events whose handler was cut off are closed out instead of staying "running" forever.
* Only users who can manage WooCommerce can edit order notification templates. Saving a template with invalid JSON no longer loses it.
* Rich menu editor: values containing quotes are escaped correctly.
* All requests to LINE use WordPress's safe HTTP functions.
* Membership cards are looked up through an index; cards issued before 1.0.1 are indexed in the background, and a card scanned before that finishes shows "being updated" rather than "not valid".
* Imagemap images are served at the quality their 1 MB check used.
* Translations are no longer bundled; they come from translate.wordpress.org.


## 1.0.0

Initial release.

LINE Login, a Messaging API bot, Flex Messages, tabbed rich menus, a
customer-service inbox, AI replies and LINE Pay, for WordPress and WooCommerce.

### Replacing Moksa LINE Login

This plugin supersedes **Moksa LINE Login** (1.4.0 and earlier), which was not
published to the plugin directory. It is a new plugin rather than an update:
the folder, main file and text domain are all different, so WordPress treats
them as unrelated and both can be installed at once.

The old plugin kept its data under the `moksa_line_` prefix; this one uses
`mofoline_`. Installing this on a site that ran the old plugin copies
everything across on first load and leaves the originals where they were:

- Channel IDs, secrets and every other setting carry over. Credentials that
  were stored as plain text are re-stored encrypted.
- Auto-reply rules move from the column the old plugin created
  (`reply_content`) to the one its code actually read (`reply_data`), which is
  why some rules may appear to work for the first time.
- Quick replies, which the old plugin stored as a single keyword and message,
  are folded into the LINE quick-reply format.
- LINE users and their WordPress account bindings are preserved, and a
  conversation is opened for each so the inbox is not empty on first use.
- The n8n-specific forwarding URL becomes the general webhook forwarding URL.

Deactivate and delete Moksa LINE Login after confirming this plugin works.
Leaving both active means two webhook handlers competing for the same events.

The import runs once, is safe to repeat, and does not double-encrypt
credentials or duplicate conversations if it does.

### What the old plugin got wrong

Worth stating, because it explains what may look different:

- Its installer created four database tables while its code wrote to nine.
  Rich menus, webhook logs and Flex templates were writing into tables that did
  not exist, and the failures were never surfaced. All fourteen tables are now
  created and versioned.
- Schema changes depended on `register_activation_hook`, which it called from a
  constructor where it does not reliably fire.
- Its OAuth flow passed the session key through the OpenID Connect `nonce`
  parameter, so replay protection was never actually in use; it never verified
  the ID token, taking identity from an unauthenticated profile read; and the
  post-login redirect was not validated. Login now uses separate state and
  nonce values, PKCE, a verified ID token, and a validated redirect.
- Channel secrets and access tokens sat in `wp_options` as plain text. They are
  now encrypted at rest with AES-256-GCM keyed off the site's WordPress salts.
- Its webhook had no idempotency, so LINE's retries could send a customer the
  same reply twice. Events are now deduplicated by `webhookEventId`.
- Keyword rules were returned in whatever order the database chose, so which
  rule won depended on insertion order. Rules now rank by match strength and an
  explicit priority.

### WooCommerce order notifications

Carried over in full from the plugin this replaces, with the data model kept
compatible so existing templates and history survive:

- Notification templates remain a custom post type with the same meta keys, so
  templates already written keep working, including those whose statuses were
  stored with the `wc-` prefix.
- Trigger conditions on payment method, shipping method and order total.
- Tracking numbers are read from ECPay, RY Tools, Advanced Shipment Tracking
  and WooCommerce Shipment Tracking, along with convenience-store pickup
  details.
- A shipping notification waits for the tracking number to appear, retrying on
  a schedule, and sends without it once the budget is spent rather than never
  arriving at all.
- Delivery history records what was sent to whom about which order, and rows
  from the old table are imported.

Three faults in that system were fixed while porting:

- Every successful send was recorded in the history as failed, because the code
  checked the push response for a key the LINE API does not return.
- The class meant to stop an order being notified twice about the same status
  was never called from anywhere, so it never did.
- Values were spliced into the template's JSON unescaped, so a customer whose
  name contained a quotation mark silently received nothing.

### Not carried over

The imagemap builder and the WooCommerce product carousel generator from the
old plugin are not reimplemented. The imagemap table is preserved, so nothing
is lost if they return.

### Notes

- The Messaging API cannot read past chats. The inbox only contains messages
  received after this plugin was installed and the webhook switched on.
- Answering an inbound message within a minute is free; anything sent
  afterwards is a push message and is billed by LINE.
- Uninstalling leaves data in place unless `MOFOLINE_REMOVE_DATA` is defined
  as `true` in `wp-config.php`.
