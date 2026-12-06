# Hooks

Actions and filters that Donate CZ provides for extensions (spec chapter 17).
All names start with `dcz_`. This list grows with each milestone.

## Actions

### `dcz_loaded`

Fires on `init` (priority 0) once the plugin is fully loaded. It does not fire in
safe mode (after a failed database migration).

```php
add_action( 'dcz_loaded', function ( \DonateCZ\Core\Plugin $plugin ) {
	$settings = $plugin->container()->get( \DonateCZ\Core\Settings::class );
} );
```

### `dcz_gateways`

Fires when the gateway registry is built. Register additional payment gateway
adapters (classes implementing `DonateCZ\Payments\GatewayInterface`).

```php
add_action( 'dcz_gateways', function ( \DonateCZ\Payments\GatewayRegistry $registry ) {
	$registry->register( new My_Gateway() );
} );
```

Gateway IDs must match `^[a-z][a-z0-9_]{1,31}$` and be unique.

### `dcz_donation_created`

Fires after a donation is validated and stored, before the donor is sent to
the gateway. The status is `pending`. Do not treat it as a payment.

```php
add_action( 'dcz_donation_created', function ( \DonateCZ\Domain\Donation $donation ) {} );
```

### `dcz_donation_status_changed`

Fires after a verified gateway notification or status query changes the
status of a donation (never from the donor's return URL).

```php
add_action( 'dcz_donation_status_changed', function ( \DonateCZ\Domain\Donation $donation, \DonateCZ\Domain\DonationStatus $previous ) {}, 10, 2 );
```

### `dcz_donation_paid`

Fires once when a donation becomes `paid`. Duplicate notifications do not fire
it again.

```php
add_action( 'dcz_donation_paid', function ( \DonateCZ\Domain\Donation $donation ) {
	// $donation->amount is a \DonateCZ\Domain\Money value in haléře.
} );
```

### `dcz_donation_refunded`

Fires when a refund of a paid donation is recorded, from the administration or
from a gateway notification. `$amount` is the newly refunded part in haléře; the
cumulative total is `$donation->refunded_amount`. A repeated notification with
the same total does not fire it again.

```php
add_action( 'dcz_donation_refunded', function ( \DonateCZ\Domain\Donation $donation, int $amount ) {
	// ...
}, 10, 2 );
```

### Monthly donations

All receive `\DonateCZ\Domain\Subscription` (amount in haléře in
`$subscription->amount`). They fire only for verified gateway events or
actions of the donor or an administrator.

| Action | Arguments | When |
|---|---|---|
| `dcz_subscription_activated` | `Subscription $subscription, Donation $donation` | The first payment was received. |
| `dcz_subscription_renewed` | `Subscription $subscription, Donation $donation` | A further monthly payment was received (`$subscription->next_payment_at` already moved on). |
| `dcz_subscription_payment_failed` | `Subscription $subscription, string $reason, bool $first` | After every failed payment (now `past_due`; `$subscription->failed_attempts` counts the failures in a row). `$first` is true for the first one in a row. |
| `dcz_subscription_needs_attention` | `Subscription $subscription, string $code` | A monthly donation needs the administrator: `duplicate` (a second paid replacement was cancelled; its first payment may need a refund) or `cancel_failed` (the gateway kept refusing to cancel a replaced one). The plugin e-mails the administrator. |
| `dcz_subscription_reminder` | `Subscription $subscription, Donation $renewal` | A monthly donation paid by hand (Pays, GP webpay, Fio) needs its next payment: `$renewal` is the pending instalment (`gateway_extra['due']` is its date). The plugin e-mails the donor a signed link to pay it (`/wp-json/donate-cz/v1/pay/{donation}`). An instalment still unpaid when the next one is due counts as missed; after `reminder_missed_limit` missed months the donation is cancelled with reason `payment_failed`. |
| `dcz_subscription_amount_changed` | `Subscription $subscription, Money $previous` | The monthly amount was changed in place (Stripe, GoPay); it applies from the next payment. |
| `dcz_subscription_cancelled` | `Subscription $subscription, SubscriptionStatus $previous` | Cancelled by the donor, an administrator, the gateway or after failed payments (`$subscription->cancel_reason`: `donor`, `admin`, `gateway`, `payment_failed`, `replaced` when a new monthly donation of the same donor took its place, `duplicate` when the same replacement was paid twice). |
| `dcz_subscription_completed` | `Subscription $subscription` | The agreed number of payments was reached. |
| `dcz_subscription_status_changed` | `Subscription $subscription, string $previous` | After any status change is saved, whatever caused it (`$previous` is `''` when the monthly donation was created). The plugin records it in `dcz_events` (gateway `dcz`) and in the audit log. |

```php
add_action( 'dcz_subscription_cancelled', function ( \DonateCZ\Domain\Subscription $subscription, \DonateCZ\Domain\SubscriptionStatus $previous ) {
	// ...
}, 10, 2 );
```

### Donors

| Action | Arguments | When |
|---|---|---|
| `dcz_donor_updated` | `int $id` | An administrator changed the donor's details. |
| `dcz_donors_merged` | `int $keep, int $remove` | Two donors were merged. |
| `dcz_donor_restricted` | `int $id, string $until` | The donor was anonymized as far as the receipts allow (`$until`: UTC end of the archiving period). |
| `dcz_donor_anonymized` | `int $id` | The donor was fully anonymized. |

### `dcz_template_before_{name}`, `dcz_template_after_{name}`

Fire before and after every output (names as in the `dcz_template_{name}`
filter below), with the output's values as the only argument. What they echo
is placed around the markup, so it is also part of the filtered HTML. Echo
escaped HTML only.

```php
add_action( 'dcz_template_after_donors', function ( array $args ) {
	echo '<p class="my-note">' . esc_html__( 'Thank you all!', 'my-theme' ) . '</p>';
} );
```

### `dcz_before_form`, `dcz_after_form`

Fire inside the donation form markup, before the first step and after the
submit button. Echo escaped HTML only.

```php
add_action( 'dcz_after_form', function ( \DonateCZ\Domain\Campaign $campaign ) {
	echo '<p class="my-note">' . esc_html__( 'Thank you!', 'my-theme' ) . '</p>';
} );
```

## Filters

### `dcz_client_ip`

Filters the client IP address used for rate limiting and hashing. By default
only `REMOTE_ADDR` is trusted, because forwarding headers can be forged. Sites
behind Cloudflare or a reverse proxy choose the header in **Settings →
Protection against abuse → Trusted IP header**; the filter runs afterwards and
can override the result. Anything that is not an IP address is ignored.

```php
add_filter( 'dcz_client_ip', function ( string $ip, array $server ) {
	return $ip;
}, 10, 2 );
```

Only trust a header when every request passes through the proxy; otherwise
clients can choose their own IP address.

### `dcz_form_args`

Filters the parsed form arguments (`layout`, `amounts`, `amount`, `frequency`,
`button_text`, `class`, `redirect`, …) before rendering. Amounts are still
clamped to the campaign limits and the server validates every submission.

```php
add_filter( 'dcz_form_args', function ( array $args, array $atts ) {
	$args['layout'] = 'single';
	return $args;
}, 10, 2 );
```

### `dcz_shortcode_atts_{tag}`

Filters the raw attributes of every `[donate_*]` shortcode (`donate_form`,
`donate_progress`, `donate_button`, `donate_campaign`, `donate_campaigns`,
`donate_donors`, `donate_stats`, `donate_share`, `donate_thankyou`) after
typographic quotes from page builders are repaired. Only scalar values are
kept. The blocks go through the same filters.

### `dcz_is_preview`

Whether the current request is a page builder or editor preview. In a preview
the form is rendered but cannot be submitted.

```php
add_filter( 'dcz_is_preview', fn( bool $preview ) => $preview || isset( $_GET['my_builder_preview'] ) );
```

### `dcz_template_{name}`, `dcz_template_path`

Every output passes through a filter named after it: `dcz_template_form`,
`dcz_template_button`, `dcz_template_progress`, `dcz_template_campaign_card`,
`dcz_template_campaigns`, `dcz_template_donors`, `dcz_template_stats`,
`dcz_template_share` and `dcz_template_thankyou`. The filter receives the
HTML and the values it was built from. Return escaped HTML.

```php
add_filter( 'dcz_template_campaign_card', function ( string $html, array $args ) {
	return $html . '<p class="my-note">' . esc_html( $args['title'] ) . '</p>';
}, 10, 2 );
```

The files in the plugin's `templates/` folder (`campaign-card.php`,
`donors.php`, `share.php`, `thankyou.php`) can be copied to
`{child theme or theme}/donate-cz/` and edited there. Templates get only
`$args` (documented at the top of each file) and must escape what they print.
Each file has a `@version` tag in its header; keep it in your copy, so that
the plugin can later warn about copies based on an older version.
`dcz_template_path` filters the chosen file (`$path`, `$name`); only an
existing file is used and template names are limited to `a-z`, `0-9` and `-`.

