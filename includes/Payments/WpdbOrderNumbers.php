<?php
/**
 * Order numbers in the dcz_order_numbers table.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\OptionStore;
use DonateCZ\Core\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * AUTO_INCREMENT gives every attempt its own number, also under parallel
 * requests. Prepared queries only.
 */
final class WpdbOrderNumbers implements OrderNumbers {

	public const BASE_OPTION = 'dcz_order_number_base';

	/**
	 * Constructor.
	 *
	 * @param \wpdb           $db      Database.
	 * @param OptionStore     $options Options (the base).
	 * @param \Closure(): int $clock   Unix time.
	 */
	public function __construct( private \wpdb $db, private OptionStore $options, private \Closure $clock ) {
	}

	/**
	 * A new number.
	 *
	 * @param int    $donation_id Donation ID.
	 * @param string $gateway     Gateway ID.
	 * @param string $now         UTC datetime.
	 * @throws \RuntimeException When the insert fails or the number is too large.
	 */
	public function next( int $donation_id, string $gateway, string $now ): int {
		$ok = $this->db->insert(
			Schema::table( $this->db->prefix, 'order_numbers' ),
			array(
				'donation_id' => $donation_id,
				'gateway'     => $gateway,
				'created_at'  => $now,
			),
			array( '%d', '%s', '%s' )
		);
		$id = (int) $this->db->insert_id;
		if ( false === $ok || $id < 1 ) {
			throw new \RuntimeException( 'Order number could not be allocated.' );
		}
		$number = $this->base() + $id;
		if ( $number > self::MAX ) {
			throw new \RuntimeException( 'Order numbers are exhausted.' );
		}
		return $number;
	}

	/**
	 * Donation of a number.
	 *
	 * @param int    $number  Order number.
	 * @param string $gateway Gateway ID.
	 */
	public function donation_id( int $number, string $gateway ): ?int {
		$id = $number - $this->base();
		if ( $id < 1 ) {
			return null;
		}
		$table = Schema::table( $this->db->prefix, 'order_numbers' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Whitelisted table name; lookup by primary key.
		$donation = $this->db->get_var( $this->db->prepare( "SELECT donation_id FROM {$table} WHERE id = %d AND gateway = %s", $id, $gateway ) );
		return null === $donation ? null : (int) $donation;
	}

	/**
	 * The base, fixed on first use.
	 */
	private function base(): int {
		$base = $this->options->get( self::BASE_OPTION, 0 );
		if ( is_int( $base ) && $base > 0 ) {
			return $base;
		}
		$base = ( $this->clock )();
		$this->options->set( self::BASE_OPTION, $base, true );
		return $base;
	}
}
