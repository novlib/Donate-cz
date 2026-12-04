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
use DonateCZ\Domain\Subscription;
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
 *   and currency agree; or to a bank standing order and the amount is
 *   its monthly amount. Payments go through the payment processor with
 *   an event keyed by the movement, so e-mails, totals and the
 *   subscription state change once.
 * - A standing order payment is a new instalment (recurring_renewal); a
 *   payment for an ended standing order is still recorded on it and the
 *   administrator is told (owner decision 4. 12. 2026, point 4).
 * - amount_mismatch: the symbol agrees, the amount does not. Nothing is
 *   paid until the administrator accepts it (Reconciliation).
 * - unmatched: no symbol, an unknown symbol, or a donation already paid
 *   or cancelled.
 */
final class Matcher {

	public const REASON_NO_SYMBOL      = 'no_symbol';
	public const REASON_UNKNOWN_SYMBOL = 'unknown_symbol';
	public const REASON_ALREADY_PAID   = 'already_paid';
	public const REASON_CANCELLED      = 'cancelled';
	public const REASON_STANDING_ORDER = 'standing_order';
	public const REASON_NOT_APPLIED    = 'not_applied';
	public const REASON_ENDED          = 'ended_standing_order';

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
		[ $status, $donation, $reason, $subscription ] = $this->decide( $transaction );
		$transaction->status                           = $status;
		$transaction->donation_id                      = $donation?->id;
		$transaction->subscription_id                  = $subscription?->id;
		$transaction->reason                           = $reason;
		$this->transactions->update( $transaction );

