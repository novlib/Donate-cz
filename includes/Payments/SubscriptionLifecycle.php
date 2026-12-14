<?php
/**
 * State of monthly donations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\MonthlySchedule;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Moves subscriptions through their states (spec 8.1, 8.4). Used only by
 * PaymentProcessor, so it runs inside the event idempotency and locking.
 *
 * - The first payment (recurring_initial donation) activates the subscription.
 * - Every following payment is a new recurring_renewal donation, created
 *   from a verified SUBSCRIPTION_RENEWED event (gateway_native) or charged
 *   by the plugin (gateway_merchant_initiated, see RenewalScheduler).
 * - Failed payments move the subscription to past_due; the gateway retries
 *   for native subscriptions, the plugin retries merchant-initiated ones
 *   after the configured number of days and cancels after the configured
 *   number of attempts (defaults MAX_FAILED_ATTEMPTS and RETRY_DAYS).
 */
final class SubscriptionLifecycle {

	/**
	 * Default number of failed renewals after which a plugin-charged subscription is cancelled.
	 */
	public const MAX_FAILED_ATTEMPTS = 3;

	/**
	 * Default number of days between retries of a failed plugin-charged renewal.
	 */
	public const RETRY_DAYS = 3;

	/**
	 * Retry policy: attempts and days between them.
	 *
	 * @var \Closure(): array{0: int, 1: int}
	 */
	private \Closure $retry_policy;

	/**
	 * Constructor.
	 *
	 * @param DonationStore                            $store        Storage.
	 * @param \Closure(Donation, DonationStatus): void $after_change Donation side effects (hooks) of PaymentProcessor.
	 * @param (\Closure(): array{0: int, 1: int})|null $retry_policy Attempts and days between them (settings).
	 */
	public function __construct(
		private DonationStore $store,
		private \Closure $after_change,
		?\Closure $retry_policy = null,
	) {
		$this->retry_policy = $retry_policy ?? static fn(): array => array( self::MAX_FAILED_ATTEMPTS, self::RETRY_DAYS );
	}

	/**
	 * Attempts and days between them, clamped to sane values.
	 *
	 * @return array{0: int, 1: int}
	 */
	public function retry_policy(): array {
		list( $attempts, $days ) = ( $this->retry_policy )();
		return array( max( 1, min( 10, $attempts ) ), max( 1, min( 14, $days ) ) );
	}

	/**
	 * Applies a verified subscription event.
	 *
	 * @param NormalizedEvent $event Event of type SUBSCRIPTION_*.
	 * @param string          $now   UTC datetime.
	 * @return array{0: string, 1: string, 2: int|null} Result, reason and the donation touched.
	 */
	public function apply_event( NormalizedEvent $event, string $now ): array {
		$subscription = $this->find( $event );
		if ( null === $subscription ) {
			return array( PaymentProcessor::ERROR, 'unknown subscription', null );
		}
		if ( $subscription->gateway !== $event->gateway ) {
			return array( PaymentProcessor::ERROR, 'gateway mismatch', null );
		}
		if ( null !== $event->mode && $event->mode !== $subscription->mode ) {
			return array( PaymentProcessor::ERROR, 'mode mismatch', null );
		}
		if ( null !== $event->gateway_subscription_id && null !== $subscription->gateway_subscription_id && ! hash_equals( $subscription->gateway_subscription_id, $event->gateway_subscription_id ) ) {
			return array( PaymentProcessor::ERROR, 'subscription id mismatch', null );
		}

		$linked = false;
		if ( null === $subscription->gateway_subscription_id && null !== $event->gateway_subscription_id ) {
			$subscription->gateway_subscription_id = $event->gateway_subscription_id;
			$this->store->update_subscription( $subscription );
			$linked = true;
		}

		return match ( $event->type ) {
			NormalizedEvent::SUBSCRIPTION_ACTIVATED      => array( $linked ? PaymentProcessor::PROCESSED : PaymentProcessor::IGNORED, $linked ? '' : 'already linked', null ),
			NormalizedEvent::SUBSCRIPTION_RENEWED        => $this->renewed( $subscription, $event, $now ),
			NormalizedEvent::SUBSCRIPTION_PAYMENT_FAILED => $this->payment_failed( $subscription, $event ),
			NormalizedEvent::SUBSCRIPTION_CANCELLED      => $this->cancelled( $subscription, '' !== $event->failure_reason ? $event->failure_reason : 'gateway', $now ),
			default                                      => array( PaymentProcessor::IGNORED, 'unsupported event type', null ),
		};
	}

