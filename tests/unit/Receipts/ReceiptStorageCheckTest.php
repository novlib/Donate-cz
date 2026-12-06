<?php
/**
 * System status of the receipts folder: constant missing, folder missing,
 * not writable, outside open_basedir, inside the web root, or fine; each
 * message names the folder found.
 *
 * Threat model rows (spec 23.1): disclosure of receipt PDFs (a folder the
 * web server hands out is an error), misconfiguration (the owner sees why
 * DCZ_RECEIPTS_DIR does not work).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Receipts;

use DonateCZ\Receipts\ReceiptStorageCheck;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Tests\Temp_Dir;

final class ReceiptStorageCheckTest extends WpTestCase {

	private string $dir;

	/** @var list<string> */
	private array $urls = array();

	protected function setUp(): void {
		parent::setUp();
		$this->dir = str_replace( '\\', '/', Temp_Dir::create() );
		mkdir( $this->dir . '/www/wp-content/uploads', 0777, true );
		mkdir( $this->dir . '/private', 0777, true );
	}

	protected function tearDown(): void {
		chmod( $this->dir . '/private', 0777 );
		Temp_Dir::remove( $this->dir );
		parent::tearDown();
	}

	/**
	 * A web server that serves the files below www/ ($serve) or refuses them.
	 *
	 * @param string|null  $constant     DCZ_RECEIPTS_DIR as PHP sees it.
	 * @param string       $mode         serve, deny or down.
	 * @param string       $open_basedir open_basedir setting.
	 * @param list<string> $similar      Similar constant names.
	 * @return array{0: string, 1: string}
	 */
	private function check( ?string $constant, string $mode = 'deny', string $open_basedir = '', array $similar = array() ): array {
		$www = $this->dir . '/www';
		return ( new ReceiptStorageCheck(
			$this->default_base(),
			$constant,
			$www,
			'https://example.org',
			function ( string $url ) use ( $www, $mode ): ?array {
				$this->urls[] = $url;
				if ( 'down' === $mode ) {
					return null;
				}
				if ( 'deny' === $mode ) {
					return array( 403, 'Forbidden' );
				}
				$file = $www . substr( $url, strlen( 'https://example.org' ) );
				return is_file( $file ) ? array( 200, (string) file_get_contents( $file ) ) : array( 404, '' );
			},
			$open_basedir,
			$similar
		) )->check();
	}

	private function default_base(): string {
		return $this->dir . '/www/wp-content/uploads/donate-cz/private/receipts';
	}

	public function test_a_writable_folder_outside_the_web_root_is_fine_and_not_probed(): void {
		$result = $this->check( $this->dir . '/private/', 'serve' );
		$this->assertSame( 'ok', $result[0] );
		$this->assertStringContainsString( $this->dir . '/private ', $result[1], 'The message names the folder found.' );
		$this->assertSame( array(), $this->urls );
	}

	public function test_a_missing_constant_names_the_folder_in_use_and_a_misspelled_one(): void {
		$result = $this->check( null );
		$this->assertSame( 'warning', $result[0] );
		$this->assertStringContainsString( 'DCZ_RECEIPTS_DIR is not set', $result[1] );
		$this->assertStringContainsString( $this->default_base(), $result[1] );
		$this->assertStringNotContainsString( 'similar name', $result[1] );

		$typo = $this->check( null, 'deny', '', array( 'DCZ_RECEIPT_DIR' ) );
		$this->assertStringContainsString( 'A constant with a similar name is defined: DCZ_RECEIPT_DIR.', $typo[1] );

		$this->assertSame(
			array( 'dcz_receipts_dir', 'DCZ_RECEIPT_DIR', 'DONATE_RECEIPTS_DIRECTORY' ),
			ReceiptStorageCheck::similar_names( array( 'DCZ_RECEIPTS_DIR', 'dcz_receipts_dir', 'DCZ_RECEIPT_DIR', 'DONATE_RECEIPTS_DIRECTORY', 'DCZ_ENCRYPTION_KEY', 'WP_DEBUG' ) )
		);
	}

	public function test_an_empty_or_relative_constant_is_an_error(): void {
		$this->assertSame( 'error', $this->check( '  ' )[0] );
		$this->assertStringContainsString( 'but empty', $this->check( '' )[1] );
		$relative = $this->check( 'dcz-receipts' );
		$this->assertSame( 'error', $relative[0] );
		$this->assertStringContainsString( 'absolute path', $relative[1] );
		$this->assertStringContainsString( '"dcz-receipts"', $relative[1] );
	}

	public function test_a_folder_that_does_not_exist_is_an_error_with_its_path(): void {
		$missing = $this->dir . '/kurz/dcz-receipts';
		$result  = $this->check( $missing );
		$this->assertSame( 'error', $result[0] );
		$this->assertStringContainsString( 'The folder ' . $missing . ' from DCZ_RECEIPTS_DIR does not exist.', $result[1] );
		$this->assertDirectoryDoesNotExist( $missing, 'The check does not create folders.' );
	}

	public function test_a_folder_php_cannot_write_to_is_an_error(): void {
		if ( '\\' === DIRECTORY_SEPARATOR || 0 === ( function_exists( 'posix_geteuid' ) ? posix_geteuid() : 1 ) ) {
			$this->markTestSkipped( 'File permissions cannot deny writing here (Windows or root).' );
		}
		chmod( $this->dir . '/private', 0555 );
		$result = $this->check( $this->dir . '/private' );
		$this->assertSame( 'error', $result[0] );
		$this->assertStringContainsString( 'PHP cannot write to the folder ' . $this->dir . '/private', $result[1] );
	}

	public function test_a_folder_outside_open_basedir_is_reported_before_php_touches_it(): void {
		$result = $this->check( $this->dir . '/private', 'deny', $this->dir . '/www' . PATH_SEPARATOR . '/tmp' );
		$this->assertSame( 'error', $result[0] );
		$this->assertStringContainsString( 'outside the open_basedir setting (' . $this->dir . '/www', $result[1] );
		$this->assertStringContainsString( $this->dir . '/private', $result[1] );

		$this->assertSame( 'ok', $this->check( $this->dir . '/private', 'deny', $this->dir . '/' )[0], 'A parent entry allows it.' );
	}

	public function test_open_basedir_rules(): void {
		$this->assertTrue( ReceiptStorageCheck::allowed_by_open_basedir( '/srv/www/kurz/dcz-receipts', '' ) );
		$this->assertTrue( ReceiptStorageCheck::allowed_by_open_basedir( '/srv/www/kurz/dcz-receipts', '/srv/www/kurz/' . PATH_SEPARATOR . '/tmp/' ) );
		$this->assertTrue( ReceiptStorageCheck::allowed_by_open_basedir( '/srv/www/kurz/dcz-receipts', '/srv/www/kurz/dcz-receipts' ) );
		$this->assertFalse( ReceiptStorageCheck::allowed_by_open_basedir( '/srv/www/kurz/dcz-receipts', '/srv/www/kurz/www/' . PATH_SEPARATOR . '/tmp/' ) );
		$this->assertTrue( ReceiptStorageCheck::allowed_by_open_basedir( '/srv/www/kurz/dcz-receipts', '.' ), 'Relative entries are not judged.' );
	}

	public function test_a_folder_served_by_the_web_server_is_an_error(): void {
		$base   = $this->default_base();
		$result = $this->check( null, 'serve' );
		$this->assertSame( 'error', $result[0] );
		$this->assertStringContainsString( 'Receipt files in ' . $base . ' can be downloaded', $result[1] );
		$this->assertCount( 1, $this->urls );
		$this->assertMatchesRegularExpression( '#^https://example\.org/wp-content/uploads/donate-cz/private/receipts/dcz-probe-[0-9a-f]{16}\.txt$#', $this->urls[0] );
		$this->assertSame( array(), glob( $base . '/dcz-probe-*' ), 'The probe is removed.' );
		$this->assertFileExists( $base . '/.htaccess' );
	}

	public function test_a_constant_inside_the_web_root_is_probed(): void {
		$inside = $this->dir . '/www/wp-content/uploads/receipts';
		mkdir( $inside );
		$this->assertSame( 'error', $this->check( $inside, 'serve' )[0] );
		$protected = $this->check( $inside, 'deny' );
		$this->assertSame( 'warning', $protected[0] );
		$this->assertStringContainsString( 'points inside the web root (' . $inside . ')', $protected[1] );
		$this->assertStringContainsString( 'could not be tested', $this->check( $inside, 'down' )[1], 'Untested is not OK.' );
		$this->assertSame( array(), glob( $inside . '/dcz-probe-*' ) );
	}

	public function test_a_protected_default_folder_is_a_warning(): void {
		$this->assertSame( 'warning', $this->check( null, 'deny' )[0] );
		$this->assertSame( 'warning', $this->check( null, 'down' )[0], 'Untested is not OK.' );
		$this->assertSame( array(), glob( $this->default_base() . '/dcz-probe-*' ) );
	}
}