### `allowed_redirect_hosts` (core)

The donor is redirected after payment only to this site or to hosts allowed
by this core WordPress filter.

## REST API (`/wp-json/donate-cz/v1/`)

| Method | Route | Purpose |
|---|---|---|
| `GET` | `session` | Short-lived signed form token (never cached; the HTML carries no nonce). |
| `POST` | `donations` | Creates a donation. JSON only, at most 16 KB, rate limited. |
| `GET` | `donations/{uuid}/status` | Status, amount, message, campaign title, whether it is monthly and whether a receipt was requested; for a donation awaiting a bank transfer also the organization's bank details and QR code. No personal data. |
| `GET` | `campaigns/{id}/progress` | Public progress of a published campaign (cacheable for 60 s). |
| `GET` | `return/{gateway}` | Donor's return from the gateway. Asks the gateway for the status, then redirects to the thank-you page. |
| `POST`, `GET` | `webhook/{gateway}` | Gateway notifications. No WordPress login: the adapter verifies every request (Stripe: signature; PayPal: verification call to PayPal; GoPay: the notification only names a payment, whose state is queried from GoPay). POST needs a JSON or form body, at most 256 KB; GET (GoPay) carries the payment ID in the query. Invalid requests are rate limited per IP. Answers only `{"received": true}` or `{"received": false}`. |

