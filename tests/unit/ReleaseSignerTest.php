<?php
/**
 * Tests for Ed25519 release signing (bin/sign-release.php).
 *
 * Threat model 23.1: compromise of the update path. A modified package or a
 * signature made with another key must never verify.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit;

use DonateCZ\Dev\Release_Signer;
use DonateCZ\Tests\Temp_Dir;
use PHPUnit\Framework\TestCase;

final class ReleaseSignerTest extends TestCase {

	private string $tmp;
	private string $file;

	protected function setUp(): void {
		$this->tmp  = Temp_Dir::create();
		$this->file = $this->tmp . '/donate-cz-1.0.0.zip';
		file_put_contents( $this->file, random_bytes( 4096 ) );
	}

	protected function tearDown(): void {
		Temp_Dir::remove( $this->tmp );
	}

	public function test_signature_round_trip(): void {
		$keys      = Release_Signer::generate_key_pair();
		$signature = Release_Signer::sign_file( $this->file, $keys['secret'] );

		$this->assertTrue( Release_Signer::verify_file( $this->file, $signature, $keys['public'] ) );
	}

	public function test_modified_file_is_rejected(): void {
		$keys      = Release_Signer::generate_key_pair();
		$signature = Release_Signer::sign_file( $this->file, $keys['secret'] );

		file_put_contents( $this->file, 'x', FILE_APPEND );

		$this->assertFalse( Release_Signer::verify_file( $this->file, $signature, $keys['public'] ) );
	}

	public function test_signature_from_other_key_is_rejected(): void {
		$keys      = Release_Signer::generate_key_pair();
		$attacker  = Release_Signer::generate_key_pair();
		$signature = Release_Signer::sign_file( $this->file, $attacker['secret'] );

		$this->assertFalse( Release_Signer::verify_file( $this->file, $signature, $keys['public'] ) );
	}

	public function test_malformed_input_is_rejected(): void {
		$keys = Release_Signer::generate_key_pair();

		$this->assertFalse( Release_Signer::verify_file( $this->file, '', $keys['public'] ) );
		$this->assertFalse( Release_Signer::verify_file( $this->file, 'not base64!', $keys['public'] ) );
		$this->assertFalse( Release_Signer::verify_file( $this->file, base64_encode( 'short' ), $keys['public'] ) );
		$this->assertFalse( Release_Signer::verify_file( $this->file, base64_encode( str_repeat( "\0", 64 ) ), $keys['public'] ) );
		$this->assertFalse( Release_Signer::verify_file( $this->tmp . '/missing.zip', base64_encode( str_repeat( "\0", 64 ) ), $keys['public'] ) );
	}

	public function test_invalid_secret_key_throws(): void {
		$this->expectException( \InvalidArgumentException::class );
		Release_Signer::sign_file( $this->file, base64_encode( 'too short' ) );
	}

	public function test_cli_never_accepts_the_secret_as_argument(): void {
		$keys = Release_Signer::generate_key_pair();
		$php  = escapeshellarg( PHP_BINARY );
		$bin  = escapeshellarg( dirname( __DIR__, 2 ) . '/bin/sign-release.php' );

		// Secret passed as an argument instead of the environment: usage error, no .sig written.
		exec( $php . ' ' . $bin . ' ' . escapeshellarg( $this->file ) . ' ' . escapeshellarg( $keys['secret'] ) . ' 2>&1', $output, $code );
		$this->assertSame( 2, $code );
		$this->assertFileDoesNotExist( $this->file . '.sig' );
		$this->assertStringNotContainsString( $keys['secret'], implode( "\n", $output ), 'The secret must never be echoed.' );
	}
}
