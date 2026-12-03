<?php
/**
 * Refunds started from the administration.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\AuditLog;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the gateway for a refund and records it through the processor.
 *
 * The caller checks the capability and nonce. Every attempt is written to
 * the audit log (spec 14.1, 23.1: refund abuse by insiders).
 */
final class RefundService {

	/**
	 * Constructor.
	 *
	 * @param GatewayRegistry  $gateways  Gateways.
	 * @param PaymentProcessor $processor State changes.
	 * @param AuditLog         $audit     Audit log.
	 */
	public function __construct(
		private GatewayRegistry $gateways,
		private PaymentProcessor $processor,
		private AuditLog $audit,
	) {
	}

	/**
	 * Refunds (part of) a donation.
	 *
	 * @param Donation $donation Donation.
	 * @param int|null $amount   Amount in haléře, null = everything that is left.
	 */
	public function refund( Donation $donation, ?int $amount ): RefundResult {
		$result = $this->attempt( $donation, $amount );

		$this->audit->record(
			$result->success ? 'donation.refunded' : 'donation.refund_failed',
			'donation',
			$donation->public_id,
			array(
				'requested' => $amount ?? 'all',
				'refunded'  => $result->refunded_amount,
				'gateway'   => $donation->gateway,
				'error'     => $result->error_message,
			)
		);

		if ( $result->success ) {
			$this->processor->process(
				new NormalizedEvent(
					gateway: $donation->gateway,
					event_id: 'refund:' . ( '' !== $result->gateway_refund_id ? substr( $result->gateway_refund_id, 0, 150 ) : bin2hex( random_bytes( 12 ) ) ),
					type: NormalizedEvent::PAYMENT_REFUNDED,
					donation_public_id: $donation->public_id,
					currency: $donation->amount->currency,
					mode: $donation->mode,
					refunded_amount: $donation->refunded_amount + $result->refunded_amount,
				)
			);
		}
		return $result;
	}

	/**
	 * Checks and calls the gateway.
	 *
	 * @param Donation $donation Donation.
	 * @param int|null $amount   Amount.
	 */
	private function attempt( Donation $donation, ?int $amount ): RefundResult {
		if ( ! in_array( $donation->status, array( DonationStatus::Paid, DonationStatus::PartiallyRefunded ), true ) ) {
			return RefundResult::failed( __( 'Only paid donations can be refunded.', 'donate-cz' ) );
		}
		$remaining = $donation->charged_amount()->amount - $donation->refunded_amount;
		if ( null !== $amount && ( $amount <= 0 || $amount > $remaining ) ) {
			return RefundResult::failed( __( 'The refund amount is not valid.', 'donate-cz' ) );
		}
		$gateway = $this->gateways->get( $donation->gateway );
		if ( null === $gateway || ! in_array( GatewayInterface::FEATURE_REFUND, $gateway->features(), true ) ) {
			return RefundResult::failed( __( 'This payment cannot be refunded online. Refund it in the gateway or by bank transfer.', 'donate-cz' ) );
		}
		try {
			$result = $gateway->refund( $donation, $amount );
		} catch ( \Throwable $e ) {
			unset( $e );
			return RefundResult::failed( __( 'The gateway could not be reached. Please try again later.', 'donate-cz' ) );
		}
		if ( $result->success && ( $result->refunded_amount <= 0 || $result->refunded_amount > $remaining ) ) {
			return RefundResult::failed( __( 'The gateway reported an unexpected refund amount. Check the payment in the gateway.', 'donate-cz' ) );
		}
		return $result;
	}
}
