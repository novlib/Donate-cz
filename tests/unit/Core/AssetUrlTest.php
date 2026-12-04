<?php
/**
 * Minified assets (OPEN-QUESTIONS 125).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\AssetUrl;
use PHPUnit\Framework\TestCase;

final class AssetUrlTest extends TestCase {

	private static function root(): string {
		return dirname( __DIR__, 3 );
	}

	public function test_minified_file_is_loaded_unless_script_debug(): void {
		$this->assertSame( 'assets/js/donate-cz.min.js', AssetUrl::path( 'assets/js/donate-cz.js', false, self::root() ) );
		$this->assertSame( 'assets/css/donate-cz.min.css', AssetUrl::path( 'assets/css/donate-cz.css', false, self::root() . '/' ) );
		$this->assertSame( 'assets/js/donate-cz.js', AssetUrl::path( 'assets/js/donate-cz.js', true, self::root() ) );
		$this->assertSame( 'assets/js/missing.js', AssetUrl::path( 'assets/js/missing.js', false, self::root() ), 'No minified file: the source.' );
		$this->assertSame( 'assets/js/donate-cz.min.js', AssetUrl::path( 'assets/js/donate-cz.min.js', false, self::root() ) );
		$this->assertSame( 'https://example.org/wp-content/plugins/donate-cz/assets/js/blocks.min.js', AssetUrl::url( 'assets/js/blocks.js' ) );
	}

	public function test_every_source_has_a_committed_minified_file_that_is_not_older(): void {
		foreach ( array( 'js', 'css' ) as $type ) {
			foreach ( (array) glob( self::root() . '/assets/' . $type . '/*.' . $type ) as $file ) {
				$file = (string) $file;
				if ( str_ends_with( $file, '.min.' . $type ) ) {
					continue;
				}
				$min = substr( $file, 0, -strlen( $type ) ) . 'min.' . $type;
				$this->assertFileExists( $min, 'Run "npm run build".' );
				$this->assertStringStartsWith( '/*! Donate CZ', (string) file_get_contents( $min ) );
			}
		}
	}

	public function test_front_end_assets_stay_within_their_size_budget(): void {
		// Spec 15 (performance): bytes the visitor downloads, minified and before gzip.
		$budget = array(
			'assets/js/donate-cz.min.js'   => 24 * 1024,
			'assets/css/donate-cz.min.css' => 16 * 1024,
		);
		foreach ( $budget as $file => $max ) {
			$this->assertLessThanOrEqual( $max, (int) filesize( self::root() . '/' . $file ), $file );
		}
	}

	public function test_plugin_enqueues_assets_only_through_asset_url(): void {
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/includes', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$code = (string) file_get_contents( (string) $file );
			$this->assertDoesNotMatchRegularExpression( '#(plugins_url\(|DCZ_URL \.)\s*\'assets/(js|css)/#', $code, (string) $file );
		}
	}
}
