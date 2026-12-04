<?php
/**
 * Why a payment failed: a short code and a cleaned message.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * OPEN-QUESTIONS 117: the gateway's reason is stored with unsuccessful
 * donations as a machine code (at most 64 characters of [a-z0-9_.-]) and
 * an optional message of at most 200 characters. The message is plain
 * text without e-mail addresses, long digit runs (card, account or phone
 * numbers) or URLs, so neither card data nor personal data can be stored.
 */
final class FailureReason {

	public const CODE_LENGTH    = 64;
	public const MESSAGE_LENGTH = 200;

	/**
	 * Set by the plugin itself.
	 */
	public const NOT_STARTED      = 'not_started';
	public const NOT_PAID_IN_TIME = 'not_paid_in_time';

	/**
	 * Failure event types.
	 */
	private const TYPES = array( NormalizedEvent::PAYMENT_FAILED, NormalizedEvent::PAYMENT_CANCELLED, NormalizedEvent::PAYMENT_EXPIRED );

	/**
	 * Code from the gateway and its raw state, only for failure events.
	 *
	 * @param string $type    Normalized event type.
	 * @param string $gateway Gateway ID.
	 * @param string $state   Raw gateway state or reason.
	 */
	public static function for_event( string $type, string $gateway, string $state ): string {
		return in_array( $type, self::TYPES, true ) ? self::code( $gateway . '_' . $state ) : '';
	}

	/**
	 * Machine code.
	 *
	 * @param string $raw Raw code.
	 */
	public static function code( string $raw ): string {
		$code = (string) preg_replace( '/[^a-z0-9_.-]+/', '_', strtolower( trim( $raw ) ) );
		return substr( trim( $code, '_' ), 0, self::CODE_LENGTH );
	}

	/**
	 * Cleaned one-line message.
	 *
	 * @param string $raw Raw message from the gateway.
	 */
	public static function message( string $raw ): string {
		$text = html_entity_decode( wp_strip_all_tags( $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/[\p{C}]+/u', ' ', $text );
		$text = (string) preg_replace( '/[^\s@]+@[^\s@]+/u', '[e-mail]', $text );
		$text = (string) preg_replace( '#\b(?:https?://|www\.)\S+#iu', '[url]', $text );
		// Six or more digits, also split by spaces or dashes: card, account, phone numbers.
		$text = (string) preg_replace( '/\d(?:[\s-]*\d){5,}/u', '[number]', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return mb_substr( $text, 0, self::MESSAGE_LENGTH );
	}
}