### `GET /ares/{ico}`

Company name and address from ARES for the form (only when the setting
`ares_lookup` is on; 20 requests per IP in 10 minutes). Answers
`{ok, name, street, city, zip}`, or 400, 404, 429, 502 with `{code}`.

### Administration routes (`/admin/…`)

Used only by the plugin's own screens. Every route needs a logged-in user
with the listed capability **and** a valid REST nonce in `X-WP-Nonce`
(action `wp_rest`, sent by `wp.apiFetch`), so an application password alone
is refused (401/403). Responses are never cached.

| Method | Route | Capability | Purpose |
|---|---|---|---|
| `GET` | `admin/dashboard?period=7d\|30d\|12m\|custom&from=Y-m-d&to=Y-m-d` | `dcz_view_donations` | Dashboard tiles, chart series, latest 10 donations and system alerts of the current payment mode. An invalid period or range falls back to the last 30 days. |
| `GET` | `admin/donations?s=&status=&mode=&campaign=&orderby=date\|amount\|status&order=&paged=` | `dcz_view_donations` | One page (20) of donations with the same whitelisted filters as before; `export` holds the CSV form fields (with its nonce) only for `dcz_export`. |
| `GET` | `admin/subscriptions?status=&paged=` | `dcz_view_donations` | One page (30) of monthly donations; `can_cancel` per row for `dcz_manage_donations`. |
| `POST` | `admin/subscriptions/{public_id}/cancel` with `{"confirm": true}` | `dcz_manage_donations` | Cancels the monthly donation at the gateway (audited). 400 without the confirmation, 404 unknown, 409 already ended, 502 when the gateway refuses. |
| `GET` | `admin/donors?s=&status=&tag=&due=1&orderby=name\|created\|total\|last&order=&paged=` | `dcz_view_donations` | One page (20) of donors, the number of donors due for anonymization and the CSV export fields for `dcz_export`. |

## E-mail tags

Templates in **Donate CZ → E-mails** accept these tags. Values are escaped in
HTML; text entered by donors is never expanded as a tag.

`{donor_salutation}`, `{donor_first_name}`, `{donor_last_name}`,
`{donor_full_name}`, `{donor_email}`, `{donor_message}`, `{amount}`,
`{refund_amount}`, `{campaign_title}`, `{donation_date}`, `{donation_id}`,
`{payment_method}`, `{organization_name}`, `{site_name}`, `{admin_link}`
(administrator e-mails), `{next_payment_date}`, `{manage_link}` (monthly
donations: signed link to the donor portal, valid for 30 days),
`{cancel_reason}`, `{login_link}` and `{login_code}` (portal sign-in e-mail only),
`{attention_reason}` (administrator e-mail "requires action" only).

## Donor portal

`[donate_portal]` shows the donor portal: sign-in by a one-time e-mail link
(30 minutes), donation history, monthly donations with cancellation and
sign-out. With the signed `{manage_link}` (`dcz_manage`, `dcz_exp`,
`dcz_sig`; 30 days) it shows a page for one monthly donation without
personal data: cancel, change the amount, pay with another card (past due)
or renew (cancelled). That link never signs the donor in. Choose the page in **Settings → Donor portal page**. The page is
sent with `no-cache` headers and `DONOTCACHEPAGE`. Forms post to
`admin-post.php?action=dcz_portal`; the session is the HttpOnly cookie
`dcz_portal`.

## Cron

| Hook | Schedule | Task |
|---|---|---|
| `dcz_daily_maintenance` | daily | Log, audit and rate limit retention, expired portal tokens, heartbeat. |
| `dcz_charge_renewals` | hourly | Charges due monthly payments the plugin collects itself (GoPay). Skipped in safe mode. |

## Shortcodes and blocks

