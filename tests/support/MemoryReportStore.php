<?php
/**
 * In-memory report store over MemoryDonationStore.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Domain\Mode;
use DonateCZ\Repositories\ReportStore;
use DonateCZ\Repositories\WpdbReportStore;

/**
 * Same rules as WpdbReportStore, computed row by row.
 */
final class MemoryReportStore implements ReportStore {

	private const COLUMNS = array(
		'campaign' => 'campaign_id',
		'gateway'  => 'gateway',
		'method'   => 'gateway_method',
		'page'     => 'source_page_id',
	);

	public function __construct( private MemoryDonationStore $store ) {
	}

	/**
	 * @return list<array<string, int|string|null>>
	 */
	private function paid( string $from, string $to, Mode $mode ): array {
		return array_values(
			array_filter(
				$this->all_paid( $mode ),
				static fn( array $r ): bool => (string) $r['paid_at'] >= $from && (string) $r['paid_at'] < $to
			)
		);
	}

	/**
	 * @return list<array<string, int|string|null>>
	 */
	private function all_paid( Mode $mode ): array {
		return array_values(
			array_filter(
				$this->store->donations,
				static fn( array $r ): bool => in_array( $r['status'], array( 'paid', 'partially_refunded' ), true ) && 'CZK' === $r['currency'] && $mode->value === $r['mode'] && null !== $r['paid_at']
			)
		);
	}

	/**
	 * @param array<string, int|string|null> $r Row.
	 */
	private static function net( array $r ): int {
		return (int) $r['amount'] + (int) $r['fee_covered_amount'] - (int) $r['refunded_amount'];
	}

	public function paid_summary( string $from, string $to, Mode $mode ): array {
		$out    = array(
			'count'           => 0,
			'sum'             => 0,
			'donors'          => 0,
			'one_time_count'  => 0,
			'one_time_sum'    => 0,
			'recurring_count' => 0,
			'recurring_sum'   => 0,
		);
		$donors = array();
		foreach ( $this->paid( $from, $to, $mode ) as $r ) {
			++$out['count'];
			$out['sum'] += self::net( $r );
			$prefix      = 'one_time' === $r['type'] ? 'one_time' : 'recurring';
			++$out[ $prefix . '_count' ];
			$out[ $prefix . '_sum' ] += self::net( $r );
			if ( null !== $r['donor_id'] ) {
				$donors[ (int) $r['donor_id'] ] = true;
			}
		}
		$out['donors'] = count( $donors );
		return $out;
	}

	public function median( string $from, string $to, Mode $mode ): int {
		$values = array_map( static fn( array $r ): int => self::net( $r ), $this->paid( $from, $to, $mode ) );
		sort( $values );
		$n = count( $values );
		if ( 0 === $n ) {
			return 0;
		}
		return WpdbReportStore::middle( array_slice( $values, intdiv( $n - 1, 2 ), 0 === $n % 2 ? 2 : 1 ) );
	}

	public function hourly( string $from, string $to, Mode $mode ): array {
		$hours = array();
		foreach ( $this->paid( $from, $to, $mode ) as $r ) {
			$h                    = substr( (string) $r['paid_at'], 0, 13 ) . ':00:00';
			$hours[ $h ]['count'] = ( $hours[ $h ]['count'] ?? 0 ) + 1;
			$hours[ $h ]['sum']   = ( $hours[ $h ]['sum'] ?? 0 ) + self::net( $r );
		}
		ksort( $hours );
		$out = array();
		foreach ( $hours as $h => $v ) {
			$out[] = array(
				'hour'  => (string) $h,
				'count' => $v['count'],
				'sum'   => $v['sum'],
			);
		}
		return $out;
	}

	public function breakdown( string $dimension, string $from, string $to, Mode $mode, int $limit ): array {
		$grouped = array();
		foreach ( $this->paid( $from, $to, $mode ) as $r ) {
			$key                      = str_starts_with( $dimension, 'utm_' )
				? WpdbReportStore::utm_value( null === $r['utm'] ? null : (string) $r['utm'], $dimension )
				: (string) ( $r[ self::COLUMNS[ $dimension ] ?? 'campaign_id' ] ?? '' );
			$grouped[ $key ]['count'] = ( $grouped[ $key ]['count'] ?? 0 ) + 1;
			$grouped[ $key ]['sum']   = ( $grouped[ $key ]['sum'] ?? 0 ) + self::net( $r );
		}
		return WpdbReportStore::top( $grouped, $limit );
	}

