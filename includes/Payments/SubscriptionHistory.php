<?php
/**
 * History of subscription status changes.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

use DonateCZ\Core\AuditLog;
use DonateCZ\Domain\Subscription;
use DonateCZ\Repositories\DonationStore;

/**
 * Records every status change of a monthly donation (OPEN-QUESTIONS 118):
 * - in dcz_events (gateway "dcz", type "subscription.<status>"), which is
 *   never pruned, so churn can later be computed from the real history;
 * - in the audit log with the previous and the new status, readable for
 *   the administrator (pruned with the audit retention).
 */
final class SubscriptionHistory {

	public const GATEWAY = 'dcz';

	/**
	 * Constructor.
	 *
	 * @param DonationStore   $store Events.
	 * @param AuditLog        $audit Audit log.
	 * @param \Closure(): int $clock Unix time.
	 */
	public function __construct(
		private DonationStore $store,
		private AuditLog $audit,
		private \Closure $clock
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'dcz_subscription_status_changed', array( $this, 'record' ), 10, 2 );
	}

	/**
	 * Records one change.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $previous     Previous status ('' = created).
	 */
	public function record( Subscription $subscription, string $previous ): void {
		$now    = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$status = $subscription->status->value;
		$id     = self::event_id( $subscription->public_id, $status, $now );
		try {
			if ( $this->store->record_event( self::GATEWAY, $id, 'subscription.' . $status, hash( 'sha256', $previous . '>' . $status ), $now ) ) {
				$this->store->finish_event( self::GATEWAY, $id, 'processed', '' === $previous ? 'created' : 'from ' . $previous, $now );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- History must never break a payment.
		}
		$this->audit->record(
			'subscription.status_changed',
			'subscription',
			$subscription->public_id,
			array(
				'from' => $previous,
				'to'   => $status,
				'mode' => $subscription->mode->value,
			)
		);
	}

	/**
	 * Unique event ID of a change.
	 *
	 * @param string $public_id Subscription public ID.
	 * @param string $status    New status.
	 * @param string $now       UTC time.
	 */
	public static function event_id( string $public_id, string $status, string $now ): string {
		return substr( 'subscription:' . $public_id . ':' . $status . ':' . str_replace( array( '-', ' ', ':' ), '', $now ) . ':' . bin2hex( random_bytes( 4 ) ), 0, 191 );
	}
}
