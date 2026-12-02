<?php
/**
 * Read access to the operational log.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Core\Logger;
use DonateCZ\Core\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Paginated, filtered log queries. Filters are whitelisted, values prepared.
 */
final class LogRepository {

	public const PER_PAGE = 50;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( private \wpdb $db ) {
	}

	/**
	 * One page of log entries, newest first.
	 *
	 * @param string $level Level filter ("" = all; unknown levels are ignored).
	 * @param int    $page  Page number from 1.
	 * @return array{rows: list<array<string, string>>, total: int}
	 */
	public function page( string $level, int $page ): array {
		$table  = Schema::table( $this->db->prefix, 'log' );
		$offset = ( max( 1, $page ) - 1 ) * self::PER_PAGE;
		$where  = '1=1';
		$args   = array();
		if ( in_array( $level, Logger::levels(), true ) ) {
			$where  = 'level = %s';
			$args[] = $level;
		}

		// $table is whitelisted, $where is one of two fixed strings; values are prepared.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$total = (int) $this->db->get_var(
			array() === $args
				? "SELECT COUNT(*) FROM `{$table}`"
				: $this->db->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE {$where}", $args )
		);
		$rows  = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, level, source, message, context, created_at FROM `{$table}` WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d",
				array_merge( $args, array( self::PER_PAGE, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$clean = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$clean[] = array_map( static fn( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', (array) $row );
		}

		return array(
			'rows'  => $clean,
			'total' => $total,
		);
	}
}
