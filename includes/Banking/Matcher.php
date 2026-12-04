<?php
/**
 * Matches bank movements to donations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Core\Logger;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Repositories\BankTransactionStore;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * The matcher of spec 7.10: by variable symbol and exact amount only,
 * never by the payer's name.
 *
 * - matched: the symbol belongs to a transfer donation waiting for the
 *   money (or abandoned or failed: late transfers count) and the amount
 *   and currency agree. The donation is paid through the payment
 *   processor with an event keyed by the movement, so the usual e-mails,
 *   totals and subscription activation run once.
 * - amount_mismatch: the symbol agrees, the amount does not. Nothing is
 *   paid; the administrator is told (dcz_bank_amount_mismatch).
 * - unmatched: no symbol, an unknown symbol, a donation already paid or
 *   cancelled, or a running standing order (renewals come with the
 *   standing-order part of M6).
 */
final class Matcher {

	public const REASON_NO_SYMBOL      = 'no_symbol';
	public const REASON_UNKNOWN_SYMBOL = 'unknown_symbol';
	public const REASON_ALREADY_PAID   = 'already_paid';
	public const REASON_CANCELLED      = 'cancelled';
	public const REASON_STANDING_ORDER = 'standing_order';
	public const REASON_NOT_APPLIED    = 'not_applied';

	/**
	 * Constructor.
	 *
	 * @param DonationStore        $donations    Donations and subscriptions.
	 * @param BankTransactionStore $transactions Movements.
	 * @param PaymentProcessor     $processor    State changes.
	 * @param Logger               $logger       Log.
	 */
	public function __construct(
		private DonationStore $donations,
		private BankTransactionStore $transactions,
		private PaymentProcessor $processor,
		private Logger $logger,
	) {
	}

	/**
	 * Matches one stored movement and saves the result.
	 *
	 * @param BankTransaction $transaction Stored movement (status unmatched).
	 * @return string Resulting status.
	 */
	public function match( BankTransaction $transaction ): string {
		if ( BankTransaction::STATUS_UNMATCHED !== $transaction->status ) {
			return $transaction->status;
		}
		[ $status, $donation, $reason ] = $this->decide( $transaction );
		$transaction->status            = $status;
		$transaction->donation_id       = $donation?->id;
		$transaction->reason            = $reason;
		$this->transactions->update( $transaction );

		if ( BankTransaction::STATUS_AMOUNT_MISMATCH === $status && null !== $donation ) {
			$this->logger->warning(
				'bank',
				'Bank transfer with a different amount.',
				array(
					'donation' => $donation->public_id,
					'expected' => $donation->charged_amount()->amount,
					'received' => $transaction->amount,
				)
			);
			/**
			 * Fires when a movement has a donation's variable symbol but another amount.
			 *
			 * @param BankTransaction $transaction Movement.
			 * @param Donation        $donation    Donation.
			 */
			do_action( 'dcz_bank_amount_mismatch', $transaction, $donation );
		}
		return $status;
	}

	/**
	 * The decision.
	 *
	 * @param BankTransaction $transaction Movement.
	 * @return array{0: string, 1: Donation|null, 2: string}
	 */
	private function decide( BankTransaction $transaction ): array {
		if ( '' === $transaction->variable_symbol ) {
			return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_NO_SYMBOL );
		}
		$donation = $this->donations->find_donation_by_variable_symbol( $transaction->variable_symbol );
		if ( null === $donation ) {
			$subscription = $this->donations->find_subscription_by_variable_symbol( $transaction->variable_symbol );
			if ( null === $subscription ) {
				return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_UNKNOWN_SYMBOL );
			}
			if ( SubscriptionStatus::Pending !== $subscription->status ) {
				return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_STANDING_ORDER );
			}
			// The first payment of a new standing order.
			foreach ( $this->donations->subscription_donations( $subscription->id ) as $candidate ) {
				if ( DonationType::RecurringInitial === $candidate->type ) {
					$donation = $candidate;
					break;
				}
			}
			if ( null === $donation ) {
				return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_STANDING_ORDER );
			}
		}
		if ( TransferGateway::ID !== $donation->gateway ) {
			return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_UNKNOWN_SYMBOL );
		}
		if ( $donation->status->counts_as_income() || DonationStatus::Refunded === $donation->status ) {
			return array( BankTransaction::STATUS_UNMATCHED, $donation, self::REASON_ALREADY_PAID );
		}
		if ( ! $donation->status->can_transition_to( DonationStatus::Paid ) ) {
			return array( BankTransaction::STATUS_UNMATCHED, $donation, self::REASON_CANCELLED );
		}
		$charged = $donation->charged_amount();
		if ( $transaction->amount !== $charged->amount || strtoupper( $transaction->currency ) !== $charged->currency ) {
			return array( BankTransaction::STATUS_AMOUNT_MISMATCH, $donation, '' );
		}
		$result = $this->pay( $donation, $transaction );
		if ( PaymentProcessor::PROCESSED !== $result ) {
			return array( BankTransaction::STATUS_UNMATCHED, $donation, self::REASON_NOT_APPLIED );
		}
		return array( BankTransaction::STATUS_MATCHED, $donation, '' );
	}

	/**
	 * Pays a donation with a movement (also used when the administrator
	 * accepts a different amount).
	 *
	 * @param Donation        $donation    Donation.
	 * @param BankTransaction $transaction Movement.
	 * @param int|null        $amount      Amount to record, null = the movement's amount.
	 * @return string PaymentProcessor result.
	 */
	public function pay( Donation $donation, BankTransaction $transaction, ?int $amount = null ): string {
		return $this->processor->process(
			new NormalizedEvent(
				gateway: $donation->gateway,
				event_id: 'bank:' . substr( hash( 'sha256', $transaction->provider . '|' . $transaction->account . '|' . $transaction->external_id ), 0, 40 ),
				type: NormalizedEvent::PAYMENT_PAID,
				donation_public_id: $donation->public_id,
				amount: $amount ?? $transaction->amount,
				currency: strtoupper( $transaction->currency ),
				payload_hash: hash( 'sha256', $transaction->provider . '|' . $transaction->external_id . '|' . $transaction->amount ),
			)
		);
	}
}
