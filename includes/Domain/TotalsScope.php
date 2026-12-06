<?php
/**
 * Which donations count in totals.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The one rule for every total in the administration: donor list and
 * detail, Dashboard, campaign list and Reports (OPEN-QUESTIONS 179).
 *
 * - Counted: paid and partially refunded donations in CZK, each net of
 *   refunds (amount + covered fee - refunded, never below zero). Pending,
 *   awaiting transfer, failed, cancelled and fully refunded donations do
 *   not count; the donor detail lists them with their status.
 * - Live donations always count; test donations only with "Include test
 *   donations", which is on by default while the site is in test mode.
 *   Totals that include test donations carry a "Test" label.
 *
 * The public campaign progress keeps its own rule (site mode only, see
 * ProgressService). SQL fragments are built from fixed values only.
 */
final class TotalsScope {

	/**
	 * Request parameter of the "Include test donations" switch (1 or 0).
	 */
	public const QUERY_ARG = 'test';

	/**
	 * Counted states.
	 */
	public const STATUSES = array( 'paid', 'partially_refunded' );

	/**
	 * Counted currency.
	 */
	public const CURRENCY = 'CZK';

	/**
	 * Constructor.
	 *
	 * @param bool $include_test Whether test donations count too.
	 */
	private function __construct( public readonly bool $include_test ) {
	}

	/**
	 * Live donations only.
	 */
	public static function live(): self {
		return new self( false );
	}

	/**
	 * Live and test donations.
	 */
	public static function with_test(): self {
		return new self( true );
	}

	/**
	 * The default: test donations count while the site is in test mode.
	 *
	 * @param Mode $site Payment mode of the site.
	 */
	public static function default_for( Mode $site ): self {
		return new self( Mode::Test === $site );
	}

	/**
	 * From the switch ("1" or "0"); anything else gives the default.
	 *
	 * @param mixed $value Request value.
	 * @param Mode  $site  Payment mode of the site.
	 */
	public static function from_input( mixed $value, Mode $site ): self {
		if ( true === $value || '1' === $value || 1 === $value ) {
			return self::with_test();
		}
		if ( false === $value || '0' === $value || 0 === $value ) {
			return self::live();
		}
		return self::default_for( $site );
	}

	/**
	 * Cache key part.
	 */
	public function key(): string {
		return $this->include_test ? 'all' : 'live';
	}

	/**
	 * Whether donations of a mode count.
	 *
	 * @param string $mode Stored mode (live or test).
	 */
	public function includes( string $mode ): bool {
		return Mode::Live->value === $mode || ( $this->include_test && Mode::Test->value === $mode );
	}

	/**
	 * Whether a stored donation row counts (same rule as where_sql()).
	 *
	 * @param array<string, mixed> $row Row from dcz_donations.
	 */
	public function counts( array $row ): bool {
		return in_array( (string) ( $row['status'] ?? '' ), self::STATUSES, true )
			&& self::CURRENCY === (string) ( $row['currency'] ?? '' )
			&& $this->includes( (string) ( $row['mode'] ?? '' ) );
	}

	/**
	 * Net amount of a stored row (same rule as net_sql()).
	 *
	 * @param array<string, mixed> $row Row from dcz_donations.
	 */
	public static function net( array $row ): int {
		return max( 0, (int) ( $row['amount'] ?? 0 ) + (int) ( $row['fee_covered_amount'] ?? 0 ) - (int) ( $row['refunded_amount'] ?? 0 ) );
	}

	/**
	 * Mode condition.
	 *
	 * @param string $alias Table alias with a dot ("d.") or ''.
	 */
	public function mode_sql( string $alias = '' ): string {
		$a = self::alias( $alias );
		return $this->include_test ? "{$a}mode IN ('live','test')" : "{$a}mode = 'live'";
	}

	/**
	 * Condition of counted donations.
	 *
	 * @param string $alias Table alias with a dot ("d.") or ''.
	 */
	public function where_sql( string $alias = '' ): string {
		$a = self::alias( $alias );
		return "{$a}status IN ('paid','partially_refunded') AND {$a}currency = 'CZK' AND " . $this->mode_sql( $alias );
	}

	/**
	 * Net amount expression.
	 *
	 * @param string $alias Table alias with a dot ("d.") or ''.
	 */
	public static function net_sql( string $alias = '' ): string {
		$a = self::alias( $alias );
		return "GREATEST(CAST({$a}amount AS SIGNED) + CAST({$a}fee_covered_amount AS SIGNED) - CAST({$a}refunded_amount AS SIGNED), 0)";
	}

	/**
	 * A safe table alias.
	 *
	 * @param string $alias Alias with a dot or ''.
	 */
	private static function alias( string $alias ): string {
		return 1 === preg_match( '/^[a-z]\.$/', $alias ) ? $alias : '';
	}
}
