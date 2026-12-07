<?php
/**
 * In-memory DonationStore.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Repositories\WpdbDonationStore;

/**
 * Keeps donors, donations and events in arrays.
 */
final class MemoryDonationStore implements DonationStore {

	/** @var array<int, array<string, string>> */
	public array $donors = array();

	/** @var array<int, array<string, int|string|null>> Rows by ID. */
	public array $donations = array();

	/** @var array<int, array<string, int|string|null>> Subscription rows by ID. */
	public array $subscriptions = array();

	/** @var array<string, array{type: string, status: string, error: string, donation_id: int|null, received_at: string}> */
	public array $events = array();

	public function find_or_create_donor( array $donor, string $now ): int {
		foreach ( $this->donors as $id => $row ) {
			if ( ( $donor['email'] ?? '' ) === $row['email'] && 'active' === ( $row['status'] ?? 'active' ) ) {
				foreach ( $donor as $key => $value ) {
					if ( '' === ( $row[ $key ] ?? '' ) && '' !== $value ) {
						$this->donors[ $id ][ $key ] = $value;
					}
				}
				return $id;
			}
		}
		$id                  = count( $this->donors ) + 1;
		$this->donors[ $id ] = $donor;
		return $id;
	}

	public function insert_donation( Donation $donation ): int {
		$id                     = count( $this->donations ) + 1;
		$this->donations[ $id ] = array( 'id' => $id ) + $donation->to_row();
		return $id;
	}

	public function update_donation( Donation $donation ): void {
		$this->donations[ $donation->id ] = array( 'id' => $donation->id ) + $donation->to_row();
	}

	public function find_donation( string $public_id ): ?Donation {
		foreach ( $this->donations as $row ) {
			if ( $row['public_id'] === $public_id ) {
				return Donation::from_row( $row );
			}
		}
		return null;
	}

	public function record_event( string $gateway, string $event_id, string $type, string $payload_hash, string $now ): bool {
		$key = $gateway . '|' . $event_id;
		if ( isset( $this->events[ $key ] ) ) {
			return false;
		}
		$this->events[ $key ] = array(
			'type'        => $type,
			'status'      => 'received',
			'error'       => '',
			'donation_id' => null,
			'received_at' => $now,
		);
		return true;
	}

	public function finish_event( string $gateway, string $event_id, string $status, string $error, string $now, ?int $donation_id = null ): void {
		$this->events[ $gateway . '|' . $event_id ]['status']      = $status;
		$this->events[ $gateway . '|' . $event_id ]['error']       = $error;
		$this->events[ $gateway . '|' . $event_id ]['donation_id'] = $donation_id;
	}

	public function forget_event( string $gateway, string $event_id ): void {
		unset( $this->events[ $gateway . '|' . $event_id ] );
	}

	public function donation_events( int $donation_id ): array {
		$out = array();
		foreach ( array_reverse( $this->events, true ) as $key => $event ) {
			if ( $donation_id === $event['donation_id'] ) {
				[ $gateway, $id ] = explode( '|', $key, 2 );
				$out[]            = array(
					'gateway'     => $gateway,
					'event_id'    => $id,
					'event_type'  => $event['type'],
					'status'      => $event['status'],
					'error'       => $event['error'],
					'received_at' => $event['received_at'],
				);
			}
		}
		return $out;
	}

	public function find_donation_by_id( int $id ): ?Donation {
		return isset( $this->donations[ $id ] ) ? Donation::from_row( $this->donations[ $id ] ) : null;
	}

	public function find_donor( int $id ): ?array {
		return isset( $this->donors[ $id ] ) ? $this->donors[ $id ] : null;
	}

	public function totals( TotalsScope $scope, int $campaign_id = 0, int $donor_id = 0 ): array {
		$out = array(
			'amount'     => 0,
			'count'      => 0,
			'test_count' => 0,
			'first'      => '',
			'last'       => '',
		);
		foreach ( $this->donations as $row ) {
			if ( ! $scope->counts( $row ) || ( $campaign_id > 0 && (int) $row['campaign_id'] !== $campaign_id ) || ( $donor_id > 0 && (int) $row['donor_id'] !== $donor_id ) ) {
				continue;
			}
			$paid               = (string) $row['paid_at'];
			$out['amount']     += TotalsScope::net( $row );
			$out['count']      += 1;
			$out['test_count'] += 'test' === $row['mode'] ? 1 : 0;
			$out['first']       = '' === $out['first'] || ( '' !== $paid && $paid < $out['first'] ) ? $paid : $out['first'];
			$out['last']        = $paid > $out['last'] ? $paid : $out['last'];
		}
		return $out;
	}

