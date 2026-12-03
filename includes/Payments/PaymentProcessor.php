<?php
/**
 * Applies verified gateway events to donations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\Lock;
use DonateCZ\Core\Logger;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * The only place where a donation's payment state changes (spec 2.5, 23.3).
 *
 * Input is a NormalizedEvent from a verified notification or an active
 * status query. The processor is idempotent (dcz_events), checks amount,
 * currency, gateway and mode against the database and moves the donation
 * only through allowed state transitions.
 *
 * Each donation is locked while an event is applied, so simultaneous
 * notifications (webhook + return + cron) cannot both act on stale data.
 *
 * TODO(donate-cz): subscription events (M4) and receipts (M7).
 */
final class PaymentProcessor {

	public const PROCESSED = 'processed';
	public const DUPLICATE = 'duplicate';
	public const IGNORED   = 'ignored';
	public const ERROR     = 'error';

	private const TARGETS = array(
		NormalizedEvent::PAYMENT_PAID      => DonationStatus::Paid,
		NormalizedEvent::PAYMENT_FAILED    => DonationStatus::Failed,
		NormalizedEvent::PAYMENT_CANCELLED => DonationStatus::Cancelled,
		NormalizedEvent::PAYMENT_EXPIRED   => DonationStatus::Abandoned,
	);

	/**
	 * Donation the current event belongs to (stored with the event).
	 *
	 * @var int|null
	 */
	private ?int $donation_id = null;

	/**
	 * Lock factory.
	 *
	 * @var (\Closure(string): Lock)|null
	 */
	private ?\Closure $locks;

	/**
	 * Constructor.
	 *
	 * @param DonationStore                 $store  Storage.
	 * @param Logger                        $logger Log.
	 * @param \Closure(): int               $clock  Unix time.
	 * @param (\Closure(string): Lock)|null $locks  Lock per donation (null = no locking, tests).
	 */
	public function __construct(
		private DonationStore $store,
		private Logger $logger,
		private \Closure $clock,
		?\Closure $locks = null,
	) {
		$this->locks = $locks;
	}

	/**
	 * Applies one event.
	 *
	 * @param NormalizedEvent $event Verified event.
	 * @return string One of the class constants.
	 * @throws \RuntimeException When another request holds the donation; the event is forgotten so the gateway retry is processed.
	 * @throws \Throwable Any storage error, after forgetting the event.
	 */
	public function process( NormalizedEvent $event ): string {
		$now = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );

		if ( ! $this->store->record_event( $event->gateway, $event->event_id, $event->type, $event->payload_hash, $now ) ) {
			return self::DUPLICATE;
		}

