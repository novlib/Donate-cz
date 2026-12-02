<?php
/**
 * Removes secrets and personal data from log content.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Applied to every log message and context before it is stored (spec 23.6).
 */
final class Redactor {

	public const REDACTED = '[redacted]';

	private const MAX_STRING = 1000;
	private const MAX_DEPTH  = 5;
	private const MAX_ITEMS  = 50;

	/**
	 * Context keys whose values are always removed.
	 */
	private const SENSITIVE_KEY = '/(secret|passw|pwd|token|api[_-]?key|private|signature|digest|^hash$|_hash$|authorization|cookie|card|^pan$|cvc|cvv|iban|account_number|birth)/i';

	/**
	 * Secret-looking substrings removed from any string.
	 *
	 * @var list<string>
	 */
	private const SECRET_PATTERNS = array(
		'/\b(?:sk|rk|pk)_(?:live|test)_[0-9A-Za-z]{8,}/',
		'/\bwhsec_[0-9A-Za-z]{8,}/',
		'/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i',
		'/\bBasic\s+[A-Za-z0-9+\/=]{8,}/i',
		'/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)/s',
		// Payment card numbers (13–19 digits, optionally grouped).
		'/\b(?:\d[ -]?){12,18}\d\b/',
	);

	/**
	 * Redacts a message string.
	 *
	 * @param string $text Text.
	 */
	public static function text( string $text ): string {
		$text = (string) preg_replace( self::SECRET_PATTERNS, self::REDACTED, $text );
		$text = self::mask_emails( $text );
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		if ( mb_strlen( $text ) > self::MAX_STRING ) {
			$text = mb_substr( $text, 0, self::MAX_STRING ) . '…';
		}
		return $text;
	}

	/**
	 * Redacts a context array recursively.
	 *
	 * @param array<mixed> $context Context.
	 * @param int          $depth   Current depth.
	 * @return array<mixed>
	 */
	public static function context( array $context, int $depth = 0 ): array {
		if ( $depth >= self::MAX_DEPTH ) {
			return array( self::REDACTED );
		}
		$clean = array();
		$count = 0;
		foreach ( $context as $key => $value ) {
			if ( ++$count > self::MAX_ITEMS ) {
				$clean['…'] = 'truncated';
				break;
			}
			if ( is_string( $key ) && 1 === preg_match( self::SENSITIVE_KEY, $key ) ) {
				$clean[ $key ] = self::REDACTED;
				continue;
			}
			if ( is_array( $value ) ) {
				$clean[ $key ] = self::context( $value, $depth + 1 );
			} elseif ( is_string( $value ) ) {
				$clean[ $key ] = self::text( $value );
			} elseif ( is_scalar( $value ) || null === $value ) {
				$clean[ $key ] = $value;
			} elseif ( $value instanceof \Throwable ) {
				$clean[ $key ] = get_class( $value ) . ': ' . self::text( $value->getMessage() );
			} else {
				$clean[ $key ] = is_object( $value ) ? get_class( $value ) : gettype( $value );
			}
		}
		return $clean;
	}

	/**
	 * Masks e-mail addresses: "jana.novakova@example.cz" → "j***@example.cz".
	 *
	 * @param string $text Text.
	 */
	public static function mask_emails( string $text ): string {
		return (string) preg_replace_callback(
			'/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9.-]+\.[A-Za-z]{2,})/',
			static fn( array $m ): string => $m[1] . '***@' . $m[2],
			$text
		);
	}
}