		if ( BankTransaction::STATUS_AMOUNT_MISMATCH === $status && ( null !== $donation || null !== $subscription ) ) {
			$this->logger->warning(
				'bank',
				'Bank transfer with a different amount.',
				array(
					'donation'     => $donation?->public_id,
					'subscription' => $subscription?->public_id,
					'expected'     => null !== $donation ? $donation->charged_amount()->amount : $subscription->amount->amount,
					'received'     => $transaction->amount,
				)
			);
			if ( null !== $donation ) {
				/**
				 * Fires when a movement has a donation's variable symbol but another amount.
				 *
				 * @param BankTransaction $transaction Movement.
				 * @param Donation        $donation    Donation.
				 */
				do_action( 'dcz_bank_amount_mismatch', $transaction, $donation );
			} elseif ( null !== $subscription ) {
				/**
				 * Fires when a standing order payment has another amount than the monthly donation.
				 *
				 * @param BankTransaction $transaction  Movement.
				 * @param Subscription    $subscription Monthly donation.
				 */
				do_action( 'dcz_bank_standing_order_mismatch', $transaction, $subscription );
			}
		}
		if ( BankTransaction::STATUS_MATCHED === $status && self::REASON_ENDED === $reason && null !== $subscription && null !== $donation ) {
			$this->late( $transaction, $subscription, $donation );
		}
		return $status;
	}

	/**
	 * The decision.
	 *
	 * @param BankTransaction $transaction Movement.
	 * @return array{0: string, 1: Donation|null, 2: string, 3: Subscription|null}
	 */
	private function decide( BankTransaction $transaction ): array {
		if ( '' === $transaction->variable_symbol ) {
			return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_NO_SYMBOL, null );
		}
		$donation = $this->donations->find_donation_by_variable_symbol( $transaction->variable_symbol );
		if ( null === $donation ) {
			$subscription = $this->donations->find_subscription_by_variable_symbol( $transaction->variable_symbol );
			if ( null === $subscription || TransferGateway::ID !== $subscription->gateway ) {
				return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_UNKNOWN_SYMBOL, null );
			}
			if ( SubscriptionStatus::Pending !== $subscription->status ) {
				return $this->standing_order( $transaction, $subscription );
			}
			// The first payment of a new standing order.
			foreach ( $this->donations->subscription_donations( $subscription->id ) as $candidate ) {
				if ( DonationType::RecurringInitial === $candidate->type ) {
					$donation = $candidate;
					break;
				}
			}
			if ( null === $donation ) {
				return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_STANDING_ORDER, $subscription );
			}
		}
		if ( TransferGateway::ID !== $donation->gateway ) {
			return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_UNKNOWN_SYMBOL, null );
		}
		if ( $donation->status->counts_as_income() || DonationStatus::Refunded === $donation->status ) {
			return array( BankTransaction::STATUS_UNMATCHED, $donation, self::REASON_ALREADY_PAID, null );
		}
		if ( ! $donation->status->can_transition_to( DonationStatus::Paid ) ) {
			return array( BankTransaction::STATUS_UNMATCHED, $donation, self::REASON_CANCELLED, null );
		}
		$charged = $donation->charged_amount();
		if ( $transaction->amount !== $charged->amount || strtoupper( $transaction->currency ) !== $charged->currency ) {
			return array( BankTransaction::STATUS_AMOUNT_MISMATCH, $donation, '', null );
		}
		$result = $this->pay( $donation, $transaction );
		if ( PaymentProcessor::PROCESSED !== $result ) {
			return array( BankTransaction::STATUS_UNMATCHED, $donation, self::REASON_NOT_APPLIED, null );
		}
		return array( BankTransaction::STATUS_MATCHED, $donation, '', null );
	}

	/**
	 * A payment of a standing order that already started (or ended).
	 *
	 * @param BankTransaction $transaction  Movement.
	 * @param Subscription    $subscription Bank standing order.
	 * @return array{0: string, 1: Donation|null, 2: string, 3: Subscription|null}
	 */
	private function standing_order( BankTransaction $transaction, Subscription $subscription ): array {
		if ( $transaction->amount !== $subscription->amount->amount || strtoupper( $transaction->currency ) !== $subscription->amount->currency ) {
			return array( BankTransaction::STATUS_AMOUNT_MISMATCH, null, '', $subscription );
		}
		$renewal = $this->renew( $subscription, $transaction, false );
		if ( null === $renewal ) {
			return array( BankTransaction::STATUS_UNMATCHED, null, self::REASON_NOT_APPLIED, $subscription );
		}
		return array( BankTransaction::STATUS_MATCHED, $renewal, $subscription->status->is_running() ? '' : self::REASON_ENDED, $subscription );
	}

	/**
	 * Pays a donation with a movement (also used when the administrator
	 * accepts a different amount, after changing the donation's amount).
	 *
	 * @param Donation        $donation    Donation.
	 * @param BankTransaction $transaction Movement.
	 * @return string PaymentProcessor result.
	 */
	public function pay( Donation $donation, BankTransaction $transaction ): string {
		return $this->submit(
			new NormalizedEvent(
				gateway: $donation->gateway,
				event_id: self::event_id( $transaction ),
				type: NormalizedEvent::PAYMENT_PAID,
				donation_public_id: $donation->public_id,
				amount: $transaction->amount,
				currency: strtoupper( $transaction->currency ),
				payload_hash: self::payload_hash( $transaction ),
			)
		);
	}

	/**
	 * Records a standing order instalment paid by a movement.
	 *
	 * @param Subscription    $subscription Bank standing order.
	 * @param BankTransaction $transaction  Movement.
	 * @param bool            $approved     The administrator accepted another amount.
	 * @return Donation|null The paid instalment.
	 */
	public function renew( Subscription $subscription, BankTransaction $transaction, bool $approved ): ?Donation {
		$payment = self::event_id( $transaction );
		$result  = $this->submit(
			new NormalizedEvent(
				gateway: $subscription->gateway,
				event_id: $payment,
				type: NormalizedEvent::SUBSCRIPTION_RENEWED,
				gateway_payment_id: $payment,
				amount: $transaction->amount,
				currency: strtoupper( $transaction->currency ),
				payload_hash: self::payload_hash( $transaction ),
				subscription_public_id: $subscription->public_id,
				amount_approved: $approved,
			)
		);
		if ( PaymentProcessor::PROCESSED !== $result ) {
			return null;
		}
		return $this->donations->find_donation_by_gateway_payment( $subscription->gateway, $payment );
	}

	/**
	 * Hands an event to the processor. The movement is the idempotency key,
	 * so it can pay at most once; an attempt that did not pay (rejected or
	 * ignored) is forgotten, so the administrator can still resolve the
	 * movement later.
	 *
	 * @param NormalizedEvent $event Event.
	 * @return string PaymentProcessor result.
	 */
	private function submit( NormalizedEvent $event ): string {
		$result = $this->processor->process( $event );
		if ( PaymentProcessor::ERROR === $result || PaymentProcessor::IGNORED === $result ) {
			$this->donations->forget_event( $event->gateway, $event->event_id );
		}
		return $result;
	}

	/**
	 * Tells the administrator about a payment for an ended standing order.
	 *
	 * @param BankTransaction $transaction  Movement.
	 * @param Subscription    $subscription Ended standing order.
	 * @param Donation        $donation     Recorded instalment.
	 */
	public function late( BankTransaction $transaction, Subscription $subscription, Donation $donation ): void {
		$this->logger->warning(
			'bank',
			'A standing order payment arrived for an ended monthly donation.',
			array(
				'subscription' => $subscription->public_id,
				'donation'     => $donation->public_id,
			)
		);
		/**
		 * Fires when money of a standing order arrives after the monthly
		 * donation ended (the donor did not cancel the order in the bank).
		 *
		 * @param BankTransaction $transaction  Movement.
		 * @param Subscription    $subscription Ended monthly donation.
		 * @param Donation        $donation     The recorded payment.
		 */
		do_action( 'dcz_bank_late_standing_order', $transaction, $subscription, $donation );
	}

	/**
	 * Idempotency key of a movement (also its payment ID for instalments).
	 *
	 * @param BankTransaction $transaction Movement.
	 */
	public static function event_id( BankTransaction $transaction ): string {
		return 'bank:' . substr( hash( 'sha256', $transaction->provider . '|' . $transaction->account . '|' . $transaction->external_id ), 0, 40 );
	}

	/**
	 * Audit hash of a movement.
	 *
	 * @param BankTransaction $transaction Movement.
	 */
	private static function payload_hash( BankTransaction $transaction ): string {
		return hash( 'sha256', $transaction->provider . '|' . $transaction->external_id . '|' . $transaction->amount );
	}
}
