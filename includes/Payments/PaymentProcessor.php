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
 * Subscription events and donations of a subscription are passed to
 * SubscriptionLifecycle inside the same idempotency and locking.
 *
 * TODO(donate-cz): receipts (M7).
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
	 * Subscription state machine.
	 *
	 * @var SubscriptionLifecycle
	 */
	private SubscriptionLifecycle $subscriptions;

	/**
	 * UTC datetime of the event being processed.
	 *
	 * @var string
	 */
	private string $now = '';

	/**
	 * Constructor.
	 *
	 * @param DonationStore                            $store  Storage.
	 * @param Logger                                   $logger Log.
	 * @param \Closure(): int                          $clock  Unix time.
	 * @param (\Closure(string): Lock)|null            $locks  Lock per donation (null = no locking, tests).
	 * @param (\Closure(): array{0: int, 1: int})|null $retry_policy Renewal attempts and days between them.
	 */
	public function __construct(
		private DonationStore $store,
		private Logger $logger,
		private \Closure $clock,
		?\Closure $locks = null,
		?\Closure $retry_policy = null,
	) {
		$this->locks         = $locks;
		$this->subscriptions = new SubscriptionLifecycle(
			$store,
			function ( Donation $donation, DonationStatus $previous ): void {
				$this->after_change( $donation, $previous );
			},
			$retry_policy
		);
	}

	/**
	 * Subscription state machine (used by the renewal scheduler and cancellations).
	 */
	public function subscriptions(): SubscriptionLifecycle {
		return $this->subscriptions;
	}

	/**
	 * Marks a donation whose payment could not even be started as failed
	 * (the gateway refused to create it). Runs the usual side effects.
	 *
	 * @param Donation $donation Pending donation.
	 */
	public function fail_unstarted( Donation $donation ): void {
		if ( ! $donation->status->is_open() ) {
			return;
		}
		$this->now              = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$previous               = $donation->status;
		$donation->status       = DonationStatus::Failed;
		$donation->failure_code = FailureReason::NOT_STARTED;
		$donation->updated_at   = $this->now;
		$this->store->update_donation( $donation );
		$this->after_change( $donation, $previous );
	}

	/**
	 * Marks a donation nobody paid as abandoned (spec 7.9), under the
	 * donation lock and only if it is still pending, so a payment that
	 * arrives at the same moment wins. Runs the usual side effects (an
	 * unpaid first monthly payment expires its subscription).
	 *
	 * @param string $public_id Donation public ID.
	 * @return bool Whether it was abandoned.
	 */
	public function abandon( string $public_id ): bool {
		$lock = null === $this->locks ? null : ( $this->locks )( 'donation_' . $public_id );
		if ( null !== $lock && ! $lock->acquire() ) {
			return false;
		}
		try {
			$donation = $this->store->find_donation( $public_id );
			if ( null === $donation || ! $donation->status->is_open() ) {
				return false;
			}
			$previous               = $donation->status;
			$this->now              = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
			$donation->status       = DonationStatus::Abandoned;
			$donation->failure_code = FailureReason::NOT_PAID_IN_TIME;
			$donation->updated_at   = $this->now;
			$this->store->update_donation( $donation );
			$this->after_change( $donation, $previous );
			return true;
		} finally {
			$lock?->release();
		}
	}

	/**
	 * Lock name of an event: the donation, else the subscription.
	 *
	 * @param NormalizedEvent $event Event.
	 */
	private static function lock_name( NormalizedEvent $event ): ?string {
		if ( null !== $event->donation_public_id ) {
			return 'donation_' . $event->donation_public_id;
		}
		if ( null !== $event->subscription_public_id ) {
			return 'subscription_' . $event->subscription_public_id;
		}
		if ( null !== $event->gateway_subscription_id ) {
			return 'subscription_' . md5( $event->gateway . '|' . $event->gateway_subscription_id );
		}
		return null === $event->gateway_payment_id ? null : 'payment_' . md5( $event->gateway . '|' . $event->gateway_payment_id );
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
		$now       = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$this->now = $now;

		if ( ! $this->store->record_event( $event->gateway, $event->event_id, $event->type, $event->payload_hash, $now ) ) {
			return self::DUPLICATE;
		}

		$name = self::lock_name( $event );
		$lock = null === $this->locks || null === $name ? null : ( $this->locks )( $name );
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
		if ( in_array( $event->type, array( NormalizedEvent::SUBSCRIPTION_ACTIVATED, NormalizedEvent::SUBSCRIPTION_RENEWED, NormalizedEvent::SUBSCRIPTION_PAYMENT_FAILED, NormalizedEvent::SUBSCRIPTION_CANCELLED ), true ) ) {
			[ $result, $reason, $this->donation_id ] = $this->subscriptions->apply_event( $event, $now );
			return array( $result, $reason );
		}

		$target = self::TARGETS[ $event->type ] ?? null;
		if ( null === $target && NormalizedEvent::PAYMENT_REFUNDED !== $event->type ) {
			return array( self::IGNORED, 'unsupported event type' );
		}

		$donation = null === $event->donation_public_id ? null : $this->store->find_donation( $event->donation_public_id );
		if ( null === $event->donation_public_id && null !== $event->gateway_payment_id ) {
			// Gateways that only know their own payment ID (e.g. refunds of subscription payments).
			$donation = $this->store->find_donation_by_gateway_payment( $event->gateway, $event->gateway_payment_id );
		}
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
		} else {
			// OPEN-QUESTIONS 117: code and cleaned message only.
			$donation->failure_code    = FailureReason::code( '' !== $event->failure_reason ? $event->failure_reason : $event->gateway . '_' . substr( $event->type, 8 ) );
			$donation->failure_message = FailureReason::message( $event->failure_message );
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
		if ( null !== $donation->subscription_id ) {
			$this->subscriptions->donation_changed( $donation, $previous, '' !== $this->now ? $this->now : gmdate( 'Y-m-d H:i:s', ( $this->clock )() ) );
		}
	}
}
