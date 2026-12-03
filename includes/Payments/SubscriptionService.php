<?php
/**
 * Cancelling monthly donations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Lock;
use DonateCZ\Core\Logger;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Cancels subscriptions on request of the donor (portal) or an
 * administrator, changes their amount, and stops them at the gateway when
 * they end for other reasons (spec 8.5). When a new monthly donation that
 * replaces an old one is paid, the old one is cancelled; a second paid
 * replacement of the same old donation is cancelled as a duplicate
 * (OPEN-QUESTIONS 75). A gateway that refuses such a cancellation is asked
 * again a few times; then the administrator is alerted (OPEN-QUESTIONS 76).
 * Every change is audited.
 */
final class SubscriptionService {

	public const REASON_DONOR = 'donor';
	public const REASON_ADMIN = 'admin';

	/**
	 * Ended because a new monthly donation took its place (another card or amount).
	 */
	public const REASON_REPLACED = 'replaced';

	/**
	 * Ended because the same replacement was paid twice; the first one stays.
	 */
	public const REASON_DUPLICATE = 'duplicate';

	public const ATTENTION_DUPLICATE     = 'duplicate';
	public const ATTENTION_CANCEL_FAILED = 'cancel_failed';

	public const AMOUNT_CHANGED   = 'changed';
	public const AMOUNT_UNCHANGED = 'unchanged';
	public const AMOUNT_NEEDS_NEW = 'needs_new';
	public const AMOUNT_FAILED    = 'failed';

	/**
	 * Constructor.
	 *
	 * @param GatewayRegistry         $gateways  Gateways.
	 * @param PaymentProcessor        $processor Owner of the subscription state machine.
	 * @param DonationStore           $store     Storage.
	 * @param AuditLog                $audit     Audit log.
	 * @param Logger                  $logger    Log.
	 * @param \Closure(string): ?Lock $locks     Lock per subscription (null = no locking, tests).
	 * @param \Closure(): int         $clock     Unix time.
	 * @param CancellationQueue|null  $queue     Retries of refused cancellations (null = none, tests).
	 */
	public function __construct(
		private GatewayRegistry $gateways,
		private PaymentProcessor $processor,
		private DonationStore $store,
		private AuditLog $audit,
		private Logger $logger,
		private \Closure $locks,
		private \Closure $clock,
		private ?CancellationQueue $queue = null,
	) {
	}

	/**
	 * Hooks: stop finished subscriptions at the gateway.
	 */
	public function register(): void {
		add_action( 'dcz_subscription_completed', array( $this, 'stop_at_gateway' ) );
		add_action( 'dcz_subscription_cancelled', array( $this, 'after_cancelled' ), 10, 2 );
		add_action( 'dcz_subscription_activated', array( $this, 'replace_previous' ), 10, 2 );
	}

	/**
	 * Changes the monthly amount of a running subscription from the next
	 * payment on. Returns AMOUNT_NEEDS_NEW when the gateway cannot change it
	 * in place (the caller starts a replacing monthly donation instead).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New monthly amount (validated by the caller).
	 * @param string       $actor        REASON_DONOR or REASON_ADMIN.
	 * @return string One of the AMOUNT_* constants.
	 */
	public function change_amount( Subscription $subscription, Money $amount, string $actor ): string {
		$lock = ( $this->locks )( 'subscription_' . $subscription->public_id );
		if ( null !== $lock && ! $lock->acquire() ) {
			return self::AMOUNT_FAILED;
		}
		try {
			$current = $this->store->find_subscription( $subscription->public_id );
			if ( null === $current || ! $current->status->is_running() || $amount->currency !== $current->amount->currency ) {
				return self::AMOUNT_FAILED;
			}
			if ( $amount->amount === $current->amount->amount ) {
				return self::AMOUNT_UNCHANGED;
			}
			$gateway = $this->gateways->get( $current->gateway );
			try {
				$changed = null === $gateway ? false : $gateway->change_subscription_amount( $current, $amount );
			} catch ( \Throwable $e ) {
				$changed = false;
			}
			if ( null === $changed ) {
				return self::AMOUNT_NEEDS_NEW;
			}
			if ( ! $changed ) {
				$this->logger->error( 'subscriptions', 'The gateway refused to change the monthly amount.', array( 'gateway' => $current->gateway ) );
				return self::AMOUNT_FAILED;
			}
			$previous        = $current->amount;
			$current->amount = $amount;
			$this->store->update_subscription( $current );
			$this->audit->record(
				'subscription.amount_changed',
				'subscription',
				$current->public_id,
				array(
					'from'  => $previous->amount,
					'to'    => $amount->amount,
					'actor' => $actor,
				)
			);
			/**
			 * Fires when the monthly amount was changed (from the next payment on).
			 *
			 * @param Subscription $subscription Subscription with the new amount.
			 * @param Money        $previous     Previous monthly amount.
			 */
			do_action( 'dcz_subscription_amount_changed', $current, $previous );
			return self::AMOUNT_CHANGED;
		} finally {
			$lock?->release();
		}
	}