		$lock = null === $this->locks || null === $event->donation_public_id ? null : ( $this->locks )( 'donation_' . $event->donation_public_id );
		if ( null !== $lock && ! $lock->acquire() ) {
			// Another request works on this donation: let the gateway retry later.
			$this->store->forget_event( $event->gateway, $event->event_id );
			throw new \RuntimeException( 'The donation is locked by another request.' );
		}
		$this->donation_id = null;
		try {
			$result = $this->apply( $event, $now );
		} catch ( \Throwable $e ) {
			// A temporary failure (database, lock) must not swallow the event: the redelivery is processed again.
			$this->store->forget_event( $event->gateway, $event->event_id );
			throw $e;
		} finally {
			$lock?->release();
		}
		$this->store->finish_event( $event->gateway, $event->event_id, $result[0], $result[1], $now, $this->donation_id );
		if ( self::ERROR === $result[0] ) {
			$this->logger->warning( 'payments', 'Gateway event rejected: ' . $result[1], array( 'gateway' => $event->gateway ) );
		}
		return $result[0];
	}

	/**
	 * Checks and applies the event.
	 *
	 * @param NormalizedEvent $event Event.
	 * @param string          $now   UTC datetime.
	 * @return array{0: string, 1: string} Result and reason.
	 */
	private function apply( NormalizedEvent $event, string $now ): array {
		$target = self::TARGETS[ $event->type ] ?? null;
		if ( null === $target && NormalizedEvent::PAYMENT_REFUNDED !== $event->type ) {
			return array( self::IGNORED, 'unsupported event type' );
		}

		$donation = null === $event->donation_public_id ? null : $this->store->find_donation( $event->donation_public_id );
		if ( null === $donation ) {
			return array( self::ERROR, 'unknown donation' );
		}
		$this->donation_id = $donation->id;
		if ( $donation->gateway !== $event->gateway ) {
			return array( self::ERROR, 'gateway mismatch' );
		}
		if ( null !== $event->mode && $event->mode !== $donation->mode ) {
			return array( self::ERROR, 'mode mismatch' );
		}
		if ( null !== $donation->gateway_payment_id && null !== $event->gateway_payment_id && ! hash_equals( $donation->gateway_payment_id, $event->gateway_payment_id ) ) {
			return array( self::ERROR, 'payment id mismatch' );
		}
		if ( null === $target ) {
			return $this->apply_refund( $donation, $event, $now );
		}
		if ( DonationStatus::Paid === $target ) {
			$charged = $donation->charged_amount();
			if ( null === $event->amount || $event->amount !== $charged->amount || null === $event->currency || strtoupper( $event->currency ) !== $charged->currency ) {
				return array( self::ERROR, 'amount or currency mismatch' );
			}
		}

		if ( $donation->status === $target ) {
			return array( self::IGNORED, 'already in this state' );
		}
		if ( ! $donation->status->can_transition_to( $target ) ) {
			return array( self::IGNORED, 'transition not allowed from ' . $donation->status->value );
		}

		$previous             = $donation->status;
		$donation->status     = $target;
		$donation->updated_at = $now;
		if ( DonationStatus::Paid === $target ) {
			$donation->paid_at = $now;
		}
		if ( null === $donation->gateway_payment_id && null !== $event->gateway_payment_id ) {
			$donation->gateway_payment_id = $event->gateway_payment_id;
		}
		$this->store->update_donation( $donation );
		$this->after_change( $donation, $previous );

		return array( self::PROCESSED, '' );
	}

	/**
	 * Applies a refund. Gateways report the total refunded so far, which
	 * makes repeated notifications harmless.
	 *
	 * @param Donation        $donation Donation.
	 * @param NormalizedEvent $event    Refund event.
	 * @param string          $now      UTC datetime.
	 * @return array{0: string, 1: string} Result and reason.
	 */
	private function apply_refund( Donation $donation, NormalizedEvent $event, string $now ): array {
		$charged = $donation->charged_amount();
		if ( null === $event->refunded_amount || $event->refunded_amount <= 0 ) {
			return array( self::ERROR, 'missing refund amount' );
		}
		if ( null !== $event->currency && strtoupper( $event->currency ) !== $charged->currency ) {
			return array( self::ERROR, 'amount or currency mismatch' );
		}
		if ( $event->refunded_amount > $charged->amount ) {
			return array( self::ERROR, 'refund exceeds the paid amount' );
		}
		if ( ! in_array( $donation->status, array( DonationStatus::Paid, DonationStatus::PartiallyRefunded ), true ) ) {
			return array( self::IGNORED, 'not paid' );
		}
		if ( $event->refunded_amount <= $donation->refunded_amount ) {
			return array( self::IGNORED, 'refund already recorded' );
		}

		$previous                  = $donation->status;
		$delta                     = $event->refunded_amount - $donation->refunded_amount;
		$donation->refunded_amount = $event->refunded_amount;
		$donation->refunded_at     = $now;
		$donation->updated_at      = $now;
		$donation->status          = $event->refunded_amount >= $charged->amount ? DonationStatus::Refunded : DonationStatus::PartiallyRefunded;
		$this->store->update_donation( $donation );

		if ( $previous !== $donation->status ) {
			$this->after_change( $donation, $previous );
		}
		/**
		 * Fires after (part of) a donation was refunded.
		 *
		 * @param Donation $donation Donation.
		 * @param int      $amount   Newly refunded amount in haléře.
		 */
		do_action( 'dcz_donation_refunded', $donation, $delta );

		return array( self::PROCESSED, '' );
	}

	/**
	 * Side effects after a state change.
	 *
	 * @param Donation       $donation Donation.
	 * @param DonationStatus $previous Previous state.
	 */
	private function after_change( Donation $donation, DonationStatus $previous ): void {
		/**
		 * Fires after a donation changed its state.
		 *
		 * @param Donation       $donation Donation.
		 * @param DonationStatus $previous Previous state.
		 */
		do_action( 'dcz_donation_status_changed', $donation, $previous );
		if ( DonationStatus::Paid === $donation->status ) {
			/**
			 * Fires when a donation was paid.
			 *
			 * @param Donation $donation Donation.
			 */
			do_action( 'dcz_donation_paid', $donation );
		}
	}
}
