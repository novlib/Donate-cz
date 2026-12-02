<?php
/**
 * Repository hygiene: plugin header, direct-access guards, secret handling.
 *
 * Threat model 23.1: secret leakage ("Únik tajemství") and the minimum PHP
 * file guards required by CLAUDE.md.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RepositoryHygieneTest extends TestCase {

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	public function test_plugin_header_has_all_required_fields(): void {
		$content = (string) file_get_contents( self::root() . '/donate-cz.php' );

		$expected = array(
			'Plugin Name'       => '/.+/',
			'Description'       => '/.+/',
			'Version'           => '/^\d+\.\d+\.\d+/',
			'Requires at least' => '/^6\.4$/',
			'Tested up to'      => '/^\d+\.\d+$/',
			'Requires PHP'      => '/^8\.1$/',
			'Author'            => '/.+/',
			'License'           => '/^GPL-2\.0-or-later$/',
			'Text Domain'       => '/^donate-cz$/',
			'Domain Path'       => '/^\/languages$/',
			'Update URI'        => '/^https:\/\/github\.com\/[\w.-]+\/[\w.-]+$/',
		);

		foreach ( $expected as $field => $pattern ) {
			$this->assertSame( 1, preg_match( '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':[ \t]*(.+?)[ \t]*$/m', $content, $m ), 'Missing header: ' . $field );
			$this->assertMatchesRegularExpression( $pattern, $m[1], 'Invalid header value: ' . $field );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function production_php_provider(): array {
		$root  = self::root();
		$files = array_merge(
			self::glob( $root . '/*.php' ),
			self::find_php( $root . '/includes' )
		);
		$data  = array();
		foreach ( $files as $file ) {
			$data[ substr( str_replace( '\\', '/', $file ), strlen( str_replace( '\\', '/', $root ) ) + 1 ) ] = array( $file );
		}
		return $data;
	}

	#[DataProvider( 'production_php_provider' )]
	public function test_production_php_files_block_direct_access( string $file ): void {
		$content = (string) file_get_contents( $file );
		$name    = basename( $file );

		if ( 'index.php' === $name ) {
			$this->assertStringContainsString( 'Silence is golden', $content );
			return;
		}
		if ( 'uninstall.php' === $name ) {
			$this->assertStringContainsString( "defined( 'WP_UNINSTALL_PLUGIN' ) || exit;", $content );
			return;
		}
		$this->assertStringContainsString( "defined( 'ABSPATH' ) || exit;", $content );
	}

	public function test_production_directories_have_index_guards(): void {
		foreach ( array( '', 'includes' ) as $dir ) {
			$this->assertFileExists( self::root() . '/' . ( '' === $dir ? '' : $dir . '/' ) . 'index.php' );
		}
	}

	public function test_gitignore_blocks_secret_files(): void {
		$content = (string) file_get_contents( self::root() . '/.gitignore' );
		foreach ( array( '.env', '*.pem', '*.key', 'auth.json', '/vendor/', '/node_modules/', '*.zip' ) as $pattern ) {
			$this->assertMatchesRegularExpression( '/^' . preg_quote( $pattern, '/' ) . '$/m', $content, '.gitignore must contain ' . $pattern );
		}
	}

	public function test_pre_commit_hook_runs_gitleaks_and_fails_closed(): void {
		$hook = (string) file_get_contents( self::root() . '/.githooks/pre-commit' );
		$this->assertStringStartsWith( '#!/bin/sh', $hook );
		$this->assertStringContainsString( 'gitleaks git --pre-commit --staged', $hook );
		$this->assertMatchesRegularExpression( '/command -v gitleaks[^\n]*\n(?:[^\n]*\n){0,3}\s*exit 1/', $hook, 'The hook must fail when gitleaks is missing.' );
	}

	public function test_no_private_keys_or_live_credentials_in_tracked_text_files(): void {
		$root  = self::root();
		$files = array();
		exec( 'git -C ' . escapeshellarg( $root ) . ' ls-files -co --exclude-standard', $files, $code );
		if ( 0 !== $code ) {
			$this->markTestSkipped( 'git is not available.' );
		}

		// None of these patterns can match its own regex source text.
		$patterns = array(
			'/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
			'/\bsk_live_[0-9a-zA-Z]{10,}/',
			'/\brk_live_[0-9a-zA-Z]{10,}/',
			'/\bwhsec_[0-9a-zA-Z]{20,}/',
			'/\bgh[pousr]_[0-9A-Za-z]{30,}/',
			'/\bgithub_pat_[0-9A-Za-z_]{30,}/',
		);

		foreach ( $files as $relative ) {
			$path = $root . '/' . $relative;
			if ( ! is_file( $path ) || filesize( $path ) > 2 * 1024 * 1024 || str_ends_with( $relative, '.zip' ) ) {
				continue;
			}
			$content = (string) file_get_contents( $path );
			foreach ( $patterns as $pattern ) {
				$this->assertDoesNotMatchRegularExpression( $pattern, $content, 'Possible secret in ' . $relative );
			}
		}
	}

	public function test_bin_scripts_refuse_to_run_outside_cli(): void {
		foreach ( self::glob( self::root() . '/bin/*.php' ) as $script ) {
			$this->assertStringContainsString( "if ( 'cli' !== PHP_SAPI ) {", (string) file_get_contents( $script ), basename( $script ) );
		}
	}

	/**
	 * @return list<string>
	 */
	private static function glob( string $pattern ): array {
		$files = glob( $pattern );
		return is_array( $files ) ? $files : array();
	}

	/**
	 * @return list<string>
	 */
	private static function find_php( string $dir ): array {
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$files = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			/** @var \SplFileInfo $file */
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		sort( $files );
		return $files;
	}
}
