<?php
/**
 * Verified payment events kept during safe mode.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\OptionQueue;
use DonateCZ\Domain\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Safe mode queue for webhooks (spec 22.1, OPEN-QUESTIONS 27 and 48).
 *
 * While migrations are failing, the webhook endpoint still verifies every
 * notification with its gateway (signature or status query; neither needs
 * the plugin's tables) and stores the resulting events here instead of
 * processing them. Storing verified events, not raw requests, avoids
 * signatures that expire (Stripe accepts 5 minutes). Once safe mode is
 * over, the pending-payments task processes the queue; events that fail
 * stay and are tried again later, so no payment is lost. Duplicates are
 * harmless: PaymentProcessor ignores events it has already processed.
 */
final class WebhookQueue {

	public const OPTION = 'dcz_webhook_queue';

	public const MAX = 1000;

	/**
	 * Constructor.
	 *
	 * @param OptionQueue $queue Storage.
	 */
	public function __construct( private OptionQueue $queue ) {
	}

	/**
	 * Stores a verified event.
	 *
	 * @param NormalizedEvent $event Event.
	 * @param int             $now   Unix time.
	 * @return bool False when it could not be stored (the gateway should retry).
	 */
	public function push( NormalizedEvent $event, int $now ): bool {
		return $this->queue->push(
			array(
				'id'       => hash( 'sha256', $event->gateway . '|' . $event->event_id . '|' . $event->type . '|' . $event->payload_hash ),
				'event'    => self::to_array( $event ),
				'at'       => $now,
				'attempts' => 0,
				'next_at'  => 0,
			)
		);
	}

	/**
	 * Number of waiting events.
	 */
	public function count(): int {
		return $this->queue->count();
	}

	/**
	 * Processes due events in order of arrival.
	 *
	 * @param \Closure(NormalizedEvent): mixed $process Processes one event (throws on failure).
	 * @param int                              $now     Unix time.
	 * @param int                              $limit   Maximum events in one run.
	 * @return array{processed: int, failed: int}
	 */
	public function drain( \Closure $process, int $now, int $limit = 100 ): array {
		$counts = array(
			'processed' => 0,
			'failed'    => 0,
		);
		$this->queue->process(
			static function ( array $item ) use ( $process, $now, &$counts ): ?array {
				if ( (int) ( $item['next_at'] ?? 0 ) > $now ) {
					return $item;
				}
				$event = is_array( $item['event'] ?? null ) ? self::from_array( $item['event'] ) : null;
				if ( null === $event ) {
					// Unreadable entry (changed format): nothing to process.
					return null;
				}
				try {
					$process( $event );
					++$counts['processed'];
					return null;
				} catch ( \Throwable $e ) {
					unset( $e );
					++$counts['failed'];
					$attempts         = (int) ( $item['attempts'] ?? 0 ) + 1;
					$item['attempts'] = $attempts;
					$item['next_at']  = $now + min( 3600, 60 * 2 ** min( $attempts, 6 ) );
					return $item;
				}
			},
			$limit
		);
		return $counts;
	}

	/**
	 * Event as plain data.
	 *
	 * @param NormalizedEvent $event Event.
	 * @return array<string, mixed>
	 */
	public static function to_array( NormalizedEvent $event ): array {
		return array(
			'gateway'                 => $event->gateway,
			'event_id'                => $event->event_id,
			'type'                    => $event->type,
			'donation_public_id'      => $event->donation_public_id,
			'gateway_payment_id'      => $event->gateway_payment_id,
			'gateway_subscription_id' => $event->gateway_subscription_id,
			'amount'                  => $event->amount,
			'currency'                => $event->currency,
			'mode'                    => $event->mode?->value,
			'refunded_amount'         => $event->refunded_amount,
			'payload_hash'            => $event->payload_hash,
			'failure_reason'          => $event->failure_reason,
			'subscription_public_id'  => $event->subscription_public_id,
			'amount_approved'         => $event->amount_approved,
			'failure_message'         => $event->failure_message,
		);
	}

	/**
	 * Event from stored data.
	 *
	 * @param array<mixed> $data Data.
	 */
	public static function from_array( array $data ): ?NormalizedEvent {
		$str = static fn( string $key ): ?string => isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : null;
		$int = static fn( string $key ): ?int => isset( $data[ $key ] ) && is_int( $data[ $key ] ) ? $data[ $key ] : null;
		if ( null === $str( 'gateway' ) || null === $str( 'event_id' ) || ! in_array( $str( 'type' ), NormalizedEvent::types(), true ) ) {
			return null;
		}
		return new NormalizedEvent(
			(string) $str( 'gateway' ),
			(string) $str( 'event_id' ),
			(string) $str( 'type' ),
			$str( 'donation_public_id' ),
			$str( 'gateway_payment_id' ),
			$str( 'gateway_subscription_id' ),
			$int( 'amount' ),
			$str( 'currency' ),
			null === $str( 'mode' ) ? null : Mode::tryFrom( (string) $str( 'mode' ) ),
			$int( 'refunded_amount' ),
			(string) $str( 'payload_hash' ),
			(string) $str( 'failure_reason' ),
			$str( 'subscription_public_id' ),
			true === ( $data['amount_approved'] ?? false ),
			(string) $str( 'failure_message' )
		);
	}
}
