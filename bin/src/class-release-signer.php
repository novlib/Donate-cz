<?php
/**
 * Ed25519 signing of release packages.
 *
 * Development tool only, never shipped in the release ZIP. The matching
 * verification inside the plugin is part of the updater (milestone M10).
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Dev;

/**
 * Creates key pairs and detached signatures with libsodium.
 *
 * Keys and signatures are exchanged as base64 strings. The signature covers
 * the raw bytes of the file.
 */
final class Release_Signer {

	/**
	 * Generates a new key pair.
	 *
	 * @return array{public: string, secret: string} Base64 encoded keys.
	 */
	public static function generate_key_pair(): array {
		$pair   = sodium_crypto_sign_keypair();
		$result = array(
			'public' => base64_encode( sodium_crypto_sign_publickey( $pair ) ),
			'secret' => base64_encode( sodium_crypto_sign_secretkey( $pair ) ),
		);
		sodium_memzero( $pair );
		return $result;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- The RuntimeException comes from read(); documenting it keeps PHPStan's exception analysis accurate.
	/**
	 * Signs a file.
	 *
	 * @param string $file       File to sign.
	 * @param string $secret_b64 Base64 encoded Ed25519 secret key (64 bytes).
	 * @return string Base64 encoded detached signature.
	 * @throws \InvalidArgumentException When the key is malformed.
	 * @throws \RuntimeException When the file cannot be read (thrown by read()).
	 */
	public static function sign_file( string $file, string $secret_b64 ): string {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		$secret = base64_decode( trim( $secret_b64 ), true );
		if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			throw new \InvalidArgumentException( 'The signing key is not a base64 encoded Ed25519 secret key.' );
		}

		$signature = sodium_crypto_sign_detached( self::read( $file ), $secret );
		sodium_memzero( $secret );

		return base64_encode( $signature );
	}

	/**
	 * Verifies a detached signature.
	 *
	 * @param string $file          Signed file.
	 * @param string $signature_b64 Base64 encoded signature.
	 * @param string $public_b64    Base64 encoded Ed25519 public key.
	 */
	public static function verify_file( string $file, string $signature_b64, string $public_b64 ): bool {
		$signature = base64_decode( trim( $signature_b64 ), true );
		$public    = base64_decode( trim( $public_b64 ), true );
		if ( false === $signature || false === $public
			|| SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature )
			|| SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public ) ) {
			return false;
		}

		try {
			return sodium_crypto_sign_verify_detached( $signature, self::read( $file ), $public );
		} catch ( \RuntimeException $e ) {
			return false;
		}
	}

	/**
	 * Reads a file.
	 *
	 * @param string $file Path.
	 * @throws \RuntimeException When the file cannot be read.
	 */
	private static function read( string $file ): string {
		$content = is_file( $file ) ? file_get_contents( $file ) : false;
		if ( false === $content ) {
			throw new \RuntimeException( sprintf( 'Cannot read %s.', $file ) );
		}
		return $content;
	}
}
