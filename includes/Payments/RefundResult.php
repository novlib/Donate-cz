<?php
/**
 * Result of a refund request.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Outcome of GatewayInterface::refund().
 */
final class RefundResult {

	/**
	 * Constructor.
	 *
	 * @param bool   $success           Whether the gateway accepted the refund.
	 * @param int    $refunded_amount   Refunded amount in minor units.
	 * @param string $gateway_refund_id Refund ID at the gateway.
	 * @param string $error_message     Safe error message for the administrator.
	 */
	public function __construct(
		public readonly bool $success,
		public readonly int $refunded_amount = 0,
		public readonly string $gateway_refund_id = '',
		public readonly string $error_message = '',
	) {
	}

	/**
	 * Successful refund.
	 *
	 * @param int    $amount    Refunded amount.
	 * @param string $refund_id Refund ID at the gateway.
	 */
	public static function ok( int $amount, string $refund_id = '' ): self {
		return new self( true, $amount, $refund_id );
	}

	/**
	 * Failed refund.
	 *
	 * @param string $message Safe error message.
	 */
	public static function failed( string $message ): self {
		return new self( false, 0, '', $message );
	}
}
