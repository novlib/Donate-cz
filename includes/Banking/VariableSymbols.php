<?php
/**
 * Variable symbol generator.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Random variable symbols without collisions (spec 7.10, OPEN-QUESTIONS 17).
 *
 * A symbol never starts with 0 (banks drop leading zeros), is checked
 * against donations and subscriptions, and the unique keys of both tables
 * catch a race between two requests.
 */
final class VariableSymbols {

	public const MIN_LENGTH = 6;
	public const MAX_LENGTH = 10;

	private const ATTEMPTS = 20;

	/**
	 * Constructor.
	 *
	 * @param DonationStore                  $store  Store.
	 * @param int                            $length Number of digits (6-10).
	 * @param (\Closure(int, int): int)|null $random Random integer source (tests).
	 */
	public function __construct(
		private DonationStore $store,
		private int $length = self::MAX_LENGTH,
		private ?\Closure $random = null,
	) {
		$this->length = max( self::MIN_LENGTH, min( self::MAX_LENGTH, $length ) );
	}

	/**
	 * A new unused variable symbol.
	 *
	 * @throws \RuntimeException When no free symbol was found.
	 */
	public function next(): string {
		$low  = 10 ** ( $this->length - 1 );
		$high = 10 ** $this->length - 1;
		for ( $i = 0; $i < self::ATTEMPTS; $i++ ) {
			$candidate = (string) ( null === $this->random ? random_int( $low, $high ) : ( $this->random )( $low, $high ) );
			if ( ! $this->store->variable_symbol_taken( $candidate ) ) {
				return $candidate;
			}
		}
		throw new \RuntimeException( 'No free variable symbol.' );
	}

	/**
	 * Normalized variable symbol from a bank statement ('' when none).
	 *
	 * @param mixed $value Raw value.
	 */
	public static function normalize( mixed $value ): string {
		$text = is_int( $value ) ? (string) $value : ( is_string( $value ) ? trim( $value ) : '' );
		if ( 1 !== preg_match( '/^\d{1,10}$/D', $text ) ) {
			return '';
		}
		$text = ltrim( $text, '0' );
		return $text;
	}
}