| Shortcode | Block | Attributes |
|---|---|---|
| `[donate_form]` | Donation form | `id`, `layout`, `amounts`, `default_amount`, `frequency`, `methods`, `show_goal`, `show_title`, `show_description`, `button_text`, `redirect`, `class` |
| `[donate_button]` | Donate button | `id`, `text`, `style` (`primary`, `outline`, `link`), `amount`, `frequency`, `class` |
| `[donate_progress]` | Campaign progress | `id`, `show`, `style` (`bar`, `circle`), `live`, `class` |
| `[donate_campaign]` | Campaign card | `id`, `layout` (`vertical`, `horizontal`), `show_form` (`modal`, `inline`, `link`), `url` (for `link`), `heading` (`h2`–`h4`), `class` |
| `[donate_campaigns]` | Campaign list | `type`, `status` (`active`, `completed`, `all`), `limit` (max. 24), `columns` (1–4), `order` (`newest`, `oldest`, `title`, `ending`), plus the card attributes |
| `[donate_donors]` | Latest donors | `id` (empty = all campaigns), `limit` (max. 50), `show_amount` (default no), `show_date`, `style` (`list`, `wall`), `class` |
| `[donate_stats]` | Campaign figure | `id`, `show` (`raised`, `donors`, `donations`, `goal`, `percent`, `remaining`, `days_left`), `format` (`text`, `number`), `class` |
| `[donate_share]` | Share campaign | `id` (title to share), `url` (default: this page), `text`, `networks` (`facebook`, `x`, `linkedin`, `whatsapp`, `telegram`, `email`), `class` |
| `[donate_thankyou]` | Thank-you message | `show_receipt_link`, `class` |
| `[donate_portal]` | – | see Donor portal |

Every shortcode except `[donate_stats]` and `[donate_portal]` also accepts
`theme` with the ID of an appearance preset (**Donate CZ → Appearance**); an
unknown ID uses the default preset. Presets set the CSS variables listed in
the stylesheet (`--dcz-color-primary`, `--dcz-radius`, …) and add variant
classes `dcz-v-*`. Dark colours apply inside any element with the class
`dcz-dark`.

Without `id` the default campaign from the settings is used. Blocks are dynamic
(category Widgets): they store only their attributes and render through the
shortcode functions. `[donate_donors]` shows the first name and the initial of
the last name, or the company name. Anonymous donations and donors who are no
longer active (anonymized, restricted, merged) are shown as "Anonymous
donor". The list is cached for 10 minutes; any payment or donor change
clears the cache. `[donate_share]` uses plain links with no third-party
scripts, plus copy link and the browser's share dialog. `[donate_thankyou]`
reads `?dcz_donation=` and asks the status endpoint, so the page itself stays
cacheable.

## JavaScript

Forms are initialised automatically, including forms added later (popups,
AJAX content). To initialise a container explicitly:

```js
window.DonateCZ.init( document.querySelector( '#my-popup' ) );
// or dispatch a bubbling event on the container:
popupElement.dispatchEvent( new CustomEvent( 'dcz:init', { bubbles: true } ) );
```

## wp-config.php constants

| Constant | Purpose |
|---|---|
| `DCZ_ENCRYPTION_KEY` | Additional key material for encrypting stored secrets (recommended). Any secret string of at least 32 characters; recommended format is 64 hexadecimal characters (32 random bytes), e.g. `openssl rand -hex 32`. Tools → System status offers a ready `define()` line while the constant is missing. See `docs/GATEWAYS.md`. |
| `DCZ_ENCRYPTION_KEY_PREVIOUS` | Previous value of `DCZ_ENCRYPTION_KEY` during key rotation. |
| `DCZ_<SECRET_NAME>` | Any gateway secret, e.g. `DCZ_STRIPE_LIVE_SECRET_KEY`. Wins over the value stored in the database. |
| `DCZ_ENABLE_MOCK_GATEWAY` | Enables the development-only mock gateway without `WP_DEBUG`. It never works in live mode. |

## Multilingual sites (Polylang, WPML)

Not hooks of Donate CZ, but the third-party ones it uses:

- Polylang: the filter `pll_get_post_types` adds `dcz_campaign`; texts are
  registered with `pll_register_string()` in the group "Donate CZ".
- WPML: `wpml-config.xml` makes `dcz_campaign` translatable and copies the
  `_dcz_campaign` meta; texts go through `wpml_register_single_string`
  (domain "Donate CZ").
- Registered names: `consent_text`, `marketing_text`, `receipt_form_info`,
  `email_footer_text`, `email_{template}_subject`, `email_{template}_body`.
- Campaign translations resolve to the original campaign ID, so
  `dcz_donation_created` and the other hooks always receive the original.
- The role name is translated with the core filter
  `gettext_with_context_default` (context "User role").
