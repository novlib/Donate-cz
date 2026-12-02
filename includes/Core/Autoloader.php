<?php
/**
 * PSR-4 autoloader for the DonateCZ namespace.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Maps DonateCZ\Foo\Bar to includes/Foo/Bar.php.
 *
 * Composer is a development tool only; production code loads through this
 * class so the release ZIP needs no Composer autoloader for plugin classes.
 */
final class Autoloader {

	private const PREFIX = 'DonateCZ\\';

	/**
	 * Base directory with a trailing slash.
	 *
	 * @var string
	 */
	private string $base_dir;

	/**
	 * Constructor.
	 *
	 * @param string $base_dir Directory that holds the namespace root.
	 */
	public function __construct( string $base_dir ) {
		$this->base_dir = rtrim( $base_dir, '/\\' ) . '/';
	}

	/**
	 * Registers the autoloader once.
	 *
	 * @param string $base_dir Directory that holds the namespace root.
	 */
	public static function register( string $base_dir ): void {
		static $registered = array();
		if ( isset( $registered[ $base_dir ] ) ) {
			return;
		}
		$registered[ $base_dir ] = true;
		spl_autoload_register( array( new self( $base_dir ), 'load' ) );
	}

	/**
	 * Resolves a class name to a file path, or null when it is not ours.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public function path_for( string $class_name ): ?string {
		if ( ! str_starts_with( $class_name, self::PREFIX ) ) {
			return null;
		}
		$relative = substr( $class_name, strlen( self::PREFIX ) );
		// Only plain identifiers: never let a crafted class name walk the filesystem.
		if ( '' === $relative || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $relative ) ) {
			return null;
		}
		return $this->base_dir . str_replace( '\\', '/', $relative ) . '.php';
	}

	/**
	 * Loads a class file if it exists.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public function load( string $class_name ): void {
		$path = $this->path_for( $class_name );
		if ( null !== $path && is_file( $path ) ) {
			require_once $path;
		}
	}
}
