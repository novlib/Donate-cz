<?php
/**
 * Report period in the site's time zone.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * A half-open range [from, to) of local days, with its UTC bounds for
 * queries and the previous period of the same length (spec 11).
 */
final class Period {

	public const PRESETS = array( 'today', 'week', 'month', 'year', 'last7', 'last30', 'last12m', 'custom' );

	/**
	 * Longest custom range (days), to keep queries bounded.
	 */
	public const MAX_DAYS = 3660;

	/**
	 * Constructor.
	 *
	 * @param string             $preset Preset name.
	 * @param \DateTimeImmutable $start  Local midnight of the first day.
	 * @param \DateTimeImmutable $end    Local midnight after the last day.
	 */
	private function __construct(
		public readonly string $preset,
		public readonly \DateTimeImmutable $start,
		public readonly \DateTimeImmutable $end
	) {
	}

	/**
	 * Builds a period from request values.
	 *
	 * @param string        $preset Preset.
	 * @param string        $from   Custom first day (Y-m-d).
	 * @param string        $to     Custom last day (Y-m-d).
	 * @param int           $now    Unix time.
	 * @param \DateTimeZone $zone   Site time zone.
	 */
	public static function from_request( string $preset, string $from, string $to, int $now, \DateTimeZone $zone ): self {
		$today = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 0, 0 );
		switch ( $preset ) {
			case 'today':
				return new self( 'today', $today, $today->modify( '+1 day' ) );
			case 'week':
				$monday = $today->modify( '-' . ( (int) $today->format( 'N' ) - 1 ) . ' days' );
				return new self( 'week', $monday, $monday->modify( '+7 days' ) );
			case 'year':
				$first = $today->setDate( (int) $today->format( 'Y' ), 1, 1 );
				return new self( 'year', $first, $first->modify( '+1 year' ) );
			case 'last7':
				return new self( 'last7', $today->modify( '-6 days' ), $today->modify( '+1 day' ) );
			case 'last12m':
				$next = $today->setDate( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), 1 )->modify( '+1 month' );
				return new self( 'last12m', $next->modify( '-12 months' ), $next );
			case 'last30':
				return new self( 'last30', $today->modify( '-29 days' ), $today->modify( '+1 day' ) );
			case 'custom':
				$start = self::day( $from, $zone );
				$end   = self::day( $to, $zone );
				if ( null !== $start && null !== $end && $end >= $start ) {
					$end = $end->modify( '+1 day' );
					if ( (int) $start->diff( $end )->days <= self::MAX_DAYS ) {
						return new self( 'custom', $start, $end );
					}
				}
				break;
		}
		$first = $today->setDate( (int) $today->format( 'Y' ), (int) $today->format( 'n' ), 1 );
		return new self( 'month', $first, $first->modify( '+1 month' ) );
	}

	/**
	 * The previous period of the same kind (calendar month, year, week) or length.
	 */
	public function previous(): self {
		return match ( $this->preset ) {
			'month' => new self( 'month', $this->start->modify( '-1 month' ), $this->start ),
			'year', 'last12m' => new self( $this->preset, $this->start->modify( '-1 year' ), $this->start ),
			default => new self( $this->preset, $this->start->modify( '-' . $this->days() . ' days' ), $this->start ),
		};
	}

	/**
	 * Number of days.
	 */
	public function days(): int {
		return (int) $this->start->diff( $this->end )->days;
	}

	/**
	 * UTC start for SQL.
	 */
	public function utc_from(): string {
		return $this->start->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * UTC end (exclusive) for SQL.
	 */
	public function utc_to(): string {
		return $this->end->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Chart buckets: days, or months for periods over 92 days.
	 *
	 * @return array{unit: string, keys: list<string>}
	 */
	public function buckets(): array {
		$monthly = $this->days() > 92;
		$keys    = array();
		$cursor  = $monthly ? $this->start->setDate( (int) $this->start->format( 'Y' ), (int) $this->start->format( 'n' ), 1 ) : $this->start;
		while ( $cursor < $this->end ) {
			$keys[] = $cursor->format( $monthly ? 'Y-m' : 'Y-m-d' );
			$cursor = $cursor->modify( $monthly ? '+1 month' : '+1 day' );
		}
		return array(
			'unit' => $monthly ? 'month' : 'day',
			'keys' => $keys,
		);
	}

	/**
	 * The bucket of a UTC time.
	 *
	 * @param string $utc  UTC "Y-m-d H:i:s".
	 * @param string $unit day or month.
	 */
	public function bucket_of( string $utc, string $unit ): string {
		$time = new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) );
		return $time->setTimezone( $this->start->getTimezone() )->format( 'month' === $unit ? 'Y-m' : 'Y-m-d' );
	}

	/**
	 * Cache key part.
	 */
	public function key(): string {
		return $this->start->format( 'Ymd' ) . '-' . $this->end->format( 'Ymd' );
	}

	/**
	 * First and last local day (Y-m-d).
	 *
	 * @return array{0: string, 1: string}
	 */
	public function label_days(): array {
		return array( $this->start->format( 'Y-m-d' ), $this->end->modify( '-1 day' )->format( 'Y-m-d' ) );
	}

	/**
	 * A strict local day.
	 *
	 * @param string        $value Y-m-d.
	 * @param \DateTimeZone $zone  Zone.
	 */
	private static function day( string $value, \DateTimeZone $zone ): ?\DateTimeImmutable {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[1] < 2000 ) {
			return null;
		}
		return new \DateTimeImmutable( $value . ' 00:00:00', $zone );
	}
}
