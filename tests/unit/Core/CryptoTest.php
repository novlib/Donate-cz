<?php
/**
 * Secret encryption.
 *
 * Threat 23.1 "Secret leakage": secrets are stored with authenticated
 * encryption; tampering, a wrong key or foreign values yield null.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Crypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CryptoTest extends TestCase {

	/**
	 * @return array<string, array{string}>
	 */
	public static function algorithms(): array {
		$algs = array( 'openssl' => array( Crypto::ALG_OPENSSL ) );
		if ( Crypto::sodium_available() ) {
			$algs['sodium'] = array( Crypto::ALG_SODIUM );
		}
		return $algs;
	}

	#[DataProvider( 'algorithms' )]
	public function test_round_trip( string $alg ): void {
		$crypto = new Crypto( 'key-material', array(), $alg );
		foreach ( array( 'sk_test_123', '', 'žluťoučký kůň', str_repeat( 'x', 5000 ) ) as $plain ) {
			$this->assertSame( $plain, $crypto->decrypt( $crypto->encrypt( $plain ) ) );
		}
	}

	#[DataProvider( 'algorithms' )]
	public function test_ciphertext_does_not_contain_plaintext_and_uses_fresh_nonce( string $alg ): void {
		$crypto = new Crypto( 'key-material', array(), $alg );
		$a      = $crypto->encrypt( 'very-secret-value' );
		$b      = $crypto->encrypt( 'very-secret-value' );
		$this->assertStringNotContainsString( 'very-secret-value', $a );
		$this->assertNotSame( $a, $b );
		$this->assertTrue( Crypto::is_encrypted( $a ) );
		$this->assertStringStartsWith( 'dcz$' . $alg . '$', $a );
	}

	#[DataProvider( 'algorithms' )]
	public function test_tampered_value_is_rejected( string $alg ): void {
		$crypto = new Crypto( 'key-material', array(), $alg );
		$value  = $crypto->encrypt( 'secret' );
		$parts  = explode( '$', $value );
		$blob   = (string) base64_decode( strtr( $parts[3], '-_', '+/' ) );

		// Flip one bit in every byte position (nonce/IV, tag and ciphertext).
		for ( $i = 0, $len = strlen( $blob ); $i < $len; $i++ ) {
			$tampered       = $blob;
			$tampered[ $i ] = chr( ord( $tampered[ $i ] ) ^ 0x01 );
			$parts[3]       = rtrim( strtr( base64_encode( $tampered ), '+/', '-_' ), '=' );
			$this->assertNull( $crypto->decrypt( implode( '$', $parts ) ), 'Byte ' . $i );
		}

		// Non-canonical spelling of the same bytes is refused too.
		$last = substr( $value, -1 );
		$this->assertNull( $crypto->decrypt( substr( $value, 0, -1 ) . ( 'A' === $last ? 'B' : 'A' ) ) );
	}

	#[DataProvider( 'algorithms' )]
	public function test_wrong_key_is_rejected( string $alg ): void {
		$value = ( new Crypto( 'key-one', array(), $alg ) )->encrypt( 'secret' );
		$this->assertNull( ( new Crypto( 'key-two', array(), $alg ) )->decrypt( $value ) );
	}

	public function test_foreign_or_malformed_values_are_rejected(): void {
		$crypto = new Crypto( 'k' );
		foreach ( array( '', 'plain', 'dcz$1$zzzzzzzz$abc', 'dcz$9$00000000$abc', 'dcz$1$00000000$', 'dcz$1$00000000$a$b', "dcz\$1\$00000000\$a\n" ) as $value ) {
			$this->assertNull( $crypto->decrypt( $value ), $value );
		}
	}

	public function test_previous_key_still_decrypts_and_rotation_is_detected(): void {
		$old   = new Crypto( 'old-key' );
		$value = $old->encrypt( 'secret' );

		$new = new Crypto( 'new-key', array( 'old-key' ) );
		$this->assertSame( 'secret', $new->decrypt( $value ) );
		$this->assertTrue( $new->needs_rotation( $value ) );
		$this->assertFalse( $new->needs_rotation( $new->encrypt( 'secret' ) ) );
	}

	public function test_algorithm_change_needs_rotation(): void {
		if ( ! Crypto::sodium_available() ) {
			$this->markTestSkipped( 'libsodium is not available.' );
		}
		$openssl = new Crypto( 'k', array(), Crypto::ALG_OPENSSL );
		$sodium  = new Crypto( 'k', array(), Crypto::ALG_SODIUM );
		$value   = $openssl->encrypt( 'secret' );
		$this->assertSame( 'secret', $sodium->decrypt( $value ) );
		$this->assertTrue( $sodium->needs_rotation( $value ) );
	}

	public function test_empty_key_material_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		new Crypto( '' );
	}

	public function test_from_wordpress_uses_salts(): void {
		$value = Crypto::from_wordpress()->encrypt( 'x' );
		$this->assertSame( 'x', Crypto::from_wordpress()->decrypt( $value ) );
	}
}
