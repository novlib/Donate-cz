<?php
/**
 * Short-lived form session token.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless signed token that the form fetches from GET /session after the
 * page loads (spec 6.2). Cached HTML therefore never contains a nonce.
 *
 * Format: "v1.<issued_at>.<device_id 32 hex>.<hmac 64 hex>". The device ID
 * is random per token and doubles as the "device" key for rate limits
 * (spec 23.2 point 2). The issue time enforces the minimum fill time.
 */
final class SessionToken {

	public const TTL = 7200;

	/**
	 * Constructor.
	 *
	 * @param string $key Secret signing key (at least 32 bytes).
	 * @throws \InvalidArgumentException When the key is too short.
	 */
	public function __construct( private string $key ) {
		if ( strlen( $key ) < 32 ) {
			throw new \InvalidArgumentException( 'Session token key is too short.' );
		}
	}

	/**
	 * Builds the instance from the WordPress salts.
	 */
	public static function from_wordpress(): self {
		return new self( hash_hmac( 'sha256', 'dcz-session-token', wp_salt( 'nonce' ) . wp_salt( 'auth' ), true ) );
	}

	/**
	 * Issues a new token.
	 *
	 * @param int $now Unix time.
	 */
	public function issue( int $now ): string {
		$payload = 'v1.' . $now . '.' . bin2hex( random_bytes( 16 ) );
		return $payload . '.' . hash_hmac( 'sha256', $payload, $this->key );
	}

	/**
	 * Verifies a token.
	 *
	 * @param mixed $token Submitted token.
	 * @param int   $now   Unix time.
	 * @return array{issued_at: int, device: string}|null Null when invalid or expired.
	 */
	public function verify( mixed $token, int $now ): ?array {
		if ( ! is_string( $token ) || 1 !== preg_match( '/^v1\.(\d{1,12})\.([0-9a-f]{32})\.([0-9a-f]{64})$/D', $token, $m ) ) {
			return null;
		}
		$payload = 'v1.' . $m[1] . '.' . $m[2];
		if ( ! hash_equals( hash_hmac( 'sha256', $payload, $this->key ), $m[3] ) ) {
			return null;
		}
		$issued_at = (int) $m[1];
		// Small allowance for clock skew between web nodes.
		if ( $issued_at > $now + 60 || $now - $issued_at > self::TTL ) {
			return null;
		}
		return array(
			'issued_at' => $issued_at,
			'device'    => $m[2],
		);
	}
}
