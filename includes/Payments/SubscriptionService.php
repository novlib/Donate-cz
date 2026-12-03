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
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Cancels subscriptions on request of the donor (portal) or an
 * administrator, and stops them at the gateway when they end for other
 * reasons (spec 8.5). Every cancellation is audited.
 */
final class SubscriptionService {

	public const REASON_DONOR = 'donor';
	public const REASON_ADMIN = 'admin';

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
	}

	/**
	 * Cancels a subscription. The gateway is asked first: if it refuses, a
	 * gateway-collected subscription stays active (the donor would still
	 * be charged), and false is returned.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $reason       REASON_DONOR or REASON_ADMIN.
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
