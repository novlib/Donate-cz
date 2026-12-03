<?php
/**
 * Token cache in WordPress transients.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Stores tokens in transients named dcz_tok_{hash} (spec 7.4). The key is
 * hashed with the gateway credentials, so changing them uses a new token.
 */
final class TransientTokenCache implements TokenCache {

	/**
	 * Cached token or null.
	 *
	 * @param string $key Cache key.
	 */
	public function get( string $key ): ?string {
		$token = get_transient( self::name( $key ) );
		return is_string( $token ) && '' !== $token ? $token : null;
	}

	/**
	 * Stores a token.
	 *
	 * @param string $key   Cache key.
	 * @param string $token Token.
	 * @param int    $ttl   Lifetime in seconds.
	 */
	public function set( string $key, string $token, int $ttl ): void {
		if ( $ttl > 0 ) {
			set_transient( self::name( $key ), $token, $ttl );
		}
	}

	/**
	 * Forgets a token.
	 *
	 * @param string $key Cache key.
	 */
	public function delete( string $key ): void {
		delete_transient( self::name( $key ) );
	}

	/**
	 * Transient name.
	 *
	 * @param string $key Cache key.
	 */
	private static function name( string $key ): string {
		return 'dcz_tok_' . substr( hash( 'sha256', $key ), 0, 32 );
	}
}
