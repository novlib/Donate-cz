<?php
/**
 * Short-lived access tokens of gateway APIs.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Caches OAuth access tokens (GoPay: 30 minutes, PayPal: hours) so that not
 * every request needs a token call. Keys are hashes; tokens are never logged.
 */
interface TokenCache {

	/**
	 * Cached token or null.
	 *
	 * @param string $key Cache key.
	 */
	public function get( string $key ): ?string;

	/**
	 * Stores a token.
	 *
	 * @param string $key   Cache key.
	 * @param string $token Token.
	 * @param int    $ttl   Lifetime in seconds.
	 */
	public function set( string $key, string $token, int $ttl ): void;

	/**
	 * Forgets a token (after the API refused it).
	 *
	 * @param string $key Cache key.
	 */
	public function delete( string $key ): void;
}