	public function campaign_totals( int $campaign_id, Mode $mode ): array {
		$amount = 0;
		$count  = 0;
		$donors = array();
		foreach ( $this->donations as $row ) {
			if ( (int) $row['campaign_id'] === $campaign_id && $row['mode'] === $mode->value && in_array( $row['status'], array( 'paid', 'partially_refunded' ), true ) ) {
				$amount += min( (int) $row['amount'], max( 0, (int) $row['amount'] + (int) $row['fee_covered_amount'] - (int) $row['refunded_amount'] ) );
				++$count;
				$donors[ $row['donor_id'] ] = true;
			}
		}
		return array(
			'amount' => $amount,
			'count'  => $count,
			'donors' => count( $donors ),
		);
	}

	public function recent_public_donations( int $campaign_id, Mode $mode, int $limit ): array {
		$rows = array_filter(
			$this->donations,
			static fn( array $r ): bool => $r['mode'] === $mode->value && in_array( $r['status'], array( 'paid', 'partially_refunded' ), true ) && 'recurring_renewal' !== $r['type'] && null !== $r['paid_at'] && ( 0 === $campaign_id || (int) $r['campaign_id'] === $campaign_id )
		);
		usort( $rows, static fn( array $a, array $b ): int => array( $b['paid_at'], $b['id'] ) <=> array( $a['paid_at'], $a['id'] ) );
		$out = array();
		foreach ( array_slice( $rows, 0, max( 1, min( 100, $limit ) ) ) as $r ) {
			$donor = $this->donors[ (int) $r['donor_id'] ] ?? array();
			$out[] = WpdbDonationStore::public_row( $r + $donor + array( 'donor_status' => $donor['status'] ?? 'active' ) );
		}
		return $out;
	}

	/**
	 * The only donation (helper for tests).
	 *
	 * @throws \LogicException When there is not exactly one donation.
	 */
	public function only(): Donation {
		if ( 1 !== count( $this->donations ) ) {
			throw new \LogicException( 'Expected exactly one donation, got ' . count( $this->donations ) . '.' );
		}
		return Donation::from_row( (array) reset( $this->donations ) );
	}

	public function find_donation_by_gateway_payment( string $gateway, string $payment_id ): ?Donation {
		foreach ( $this->donations as $row ) {
			if ( '' !== $payment_id && $row['gateway'] === $gateway && $row['gateway_payment_id'] === $payment_id ) {
				return Donation::from_row( $row );
			}
		}
		return null;
	}

	public function donor_donations( int $donor_id, int $limit ): array {
		$out = array();
		foreach ( array_reverse( $this->donations, true ) as $row ) {
			if ( (int) $row['donor_id'] === $donor_id ) {
				$out[] = Donation::from_row( $row );
			}
		}
		return array_slice( $out, 0, $limit );
	}

	public function pending_donations( string $created_from, string $created_to, int $limit ): array {
		$rows = array_filter( $this->donations, static fn( array $r ): bool => 'pending' === $r['status'] && null !== $r['gateway_payment_id'] && $r['created_at'] >= $created_from && $r['created_at'] <= $created_to );
		usort( $rows, static fn( array $a, array $b ): int => array( $a['updated_at'] ?? $a['created_at'], $a['id'] ) <=> array( $b['updated_at'] ?? $b['created_at'], $b['id'] ) );
		return array_slice( array_map( static fn( array $r ): Donation => Donation::from_row( $r ), $rows ), 0, $limit );
	}

	public function stale_donations( string $created_before, int $limit ): array {
		$rows = array_filter( $this->donations, static fn( array $r ): bool => 'pending' === $r['status'] && in_array( $r['type'], array( 'one_time', 'recurring_initial' ), true ) && $r['created_at'] < $created_before );
		return array_slice( array_map( static fn( array $r ): Donation => Donation::from_row( $r ), array_values( $rows ) ), 0, $limit );
	}

	public function variable_symbol_taken( string $variable_symbol ): bool {
		foreach ( array_merge( $this->donations, $this->subscriptions ) as $row ) {
			if ( ( $row['variable_symbol'] ?? null ) === $variable_symbol ) {
				return true;
			}
		}
		return false;
	}

	public function find_donation_by_variable_symbol( string $variable_symbol ): ?Donation {
		foreach ( $this->donations as $row ) {
			if ( ( $row['variable_symbol'] ?? null ) === $variable_symbol ) {
				return Donation::from_row( $row );
			}
		}
		return null;
	}

