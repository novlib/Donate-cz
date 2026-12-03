<?php
/**
 * Charges merchant-initiated monthly payments.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\Lock;
use DonateCZ\Core\Logger;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Hourly job for subscriptions of RenewalMode::GatewayMerchantInitiated
 * (GoPay ON_DEMAND, later Comgate and ČSOB): when a payment is due, a
 * pending renewal donation is stored first and only then charged, so a
 * crash can never charge twice for the same month. The state of the charge
 * arrives as a verified notification or status query.
 */
final class RenewalScheduler {

	/**
	 * Subscriptions handled per run.
	 */
	public const BATCH = 25;

	/**
	 * A renewal still open after this many seconds is checked by a status
	 * query (the notification may have been lost). An open renewal always
	 * blocks a new charge, so a month is never charged twice.
	 */
	public const STATUS_CHECK_AFTER = 3600;

	/**
	 * Constructor.
	 *
	 * @param DonationStore           $store     Storage.
	 * @param GatewayRegistry         $gateways  Gateways.
	 * @param PaymentProcessor        $processor State changes.
	 * @param Logger                  $logger    Log.
	 * @param \Closure(string): ?Lock $locks     Lock per subscription.
	 * @param \Closure(): int         $clock     Unix time.
	 */
	public function __construct(
		private DonationStore $store,
		private GatewayRegistry $gateways,
		private PaymentProcessor $processor,
		private Logger $logger,
		private \Closure $locks,
		private \Closure $clock,
	) {
	}

	/**
	 * Charges all due subscriptions of this batch.
	 *
	 * @return int Charges started.
	 */
	public function run(): int {
		$time    = ( $this->clock )();
		$now     = gmdate( 'Y-m-d H:i:s', $time );
		$started = 0;
		foreach ( $this->store->due_subscriptions( RenewalMode::GatewayMerchantInitiated, $now, self::BATCH ) as $due ) {
			$lock = ( $this->locks )( 'subscription_' . $due->public_id );
			if ( null !== $lock && ! $lock->acquire() ) {
				continue;
			}
			try {
				$started += $this->charge( $due->public_id, $time ) ? 1 : 0;
			} catch ( \Throwable $e ) {
				$this->logger->error( 'subscriptions', 'Renewal could not be charged.', array( 'error' => get_class( $e ) . ': ' . $e->getMessage() ) );
			} finally {
				$lock?->release();
			}
		}
		return $started;
	}

	/**
	 * Charges one subscription (inside its lock, re-read from the database).
	 *
	 * @param string $public_id Subscription public ID.
	 * @param int    $time      Unix time.
	 */
	private function charge( string $public_id, int $time ): bool {
		$now          = gmdate( 'Y-m-d H:i:s', $time );
		$subscription = $this->store->find_subscription( $public_id );
		if ( null === $subscription || ! $subscription->status->is_running() || null === $subscription->next_payment_at || $subscription->next_payment_at > $now ) {
			return false;
		}
		$gateway = $this->gateways->get( $subscription->gateway );
		if ( null === $gateway || RenewalMode::GatewayMerchantInitiated !== $gateway->renewal_mode() ) {
			$this->logger->warning( 'subscriptions', 'The gateway of a due subscription is not available.', array( 'gateway' => $subscription->gateway ) );
			return false;
		}
		$due  = $subscription->next_payment_at;
		$last = true;
		foreach ( $this->store->subscription_donations( $subscription->id ) as $donation ) {
			if ( DonationType::RecurringRenewal !== $donation->type ) {
				continue;
			}
			if ( $donation->status->is_open() ) {
				// The previous charge has no result yet: ask the gateway, charge nothing.
				if ( $time - (int) strtotime( $donation->created_at . ' UTC' ) >= self::STATUS_CHECK_AFTER ) {
					if ( null !== $donation->gateway_payment_id ) {
						$this->processor->process( $gateway->fetch_status( $donation ) );
					} else {
						// The charge call was interrupted: only the gateway knows whether it ran.
						$this->logger->error( 'subscriptions', 'A monthly charge has no result and no gateway payment ID. Check the payment at the gateway, then mark the donation failed or paid.', array( 'donation' => $donation->public_id ) );
					}
				}
				return false;
			}
			// A retry pays the month the failed attempt was for (no month is skipped).
			if ( $last && ! $donation->status->counts_as_income() && is_string( $donation->gateway_extra['due'] ?? null ) ) {
				$due = $donation->gateway_extra['due'];
			}
			$last = false;
		}

		$renewal                       = $this->processor->subscriptions()->new_renewal( $subscription, $now );
		$renewal->gateway_extra['due'] = $due;
		$renewal->id                   = $this->store->insert_donation( $renewal );
		// Until the result arrives the subscription is not due again.
		$subscription->next_payment_at = gmdate( 'Y-m-d H:i:s', $time + 86400 );
		$this->store->update_subscription( $subscription );

		try {
			$result = $gateway->charge_renewal( $subscription, $renewal );
		} catch ( \Throwable $e ) {
			$result = PaymentResult::error( 'exception', get_class( $e ) );
		}
		if ( $result->is_error() ) {
			$this->logger->error(
				'subscriptions',
				'The gateway refused a renewal charge.',
				array(
					'gateway' => $subscription->gateway,
					'code'    => $result->error_code,
				)
			);
			$this->processor->fail_unstarted( $renewal );
			return false;
		}
		if ( null !== $result->gateway_payment_id ) {
			$fresh = $this->store->find_donation_by_id( $renewal->id );
			if ( null !== $fresh && null === $fresh->gateway_payment_id ) {
				$fresh->gateway_payment_id = $result->gateway_payment_id;
				$fresh->updated_at         = $now;
				$this->store->update_donation( $fresh );
			}
		}
		return true;
	}
}
