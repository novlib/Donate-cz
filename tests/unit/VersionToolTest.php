<?php
/**
 * Tests for bin/check-version.php and bin/bump-version.php logic.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit;

use DonateCZ\Dev\Version_Tool;
use DonateCZ\Tests\Temp_Dir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionToolTest extends TestCase {

	private string $root;

	protected function setUp(): void {
		$this->root = Temp_Dir::create();
		$this->write_fixture( '1.2.3' );
	}

	protected function tearDown(): void {
		Temp_Dir::remove( $this->root );
	}

	public function test_repository_versions_match(): void {
		$tool = new Version_Tool( dirname( __DIR__, 2 ) );
		$this->assertSame( array(), $tool->check() );
		$this->assertArrayHasKey( 'readme.txt (Stable tag)', $tool->read_all() );
		$this->assertArrayHasKey( 'composer.json', $tool->read_all() );
		$this->assertArrayHasKey( 'package.json', $tool->read_all() );
	}

	public function test_matching_fixture_passes(): void {
		$tool = new Version_Tool( $this->root );
		$this->assertSame( array(), $tool->check() );
		$this->assertCount( 7, $tool->read_all() );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function mismatch_provider(): array {
		return array(
			'constant'       => array( 'donate-cz.php', "'DCZ_VERSION', '1.2.3'", "'DCZ_VERSION', '1.2.4'" ),
			'readme'         => array( 'readme.txt', 'Stable tag: 1.2.3', 'Stable tag: 1.2.2' ),
			'composer'       => array( 'composer.json', '"version": "1.2.3"', '"version": "1.3.0"' ),
			'package'        => array( 'package.json', '"version": "1.2.3"', '"version": "2.0.0"' ),
			'missing header' => array( 'donate-cz.php', ' * Version:           1.2.3', ' * Versio:            1.2.3' ),
		);
	}

	#[DataProvider( 'mismatch_provider' )]
	public function test_any_mismatch_fails( string $file, string $search, string $replace ): void {
		$path = $this->root . '/' . $file;
		file_put_contents( $path, str_replace( $search, $replace, (string) file_get_contents( $path ) ) );

		$this->assertNotSame( array(), ( new Version_Tool( $this->root ) )->check() );
	}

	public function test_invalid_semver_fails(): void {
		$this->write_fixture( '1.2' );
		$errors = ( new Version_Tool( $this->root ) )->check();
		$this->assertStringContainsString( 'not a valid semantic version', implode( "\n", $errors ) );
	}

	public function test_tag_must_match_version_and_changelog(): void {
		$tool = new Version_Tool( $this->root );
		$this->assertSame( array(), $tool->check( 'v1.2.3' ) );
		$this->assertNotSame( array(), $tool->check( 'v1.2.4' ) );
		$this->assertNotSame( array(), $tool->check( '1.2.3' ) );

		file_put_contents( $this->root . '/CHANGELOG.md', "# Changelog\n\n## [Unreleased]\n" );
		$this->assertStringContainsString( 'CHANGELOG.md', implode( "\n", $tool->check( 'v1.2.3' ) ) );
	}

	public function test_cli_exit_codes(): void {
		$php = escapeshellarg( PHP_BINARY );
		$bin = escapeshellarg( dirname( __DIR__, 2 ) . '/bin/check-version.php' );

		exec( $php . ' ' . $bin . ' 2>&1', $output, $code );
		$this->assertSame( 0, $code, implode( "\n", $output ) );

		exec( $php . ' ' . $bin . ' --tag=v999.0.0 2>&1', $output, $code );
		$this->assertSame( 1, $code );
	}

	public function test_bump_updates_every_location_and_changelog(): void {
		$tool    = new Version_Tool( $this->root );
		$changed = $tool->bump( '1.3.0-beta.1', '2026-12-24' );

		$this->assertSame( array(), $tool->check( 'v1.3.0-beta.1' ) );
		foreach ( array( 'donate-cz.php', 'readme.txt', 'composer.json', 'package.json', 'package-lock.json', 'CHANGELOG.md' ) as $file ) {
			$this->assertContains( $file, $changed );
		}

		$changelog = (string) file_get_contents( $this->root . '/CHANGELOG.md' );
		$this->assertStringContainsString( "## [Unreleased]\n\n## [1.3.0-beta.1] - 2026-12-24\n\n### Added\n\n- Feature.", $changelog );
		$this->assertStringContainsString( '[Unreleased]: https://github.com/o/r/compare/v1.3.0-beta.1...HEAD', $changelog );
		$this->assertStringContainsString( '[1.3.0-beta.1]: https://github.com/o/r/compare/v1.2.3...v1.3.0-beta.1', $changelog );

		$main = (string) file_get_contents( $this->root . '/donate-cz.php' );
		$this->assertStringContainsString( 'Requires PHP:      8.1', $main, 'Other header fields must stay untouched.' );

		$lock = json_decode( (string) file_get_contents( $this->root . '/package-lock.json' ), true );
		$this->assertIsArray( $lock );
		$this->assertSame( '1.3.0-beta.1', $lock['packages']['']['version'] );
		$this->assertSame( '9.9.9', $lock['packages']['node_modules/dep']['version'], 'Dependency versions must stay untouched.' );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function bad_bump_provider(): array {
		return array(
			'not semver'   => array( '1.3' ),
			'leading zero' => array( '01.3.0' ),
			'same'         => array( '1.2.3' ),
			'lower'        => array( '1.2.2' ),
			'injection'    => array( "1.3.0\n * Plugin Name: x" ),
			'trailing nl'  => array( "1.3.0\n" ),
		);
	}

	#[DataProvider( 'bad_bump_provider' )]
	public function test_bump_rejects_invalid_versions( string $version ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new Version_Tool( $this->root ) )->bump( $version, '2026-12-24' );
	}

	/**
	 * Writes a consistent fixture repository with the given version.
	 *
	 * @param string $version Version.
	 */
	private function write_fixture( string $version ): void {
		Temp_Dir::put(
			$this->root,
			'donate-cz.php',
			"<?php\n/**\n * Plugin Name:       Donate CZ\n * Version:           {$version}\n * Requires PHP:      8.1\n */\ndefine( 'DCZ_VERSION', '{$version}' );\n"
		);
		Temp_Dir::put( $this->root, 'readme.txt', "=== Donate CZ ===\nRequires PHP: 8.1\nStable tag: {$version}\n" );
		Temp_Dir::put( $this->root, 'composer.json', "{\n  \"name\": \"x/y\",\n  \"version\": \"{$version}\"\n}\n" );
		Temp_Dir::put( $this->root, 'package.json', "{\n  \"name\": \"y\",\n  \"version\": \"{$version}\"\n}\n" );
		Temp_Dir::put(
			$this->root,
			'package-lock.json',
			"{\n  \"name\": \"y\",\n  \"version\": \"{$version}\",\n  \"lockfileVersion\": 3,\n  \"packages\": {\n    \"\": {\n      \"name\": \"y\",\n      \"version\": \"{$version}\"\n    },\n    \"node_modules/dep\": {\n      \"version\": \"9.9.9\"\n    }\n  }\n}\n"
		);
		Temp_Dir::put(
			$this->root,
			'CHANGELOG.md',
			"# Changelog\n\n## [Unreleased]\n\n### Added\n\n- Feature.\n\n## [{$version}] - 2026-01-01\n\n[Unreleased]: https://github.com/o/r/compare/v{$version}...HEAD\n[{$version}]: https://github.com/o/r/releases/tag/v{$version}\n"
		);
	}
}
