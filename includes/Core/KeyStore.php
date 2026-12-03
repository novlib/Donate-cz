<?php
/**
 * Where gateway keys (PEM) come from.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

use DonateCZ\Security\RsaKey;

defined( 'ABSPATH' ) || exit;

/**
 * A key is read, in this order, from (owner decision, M5):
 *  1. a file whose path is in the wp-config constant DCZ_<NAME>_FILE
 *     (ideally outside the web root),
 *  2. the constant DCZ_<NAME> or the encrypted store (Settings secrets),
 *     where the administration saves a pasted key.
 */
final class KeyStore {

	public const SOURCE_FILE = 'file';

	/**
	 * Resolves wp-config constants by name.
	 *
	 * @var \Closure(string): ?string
	 */
	private \Closure $constant_lookup;

	/**
	 * Constructor.
	 *
	 * @param Settings                         $settings        Secrets.
	 * @param (\Closure(string): ?string)|null $constant_lookup Constant resolver (tests inject one).
	 */
	public function __construct( private Settings $settings, ?\Closure $constant_lookup = null ) {
		$this->constant_lookup = $constant_lookup ?? static function ( string $name ): ?string {
			if ( ! defined( $name ) ) {
				return null;
			}
			$value = constant( $name );
			return is_string( $value ) ? $value : null;
		};
	}

	/**
	 * The wp-config constant holding the path of a key file.
	 *
	 * @param string $name Secret name.
	 */
	public static function file_constant( string $name ): string {
		return Settings::constant_name( $name ) . '_FILE';
	}

	/**
	 * The key text ('' when none or unreadable).
	 *
	 * @param string $name Secret name.
	 */
	public function get( string $name ): string {
		$path = $this->path( $name );
		if ( null !== $path ) {
			return $this->read_file( $path );
		}
		return RsaKey::normalize( $this->settings->get_secret( $name ) );
	}

	/**
	 * Source: "file", "constant", "database" or "none".
	 *
	 * @param string $name Secret name.
	 */
	public function source( string $name ): string {
		return null !== $this->path( $name ) ? self::SOURCE_FILE : $this->settings->secret_source( $name );
	}

	/**
	 * The configured file path, or null.
	 *
	 * @param string $name Secret name.
	 */
	private function path( string $name ): ?string {
		$path = ( $this->constant_lookup )( self::file_constant( $name ) );
		return null === $path || '' === trim( $path ) ? null : trim( $path );
	}

	/**
	 * Reads a key file (bounded size, PEM only).
	 *
	 * @param string $path Absolute path from wp-config.php.
	 */
	private function read_file( string $path ): string {
		if ( ! is_file( $path ) || ! is_readable( $path ) || filesize( $path ) > RsaKey::MAX_PEM ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local key file named by the site owner in wp-config.php.
		$pem = file_get_contents( $path );
		return is_string( $pem ) && '' !== RsaKey::kind( $pem ) ? RsaKey::normalize( $pem ) : '';
	}
}
