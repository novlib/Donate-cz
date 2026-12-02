<?php
/**
 * Environment requirements.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Checks PHP, WordPress and PHP extensions (spec 2.1).
 */
final class Requirements {

	public const MIN_PHP = '8.1';
	public const MIN_WP  = '6.4';

	/**
	 * Extensions without which the plugin does not activate.
	 */
	public const REQUIRED_EXTENSIONS = array( 'openssl', 'json', 'mbstring' );

	/**
	 * Tells whether a PHP extension is loaded.
	 *
	 * @var \Closure(string): bool
	 */
	private \Closure $extension_loaded;

	/**
	 * Constructor.
	 *
	 * @param string                        $php_version      PHP version.
	 * @param string                        $wp_version       WordPress version.
	 * @param (\Closure(string): bool)|null $extension_loaded Extension check (tests inject one).
	 */
	public function __construct( private string $php_version, private string $wp_version, ?\Closure $extension_loaded = null ) {
		$this->extension_loaded = $extension_loaded ?? static fn( string $ext ): bool => extension_loaded( $ext );
	}

	/**
	 * Builds the check for the running site.
	 */
	public static function for_environment(): self {
		global $wp_version;
		return new self( PHP_VERSION, is_string( $wp_version ) ? $wp_version : '0' );
	}

	/**
	 * Problems that block activation.
	 *
	 * @return list<string>
	 */
	public function errors(): array {
		$errors = array();
		if ( version_compare( $this->php_version, self::MIN_PHP, '<' ) ) {
			$errors[] = sprintf(
				/* translators: 1: required PHP version, 2: current PHP version. */
				__( 'PHP %1$s or newer is required (this site runs %2$s).', 'donate-cz' ),
				self::MIN_PHP,
				$this->php_version
			);
		}
		if ( version_compare( $this->wp_version, self::MIN_WP, '<' ) ) {
			$errors[] = sprintf(
				/* translators: 1: required WordPress version, 2: current WordPress version. */
				__( 'WordPress %1$s or newer is required (this site runs %2$s).', 'donate-cz' ),
				self::MIN_WP,
				$this->wp_version
			);
		}
		foreach ( self::REQUIRED_EXTENSIONS as $ext ) {
			if ( ! ( $this->extension_loaded )( $ext ) ) {
				$errors[] = sprintf(
					/* translators: %s: PHP extension name. */
					__( 'The PHP extension "%s" is required.', 'donate-cz' ),
					$ext
				);
			}
		}
		return $errors;
	}

	/**
	 * Problems that do not block activation but should be fixed.
	 *
	 * @return list<string>
	 */
	public function warnings(): array {
		$warnings = array();
		if ( ! ( $this->extension_loaded )( 'curl' ) ) {
			$warnings[] = __( 'The PHP extension "curl" is missing. Payment gateways will use the slower WordPress HTTP fallback.', 'donate-cz' );
		}
		if ( ! ( $this->extension_loaded )( 'sodium' ) ) {
			$warnings[] = __( 'The PHP extension "sodium" is missing. Secrets are encrypted with OpenSSL AES-256-GCM instead of libsodium.', 'donate-cz' );
		}
		return $warnings;
	}
}
