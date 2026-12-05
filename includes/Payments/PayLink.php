<?php
/**
 * Signed links that let a donor pay one prepared donation.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\LazyUrl;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;

defined( 'ABSPATH' ) || exit;

/**
 * The reminder e-mail of a monthly donation paid by hand (spec 8.3) links
 * to /wp-json/donate-cz/v1/pay/{donation}?dcz_exp=…&dcz_sig=… . The HMAC
 * binds the donation and the expiry; the link only starts the payment of
 * that one pending instalment, it never signs anybody in.
 */
final class PayLink {

	/**
	 * A link stays valid this long (a little over a month: until the next reminder).
	 */
	public const TTL = 3456000;

	/**
	 * Constructor.
	 *
	 * @param string          $key   Secret HMAC key (at least 32 bytes).
	 * @param string|LazyUrl  $base  Route URL without the donation ID.
	 * @param \Closure(): int $clock Unix time.
	 * @throws \InvalidArgumentException When the key is too short.
	 */
	public function __construct( private string $key, private string|LazyUrl $base, private \Closure $clock ) {
		if ( strlen( $key ) < 32 ) {
			throw new \InvalidArgumentException( 'Pay link key is too short.' );
		}
	}

	/**
	 * Key derived from the WordPress salts.
	 */
	public static function wordpress_key(): string {
		return hash_hmac( 'sha256', 'dcz-pay', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
	}

	/**
	 * Link for a donation.
	 *
	 * @param Donation $donation Pending donation.
	 */
	public function url( Donation $donation ): string {
		$expires = ( $this->clock )() + self::TTL;
		return add_query_arg(
			array(
				'dcz_exp' => (string) $expires,
				'dcz_sig' => $this->signature( $donation->public_id, $expires ),
			),
			rtrim( LazyUrl::resolve( $this->base ), '/' ) . '/' . $donation->public_id
		);
	}

	/**
	 * Whether a link is authentic and not expired.
	 *
	 * @param mixed $public_id Donation public ID.
	 * @param mixed $expires   Expiry (Unix time).
	 * @param mixed $signature Signature.
	 */
	public function verify( mixed $public_id, mixed $expires, mixed $signature ): bool {
		if ( ! is_string( $public_id ) || ! Uuid::is_valid( $public_id ) || ! is_string( $signature ) || 1 !== preg_match( '/^[0-9a-f]{64}$/D', $signature ) ) {
			return false;
		}
		if ( ! is_string( $expires ) || 1 !== preg_match( '/^\d{1,12}$/D', $expires ) || (int) $expires < ( $this->clock )() ) {
			return false;
		}
		return hash_equals( $this->signature( $public_id, (int) $expires ), $signature );
	}

	/**
	 * HMAC of a link.
	 *
	 * @param string $public_id Donation public ID.
	 * @param int    $expires   Expiry.
	 */
	private function signature( string $public_id, int $expires ): string {
		return hash_hmac( 'sha256', 'pay|' . $public_id . '|' . $expires, $this->key );
	}
}
