<?php
/**
 * A URL that is built when it is first needed.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps rest_url() and friends. They need $wp_rewrite, which WordPress
 * creates only after plugins_loaded, so services that may be created early
 * (gateways, pay links) keep the closure and call it on first use.
 */
final class LazyUrl {

	/**
	 * The URL once built.
	 *
	 * @var string|null
	 */
	private ?string $url = null;

	/**
	 * Constructor.
	 *
	 * @param \Closure(): string $build Builds the URL.
	 */
	public function __construct( private \Closure $build ) {
	}

	/**
	 * The URL; a plain string is returned as it is.
	 *
	 * @param string|self $url URL or lazy URL.
	 */
	public static function resolve( string|self $url ): string {
		return is_string( $url ) ? $url : $url->get();
	}

	/**
	 * Lazy REST URL of the plugin's namespace.
	 *
	 * @param string $route Route below donate-cz/v1, e.g. "/webhook/stripe".
	 */
	public static function rest( string $route ): self {
		return new self( static fn(): string => rest_url( 'donate-cz/v1' . $route ) );
	}

	/**
	 * Builds the URL once.
	 */
	public function get(): string {
		$this->url ??= (string) ( $this->build )();
		return $this->url;
	}
}
