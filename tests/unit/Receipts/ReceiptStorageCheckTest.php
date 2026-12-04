<?php
/**
 * System status: is the receipts folder reachable from the web?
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
		$this->dir = Temp_Dir::create();
		mkdir( $this->dir . '/www/wp-content/uploads', 0777, true );
		mkdir( $this->dir . '/private', 0777, true );
	}

	protected function tearDown(): void {
		Temp_Dir::remove( $this->dir );
		parent::tearDown();
	}

	/**
	 * A web server that serves the files below www/ ($serve) or refuses them.
	 *
	 * @param string $base     Receipts folder.
	 * @param bool   $constant DCZ_RECEIPTS_DIR set.
	 * @param string $mode     serve, deny or down.
	 * @return array{0: string, 1: string}
	 */
	private function check( string $base, bool $constant, string $mode ): array {
		$www = $this->dir . '/www';
		return ( new ReceiptStorageCheck(
			$base,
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
			}
		) )->check();
	}

	public function test_a_folder_outside_the_web_root_is_fine_and_not_probed(): void {
		$this->assertSame( 'ok', $this->check( $this->dir . '/private/receipts', true, 'serve' )[0] );
		$this->assertSame( array(), $this->urls );
	}

	public function test_a_folder_served_by_the_web_server_is_an_error(): void {
		$base   = $this->dir . '/www/wp-content/uploads/donate-cz/private/receipts';
		$result = $this->check( $base, false, 'serve' );
		$this->assertSame( 'error', $result[0] );
		$this->assertStringContainsString( 'DCZ_RECEIPTS_DIR', $result[1] );
		$this->assertCount( 1, $this->urls );
		$this->assertMatchesRegularExpression( '#^https://example\.org/wp-content/uploads/donate-cz/private/receipts/dcz-probe-[0-9a-f]{16}\.txt$#', $this->urls[0] );
		$this->assertSame( array(), glob( $base . '/dcz-probe-*' ), 'The probe is removed.' );
		$this->assertFileExists( $base . '/.htaccess' );
	}

	public function test_a_protected_folder_inside_the_web_root_or_a_missing_constant_is_a_warning(): void {
		$base = $this->dir . '/www/wp-content/uploads/donate-cz/private/receipts';
		$this->assertSame( 'warning', $this->check( $base, false, 'deny' )[0] );
		$this->assertSame( 'warning', $this->check( $base, true, 'deny' )[0] );
		$this->assertSame( 'warning', $this->check( $base, false, 'down' )[0], 'Untested is not OK.' );
		$this->assertSame( array(), glob( $base . '/dcz-probe-*' ) );
	}
}
