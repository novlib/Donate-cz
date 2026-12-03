<?php
/**
 * RSA signatures for gateway messages.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Signs and verifies with PEM keys through ext-openssl (PKCS#1 v1.5):
 * GP webpay uses SHA-1, ČSOB SHA-256. Keys are never logged or shown; the
 * administration only displays a fingerprint.
 */
final class RsaKey {

	public const SHA1   = 'sha1';
	public const SHA256 = 'sha256';

	/**
	 * Largest accepted PEM text.
	 */
	public const MAX_PEM = 16384;

	private const PEM = '/^-----BEGIN (RSA PRIVATE KEY|ENCRYPTED PRIVATE KEY|PRIVATE KEY|PUBLIC KEY|RSA PUBLIC KEY|CERTIFICATE)-----\n(?:[A-Za-z0-9+\/=:,\- ]*\n)*?[A-Za-z0-9+\/=]+\n(?:[A-Za-z0-9+\/=]*\n)*-----END \1-----$/D';

	/**
	 * Normalizes pasted PEM text (line endings, surrounding whitespace).
	 *
	 * @param string $pem PEM text.
	 */
	public static function normalize( string $pem ): string {
		return trim( str_replace( array( "\r\n", "\r" ), "\n", $pem ) );
	}

	/**
	 * Kind of a PEM block: "private", "public" or "" when it is not one.
	 *
	 * @param string $pem PEM text.
	 */
	public static function kind( string $pem ): string {
		$pem = self::normalize( $pem );
		if ( strlen( $pem ) > self::MAX_PEM || 1 !== preg_match( self::PEM, $pem, $m ) ) {
			return '';
		}
		return str_contains( $m[1], 'PRIVATE' ) ? 'private' : 'public';
	}

	/**
	 * Fingerprint for the administration: SHA-256 of the key data, first
	 * 16 bytes as colon-separated hex. Reveals nothing about the key.
	 *
	 * @param string $pem PEM text.
	 */
	public static function fingerprint( string $pem ): string {
		if ( '' === self::kind( $pem ) ) {
			return '';
		}
		$body = (string) preg_replace( '/-----[A-Z ]+-----|[^A-Za-z0-9+\/=]/', '', self::normalize( $pem ) );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- PEM body.
		$der = base64_decode( $body, true );
		if ( false === $der || '' === $der ) {
			return '';
		}
		return implode( ':', str_split( substr( hash( 'sha256', $der ), 0, 32 ), 2 ) );
	}

	/**
	 * Signs data with a private key; base64 signature, or null on failure.
	 *
	 * @param string $data       Text to sign.
	 * @param string $pem        Private key (PEM).
	 * @param string $passphrase Passphrase ('' for none).
	 * @param string $algorithm  SHA1 or SHA256.
	 */
	public static function sign( string $data, string $pem, string $passphrase, string $algorithm ): ?string {
		if ( 'private' !== self::kind( $pem ) ) {
			return null;
		}
		$key = openssl_pkey_get_private( self::normalize( $pem ), $passphrase );
		if ( false === $key ) {
			return null;
		}
		$signature = '';
		if ( ! openssl_sign( $data, $signature, $key, self::algorithm( $algorithm ) ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Signature transport encoding.
		return base64_encode( $signature );
	}

	/**
	 * Verifies a base64 signature with a public key or certificate. Any
	 * problem (bad key, bad encoding) counts as an invalid signature.
	 *
	 * @param string $data      Signed text.
	 * @param string $signature Base64 signature.
	 * @param string $pem       Public key or certificate (PEM).
	 * @param string $algorithm SHA1 or SHA256.
	 */
	public static function verify( string $data, string $signature, string $pem, string $algorithm ): bool {
		if ( 'public' !== self::kind( $pem ) || '' === $signature || strlen( $signature ) > 4096 ) {
			return false;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Signature transport encoding.
		$raw = base64_decode( $signature, true );
		$key = openssl_pkey_get_public( self::normalize( $pem ) );
		if ( false === $raw || false === $key ) {
			return false;
		}
		return 1 === openssl_verify( $data, $raw, $key, self::algorithm( $algorithm ) );
	}

	/**
	 * Whether a private key opens with the passphrase.
	 *
	 * @param string $pem        Private key.
	 * @param string $passphrase Passphrase.
	 */
	public static function opens( string $pem, string $passphrase ): bool {
		return 'private' === self::kind( $pem ) && false !== openssl_pkey_get_private( self::normalize( $pem ), $passphrase );
	}

	/**
	 * OpenSSL algorithm constant.
	 *
	 * @param string $algorithm SHA1 or SHA256.
	 * @throws \InvalidArgumentException For other algorithms.
	 */
	private static function algorithm( string $algorithm ): int {
		return match ( $algorithm ) {
			self::SHA1   => OPENSSL_ALGO_SHA1,
			self::SHA256 => OPENSSL_ALGO_SHA256,
			default      => throw new \InvalidArgumentException( 'Unsupported algorithm.' ),
		};
	}
}
