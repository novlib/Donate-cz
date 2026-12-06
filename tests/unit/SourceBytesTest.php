<?php
/**
 * Source files contain no raw control bytes.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A raw NUL byte inside a regular expression breaks preg_* on PHP 8.1 (the
 * transfer message fell back to "Donation"); bytes belong in escapes
 * such as "\x00" or "\0".
 */
final class SourceBytesTest extends TestCase {

	public function test_no_raw_control_bytes_in_source(): void {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		foreach ( array( 'includes', 'templates', 'bin', 'tests', 'assets/js', 'src' ) as $dir ) {
			if ( ! is_dir( $root . '/' . $dir ) ) {
				continue;
			}
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( ! preg_match( '/\.(php|js|mjs)$/', $file->getFilename() ) ) {
					continue;
				}
				$code = (string) file_get_contents( $file->getPathname() );
				if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $code ) ) {
					$found[] = substr( $file->getPathname(), strlen( $root ) + 1 );
				}
			}
		}
		foreach ( array( 'donate-cz.php', 'uninstall.php' ) as $file ) {
			if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', (string) file_get_contents( $root . '/' . $file ) ) ) {
				$found[] = $file;
			}
		}
		$this->assertSame( array(), $found, 'Use escape sequences instead of raw control bytes.' );
	}
}
