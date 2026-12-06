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

		// "Tested up to" lives only in readme.txt (Plugin Check: two copies drift apart).
		$this->assertSame( 0, preg_match( '/^[ \t\/*#@]*Tested up to:/m', $content ), 'Tested up to belongs in readme.txt only.' );
		$readme = (string) file_get_contents( self::root() . '/readme.txt' );
		$this->assertSame( 1, preg_match( '/^Tested up to:[ \t]*(\d+\.\d+)[ \t]*$/m', $readme ), 'readme.txt needs Tested up to.' );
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
		$dirs   = array( self::root(), self::root() . '/languages', self::root() . '/assets', self::root() . '/assets/css', self::root() . '/assets/js' );
		$it     = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/includes', \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		$dirs[] = self::root() . '/includes';
		foreach ( $it as $item ) {
			/** @var \SplFileInfo $item */
			if ( $item->isDir() ) {
				$dirs[] = $item->getPathname();
			}
		}
		foreach ( $dirs as $dir ) {
			$this->assertFileExists( $dir . '/index.php' );
		}
	}

	/**
	 * Spec 23.5: no eval, extract, unserialize, create_function or shell
	 * calls; TLS verification never disabled; strict types everywhere.
	 */
	#[DataProvider( 'production_php_provider' )]
	public function test_production_code_avoids_dangerous_constructs( string $file ): void {
		$tokens = token_get_all( (string) file_get_contents( $file ) );
		$banned = array( 'extract', 'unserialize', 'create_function', 'shell_exec', 'exec', 'system', 'passthru', 'proc_open', 'popen', 'assert', 'maybe_unserialize' );
		foreach ( $tokens as $i => $token ) {
			if ( ! is_array( $token ) ) {
				continue;
			}
			$this->assertNotSame( T_EVAL, $token[0], 'eval() in ' . $file );
			if ( T_STRING === $token[0] && in_array( strtolower( $token[1] ), $banned, true ) ) {
				// Only a call counts (not a method name or a constant with the same text).
				$prev      = $tokens[ $i - 1 ] ?? null;
				$next      = $tokens[ $i + 1 ] ?? null;
				$is_method = is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR ), true );
				$this->assertFalse( '(' === $next && ! $is_method, $token[1] . '() in ' . $file );
			}
		}

		$content = (string) file_get_contents( $file );
		$this->assertDoesNotMatchRegularExpression( "/['\"]sslverify['\"]\s*=>\s*false/", $content, 'TLS verification disabled in ' . $file );
		$this->assertStringNotContainsString( '`', preg_replace( '/(["\'])(?:\\\\.|(?!\1).)*\1|\/\*.*?\*\/|\/\/[^\n]*/s', '', $content ) ?? '', 'Backtick shell execution in ' . $file );

		if ( str_contains( str_replace( '\\', '/', $file ), '/includes/' ) && 'index.php' !== basename( $file ) ) {
			$this->assertStringContainsString( 'declare(strict_types=1);', $content, $file );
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

	public function test_prefixed_classmap_is_sorted_so_every_platform_builds_the_same_file(): void {
		preg_match_all( "/^   '([^']+)' => /m", (string) file_get_contents( self::root() . '/vendor-prefixed/autoload-classmap.php' ), $m );
		$this->assertNotEmpty( $m[1] );
		$sorted = $m[1];
		usort( $sorted, 'strcmp' );
		$this->assertSame( $sorted, $m[1], 'Run php bin/prefix-dependencies.php (it sorts the classmap).' );
	}

	public function test_ci_checks_every_table_after_activation(): void {
		$ci = (string) file_get_contents( self::root() . '/.github/workflows/ci.yml' );
		$this->assertSame( 1, preg_match( '/^\s*for table in ([a-z_ ]+); do$/m', $ci, $m ), 'Table loop in the install job.' );
		$this->assertSame( \DonateCZ\Core\Schema::TABLES, explode( ' ', $m[1] ) );
	}

	/**
	 * 1.0.0 crashed only with pretty permalinks; the install job must load real
	 * pages with them, not only run WP-CLI.
	 */
	public function test_ci_smoke_tests_pages_with_pretty_permalinks(): void {
		$ci = (string) file_get_contents( self::root() . '/.github/workflows/ci.yml' );
		$this->assertStringContainsString( "rewrite structure '/%postname%/'", $ci );
		foreach ( array( 'check /', 'check /wp-json/donate-cz/v1', 'check /wp-admin/', "check '/wp-admin/admin.php?page=donate-cz'", "check '/wp-admin/admin.php?page=donate-cz-donations'", "grep -qx 'dcz_bank,900'", "grep -qx 'dcz_pending,600'", 'plugins/_donate-cz', 'Donate CZ is installed twice' ) as $check ) {
			$this->assertStringContainsString( $check, $ci );
		}
		$this->assertLessThan( strpos( $ci, 'Uninstall keeps data by default' ), strpos( $ci, 'Smoke test' ), 'Smoke test runs while the plugin is active.' );
	}

	public function test_workflow_scripts_have_no_literal_escapes(): void {
		foreach ( self::glob( self::root() . '/.github/workflows/*.yml' ) as $workflow ) {
			foreach ( (array) file( $workflow ) as $number => $line ) {
				// A "\n" outside quotes is a plain "n" in the shell (shellcheck SC1001), e.g. a broken line continuation.
				$this->assertDoesNotMatchRegularExpression( '/\s\\\\n(\s|$)/', (string) $line, basename( $workflow ) . ':' . ( $number + 1 ) );
			}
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
