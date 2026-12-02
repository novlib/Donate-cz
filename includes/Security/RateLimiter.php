<?php
/**
 * Fixed-window rate limiter.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Counts hits per bucket (e.g. "donation:ip" + IP hash) in fixed windows.
 * Identifiers are hashed again with the bucket name, so the table never
 * holds an e-mail address or IP.
 */
final class RateLimiter {

	/**
	 * Constructor.
	 *
	 * @param CounterStore $store Counters.
	 * @param string       $salt  Site secret mixed into the keys.
	 */
	public function __construct( private CounterStore $store, private string $salt ) {
	}

	/**
	 * Records a hit and tells whether it is within the limit.
	 *
	 * @param string $bucket     Bucket name, e.g. "donation:ip".
	 * @param string $identifier Identifier (hash, e-mail, device ID); empty identifiers are not limited.
	 * @param int    $limit      Allowed hits per window.
	 * @param int    $window     Window length in seconds.
	 * @param int    $now        Unix time.
	 */
	public function hit( string $bucket, string $identifier, int $limit, int $window, int $now ): bool {
		if ( '' === $identifier ) {
			return true;
		}
		$start = intdiv( $now, $window ) * $window;
		return $this->store->increment( $this->key( $bucket, $identifier, $start ), $start + $window, $now ) <= $limit;
	}

	/**
	 * Whether the limit is already exhausted (without counting a hit).
	 *
	 * @param string $bucket     Bucket name.
	 * @param string $identifier Identifier.
	 * @param int    $limit      Allowed hits per window.
	 * @param int    $window     Window length in seconds.
	 * @param int    $now        Unix time.
	 */
	public function exceeded( string $bucket, string $identifier, int $limit, int $window, int $now ): bool {
		if ( '' === $identifier ) {
			return false;
		}
		$start = intdiv( $now, $window ) * $window;
		return $this->store->get( $this->key( $bucket, $identifier, $start ), $now ) >= $limit;
	}

	/**
	 * Deletes expired counters.
	 *
	 * @param int $now Unix time.
	 */
	public function prune( int $now ): int {
		return $this->store->prune( $now );
	}

	/**
	 * Bucket key.
	 *
	 * @param string $bucket     Bucket.
	 * @param string $identifier Identifier.
	 * @param int    $start      Window start.
	 */
	private function key( string $bucket, string $identifier, int $start ): string {
		return hash_hmac( 'sha256', $bucket . '|' . strtolower( $identifier ) . '|' . $start, $this->salt );
	}
}
