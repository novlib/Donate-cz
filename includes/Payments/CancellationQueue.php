<?php
/**
 * Monthly donations whose cancellation at the gateway must be retried.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\OptionStore;

defined( 'ABSPATH' ) || exit;

/**
 * When a gateway refuses to cancel a monthly donation that the plugin must
 * end (a newer one replaced it, or it is a duplicate), the cancellation is
 * retried a few times over several hours (owner decision, OPEN-QUESTIONS
 * 76). After the last failed retry the entry stays as "needs attention":
 * the administrator gets an e-mail, a notice and a mark in the list.
 *
 * Stored in one non-autoloaded option keyed by the subscription public ID;
 * the list stays short (entries leave as soon as the cancellation succeeds).
 */
final class CancellationQueue {

	public const OPTION = 'dcz_cancel_queue';

	/**
	 * Waits before the retries after the first failed attempt: 1, 3 and 6
	 * hours after it.
	 */
	public const DELAYS = array( 3600, 7200, 10800 );

	private const ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

	/**
	 * Constructor.
	 *
	 * @param OptionStore $options Options.
	 */
	public function __construct( private OptionStore $options ) {
	}

	/**
	 * All entries.
	 *
	 * @return array<string, array{reason: string, retries: int, next_at: int, attention: bool}>
	 */
	public function all(): array {
		$stored = $this->options->get( self::OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $id => $entry ) {
			if ( ! is_string( $id ) || 1 !== preg_match( self::ID, $id ) || ! is_array( $entry ) ) {
				continue;
			}
			$out[ $id ] = array(
				'reason'    => is_string( $entry['reason'] ?? null ) ? $entry['reason'] : '',
				'retries'   => is_int( $entry['retries'] ?? null ) ? $entry['retries'] : 0,
				'next_at'   => is_int( $entry['next_at'] ?? null ) ? $entry['next_at'] : 0,
				'attention' => true === ( $entry['attention'] ?? false ),
			);
		}
		return $out;
	}

	/**
	 * Adds a subscription after the first failed attempt (no-op when queued).
	 *
	 * @param string $public_id Subscription public ID.
	 * @param string $reason    Cancellation reason to use.
	 * @param int    $now       Unix time.
	 */
	public function add( string $public_id, string $reason, int $now ): void {
		$all = $this->all();
		if ( isset( $all[ $public_id ] ) || 1 !== preg_match( self::ID, $public_id ) ) {
			return;
		}
		$all[ $public_id ] = array(
			'reason'    => $reason,
			'retries'   => 0,
			'next_at'   => $now + self::DELAYS[0],
			'attention' => false,
		);
		$this->save( $all );
	}

	/**
	 * Entries due for a retry.
	 *
	 * @param int $now Unix time.
	 * @return array<string, array{reason: string, retries: int, next_at: int, attention: bool}>
	 */
	public function due( int $now ): array {
		return array_filter( $this->all(), static fn( array $e ): bool => ! $e['attention'] && $e['next_at'] <= $now );
	}

	/**
	 * Records a failed retry.
	 *
	 * @param string $public_id Subscription public ID.
	 * @param int    $now       Unix time.
	 * @return bool True when this was the last retry (now needs attention).
	 */
	public function failed( string $public_id, int $now ): bool {
		$all = $this->all();
		if ( ! isset( $all[ $public_id ] ) || $all[ $public_id ]['attention'] ) {
			return false;
		}
		$retries = $all[ $public_id ]['retries'] + 1;
		$last    = $retries >= count( self::DELAYS );

		$all[ $public_id ]['retries']   = $retries;
		$all[ $public_id ]['attention'] = $last;
		$all[ $public_id ]['next_at']   = $last ? 0 : $now + self::DELAYS[ $retries ];
		$this->save( $all );
		return $last;
	}

	/**
	 * Removes an entry (cancelled, or ended otherwise).
	 *
	 * @param string $public_id Subscription public ID.
	 */
	public function remove( string $public_id ): void {
		$all = $this->all();
		if ( isset( $all[ $public_id ] ) ) {
			unset( $all[ $public_id ] );
			$this->save( $all );
		}
	}

	/**
	 * Whether a subscription needs the administrator.
	 *
	 * @param string $public_id Subscription public ID.
	 */
	public function needs_attention( string $public_id ): bool {
		return $this->all()[ $public_id ]['attention'] ?? false;
	}

	/**
	 * Number of subscriptions that need the administrator.
	 */
	public function attention_count(): int {
		return count( array_filter( $this->all(), static fn( array $e ): bool => $e['attention'] ) );
	}

	/**
	 * Stores the entries.
	 *
	 * @param array<string, array{reason: string, retries: int, next_at: int, attention: bool}> $all Entries.
	 */
	private function save( array $all ): void {
		if ( array() === $all ) {
			$this->options->delete( self::OPTION );
			return;
		}
		$this->options->set( self::OPTION, $all, false );
	}
}
