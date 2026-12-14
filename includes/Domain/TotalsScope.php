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
 * The one rule for every figure in the administration: Dashboard,
 * Donations, Donors, campaign list, Reports and CSV exports
 * (OPEN-QUESTIONS 179, changed by 180).
 *
 * - Mode: the payment mode of the site decides. In test mode only test
 *   donations count and are listed, in live mode only live ones; the two
 *   are never mixed and there is no switch.
 * - Counted: paid and partially refunded donations in CZK, each net of
 *   refunds (amount + covered fee - refunded, never below zero). Pending,
 *   awaiting transfer, failed, cancelled and fully refunded donations do
 *   not count; lists show them with their status.
 * - Campaign: optional, for the Dashboard filter (0 = all campaigns).
 *
 * The public campaign progress keeps its own rule (site mode too, see
 * ProgressService). SQL fragments are built from fixed values and an
 * integer only.
 */
final class TotalsScope {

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
	 * @param Mode $mode        Mode whose donations count.
	 * @param int  $campaign_id Campaign, 0 = all.
	 */
	private function __construct( public readonly Mode $mode, public readonly int $campaign_id = 0 ) {
	}

	/**
	 * The scope of the site: donations of its payment mode.
	 *
	 * @param Mode $site        Payment mode of the site.
	 * @param int  $campaign_id Campaign, 0 = all.
	 */
	public static function for_mode( Mode $site, int $campaign_id = 0 ): self {
		return new self( $site, max( 0, $campaign_id ) );
	}

	/**
	 * Live donations only (stored donor summaries).
	 */
	public static function live(): self {
		return new self( Mode::Live );
	}

	/**
	 * Whether the figures are test donations.
	 */
	public function is_test(): bool {
		return Mode::Test === $this->mode;
	}

	/**
	 * Cache key part.
	 */
	public function key(): string {
		return $this->mode->value . ( $this->campaign_id > 0 ? '-c' . $this->campaign_id : '' );
	}

	/**
	 * Whether donations of a mode count.
	 *
	 * @param string $mode Stored mode (live or test).
	 */
	public function includes( string $mode ): bool {
		return $this->mode->value === $mode;
	}

	/**
	 * Whether a stored row (donation or monthly donation) is in the scope:
	 * its mode and campaign, whatever its status (same rule as mode_sql()).
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public function matches( array $row ): bool {
		return $this->includes( (string) ( $row['mode'] ?? '' ) )
			&& ( 0 === $this->campaign_id || (int) ( $row['campaign_id'] ?? 0 ) === $this->campaign_id );
	}

	/**
	 * Whether a stored donation row counts (same rule as where_sql()).
	 *
	 * @param array<string, mixed> $row Row from dcz_donations.
	 */
	public function counts( array $row ): bool {
		return in_array( (string) ( $row['status'] ?? '' ), self::STATUSES, true )
			&& self::CURRENCY === (string) ( $row['currency'] ?? '' )
			&& $this->matches( $row );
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
	 * Mode (and campaign) condition, for donations and monthly donations.
	 *
	 * @param string $alias Table alias with a dot ("d.") or ''.
	 */
	public function mode_sql( string $alias = '' ): string {
		$a   = self::alias( $alias );
		$sql = "{$a}mode = '" . ( $this->is_test() ? 'test' : 'live' ) . "'";
		return $this->campaign_id > 0 ? $sql . " AND {$a}campaign_id = " . (int) $this->campaign_id : $sql;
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