	/**
	 * Reacts to a state change of a donation that belongs to a subscription.
	 *
	 * @param Donation       $donation Donation after the change.
	 * @param DonationStatus $previous Previous state.
	 * @param string         $now      UTC datetime.
	 */
	public function donation_changed( Donation $donation, DonationStatus $previous, string $now ): void {
		$subscription = null === $donation->subscription_id ? null : $this->store->find_subscription_by_id( $donation->subscription_id );
		if ( null === $subscription || $subscription->status->is_final() ) {
			return;
		}

		if ( DonationStatus::Paid === $donation->status && $previous->is_open() ) {
			$this->payment_received( $subscription, $donation, $now );
			return;
		}
		if ( ! $previous->is_open() || $donation->status->is_open() || DonationStatus::Paid === $donation->status ) {
			return;
		}

		// The payment did not happen (failed, abandoned, cancelled).
		if ( DonationType::RecurringInitial === $donation->type && SubscriptionStatus::Pending === $subscription->status ) {
			$subscription->status = SubscriptionStatus::Expired;
			$this->store->update_subscription( $subscription );
			return;
		}
		// Reminder instalments are counted by the ReminderScheduler (a missed month, not a retry).
		if ( DonationType::RecurringRenewal === $donation->type && $subscription->status->is_running() && RenewalMode::Reminder !== $subscription->mode_of_renewal ) {
			$this->renewal_failed( $subscription, 'payment_failed', $now );
		}
	}

	/**
	 * Finds the subscription of an event.
	 *
	 * @param NormalizedEvent $event Event.
	 */
	private function find( NormalizedEvent $event ): ?Subscription {
		if ( null !== $event->subscription_public_id ) {
			return $this->store->find_subscription( $event->subscription_public_id );
		}
		return null === $event->gateway_subscription_id ? null : $this->store->find_subscription_by_gateway_id( $event->gateway, $event->gateway_subscription_id );
	}

	/**
	 * A payment of a native subscription was collected by the gateway.
	 *
	 * @param Subscription    $subscription Subscription.
	 * @param NormalizedEvent $event        Event.
	 * @param string          $now          UTC datetime.
	 * @return array{0: string, 1: string, 2: int|null}
	 */
	private function renewed( Subscription $subscription, NormalizedEvent $event, string $now ): array {
		// A bank standing order may bring another amount; an administrator then approves it.
		$approved = $event->amount_approved && RenewalMode::BankStandingOrder === $subscription->mode_of_renewal && null !== $event->amount && $event->amount > 0;
		if ( null === $event->amount || null === $event->currency || strtoupper( $event->currency ) !== $subscription->amount->currency || ( ! $approved && ! in_array( $event->amount, $this->accepted_amounts( $subscription ), true ) ) ) {
			return array( PaymentProcessor::ERROR, 'amount or currency mismatch', null );
		}
		if ( null === $event->gateway_payment_id || '' === $event->gateway_payment_id ) {
			return array( PaymentProcessor::ERROR, 'missing payment id', null );
		}
		$known = $this->store->find_donation_by_gateway_payment( $subscription->gateway, $event->gateway_payment_id );
		if ( null !== $known ) {
			return array( PaymentProcessor::IGNORED, 'payment already recorded', $known->id );
		}

		// The first collected payment pays the initial donation.
		foreach ( $this->store->subscription_donations( $subscription->id ) as $donation ) {
			if ( DonationType::RecurringInitial === $donation->type && $donation->status->is_open() ) {
				$previous = $donation->status;
				if ( null !== $donation->gateway_payment_id && $donation->gateway_payment_id !== $event->gateway_payment_id ) {
					$donation->gateway_extra['checkout_id'] = $donation->gateway_payment_id;
				}
				$donation->gateway_payment_id = $event->gateway_payment_id;
				$donation->status             = DonationStatus::Paid;
				$donation->paid_at            = $now;
				$donation->updated_at         = $now;
				$this->store->update_donation( $donation );
				( $this->after_change )( $donation, $previous );
				return array( PaymentProcessor::PROCESSED, '', $donation->id );
			}
		}

		$renewal                     = $this->new_renewal( $subscription, $now );
		$renewal->amount             = Money::of( $event->amount, $subscription->amount->currency );
		$renewal->gateway_payment_id = $event->gateway_payment_id;
		$renewal->status             = DonationStatus::Paid;
		$renewal->paid_at            = $now;
		$renewal->id                 = $this->store->insert_donation( $renewal );
		( $this->after_change )( $renewal, DonationStatus::Pending );
		return array( PaymentProcessor::PROCESSED, '', $renewal->id );
	}

