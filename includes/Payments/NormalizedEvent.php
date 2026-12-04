<?php
/**
 * Gateway-independent payment event.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Domain\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * A verified notification or status query result, translated from the
 * gateway's vocabulary. PaymentProcessor::process() consumes these.
 */
final class NormalizedEvent {

	public const PAYMENT_PAID                = 'payment.paid';
	public const PAYMENT_PENDING             = 'payment.pending';
	public const PAYMENT_FAILED              = 'payment.failed';
	public const PAYMENT_CANCELLED           = 'payment.cancelled';
	public const PAYMENT_EXPIRED             = 'payment.expired';
	public const PAYMENT_REFUNDED            = 'payment.refunded';
	public const SUBSCRIPTION_ACTIVATED      = 'subscription.activated';
	public const SUBSCRIPTION_RENEWED        = 'subscription.renewed';
	public const SUBSCRIPTION_PAYMENT_FAILED = 'subscription.payment_failed';
	public const SUBSCRIPTION_CANCELLED      = 'subscription.cancelled';
	public const UNKNOWN                     = 'unknown';

	/**
	 * Constructor.
	 *
	 * @param string      $gateway                 Gateway ID.
	 * @param string      $event_id                Unique event ID at the gateway (idempotency key).
	 * @param string      $type                    One of the class constants.
	 * @param string|null $donation_public_id      Our donation public ID, when the gateway echoes it.
	 * @param string|null $gateway_payment_id      Payment ID at the gateway.
	 * @param string|null $gateway_subscription_id Subscription ID at the gateway.
	 * @param int|null    $amount                  Amount in minor units as reported by the gateway.
	 * @param string|null $currency                Currency as reported by the gateway.
	 * @param Mode|null   $mode                    Live or test, when the gateway reports it.
	 * @param int|null    $refunded_amount         Total refunded so far, for refunds.
	 * @param string      $payload_hash            SHA-256 of the raw payload (audit only).
	 * @param string      $failure_reason          Machine reason for failures.
	 * @param string|null $subscription_public_id  Our subscription public ID, when the gateway echoes it.
	 * @param bool        $amount_approved         An administrator accepted another amount of a
	 *                                             standing order payment (honoured only for
	 *                                             bank standing orders, never from a gateway).
	 * @param string      $failure_message         Gateway message of a failure (cleaned by FailureReason).
	 */
	public function __construct(
		public readonly string $gateway,
		public readonly string $event_id,
		public readonly string $type,
		public readonly ?string $donation_public_id = null,
		public readonly ?string $gateway_payment_id = null,
		public readonly ?string $gateway_subscription_id = null,
		public readonly ?int $amount = null,
		public readonly ?string $currency = null,
		public readonly ?Mode $mode = null,
		public readonly ?int $refunded_amount = null,
		public readonly string $payload_hash = '',
		public readonly string $failure_reason = '',
		public readonly ?string $subscription_public_id = null,
		public readonly bool $amount_approved = false,
		public readonly string $failure_message = '',
	) {
	}

	/**
	 * All event types.
	 *
	 * @return list<string>
	 */
	public static function types(): array {
		return array(
			self::PAYMENT_PAID,
			self::PAYMENT_PENDING,
			self::PAYMENT_FAILED,
			self::PAYMENT_CANCELLED,
			self::PAYMENT_EXPIRED,
			self::PAYMENT_REFUNDED,
			self::SUBSCRIPTION_ACTIVATED,
			self::SUBSCRIPTION_RENEWED,
			self::SUBSCRIPTION_PAYMENT_FAILED,
			self::SUBSCRIPTION_CANCELLED,
			self::UNKNOWN,
		);
	}
}
