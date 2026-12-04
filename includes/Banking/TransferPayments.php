<?php
/**
 * Bank transfers confirmed by an administrator.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Core\AuditLog;
use DonateCZ\Domain\Donation;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;

defined( 'ABSPATH' ) || exit;

/**
 * "Mark as paid" for a bank transfer (spec 7.10, 11). The administrator
 * saw the money in the bank; the change goes through the payment
 * processor as an event (donation lock, idempotency, the usual e-mails and
 * subscription activation) and is written to the audit log.
 */
final class TransferPayments {

	/**
	 * Constructor.
	 *
	 * @param PaymentProcessor $processor State changes.
	 * @param AuditLog         $audit     Audit log.
	 */
	public function __construct(
		private PaymentProcessor $processor,
		private AuditLog $audit,
	) {
	}

	/**
	 * Whether a donation can be marked as paid by hand.
	 *
	 * @param Donation $donation Donation.
	 */
	public static function can_mark_paid( Donation $donation ): bool {
		return TransferGateway::ID === $donation->gateway && TransferScheduler::can_mark_paid( $donation->status );
	}

	/**
	 * Marks a transfer as paid with its expected amount.
	 *
	 * @param Donation $donation Donation awaiting the transfer (or abandoned).
	 * @return bool Whether the donation is paid now.
	 */
	public function mark_paid( Donation $donation ): bool {
		if ( ! self::can_mark_paid( $donation ) ) {
			return false;
		}
		$charged = $donation->charged_amount();
		$result  = $this->processor->process(
			new NormalizedEvent(
				gateway: $donation->gateway,
				event_id: 'manual:' . $donation->public_id,
				type: NormalizedEvent::PAYMENT_PAID,
				donation_public_id: $donation->public_id,
				amount: $charged->amount,
				currency: $charged->currency,
				mode: $donation->mode,
				payload_hash: hash( 'sha256', 'manual|' . $donation->public_id ),
			)
		);
		$paid    = PaymentProcessor::PROCESSED === $result;
		$this->audit->record(
			$paid ? 'donation.marked_paid' : 'donation.mark_paid_failed',
			'donation',
			$donation->public_id,
			array(
				'amount' => $charged->amount,
				'result' => $result,
			)
		);
		return $paid;
	}
}
