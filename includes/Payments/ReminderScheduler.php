<?php
/**
 * Monthly donations paid by hand from a reminder e-mail.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\Lock;
use DonateCZ\Core\Logger;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\MonthlySchedule;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * RenewalMode::Reminder (spec 8.3), for gateways without automatic monthly
 * payments (Pays, GP webpay, Fio): the plugin keeps the schedule. The
 * configured number of days before each payment date it stores a pending
 * instalment and e-mails the donor a signed link to pay it
 * (dcz_subscription_reminder). An instalment still unpaid when the next one
 * is due counts as missed (it is abandoned; a late payment is still
 * recorded); after the configured number of missed months in a row the
 * monthly donation ends with the usual e-mail.
 */
final class ReminderScheduler {

	/**
	 * Subscriptions looked at per run (no gateway calls, database only).
	 */
	public const BATCH = 200;

	/**
	 * Constructor.
	 *
	 * @param DonationStore                     $store     Storage.
	 * @param PaymentProcessor                  $processor State changes.
	 * @param Logger                            $logger    Log.
	 * @param \Closure(string): ?Lock           $locks     Lock per subscription.
	 * @param \Closure(): int                   $clock     Unix time.
	 * @param \Closure(): array{0: int, 1: int} $policy    Days before the date, missed months before ending.
	 */
	public function __construct(
		private DonationStore $store,
		private PaymentProcessor $processor,
		private Logger $logger,
		private \Closure $locks,
		private \Closure $clock,
		private \Closure $policy,
	) {
	}

	/**
	 * Days before the date and missed months allowed, clamped.
	 *
	 * @return array{0: int, 1: int}
	 */
	public function policy(): array {
		list( $days, $missed ) = ( $this->policy )();
		return array( max( 1, min( 14, $days ) ), max( 1, min( 6, $missed ) ) );
	}

	/**
	 * Sends the reminders that are due.
	 *
	 * @return int Reminders sent.
	 */
	public function run(): int {
		$time         = ( $this->clock )();
		list( $days ) = $this->policy();
		$horizon      = gmdate( 'Y-m-d H:i:s', $time + $days * 86400 );
		$sent         = 0;
		foreach ( $this->store->due_subscriptions( RenewalMode::Reminder, $horizon, self::BATCH ) as $due ) {
			$lock = ( $this->locks )( 'subscription_' . $due->public_id );
			if ( null !== $lock && ! $lock->acquire() ) {
				continue;
			}
			try {
				$sent += $this->remind( $due->public_id, $time ) ? 1 : 0;
			} catch ( \Throwable $e ) {
				$this->logger->error( 'subscriptions', 'A payment reminder could not be prepared.', array( 'error' => get_class( $e ) . ': ' . $e->getMessage() ) );
			} finally {
				$lock?->release();
			}
		}
		return $sent;
	}

	/**
	 * One subscription (inside its lock, re-read).
	 *
	 * @param string $public_id Subscription public ID.
	 * @param int    $time      Unix time.
	 */
	private function remind( string $public_id, int $time ): bool {
		list( $days, $missed_limit ) = $this->policy();
		$now                         = gmdate( 'Y-m-d H:i:s', $time );
		$subscription                = $this->store->find_subscription( $public_id );
		if ( null === $subscription || RenewalMode::Reminder !== $subscription->mode_of_renewal || ! $subscription->status->is_running() || null === $subscription->next_payment_at ) {
			return false;
		}
		$due = $subscription->next_payment_at;
		if ( $due > gmdate( 'Y-m-d H:i:s', $time + $days * 86400 ) ) {
			return false;
		}

		foreach ( $this->store->subscription_donations( $subscription->id ) as $donation ) {
			if ( ! self::is_open_reminder( $donation ) ) {
				continue;
			}
			// The reminder for this date went out already; it counts as missed
			// once the reminder for the following month is due.
			$next = MonthlySchedule::add_months( $due, $subscription->day_of_month );
			if ( $next > gmdate( 'Y-m-d H:i:s', $time + $days * 86400 ) ) {
				return false;
			}
			$this->processor->abandon( $donation->public_id );
			$subscription = $this->missed( $subscription, $next, $missed_limit, $now );
			if ( null === $subscription || null === $subscription->next_payment_at ) {
				return false;
			}
			$due = $subscription->next_payment_at;
			break;
		}

		$renewal                            = $this->processor->subscriptions()->new_renewal( $subscription, $now );
		$renewal->gateway_extra['due']      = $due;
		$renewal->gateway_extra['reminder'] = true;
		$renewal->id                        = $this->store->insert_donation( $renewal );

		/**
		 * Fires when a monthly donation paid by hand needs its next payment:
		 * the plugin e-mails the donor a link to pay $renewal.
		 *
		 * @param Subscription $subscription Subscription.
		 * @param Donation     $renewal      Pending instalment (gateway_extra['due'] is its date).
		 */
		do_action( 'dcz_subscription_reminder', $subscription, $renewal );
		return true;
	}

	/**
	 * Counts a missed month; ends the subscription after the limit.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $next         Date of the following payment.
	 * @param int          $limit        Missed months allowed.
	 * @param string       $now          UTC datetime.
	 * @return Subscription|null The subscription to remind again, null when it ended.
	 */
	private function missed( Subscription $subscription, string $next, int $limit, string $now ): ?Subscription {
		$fresh = $this->store->find_subscription( $subscription->public_id );
		if ( null === $fresh || ! $fresh->status->is_running() ) {
			return null;
		}
		if ( $fresh->next_payment_at !== $subscription->next_payment_at ) {
			// A late payment moved the schedule in the meantime.
			return $fresh;
		}
		++$fresh->failed_attempts;
		if ( $fresh->failed_attempts >= $limit ) {
			$this->processor->subscriptions()->cancelled( $fresh, 'payment_failed', $now );
			return null;
		}
		$fresh->status          = SubscriptionStatus::PastDue;
		$fresh->next_payment_at = $next;
		$this->store->update_subscription( $fresh );
		return $fresh;
	}

	/**
	 * Whether a donation is an unpaid reminder instalment.
	 *
	 * @param Donation $donation Donation.
	 */
	public static function is_open_reminder( Donation $donation ): bool {
		return DonationType::RecurringRenewal === $donation->type && DonationStatus::Pending === $donation->status && true === ( $donation->gateway_extra['reminder'] ?? false );
	}
}
