<?php
/**
 * URLs of the plugin's scripts and styles.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Minified files built by "npm run build" (OPEN-QUESTIONS 125); the
 * readable source when SCRIPT_DEBUG is on or the minified file is missing.
 */
final class AssetUrl {

	/**
	 * URL of an asset.
	 *
	 * @param string $file Path relative to the plugin, e.g. assets/js/donate-cz.js.
	 */
	public static function url( string $file ): string {
		return plugins_url( self::path( $file, defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG, DCZ_PATH ), DCZ_FILE );
	}

	/**
	 * Relative path of the file to load.
	 *
	 * @param string $file  Source path (.js or .css).
	 * @param bool   $debug SCRIPT_DEBUG.
	 * @param string $root  Plugin directory.
	 */
	public static function path( string $file, bool $debug, string $root ): string {
		$min = (string) preg_replace( '/(?<!\.min)\.(js|css)$/D', '.min.$1', $file );
		if ( $debug || $min === $file || ! is_file( rtrim( $root, '/\\' ) . '/' . $min ) ) {
			return $file;
		}
		return $min;
	}
}
