<?php
/**
 * Encryption of stored secrets.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticated encryption for gateway keys and tokens (spec 14.2, 23.6).
 *
 * Format: "dcz$<alg>$<key id>$<base64url(nonce || ciphertext)>".
 *  - alg 1 = libsodium crypto_secretbox (XSalsa20-Poly1305),
 *  - alg 2 = OpenSSL AES-256-GCM (only where libsodium is missing).
 * The key id (first 8 hex chars of SHA-256 of the key) lets values encrypted
 * with a previous key still be read after rotation and re-encrypted.
 */
final class Crypto {

	public const ALG_SODIUM  = '1';
	public const ALG_OPENSSL = '2';

	private const PREFIX  = 'dcz$';
	private const GCM_TAG = 16;
	private const GCM_IV  = 12;

	/**
	 * Keys by key id; the first one is the current key.
	 *
	 * @var array<string, string>
	 */
	private array $keys = array();

	/**
	 * Algorithm used for new values.
	 *
	 * @var string
	 */
	private string $algorithm;

	/**
	 * Constructor.
	 *
	 * @param string       $key_material      Current key material (any length, never empty).
	 * @param list<string> $previous_material Older key materials still accepted for reading.
	 * @param string|null  $algorithm         Force an algorithm (tests); null = best available.
	 * @throws \InvalidArgumentException When the key material is empty or the algorithm unknown.
	 */
	public function __construct( string $key_material, array $previous_material = array(), ?string $algorithm = null ) {
		if ( '' === $key_material ) {
			throw new \InvalidArgumentException( 'Key material must not be empty.' );
		}
		foreach ( array_merge( array( $key_material ), $previous_material ) as $material ) {
			if ( '' === $material ) {
				continue;
			}
			$key                                  = self::derive( $material );
			$this->keys[ self::key_id( $key ) ] ??= $key;
		}
		$algorithm ??= self::sodium_available() ? self::ALG_SODIUM : self::ALG_OPENSSL;
		if ( self::ALG_SODIUM !== $algorithm && self::ALG_OPENSSL !== $algorithm ) {
			throw new \InvalidArgumentException( 'Unknown algorithm.' );
		}
		$this->algorithm = $algorithm;
	}

	/**
	 * Builds the instance from WordPress salts and wp-config constants.
	 *
	 * DCZ_ENCRYPTION_KEY (recommended) is combined with the AUTH salt;
	 * DCZ_ENCRYPTION_KEY_PREVIOUS keeps old values readable during rotation.
	 */
	public static function from_wordpress(): self {
		$salt     = wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		$current  = ( defined( 'DCZ_ENCRYPTION_KEY' ) ? (string) constant( 'DCZ_ENCRYPTION_KEY' ) : '' ) . '|' . $salt;
		$previous = array();
		if ( defined( 'DCZ_ENCRYPTION_KEY_PREVIOUS' ) ) {
			$previous[] = (string) constant( 'DCZ_ENCRYPTION_KEY_PREVIOUS' ) . '|' . $salt;
		}
		// Values written before DCZ_ENCRYPTION_KEY was added stay readable.
		if ( defined( 'DCZ_ENCRYPTION_KEY' ) ) {
			$previous[] = '|' . $salt;
		}
		return new self( $current, $previous );
	}

	/**
	 * Whether libsodium secretbox is available.
	 */
	public static function sodium_available(): bool {
		return function_exists( 'sodium_crypto_secretbox' );
	}

