<?php
/**
 * RSA signatures and key storage for the Czech gateways (M5).
 *
 * Threat model rows (spec 23.1): forged gateway response (signature),
 * private key disclosure (the administration shows only a fingerprint;
 * key files are read with a size limit and only when they are PEM).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Security;

use DonateCZ\Core\Crypto;
use DonateCZ\Core\KeyStore;
use DonateCZ\Core\Settings;
use DonateCZ\Security\RsaKey;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\TestKeys;
use DonateCZ\Tests\Support\WpTestCase;

final class RsaKeyTest extends WpTestCase {

	/** @var list<string> */
	private array $files = array();

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		parent::tearDown();
	}

	private function temp_file( string $content ): string {
		$file = (string) tempnam( sys_get_temp_dir(), 'dcz' );
		file_put_contents( $file, $content );
		$this->files[] = $file;
		return $file;
	}

	public function test_signs_and_verifies_with_both_algorithms(): void {
		$pair = TestKeys::pair();
		foreach ( array( RsaKey::SHA1, RsaKey::SHA256 ) as $algorithm ) {
			$signature = RsaKey::sign( 'a|b|c', $pair['private'], '', $algorithm );
			$this->assertNotNull( $signature );
			$this->assertTrue( RsaKey::verify( 'a|b|c', (string) $signature, $pair['public'], $algorithm ) );
			$this->assertFalse( RsaKey::verify( 'a|b|d', (string) $signature, $pair['public'], $algorithm ), 'Changed data must fail.' );
		}
		$sha1 = (string) RsaKey::sign( 'a|b|c', $pair['private'], '', RsaKey::SHA1 );
		$this->assertFalse( RsaKey::verify( 'a|b|c', $sha1, $pair['public'], RsaKey::SHA256 ), 'Algorithm mismatch must fail.' );
	}

	public function test_forged_or_malformed_signatures_fail(): void {
		$pair  = TestKeys::pair();
		$other = TestKeys::pair( 'other' );
		$sig   = (string) RsaKey::sign( 'data', $other['private'], '', RsaKey::SHA256 );
		$this->assertFalse( RsaKey::verify( 'data', $sig, $pair['public'], RsaKey::SHA256 ), 'A signature by another key must fail.' );
		$this->assertFalse( RsaKey::verify( 'data', '', $pair['public'], RsaKey::SHA256 ) );
		$this->assertFalse( RsaKey::verify( 'data', '%%%not base64', $pair['public'], RsaKey::SHA256 ) );
		$this->assertFalse( RsaKey::verify( 'data', str_repeat( 'A', 5000 ), $pair['public'], RsaKey::SHA256 ) );
		$this->assertFalse( RsaKey::verify( 'data', $sig, $other['private'], RsaKey::SHA256 ), 'Verification needs a public key.' );
		$this->assertFalse( RsaKey::verify( 'data', $sig, 'garbage', RsaKey::SHA256 ) );
		$this->expectException( \InvalidArgumentException::class );
		RsaKey::sign( 'data', $pair['private'], '', 'md5' );
	}

	public function test_passphrase_protected_keys(): void {
		$pair = TestKeys::pair( 'protected', 'correct horse' );
		$this->assertTrue( RsaKey::opens( $pair['private'], 'correct horse' ) );
		$this->assertFalse( RsaKey::opens( $pair['private'], 'wrong' ) );
		$this->assertNull( RsaKey::sign( 'x', $pair['private'], 'wrong', RsaKey::SHA256 ) );
		$signature = (string) RsaKey::sign( 'x', $pair['private'], 'correct horse', RsaKey::SHA256 );
		$this->assertTrue( RsaKey::verify( 'x', $signature, $pair['public'], RsaKey::SHA256 ) );
	}

	public function test_kind_and_fingerprint(): void {
		$pair = TestKeys::pair();
		$this->assertSame( 'private', RsaKey::kind( $pair['private'] ) );
		$this->assertSame( 'private', RsaKey::kind( TestKeys::pair( 'protected', 'correct horse' )['private'] ) );
		$this->assertSame( 'public', RsaKey::kind( "  \r\n" . str_replace( "\n", "\r\n", $pair['public'] ) ) );
		$this->assertSame( '', RsaKey::kind( 'not a key' ) );
		$this->assertSame( '', RsaKey::kind( '-----BEGIN ' . 'CERTIFICATE-----' ) );
		$this->assertSame( '', RsaKey::kind( $pair['public'] . str_repeat( 'x', RsaKey::MAX_PEM ) ) );

		$fingerprint = RsaKey::fingerprint( $pair['private'] );
		$this->assertMatchesRegularExpression( '/^([0-9a-f]{2}:){15}[0-9a-f]{2}$/D', $fingerprint );
		$this->assertSame( $fingerprint, RsaKey::fingerprint( str_replace( "\n", "\r\n", $pair['private'] ) ), 'Line endings do not change it.' );
		$this->assertNotSame( $fingerprint, RsaKey::fingerprint( TestKeys::pair( 'other' )['private'] ) );
		$this->assertSame( '', RsaKey::fingerprint( 'nothing' ) );
	}

	public function test_key_store_prefers_the_file_and_validates_it(): void {
		$pair    = TestKeys::pair();
		$options = new ArrayOptionStore();
		/** @var array<string, string> $constant */
		$constant = array();
		$lookup   = static function ( string $name ) use ( &$constant ): ?string {
			return $constant[ $name ] ?? null;
		};
		$settings = new Settings( $options, new Crypto( 'test-key', array() ), $lookup );
		$keys     = new KeyStore( $settings, $lookup );

		$this->assertSame( 'DCZ_GPWEBPAY_PRIVATE_KEY_FILE', KeyStore::file_constant( 'gpwebpay_private_key' ) );
		$this->assertSame( '', $keys->get( 'gpwebpay_private_key' ) );
		$this->assertSame( 'none', $keys->source( 'gpwebpay_private_key' ) );

		$settings->set_secret( 'gpwebpay_private_key', $pair['private'] );
		$this->assertSame( 'database', $keys->source( 'gpwebpay_private_key' ) );
		$this->assertSame( RsaKey::normalize( $pair['private'] ), $keys->get( 'gpwebpay_private_key' ) );
		$this->assertStringNotContainsString( 'PRIVATE', (string) wp_json_encode( $options->values ), 'The stored key is encrypted.' );

		$other                                     = TestKeys::pair( 'other' );
		$constant['DCZ_GPWEBPAY_PRIVATE_KEY_FILE'] = $this->temp_file( $other['private'] );
		$this->assertSame( KeyStore::SOURCE_FILE, $keys->source( 'gpwebpay_private_key' ) );
		$this->assertSame( RsaKey::normalize( $other['private'] ), $keys->get( 'gpwebpay_private_key' ), 'The file wins.' );

		$constant['DCZ_GPWEBPAY_PRIVATE_KEY_FILE'] = $this->temp_file( "<?php echo 'not a key';" );
		$this->assertSame( '', $keys->get( 'gpwebpay_private_key' ), 'A file that is not PEM is ignored.' );
		$constant['DCZ_GPWEBPAY_PRIVATE_KEY_FILE'] = $this->temp_file( str_repeat( 'A', RsaKey::MAX_PEM + 1 ) );
		$this->assertSame( '', $keys->get( 'gpwebpay_private_key' ), 'Oversized files are not read.' );
		$constant['DCZ_GPWEBPAY_PRIVATE_KEY_FILE'] = sys_get_temp_dir() . '/dcz-missing-' . bin2hex( random_bytes( 4 ) );
		$this->assertSame( '', $keys->get( 'gpwebpay_private_key' ) );
	}
}
