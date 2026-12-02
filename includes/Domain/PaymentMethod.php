<?php
/**
 * Payment method groups.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Donors choose a way to pay, not a gateway (spec 4).
 */
final class PaymentMethod {

	public const CARD        = 'card';
	public const BANK_BUTTON = 'bank_button';
	public const QR          = 'qr';
	public const PAYPAL      = 'paypal';
	public const TRANSFER    = 'transfer';
	public const GATEWAY     = 'gateway';

	/**
	 * All method group IDs in their default order.
	 *
	 * "gateway" is the "Pay via {gateway}" single button for gateways that
	 * offer their own method selection (Pays, GP webpay, ČSOB).
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array( self::CARD, self::BANK_BUTTON, self::QR, self::PAYPAL, self::TRANSFER, self::GATEWAY );
	}

	/**
	 * Whether a method is a card payment (card testing protection applies).
	 *
	 * @param string $method Method ID.
	 */
	public static function is_card( string $method ): bool {
		return self::CARD === $method;
	}

	/**
	 * Default label.
	 *
	 * @param string $method Method ID.
	 */
	public static function label( string $method ): string {
		return match ( $method ) {
			self::CARD        => __( 'Card, Apple Pay, Google Pay', 'donate-cz' ),
			self::BANK_BUTTON => __( 'Online bank transfer', 'donate-cz' ),
			self::QR          => __( 'QR payment', 'donate-cz' ),
			self::PAYPAL      => __( 'PayPal', 'donate-cz' ),
			self::TRANSFER    => __( 'Bank transfer', 'donate-cz' ),
			self::GATEWAY     => __( 'Pay online', 'donate-cz' ),
			default           => $method,
		};
	}
}
