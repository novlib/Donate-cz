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
 * replaces an old one is paid, the old one is cancelled. Every change is
 * audited.
 */
final class SubscriptionService {

	public const REASON_DONOR = 'donor';
	public const REASON_ADMIN = 'admin';

	/**
	 * Ended because a new monthly donation took its place (another card or amount).
	 */
	public const REASON_REPLACED = 'replaced';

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
	 */
	public function __construct(
		private GatewayRegistry $gateways,
		private PaymentProcessor $processor,
		private DonationStore $store,
		private AuditLog $audit,
		private Logger $logger,
		private \Closure $locks,
		private \Closure $clock,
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
	 * The first payment of a replacing monthly donation arrived: the old one
	 * (same donor) is cancelled, at the gateway too.
	 *
	 * @param Subscription $subscription New subscription.
	 * @param Donation     $donation     Its first payment.
	 */
	public function replace_previous( Subscription $subscription, Donation $donation ): void {
		$replaces = $donation->gateway_extra['replaces'] ?? null;
		if ( ! is_string( $replaces ) || '' === $replaces || $replaces === $subscription->public_id ) {
			return;
		}
		$old = $this->store->find_subscription( $replaces );
		if ( null === $old || $old->donor_id !== $subscription->donor_id || $old->status->is_final() ) {
			return;
		}
		if ( ! $this->cancel( $old, self::REASON_REPLACED ) ) {
			$this->logger->error( 'subscriptions', 'A replaced monthly donation could not be cancelled. Cancel it in Donate CZ → Monthly donations.', array( 'subscription' => $old->public_id ) );
		}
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
