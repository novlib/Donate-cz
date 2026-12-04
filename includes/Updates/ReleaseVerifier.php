<?php
/**
 * Integrity check of a downloaded release.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Updates;

defined( 'ABSPATH' ) || exit;

/**
 * Checks a release ZIP before WordPress installs it (spec 22.3, 22.4):
 * its SHA-256 must match the published checksum (and GitHub's asset
 * digest, when present) and its Ed25519 signature must be valid for one
 * of the public keys built into the plugin. libsodium comes with PHP and,
 * as sodium_compat, with WordPress.
 *
 * Several keys allow a key rotation (SECURITY.md): a release signed with a
 * new key ships the new public key next to the old one first.
 */
final class ReleaseVerifier {

	/**
	 * Base64 Ed25519 public keys that may sign releases. The matching
	 * secret key is only in the GitHub environment "release" (OPEN-QUESTIONS
	 * 136, 143). Key rotation: SECURITY.md.
	 *
	 * @var list<string>
	 */
	public const PUBLIC_KEYS = array(
		// Release key since 4. 12. 2026.
		'mDvuK2dRjs/AAlAi2tZanqwI0602rOUCVjHCR1i66L8=',
	);

	/**
	 * Decoded public keys.
	 *
	 * @var list<string>
	 */
	private array $keys = array();

	/**
	 * Constructor.
	 *
	 * @param list<string>|null $public_keys Base64 keys (null = the built-in ones).
	 */
	public function __construct( ?array $public_keys = null ) {
		foreach ( $public_keys ?? self::PUBLIC_KEYS as $key ) {
			$raw = base64_decode( trim( $key ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Public key.
			if ( false !== $raw && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $raw ) ) {
				$this->keys[] = $raw;
			}
		}
	}

	/**
	 * Whether at least one valid public key is built in.
	 */
	public function has_keys(): bool {
		return array() !== $this->keys;
	}

	/**
	 * Checks a release package. Returns '' when it is valid, otherwise the
	 * reason (English, for the log and the error shown by WordPress).
	 *
	 * @param string      $zip       ZIP bytes.
	 * @param string      $checksum  Content of the .sha256 file ("<hex>  <name>").
	 * @param string      $signature Content of the .sig file (base64).
	 * @param string|null $digest    GitHub's asset digest ("sha256:<hex>"), if any.
	 */
	public function check( string $zip, string $checksum, string $signature, ?string $digest = null ): string {
		if ( ! $this->has_keys() ) {
			return 'This version of Donate CZ contains no release signing key, so updates cannot be verified.';
		}
		$actual = hash( 'sha256', $zip );
		if ( 1 !== preg_match( '/^([a-f0-9]{64})\b/i', trim( $checksum ), $m ) || ! hash_equals( strtolower( $m[1] ), $actual ) ) {
			return 'The SHA-256 checksum of the package does not match.';
		}
		if ( null !== $digest && '' !== $digest && ! hash_equals( 'sha256:' . $actual, strtolower( trim( $digest ) ) ) ) {
			return 'The package does not match the digest reported by GitHub.';
		}
		$sig = base64_decode( trim( $signature ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Detached signature.
		if ( false === $sig || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig ) ) {
			return 'The package signature is missing or malformed.';
		}
		foreach ( $this->keys as $key ) {
			try {
				if ( sodium_crypto_sign_verify_detached( $sig, $zip, $key ) ) {
					return '';
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return 'The package signature is not valid.';
	}
}
