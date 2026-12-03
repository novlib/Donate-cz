<?php
/**
 * Throwaway RSA keys generated for a test run (never stored in the repository).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

/**
 * Keys are generated once per process with a minimal OpenSSL configuration
 * (tests/fixtures/openssl.cnf), so the tests run where no system
 * openssl.cnf exists.
 */
final class TestKeys {

	/** @var array<string, array{private: string, public: string}> */
	private static array $pairs = array();

	/**
	 * A key pair; the private key is encrypted when a passphrase is given.
	 *
	 * @return array{private: string, public: string}
	 * @throws \RuntimeException When OpenSSL cannot generate or export a key.
	 */
	public static function pair( string $name = 'default', string $passphrase = '' ): array {
		$cache = $name . '|' . $passphrase;
		if ( isset( self::$pairs[ $cache ] ) ) {
			return self::$pairs[ $cache ];
		}
		$config = array( 'config' => dirname( __DIR__ ) . '/fixtures/openssl.cnf' );
		$key    = openssl_pkey_new(
			$config + array(
				'private_key_bits' => 2048,
				'private_key_type' => OPENSSL_KEYTYPE_RSA,
			)
		);
		if ( false === $key ) {
			throw new \RuntimeException( 'Test key generation failed: ' . (string) openssl_error_string() );
		}
		$private = '';
		openssl_pkey_export( $key, $private, '' === $passphrase ? null : $passphrase, $config );
		$details = openssl_pkey_get_details( $key );
		if ( false === $details || ! is_string( $private ) ) {
			throw new \RuntimeException( 'Test key export failed.' );
		}
		self::$pairs[ $cache ] = array(
			'private' => $private,
			'public'  => (string) $details['key'],
		);
		return self::$pairs[ $cache ];
	}
}
