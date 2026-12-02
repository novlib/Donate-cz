<?php
/**
 * Client IP detection and hashing.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * IP addresses are only ever stored as salted hashes (spec 14.4).
 *
 * Only REMOTE_ADDR is trusted by default: forwarding headers can be forged
 * by any client. Sites behind a reverse proxy or Cloudflare use the
 * "dcz_client_ip" filter to read the right header.
 */
final class ClientIp {

	public const SALT_OPTION = 'dcz_ip_salt';

	/**
	 * Constructor.
	 *
	 * @param string $salt Secret salt (random, per site).
	 */
	public function __construct( private string $salt ) {
	}

	/**
	 * Builds the instance with the per-site salt, creating it on first use.
	 *
	 * @param OptionStore $options Storage.
	 */
	public static function from_options( OptionStore $options ): self {
		$salt = $options->get( self::SALT_OPTION, '' );
		if ( ! is_string( $salt ) || strlen( $salt ) < 32 ) {
			$salt = bin2hex( random_bytes( 32 ) );
			$options->set( self::SALT_OPTION, $salt, true );
		}
		return new self( $salt );
	}

	/**
	 * Detects the client IP from server variables.
	 *
	 * Forwarding headers are trusted only when the site owner chose one in the
	 * settings ("trusted_ip_header"), because anyone can send them:
	 * - "cf": CF-Connecting-IP (Cloudflare),
	 * - "xff": the right-most address of X-Forwarded-For, i.e. the one that
	 *   the site's own reverse proxy appended (left entries are client-made).
	 * Anything that is not a valid IP falls back to REMOTE_ADDR.
	 *
	 * @param array<string, mixed> $server         $_SERVER or a test array.
	 * @param string               $trusted_header "off", "cf" or "xff".
	 */
	public static function detect( array $server, string $trusted_header = 'off' ): string {
		$ip = isset( $server['REMOTE_ADDR'] ) && is_string( $server['REMOTE_ADDR'] ) ? trim( $server['REMOTE_ADDR'] ) : '';

		$forwarded = '';
		if ( 'cf' === $trusted_header && isset( $server['HTTP_CF_CONNECTING_IP'] ) && is_string( $server['HTTP_CF_CONNECTING_IP'] ) ) {
			$forwarded = trim( $server['HTTP_CF_CONNECTING_IP'] );
		} elseif ( 'xff' === $trusted_header && isset( $server['HTTP_X_FORWARDED_FOR'] ) && is_string( $server['HTTP_X_FORWARDED_FOR'] ) ) {
			$parts     = explode( ',', $server['HTTP_X_FORWARDED_FOR'] );
			$forwarded = trim( (string) end( $parts ) );
		}
		if ( '' !== $forwarded && false !== filter_var( $forwarded, FILTER_VALIDATE_IP ) ) {
			$ip = $forwarded;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$ip = (string) apply_filters( 'dcz_client_ip', $ip, $server );
		}
		return false === filter_var( $ip, FILTER_VALIDATE_IP ) ? '' : $ip;
	}

	/**
	 * Hashes an IP address (HMAC-SHA256 with the site salt).
	 *
	 * @param string $ip IP address.
	 */
	public function hash( string $ip ): string {
		return '' === $ip ? '' : hash_hmac( 'sha256', $ip, $this->salt );
	}

	/**
	 * Hashes the /24 (IPv4) or /64 (IPv6) network, for detecting abuse from a subnet.
	 *
	 * @param string $ip IP address.
	 */
	public function subnet_hash( string $ip ): string {
		$packed = '' === $ip ? false : inet_pton( $ip );
		if ( false === $packed ) {
			return '';
		}
		$network = 4 === strlen( $packed ) ? substr( $packed, 0, 3 ) : substr( $packed, 0, 8 );
		return hash_hmac( 'sha256', 'net|' . bin2hex( $network ), $this->salt );
	}
}
