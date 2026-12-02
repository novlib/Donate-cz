<?php
/**
 * Open redirect protection.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts only http(s) URLs on the site's own host or on hosts the site
 * owner approved with the "allowed_redirect_hosts" filter (spec 23.5).
 */
final class RedirectGuard {

	/**
	 * Constructor.
	 *
	 * @param list<string> $allowed_hosts Lower-case host names (the site's own host first).
	 */
	public function __construct( private array $allowed_hosts ) {
	}

	/**
	 * Builds the guard from WordPress (home host + allowed_redirect_hosts).
	 */
	public static function from_wordpress(): self {
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		// Core filter, intentionally not prefixed.
		$hosts = (array) apply_filters( 'allowed_redirect_hosts', array( $home ), $home ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return new self( array_values( array_map( static fn( $h ): string => strtolower( (string) $h ), $hosts ) ) );
	}

	/**
	 * Whether a URL may be used as a redirect target.
	 *
	 * @param string $url URL.
	 */
	public function is_allowed( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url || 1 === preg_match( '/[\x00-\x20\\\\]/', $url ) ) {
			return false;
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure helper, also used without WordPress.
		if ( false === $parts || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		return in_array( strtolower( $parts['host'] ), $this->allowed_hosts, true );
	}

	/**
	 * Returns the URL when allowed, otherwise the fallback.
	 *
	 * @param string $url      Candidate.
	 * @param string $fallback Safe fallback.
	 */
	public function validate( string $url, string $fallback ): string {
		return $this->is_allowed( $url ) ? $url : $fallback;
	}
}