	/**
	 * The first payment of a monthly donation started from the management
	 * page arrived. If another one started from the same old donation is
	 * already running, this one is a duplicate and is cancelled (the
	 * administrator is told). Otherwise the old one (same donor) is
	 * cancelled, at the gateway too.
	 *
	 * @param Subscription $subscription New subscription.
	 * @param Donation     $donation     Its first payment.
	 */
	public function replace_previous( Subscription $subscription, Donation $donation ): void {
		$origin = $donation->gateway_extra['restart_of'] ?? null;
		if ( ! is_string( $origin ) || '' === $origin || $origin === $subscription->public_id ) {
			return;
		}
		if ( $this->has_running_sibling( $subscription, $origin ) ) {
			$this->logger->warning( 'subscriptions', 'A replacement was paid twice; the second monthly donation is cancelled.', array( 'subscription' => $subscription->public_id ) );
			$this->end( $subscription, self::REASON_DUPLICATE );
			$this->attention( $subscription, self::ATTENTION_DUPLICATE );
			return;
		}
		$replaces = $donation->gateway_extra['replaces'] ?? null;
		$old      = is_string( $replaces ) && $replaces === $origin ? $this->store->find_subscription( $replaces ) : null;
		if ( null === $old || $old->donor_id !== $subscription->donor_id || $old->status->is_final() ) {
			return;
		}
		$this->end( $old, self::REASON_REPLACED );
	}

	/**
	 * Retries refused cancellations that are due (hourly cron). After the
	 * last retry the administrator is alerted once.
	 *
	 * @return int Cancellations that succeeded.
	 */
	public function retry_cancellations(): int {
		if ( null === $this->queue ) {
			return 0;
		}
		$now  = ( $this->clock )();
		$done = 0;
		foreach ( $this->queue->due( $now ) as $public_id => $entry ) {
			$subscription = $this->store->find_subscription( $public_id );
			if ( null === $subscription || $subscription->status->is_final() ) {
				$this->queue->remove( $public_id );
				continue;
			}
			if ( $this->cancel( $subscription, $entry['reason'] ) ) {
				$this->queue->remove( $public_id );
				++$done;
				continue;
			}
			if ( $this->queue->failed( $public_id, $now ) ) {
				$this->logger->error( 'subscriptions', 'The gateway still refuses to cancel a monthly donation. It needs the administrator.', array( 'subscription' => $public_id ) );
				$this->attention( $subscription, self::ATTENTION_CANCEL_FAILED );
			}
		}
		return $done;
	}

	/**
	 * Number of monthly donations whose cancellation needs the administrator.
	 */
	public function attention_count(): int {
		return null === $this->queue ? 0 : $this->queue->attention_count();
	}

	/**
	 * Whether a subscription needs the administrator (cancellation refused).
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function needs_attention( Subscription $subscription ): bool {
		return null !== $this->queue && $this->queue->needs_attention( $subscription->public_id ) && ! $subscription->status->is_final();
	}

	/**
	 * Ends a subscription the plugin must stop. If the gateway refuses, the
	 * cancellation is queued for retries. Plugin-charged subscriptions
	 * (GoPay) are always cancelled here, so nothing more is charged.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $reason       Reason.
	 */
	private function end( Subscription $subscription, string $reason ): void {
		if ( $this->cancel( $subscription, $reason ) ) {
			return;
		}
		$this->logger->error( 'subscriptions', 'The gateway refused to cancel a monthly donation; it will be retried.', array( 'subscription' => $subscription->public_id ) );
		$this->queue?->add( $subscription->public_id, $reason, ( $this->clock )() );
	}