	public function find_subscription_by_variable_symbol( string $variable_symbol ): ?Subscription {
		foreach ( $this->subscriptions as $row ) {
			if ( ( $row['variable_symbol'] ?? null ) === $variable_symbol ) {
				return Subscription::from_row( $row );
			}
		}
		return null;
	}

	public function awaiting_transfers( string $created_before, int $limit ): array {
		$rows = array_filter( $this->donations, static fn( array $r ): bool => 'awaiting_transfer' === $r['status'] && $r['created_at'] < $created_before );
		return array_slice( array_map( static fn( array $r ): Donation => Donation::from_row( $r ), array_values( $rows ) ), 0, $limit );
	}

	public function find_donor_by_email( string $email ): ?int {
		foreach ( $this->donors as $id => $row ) {
			if ( '' !== $email && ( $row['email'] ?? '' ) === $email && 'active' === ( $row['status'] ?? 'active' ) ) {
				return $id;
			}
		}
		return null;
	}

	public function insert_subscription( Subscription $subscription ): int {
		$id                         = count( $this->subscriptions ) + 1;
		$this->subscriptions[ $id ] = array( 'id' => $id ) + $subscription->to_row();
		WpdbDonationStore::status_changed( $subscription, '' );
		return $id;
	}

	public function update_subscription( Subscription $subscription ): void {
		$previous                                 = (string) ( $this->subscriptions[ $subscription->id ]['status'] ?? '' );
		$this->subscriptions[ $subscription->id ] = array( 'id' => $subscription->id ) + $subscription->to_row();
		if ( $previous !== $subscription->status->value ) {
			WpdbDonationStore::status_changed( $subscription, $previous );
		}
	}

	public function find_subscription( string $public_id ): ?Subscription {
		foreach ( $this->subscriptions as $row ) {
			if ( $row['public_id'] === $public_id ) {
				return Subscription::from_row( $row );
			}
		}
		return null;
	}

	public function find_subscription_by_id( int $id ): ?Subscription {
		return isset( $this->subscriptions[ $id ] ) ? Subscription::from_row( $this->subscriptions[ $id ] ) : null;
	}

	public function find_subscription_by_gateway_id( string $gateway, string $subscription_id ): ?Subscription {
		foreach ( $this->subscriptions as $row ) {
			if ( '' !== $subscription_id && $row['gateway'] === $gateway && $row['gateway_subscription_id'] === $subscription_id ) {
				return Subscription::from_row( $row );
			}
		}
		return null;
	}

	public function subscription_donations( int $subscription_id ): array {
		$out = array();
		foreach ( array_reverse( $this->donations, true ) as $row ) {
			if ( (int) $row['subscription_id'] === $subscription_id ) {
				$out[] = Donation::from_row( $row );
			}
		}
		return $out;
	}

	public function due_subscriptions( RenewalMode $mode, string $now, int $limit ): array {
		$out = array();
		foreach ( $this->subscriptions as $row ) {
			if ( $row['mode_of_renewal'] === $mode->value && in_array( $row['status'], array( 'active', 'past_due' ), true ) && null !== $row['next_payment_at'] && $row['next_payment_at'] <= $now ) {
				$out[] = Subscription::from_row( $row );
			}
		}
		return array_slice( $out, 0, $limit );
	}

	public function donor_subscriptions( int $donor_id ): array {
		$out = array();
		foreach ( array_reverse( $this->subscriptions, true ) as $row ) {
			if ( (int) $row['donor_id'] === $donor_id ) {
				$out[] = Subscription::from_row( $row );
			}
		}
		return $out;
	}

	public function subscription_page( string $status, int $page, int $per_page ): array {
		$rows = array_values( array_filter( array_reverse( $this->subscriptions ), static fn( array $row ): bool => '' === $status || $row['status'] === $status ) );
		return array(
			'items' => array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), array_slice( $rows, ( max( 1, $page ) - 1 ) * $per_page, $per_page ) ),
			'total' => count( $rows ),
		);
	}

	/**
	 * The only subscription (helper for tests).
	 *
	 * @throws \LogicException When there is not exactly one subscription.
	 */
	public function only_subscription(): Subscription {
		if ( 1 !== count( $this->subscriptions ) ) {
			throw new \LogicException( 'Expected exactly one subscription, got ' . count( $this->subscriptions ) . '.' );
		}
		return Subscription::from_row( (array) reset( $this->subscriptions ) );
	}
}
