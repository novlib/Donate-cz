<?php
/**
 * Tests for the release ZIP builder (bin/build-zip.php).
 *
 * Threat model 23.1: secret leakage and supply chain. The release ZIP must
 * never contain development files, secrets or entries outside donate-cz/.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit;

use DonateCZ\Dev\Dist_Builder;
use DonateCZ\Tests\Temp_Dir;
use PHPUnit\Framework\TestCase;

final class DistBuilderTest extends TestCase {

	private string $tmp;

	protected function setUp(): void {
		$this->tmp = Temp_Dir::create();
	}

	protected function tearDown(): void {
		Temp_Dir::remove( $this->tmp );
	}

	public function test_repository_package_is_clean(): void {
		$repo    = dirname( __DIR__, 2 );
		$builder = new Dist_Builder( $repo );
		$zip     = $this->tmp . '/donate-cz.zip';
		$files   = $builder->build( $zip );

		$this->assertSame( array(), $builder->verify( $zip ) );
		$this->assertContains( 'donate-cz.php', $files );
		$this->assertContains( 'includes/Core/Plugin.php', $files );
		$this->assertContains( 'includes/Core/Autoloader.php', $files );
		$this->assertContains( 'languages/index.php', $files );
		$this->assertContains( 'assets/js/donate-cz.js', $files );
		$this->assertContains( 'assets/css/donate-cz.css', $files );
		$this->assertContains( 'assets/js/donate-cz.min.js', $files );
		$this->assertContains( 'assets/css/donate-cz.min.css', $files );
		$this->assertContains( 'wpml-config.xml', $files );

		$names = $this->entries( $zip );
		$this->assertSame( array( 'donate-cz' ), array_values( array_unique( array_map( static fn( string $n ): string => explode( '/', $n )[0], $names ) ) ) );

		$forbidden = '#^donate-cz/(\.|bin/|tests/|docs/|vendor/|node_modules/|build/|CLAUDE\.md|README\.md|CHANGELOG\.md|composer\.|package|phpcs|phpstan|phpunit|psalm)#';
		foreach ( $names as $name ) {
			$this->assertDoesNotMatchRegularExpression( $forbidden, $name );
		}
	}

	public function test_secrets_and_dev_files_are_never_packaged(): void {
		$root = $this->tmp . '/repo';
		$this->write_minimal_plugin( $root );
		$leaks = array(
			'.env',
			'.env.local',
			'includes/gateway.pem',
			'includes/private.key',
			'includes/cert.p12',
			'wp-config.php',
			'auth.json',
			'.git/config',
			'.github/workflows/ci.yml',
			'.githooks/pre-commit',
			'.claude/settings.local.json',
			'tests/unit/FooTest.php',
			'bin/check-version.php',
			'node_modules/x/index.js',
			'docs/OPEN-QUESTIONS.md',
			'CLAUDE.md',
			'composer.json',
			'phpunit.xml.dist',
			'includes/debug.log',
			'old-release.zip',
		);
		foreach ( $leaks as $leak ) {
			Temp_Dir::put( $root, $leak, 'secret' );
		}
		Temp_Dir::put( $root, '.distignore', "# comment\n/composer.json\n/phpunit.xml.dist\n*.log\n" );

		$builder = new Dist_Builder( $root );
		$files   = $builder->build( $this->tmp . '/out.zip' );

		$this->assertSame( array( 'LICENSE', 'donate-cz.php', 'includes/class-x.php', 'index.php', 'readme.txt', 'uninstall.php' ), $files );
		$this->assertSame( array(), $builder->verify( $this->tmp . '/out.zip' ) );
	}

	public function test_build_fails_without_required_files(): void {
		$root = $this->tmp . '/repo';
		$this->write_minimal_plugin( $root );
		unlink( $root . '/readme.txt' );

		$this->expectException( \RuntimeException::class );
		( new Dist_Builder( $root ) )->build( $this->tmp . '/out.zip' );
	}

	public function test_verify_rejects_tampered_packages(): void {
		$root = $this->tmp . '/repo';
		$this->write_minimal_plugin( $root );
		$builder = new Dist_Builder( $root );

		$bad = array(
			'donate-cz/.env'               => 'Development or secret file',
			'donate-cz/includes/key.pem'   => 'Development or secret file',
			'donate-cz/tests/a.php'        => 'Development or secret file',
			'other/donate-cz.php'          => 'outside the donate-cz/ directory',
			'donate-cz/../../evil.php'     => 'Unsafe entry name',
			'donate-cz/includes\\evil.php' => 'Unsafe entry name',
		);

		foreach ( $bad as $entry => $expected ) {
			$zip_path = $this->tmp . '/bad-' . md5( $entry ) . '.zip';
			$builder->build( $zip_path );
			$zip = new \ZipArchive();
			$zip->open( $zip_path );
			$zip->addFromString( $entry, 'x' );
			$zip->close();

			$this->assertStringContainsString( $expected, implode( "\n", $builder->verify( $zip_path ) ), $entry );
		}
	}

	public function test_verify_reports_missing_main_file(): void {
		$zip_path = $this->tmp . '/empty.zip';
		$zip      = new \ZipArchive();
		$zip->open( $zip_path, \ZipArchive::CREATE );
		$zip->addFromString( 'donate-cz/index.php', '<?php' );
		$zip->close();

		$errors = ( new Dist_Builder( $this->tmp ) )->verify( $zip_path );
		$this->assertStringContainsString( 'donate-cz.php', implode( "\n", $errors ) );
	}

	public function test_build_is_reproducible(): void {
		$root = $this->tmp . '/repo';
		$this->write_minimal_plugin( $root );
		$builder = new Dist_Builder( $root );

		$builder->build( $this->tmp . '/a.zip' );
		touch( $root . '/donate-cz.php', time() - 3600 );
		$builder->build( $this->tmp . '/b.zip' );

		$this->assertSame( hash_file( 'sha256', $this->tmp . '/a.zip' ), hash_file( 'sha256', $this->tmp . '/b.zip' ) );
	}

	/**
	 * @return list<string>
	 */
	private function entries( string $zip_path ): array {
		$zip = new \ZipArchive();
		$this->assertTrue( $zip->open( $zip_path ) );
		$names = array();
		$count = $zip->count();
		for ( $i = 0; $i < $count; $i++ ) {
			$names[] = (string) $zip->getNameIndex( $i );
		}
		$zip->close();
		return $names;
	}

	private function write_minimal_plugin( string $root ): void {
		foreach ( array( 'donate-cz.php', 'readme.txt', 'LICENSE', 'uninstall.php', 'index.php', 'includes/class-x.php' ) as $file ) {
			Temp_Dir::put( $root, $file, $file );
		}
	}
}
