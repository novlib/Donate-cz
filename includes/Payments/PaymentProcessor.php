<?php
/**
 * Applies verified gateway events to donations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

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
 * TODO(donate-cz): M3 extends this with refunds, subscription events,
 * receipts and e-mails.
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
	 * Constructor.
	 *
	 * @param DonationStore   $store  Storage.
	 * @param Logger          $logger Log.
	 * @param \Closure(): int $clock  Unix time.
	 */
	public function __construct(
		private DonationStore $store,
		private Logger $logger,
		private \Closure $clock,
	) {
	}

	/**
	 * Applies one event.
	 *
	 * @param NormalizedEvent $event Verified event.
	 * @return string One of the class constants.
	 */
	public function process( NormalizedEvent $event ): string {
		$now = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );

		if ( ! $this->store->record_event( $event->gateway, $event->event_id, $event->type, $event->payload_hash, $now ) ) {
			return self::DUPLICATE;
		}

		$result = $this->apply( $event, $now );
		$this->store->finish_event( $event->gateway, $event->event_id, $result[0], $result[1], $now );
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
		if ( null === $target ) {
			return array( self::IGNORED, 'unsupported event type' );
		}

		$donation = null === $event->donation_public_id ? null : $this->store->find_donation( $event->donation_public_id );
		if ( null === $donation ) {
			return array( self::ERROR, 'unknown donation' );
		}
		if ( $donation->gateway !== $event->gateway ) {
			return array( self::ERROR, 'gateway mismatch' );
		}
		if ( null !== $event->mode && $event->mode !== $donation->mode ) {
			return array( self::ERROR, 'mode mismatch' );
		}
		if ( null !== $donation->gateway_payment_id && null !== $event->gateway_payment_id && ! hash_equals( $donation->gateway_payment_id, $event->gateway_payment_id ) ) {
			return array( self::ERROR, 'payment id mismatch' );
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