	/**
	 * Whether another running monthly donation of the donor was started from
	 * the same old one.
	 *
	 * @param Subscription $subscription New subscription.
	 * @param string       $origin       Public ID of the old one.
	 */
	private function has_running_sibling( Subscription $subscription, string $origin ): bool {
		foreach ( $this->store->donor_subscriptions( $subscription->donor_id ) as $other ) {
			if ( $other->id === $subscription->id || ! $other->status->is_running() ) {
				continue;
			}
			foreach ( $this->store->subscription_donations( $other->id ) as $donation ) {
				if ( DonationType::RecurringInitial === $donation->type && ( $donation->gateway_extra['restart_of'] ?? null ) === $origin ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Alerts the administrator (e-mail, notice) and audits it.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $code         ATTENTION_* constant.
	 */
	private function attention( Subscription $subscription, string $code ): void {
		$this->audit->record( 'subscription.needs_attention', 'subscription', $subscription->public_id, array( 'code' => $code ) );
		/**
		 * Fires when a monthly donation needs the administrator: a duplicate
		 * was cancelled (its first payment may need a refund), or the gateway
		 * keeps refusing to cancel a replaced one.
		 *
		 * @param Subscription $subscription Subscription.
		 * @param string       $code         duplicate or cancel_failed.
		 */
		do_action( 'dcz_subscription_needs_attention', $subscription, $code );
	}

	/**
	 * Cancels a subscription. The gateway is asked first: if it refuses, a
	 * gateway-collected subscription stays active (the donor would still
	 * be charged), and false is returned.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $reason       REASON_DONOR, REASON_ADMIN or REASON_REPLACED.
	 */
	public function cancel( Subscription $subscription, string $reason ): bool {
		$lock = ( $this->locks )( 'subscription_' . $subscription->public_id );
		if ( null !== $lock && ! $lock->acquire() ) {
			return false;
		}
		try {
			$current = $this->store->find_subscription( $subscription->public_id );
			if ( null === $current || $current->status->is_final() ) {
				return null !== $current && SubscriptionStatus::Cancelled === $current->status;
			}

			$gateway = $this->gateways->get( $current->gateway );
			$stopped = null === $current->gateway_subscription_id || ( null !== $gateway && $gateway->cancel_subscription( $current ) );
			if ( ! $stopped && RenewalMode::GatewayNative === $current->mode_of_renewal ) {
				$this->logger->error( 'subscriptions', 'The gateway refused to cancel a subscription.', array( 'gateway' => $current->gateway ) );
				$this->audit->record( 'subscription.cancel_failed', 'subscription', $current->public_id, array( 'reason' => $reason ) );
				return false;
			}
			if ( ! $stopped ) {
				// The plugin charges these itself: no further charge happens once cancelled here.
				$this->logger->warning( 'subscriptions', 'The gateway did not confirm stopping the recurrence.', array( 'gateway' => $current->gateway ) );
			}

			$this->processor->subscriptions()->cancelled( $current, $reason, gmdate( 'Y-m-d H:i:s', ( $this->clock )() ) );
			$this->audit->record( 'subscription.cancelled', 'subscription', $current->public_id, array( 'reason' => $reason ) );
			$this->queue?->remove( $current->public_id );
			return true;
		} finally {
			$lock?->release();
		}
	}

	/**
	 * After the plugin itself ended a subscription (failed payments), the
	 * gateway is told to stop as well.
	 *
	 * @param Subscription       $subscription Subscription.
	 * @param SubscriptionStatus $previous     Previous state.
	 */
	public function after_cancelled( Subscription $subscription, SubscriptionStatus $previous ): void {
		unset( $previous );
		$this->queue?->remove( $subscription->public_id );
		if ( 'payment_failed' === $subscription->cancel_reason ) {
			$this->stop_at_gateway( $subscription );
		}
	}

	/**
	 * Stops collecting at the gateway (best effort, logged).
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function stop_at_gateway( Subscription $subscription ): void {
		$gateway = $this->gateways->get( $subscription->gateway );
		if ( null === $gateway || null === $subscription->gateway_subscription_id ) {
			return;
		}
		try {
			$ok = $gateway->cancel_subscription( $subscription );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		if ( ! $ok ) {
			$this->logger->error( 'subscriptions', 'Could not stop a finished subscription at the gateway.', array( 'gateway' => $subscription->gateway ) );
		}
	}
}