	/**
	 * Encrypts a value.
	 *
	 * @param string $plaintext Secret.
	 * @throws \RuntimeException When encryption fails.
	 */
	public function encrypt( string $plaintext ): string {
		$key_id = (string) array_key_first( $this->keys );
		$key    = $this->keys[ $key_id ];

		if ( self::ALG_SODIUM === $this->algorithm ) {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $key );
			$blob   = $nonce . $cipher;
		} else {
			$iv     = random_bytes( self::GCM_IV );
			$tag    = '';
			$cipher = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::PREFIX . $key_id, self::GCM_TAG );
			if ( false === $cipher ) {
				throw new \RuntimeException( 'Encryption failed.' );
			}
			$blob = $iv . $tag . $cipher;
		}

		return self::PREFIX . $this->algorithm . '$' . $key_id . '$' . self::b64_encode( $blob );
	}

	/**
	 * Decrypts a value; returns null when it is not ours, was tampered with
	 * or the key is unknown. Never throws and never reveals why.
	 *
	 * @param string $value Encrypted value.
	 */
	public function decrypt( string $value ): ?string {
		$parts = self::parse( $value );
		if ( null === $parts || ! isset( $this->keys[ $parts['key_id'] ] ) ) {
			return null;
		}
		$key  = $this->keys[ $parts['key_id'] ];
		$blob = self::b64_decode( $parts['payload'] );
		if ( null === $blob ) {
			return null;
		}

		if ( self::ALG_SODIUM === $parts['alg'] ) {
			if ( ! self::sodium_available() || strlen( $blob ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return null;
			}
			$plain = sodium_crypto_secretbox_open( substr( $blob, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $blob, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
			return false === $plain ? null : $plain;
		}

		if ( strlen( $blob ) < self::GCM_IV + self::GCM_TAG ) {
			return null;
		}
		$plain = openssl_decrypt(
			substr( $blob, self::GCM_IV + self::GCM_TAG ),
			'aes-256-gcm',
			$key,
			OPENSSL_RAW_DATA,
			substr( $blob, 0, self::GCM_IV ),
			substr( $blob, self::GCM_IV, self::GCM_TAG ),
			self::PREFIX . $parts['key_id']
		);
		return false === $plain ? null : $plain;
	}

	/**
	 * Whether a value looks like an encrypted value of this class.
	 *
	 * @param string $value Value.
	 */
	public static function is_encrypted( string $value ): bool {
		return null !== self::parse( $value );
	}

	/**
	 * Whether the value was encrypted with an older key or algorithm and should be re-encrypted.
	 *
	 * @param string $value Encrypted value.
	 */
	public function needs_rotation( string $value ): bool {
		$parts = self::parse( $value );
		return null !== $parts && ( array_key_first( $this->keys ) !== $parts['key_id'] || $this->algorithm !== $parts['alg'] );
	}

	/**
	 * Splits the stored format.
	 *
	 * @param string $value Encrypted value.
	 * @return array{alg: string, key_id: string, payload: string}|null
	 */
	private static function parse( string $value ): ?array {
		if ( 1 !== preg_match( '/^dcz\$([12])\$([0-9a-f]{8})\$([A-Za-z0-9_-]+)$/', $value, $m ) ) {
			return null;
		}
		return array(
			'alg'     => $m[1],
			'key_id'  => $m[2],
			'payload' => $m[3],
		);
	}

	/**
	 * Derives a 256-bit key from key material.
	 *
	 * @param string $material Key material.
	 */
	private static function derive( string $material ): string {
		return hash_hmac( 'sha256', $material, 'donate-cz/secret-store/v1', true );
	}

	/**
	 * Short public identifier of a key.
	 *
	 * @param string $key Derived key.
	 */
	private static function key_id( string $key ): string {
		return substr( hash( 'sha256', 'key-id|' . $key ), 0, 8 );
	}

	/**
	 * URL-safe base64 without padding.
	 *
	 * @param string $data Binary data.
	 */
	private static function b64_encode( string $data ): string {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext encoding, not obfuscation.
	}

	/**
	 * Decodes URL-safe base64.
	 *
	 * @param string $data Encoded data.
	 */
	private static function b64_decode( string $data ): ?string {
		$decoded = base64_decode( strtr( $data, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext decoding, not obfuscation.
		// Accept only the canonical encoding, so one stored value has exactly one spelling.
		if ( false === $decoded || self::b64_encode( $decoded ) !== $data ) {
			return null;
		}
		return $decoded;
	}
}
