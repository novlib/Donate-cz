<?php
/**
 * Guard: no real bank statement in the repository (docs/BANK-IMPORT-CHECKLIST.md).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Banking;

use PHPUnit\Framework\TestCase;

/**
 * Every file that looks like a bank statement must be a synthetic fixture
 * in tests/fixtures/bank/, carry the DCZ-SYNTHETIC marker and use only the
 * test accounts. Real statements belong to the git-ignored
 * private-statements/ folder.
 */
final class BankFixturesTest extends TestCase {

	public const MARKER = 'DCZ-SYNTHETIC';

	/**
	 * Test IBANs a fixture may contain (see the checklist, chapter 6).
	 */
	public const ALLOWED_IBANS = array( 'CZ9320100000002000145399', 'CZ6508000000192000145399' );

	/**
	 * Folders that are not part of the repository.
	 */
	private const SKIP = array( 'vendor', 'node_modules', '.git', 'private-statements', 'build', 'dist', 'release', 'wordpress', 'wp-content' );

	/**
	 * Files of the working tree that look like bank statements.
	 *
	 * @return list<string> Paths relative to the root.
	 */
	public static function statement_like_files( string $root ): array {
		$found = array();
		$it    = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
				static fn( \SplFileInfo $file ): bool => ! ( $file->isDir() && in_array( $file->getFilename(), self::SKIP, true ) )
			)
		);
		foreach ( $it as $file ) {
			/** @var \SplFileInfo $file */
			$extension = strtolower( $file->getExtension() );
			if ( ! in_array( $extension, array( 'gpc', 'abo', 'xml', 'csv', 'txt', 'sta', 'mt940' ), true ) || $file->getSize() > 10_000_000 ) {
				continue;
			}
			$head = (string) file_get_contents( $file->getPathname(), false, null, 0, 65536 );
			$path = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			if ( in_array( $extension, array( 'gpc', 'abo', 'sta', 'mt940' ), true )
				|| 1 === preg_match( '/^07[45]\d{16}/m', $head )
				|| str_contains( $head, 'camt.05' )
				|| str_contains( $head, 'BkToCstmrStmt' )
				|| str_starts_with( $path, 'tests/fixtures/bank/' ) ) {
				$found[] = $path;
			}
		}
		sort( $found );
		return $found;
	}

	public function test_no_real_statement_in_the_repository(): void {
		$root  = dirname( __DIR__, 3 );
		$files = self::statement_like_files( $root );
		$this->addToAssertionCount( 1 );
		foreach ( $files as $path ) {
			$this->assertStringStartsWith( 'tests/fixtures/bank/', $path, $path . ' looks like a bank statement. Real statements belong to private-statements/ (git-ignored).' );
			$content = (string) file_get_contents( $root . '/' . $path );
			$this->assertStringContainsString( self::MARKER, $content, $path . ' has no ' . self::MARKER . ' marker (docs/BANK-IMPORT-CHECKLIST.md, chapter 6).' );
			preg_match_all( '/\b[A-Z]{2}\d{2}(?:\s?[0-9A-Z]{4}){3,7}(?:\s?[0-9A-Z]{1,4})?\b/', $content, $m );
			foreach ( $m[0] as $iban ) {
				$this->assertContains( str_replace( ' ', '', $iban ), self::ALLOWED_IBANS, $path . ' contains an IBAN that is not a test account.' );
			}
		}
	}

	public function test_the_guard_finds_statements(): void {
		$dir = sys_get_temp_dir() . '/dcz-guard-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir . '/docs', 0777, true );
		mkdir( $dir . '/vendor', 0777, true );
		file_put_contents( $dir . '/docs/vypis.xml', '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"/>' );
		file_put_contents( $dir . '/docs/export.txt', '075' . str_repeat( '0', 16 ) . "\r\n" );
		file_put_contents( $dir . '/docs/notes.txt', 'nothing' );
		file_put_contents( $dir . '/vendor/x.gpc', '' );
		try {
			$this->assertSame( array( 'docs/export.txt', 'docs/vypis.xml' ), self::statement_like_files( $dir ) );
		} finally {
			foreach ( array( 'docs/vypis.xml', 'docs/export.txt', 'docs/notes.txt', 'vendor/x.gpc' ) as $file ) {
				unlink( $dir . '/' . $file );
			}
			rmdir( $dir . '/docs' );
			rmdir( $dir . '/vendor' );
			rmdir( $dir );
		}
	}
}