	/**
	 * Amounts a gateway-collected payment may have: the current monthly
	 * amount and, after a change, the amount of the last paid instalment
	 * (the gateway may have prepared that payment before the change).
	 *
	 * @param Subscription $subscription Subscription.
	 * @return list<int>
	 */
	private function accepted_amounts( Subscription $subscription ): array {
		$amounts = array( $subscription->amount->amount );
		// Newest first.
		foreach ( $this->store->subscription_donations( $subscription->id ) as $donation ) {
			if ( $donation->status->counts_as_income() ) {
				$amounts[] = $donation->charged_amount()->amount;
				break;
			}
		}
		return $amounts;
	}

	/**
	 * A new renewal donation copied from the subscription and its first payment.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $now          UTC datetime.
	 */
	public function new_renewal( Subscription $subscription, string $now ): Donation {
		$initial = null;
		foreach ( $this->store->subscription_donations( $subscription->id ) as $donation ) {
			if ( DonationType::RecurringInitial === $donation->type ) {
				$initial = $donation;
			}
		}
		$renewal                  = new Donation( $subscription->amount );
		$renewal->public_id       = Uuid::v4();
		$renewal->campaign_id     = $subscription->campaign_id;
		$renewal->donor_id        = $subscription->donor_id;
		$renewal->subscription_id = $subscription->id;
		$renewal->type            = DonationType::RecurringRenewal;
		$renewal->status          = DonationStatus::Pending;
		$renewal->gateway         = $subscription->gateway;
		$renewal->gateway_method  = $subscription->gateway_method;
		$renewal->mode            = $subscription->mode;
		$renewal->created_at      = $now;
		if ( null !== $initial ) {
			$renewal->is_anonymous          = $initial->is_anonymous;
			$renewal->tax_receipt_requested = $initial->tax_receipt_requested;
			$renewal->dedication_type       = $initial->dedication_type;
			$renewal->dedication_name       = $initial->dedication_name;
			$renewal->form_fields           = $initial->form_fields;
			$renewal->locale                = $initial->locale;
		}
		return $renewal;
	}

	/**
	 * A collected payment moves the subscription forward.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $donation     Paid donation.
	 * @param string       $now          UTC datetime.
	 */
	private function payment_received( Subscription $subscription, Donation $donation, string $now ): void {
		$previous = $subscription->status;
		$next_due = $subscription->next_payment_at;
		$due      = is_string( $donation->gateway_extra['due'] ?? null ) ? $donation->gateway_extra['due'] : ( $donation->paid_at ?? $now );
		if ( SubscriptionStatus::Pending === $previous ) {
			$subscription->day_of_month = MonthlySchedule::day_of( $due );
		}
		$subscription->status          = SubscriptionStatus::Active;
		$subscription->failed_attempts = 0;
		++$subscription->installments_paid;
		$subscription->next_payment_at = MonthlySchedule::add_months( $due, $subscription->day_of_month );
		if ( RenewalMode::BankStandingOrder === $subscription->mode_of_renewal && SubscriptionStatus::Pending !== $previous && null !== $next_due ) {
			// A standing order payment covers one month, whenever it is matched
			// (a statement may bring several months at once). A late payment
			// covers the missed month, whose due date was already moved on.
			$subscription->next_payment_at = SubscriptionStatus::PastDue === $previous ? $next_due : MonthlySchedule::add_months( $next_due, $subscription->day_of_month );
		}
		if ( null !== $subscription->installments_total && $subscription->installments_paid >= $subscription->installments_total ) {
			$subscription->status          = SubscriptionStatus::Completed;
			$subscription->next_payment_at = null;
		}
		$this->store->update_subscription( $subscription );

		if ( SubscriptionStatus::Pending === $previous ) {
			/**
			 * Fires when the first payment of a monthly donation was received.
			 *
			 * @param Subscription $subscription Subscription.
			 * @param Donation     $donation     First payment.
			 */
			do_action( 'dcz_subscription_activated', $subscription, $donation );
		} else {
			/**
			 * Fires when a further monthly payment was received.
			 *
			 * @param Subscription $subscription Subscription (next_payment_at moved on).
			 * @param Donation     $donation     Paid renewal.
			 */
			do_action( 'dcz_subscription_renewed', $subscription, $donation );
		}
		if ( SubscriptionStatus::Completed === $subscription->status ) {
			/**
			 * Fires when the last agreed instalment was paid. The plugin then
			 * stops the subscription at the gateway.
			 *
			 * @param Subscription $subscription Subscription.
			 */
			do_action( 'dcz_subscription_completed', $subscription );
		}
	}