	public function donor_split( string $from, string $to, Mode $mode ): array {
		$first = array();
		foreach ( $this->all_paid( $mode ) as $r ) {
			$id           = (int) $r['donor_id'];
			$first[ $id ] = min( $first[ $id ] ?? '9999', (string) $r['paid_at'] );
		}
		$totals = array();
		foreach ( $this->paid( $from, $to, $mode ) as $r ) {
			$totals[ (int) $r['donor_id'] ] = ( $totals[ (int) $r['donor_id'] ] ?? 0 ) + self::net( $r );
		}
		$out = array(
			'new_donors'       => 0,
			'new_sum'          => 0,
			'returning_donors' => 0,
			'returning_sum'    => 0,
		);
		foreach ( $totals as $id => $sum ) {
			$kind = $first[ $id ] >= $from ? 'new' : 'returning';
			++$out[ $kind . '_donors' ];
			$out[ $kind . '_sum' ] += $sum;
		}
		return $out;
	}

	public function top_donors( string $from, string $to, Mode $mode, int $limit ): array {
		$grouped = array();
		foreach ( $this->paid( $from, $to, $mode ) as $r ) {
			if ( null === $r['donor_id'] ) {
				continue;
			}
			$id                      = (int) $r['donor_id'];
			$grouped[ $id ]['count'] = ( $grouped[ $id ]['count'] ?? 0 ) + 1;
			$grouped[ $id ]['sum']   = ( $grouped[ $id ]['sum'] ?? 0 ) + self::net( $r );
		}
		$out = array();
		foreach ( $grouped as $id => $v ) {
			$out[] = array(
				'donor_id' => $id,
				'count'    => $v['count'],
				'sum'      => $v['sum'],
			);
		}
		usort( $out, static fn( array $a, array $b ): int => array( $b['sum'], $a['donor_id'] ) <=> array( $a['sum'], $b['donor_id'] ) );
		return array_slice( $out, 0, $limit );
	}

	public function created_statuses( string $from, string $to, Mode $mode ): array {
		$grouped = array();
		foreach ( $this->store->donations as $r ) {
			if ( $mode->value === $r['mode'] && (string) $r['created_at'] >= $from && (string) $r['created_at'] < $to && 'recurring_renewal' !== $r['type'] ) {
				$key             = $r['status'] . '|' . $r['gateway'] . '|' . $r['failure_code'];
				$grouped[ $key ] = ( $grouped[ $key ] ?? 0 ) + 1;
			}
		}
		$out = array();
		foreach ( $grouped as $key => $count ) {
			[ $status, $gateway, $reason ] = explode( '|', (string) $key, 3 );
			$out[]                         = array(
				'status'  => $status,
				'gateway' => $gateway,
				'reason'  => $reason,
				'count'   => $count,
			);
		}
		return $out;
	}

	public function subscriptions( string $from, string $to, Mode $mode ): array {
		$out = array(
			'active'          => 0,
			'mrr'             => 0,
			'new'             => 0,
			'cancelled'       => 0,
			'active_at_start' => 0,
		);
		foreach ( $this->store->subscriptions as $s ) {
			if ( $mode->value !== $s['mode'] ) {
				continue;
			}
			if ( in_array( $s['status'], array( 'active', 'past_due' ), true ) ) {
				++$out['active'];
				$out['mrr'] += 'CZK' === $s['currency'] ? (int) $s['amount'] : 0;
			}
			$cancelled = null === $s['cancelled_at'] ? null : (string) $s['cancelled_at'];
			if ( 'pending' !== $s['status'] && (string) $s['created_at'] >= $from && (string) $s['created_at'] < $to ) {
				++$out['new'];
			}
			if ( null !== $cancelled && $cancelled >= $from && $cancelled < $to ) {
				++$out['cancelled'];
			}
			if ( 'pending' !== $s['status'] && (string) $s['created_at'] < $from && ( null === $cancelled || $cancelled >= $from ) ) {
				++$out['active_at_start'];
			}
		}
		return $out;
	}

	public function lifetime( Mode $mode ): array {
		$donors = array();
		$sum    = 0;
		foreach ( $this->all_paid( $mode ) as $r ) {
			$sum += self::net( $r );
			if ( null !== $r['donor_id'] ) {
				$donors[ (int) $r['donor_id'] ] = true;
			}
		}
		return array(
			'donors' => count( $donors ),
			'sum'    => $sum,
		);
	}

	public function count_status( string $status, Mode $mode ): int {
		return count( array_filter( $this->store->donations, static fn( array $r ): bool => $status === $r['status'] && $mode->value === $r['mode'] ) );
	}
}
