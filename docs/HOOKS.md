# Hooks

Actions and filters that Donate CZ provides for extensions (spec chapter 17).
All names start with `dcz_`. This list grows with each milestone.

## Actions

### `dcz_loaded`

Fires on `plugins_loaded` once the plugin is fully loaded. It does not fire in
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

## Filters

### `dcz_client_ip`

Filters the client IP address used for rate limiting and hashing. By default
only `REMOTE_ADDR` is trusted, because forwarding headers can be forged.
Sites behind Cloudflare or a reverse proxy select the right header here. The
returned value is validated; anything that is not an IP address is ignored.

```php
// Cloudflare: trust CF-Connecting-IP only when the request came from Cloudflare.
add_filter( 'dcz_client_ip', function ( string $ip, array $server ) {
	return $server['HTTP_CF_CONNECTING_IP'] ?? $ip;
}, 10, 2 );
```

Only use this when every request passes through the proxy; otherwise clients
can choose their own IP address.

## wp-config.php constants

| Constant | Purpose |
|---|---|
| `DCZ_ENCRYPTION_KEY` | Additional key material for encrypting stored secrets (recommended, 32+ random characters). |
| `DCZ_ENCRYPTION_KEY_PREVIOUS` | Previous value of `DCZ_ENCRYPTION_KEY` during key rotation. |
| `DCZ_<SECRET_NAME>` | Any gateway secret, e.g. `DCZ_STRIPE_LIVE_SECRET_KEY`. Wins over the value stored in the database. |
| `DCZ_ENABLE_MOCK_GATEWAY` | Enables the development-only mock gateway without `WP_DEBUG`. It never works in live mode. |