	/**
	 * The gateway reports a failed payment of a native subscription. The
	 * gateway retries on its own; the plugin only records it and informs.
	 *
	 * @param Subscription    $subscription Subscription.
	 * @param NormalizedEvent $event        Event.
	 * @return array{0: string, 1: string, 2: int|null}
	 */
	private function payment_failed( Subscription $subscription, NormalizedEvent $event ): array {
		if ( ! $subscription->status->is_running() ) {
			return array( PaymentProcessor::IGNORED, 'subscription not running', null );
		}
		$previous = $subscription->status;
		++$subscription->failed_attempts;
		$subscription->status = SubscriptionStatus::PastDue;
		$this->store->update_subscription( $subscription );
		$this->announce_failure( $subscription, '' !== $event->failure_reason ? $event->failure_reason : 'payment_failed', SubscriptionStatus::Active === $previous );
		return array( PaymentProcessor::PROCESSED, '', null );
	}

	/**
	 * A renewal charged by the plugin failed: retry later or give up.
	 *
	 * @param Subscription $subscription Running subscription.
	 * @param string       $reason       Machine reason.
	 * @param string       $now          UTC datetime.
	 */
	public function renewal_failed( Subscription $subscription, string $reason, string $now ): void {
		$previous = $subscription->status;
		++$subscription->failed_attempts;
		list( $attempts, $days ) = $this->retry_policy();
		if ( $subscription->failed_attempts >= $attempts ) {
			$this->cancelled( $subscription, 'payment_failed', $now );
			return;
		}
		$subscription->status          = SubscriptionStatus::PastDue;
		$subscription->next_payment_at = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now . ' UTC' ) + $days * 86400 );
		$this->store->update_subscription( $subscription );
		$this->announce_failure( $subscription, $reason, SubscriptionStatus::Active === $previous );
	}

	/**
	 * Ends a subscription.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $reason       Machine reason (gateway, donor, admin, payment_failed).
	 * @param string       $now          UTC datetime.
	 * @return array{0: string, 1: string, 2: int|null}
	 */
	public function cancelled( Subscription $subscription, string $reason, string $now ): array {
		if ( $subscription->status->is_final() ) {
			return array( PaymentProcessor::IGNORED, 'already ended', null );
		}
		$previous                      = $subscription->status;
		$subscription->status          = SubscriptionStatus::Cancelled;
		$subscription->cancelled_at    = $now;
		$subscription->cancel_reason   = substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( $reason ) ) ?? '', 0, 64 );
		$subscription->next_payment_at = null;
		$this->store->update_subscription( $subscription );
		/**
		 * Fires when a monthly donation ended (cancelled by the donor, an
		 * administrator, the gateway, or after failed payments).
		 *
		 * @param Subscription       $subscription Subscription.
		 * @param SubscriptionStatus $previous     Previous state.
		 */
		do_action( 'dcz_subscription_cancelled', $subscription, $previous );
		return array( PaymentProcessor::PROCESSED, '', null );
	}

	/**
	 * Fires the dunning hook (e-mails to the donor and the administrator).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $reason       Machine reason.
	 * @param bool         $first        First failure in a row.
	 */
	private function announce_failure( Subscription $subscription, string $reason, bool $first ): void {
		/**
		 * Fires after every failed monthly payment (the subscription is now
		 * past_due; $subscription->failed_attempts counts the failures in a row).
		 *
		 * @param Subscription $subscription Subscription.
		 * @param string       $reason       Machine reason.
		 * @param bool         $first        Whether this is the first failure in a row.
		 */
		do_action( 'dcz_subscription_payment_failed', $subscription, $reason, $first );
	}
}
