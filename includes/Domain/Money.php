<?php
/**
 * Money value object.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable amount in minor units (haléře for CZK).
 *
 * Amounts never pass through floats. The currency is a column in every table
 * so that more currencies can be added later; today only CZK is used.
 */
final class Money {

	public const DEFAULT_CURRENCY = 'CZK';

	/**
	 * Upper bound for a single amount: 10 billion CZK in haléře. Far above any
	 * real gift, low enough that arithmetic below can never overflow.
	 */
	public const MAX_AMOUNT = 1_000_000_000_000;

	private const NBSP = "\u{00A0}";

	/**
	 * Amount in minor units.
	 *
	 * @var int
	 */
	public readonly int $amount;

	/**
	 * ISO 4217 currency code.
	 *
	 * @var string
	 */
	public readonly string $currency;

	/**
	 * Constructor.
	 *
	 * @param int    $amount   Amount in minor units.
	 * @param string $currency ISO 4217 code.
	 * @throws \InvalidArgumentException When the amount or currency is invalid.
	 */
	private function __construct( int $amount, string $currency ) {
		if ( $amount < 0 ) {
			throw new \InvalidArgumentException( 'Amount must not be negative.' );
		}
		if ( $amount > self::MAX_AMOUNT ) {
			throw new \InvalidArgumentException( 'Amount is too large.' );
		}
		if ( 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) ) {
			throw new \InvalidArgumentException( 'Invalid currency code.' );
		}
		$this->amount   = $amount;
		$this->currency = $currency;
	}

	/**
	 * Creates money from minor units.
	 *
	 * @param int    $minor_units Amount in haléře.
	 * @param string $currency    ISO 4217 code.
	 */
	public static function of( int $minor_units, string $currency = self::DEFAULT_CURRENCY ): self {
		return new self( $minor_units, $currency );
	}

	/**
	 * Creates money from whole crowns.
	 *
	 * @param int    $crowns   Whole units.
	 * @param string $currency ISO 4217 code.
	 * @throws \InvalidArgumentException When the amount is out of range.
	 */
	public static function from_major( int $crowns, string $currency = self::DEFAULT_CURRENCY ): self {
		if ( $crowns < 0 || $crowns > intdiv( self::MAX_AMOUNT, 100 ) ) {
			throw new \InvalidArgumentException( 'Amount is out of range.' );
		}
		return new self( $crowns * 100, $currency );
	}

	/**
	 * Parses a human-entered amount in major units ("1 000", "1000,50", "250 Kč").
	 *
	 * Accepts spaces (including non-breaking) as thousands separators and a
	 * comma or dot as the decimal separator with at most two decimals.
	 *
	 * @param string $input    User input.
	 * @param string $currency ISO 4217 code.
	 * @throws \InvalidArgumentException When the input is not a valid amount.
	 */
	public static function parse( string $input, string $currency = self::DEFAULT_CURRENCY ): self {
		$clean = str_replace( array( self::NBSP, "\u{202F}", ' ', "\t" ), '', trim( $input ) );
		$clean = (string) preg_replace( '/(Kč|kč|KČ|CZK|czk)$/u', '', $clean );
		if ( 1 !== preg_match( '/^(\d{1,13})(?:[.,](\d{1,2}))?$/', $clean, $m ) ) {
			throw new \InvalidArgumentException( 'Invalid amount format.' );
		}
		$major = (int) $m[1];
		$minor = isset( $m[2] ) ? (int) str_pad( $m[2], 2, '0' ) : 0;
		if ( $major > intdiv( self::MAX_AMOUNT, 100 ) ) {
			throw new \InvalidArgumentException( 'Amount is too large.' );
		}
		return new self( $major * 100 + $minor, $currency );
	}

	/**
	 * Returns the sum.
	 *
	 * @param Money $other Amount to add.
	 */
	public function add( Money $other ): self {
		$this->assert_same_currency( $other );
		return new self( $this->amount + $other->amount, $this->currency );
	}

	/**
	 * Returns the difference; the result must not be negative.
	 *
	 * @param Money $other Amount to subtract.
	 */
	public function subtract( Money $other ): self {
		$this->assert_same_currency( $other );
		return new self( $this->amount - $other->amount, $this->currency );
	}

	/**
	 * Returns a percentage of this amount, rounded half up to minor units.
	 *
	 * @param int $basis_points Percentage in basis points (1.5 % = 150).
	 * @throws \InvalidArgumentException When the rate is out of range.
	 */
	public function percentage( int $basis_points ): self {
		if ( $basis_points < 0 || $basis_points > 10000 ) {
			throw new \InvalidArgumentException( 'Percentage must be between 0 and 100 %.' );
		}
		return new self( intdiv( $this->amount * $basis_points + 5000, 10000 ), $this->currency );
	}

	/**
	 * Whether both amounts are equal (amount and currency).
	 *
	 * @param Money $other Other amount.
	 */
	public function equals( Money $other ): bool {
		return $this->amount === $other->amount && $this->currency === $other->currency;
	}

	/**
	 * Compares two amounts of the same currency: -1, 0 or 1.
	 *
	 * @param Money $other Other amount.
	 */
	public function compare( Money $other ): int {
		$this->assert_same_currency( $other );
		return $this->amount <=> $other->amount;
	}

	/**
	 * Whether the amount is zero.
	 */
	public function is_zero(): bool {
		return 0 === $this->amount;
	}

	/**
	 * Whole major units (rounded down).
	 */
	public function major(): int {
		return intdiv( $this->amount, 100 );
	}

	/**
	 * Machine format with a dot and two decimals, e.g. "1000.50" (for APIs and SPAYD).
	 */
	public function to_decimal_string(): string {
		return sprintf( '%d.%02d', intdiv( $this->amount, 100 ), $this->amount % 100 );
	}

	/**
	 * Czech display format: "1 000 Kč", "1 000,50 Kč" (non-breaking spaces).
	 *
	 * Decimals are shown only when the amount has haléře, unless forced.
	 *
	 * @param bool $force_decimals Always show two decimals.
	 */
	public function format( bool $force_decimals = false ): string {
		$major    = intdiv( $this->amount, 100 );
		$minor    = $this->amount % 100;
		$grouped  = self::group_thousands( (string) $major );
		$number   = ( $force_decimals || 0 !== $minor ) ? $grouped . ',' . sprintf( '%02d', $minor ) : $grouped;
		$currency = 'CZK' === $this->currency ? 'Kč' : $this->currency;
		return $number . self::NBSP . $currency;
	}

	/**
	 * Inserts non-breaking spaces between groups of three digits.
	 *
	 * @param string $digits Digits only.
	 */
	private static function group_thousands( string $digits ): string {
		$head = strlen( $digits ) % 3;
		$tail = substr( $digits, $head );
		// str_split( '' ) is array( '' ) before PHP 8.2, which added a stray separator to 1–2 digit amounts.
		$rest = '' === $tail ? array() : str_split( $tail, 3 );
		return implode( self::NBSP, 0 === $head ? $rest : array_merge( array( substr( $digits, 0, $head ) ), $rest ) );
	}

	/**
	 * Throws when the currencies differ.
	 *
	 * @param Money $other Other amount.
	 * @throws \InvalidArgumentException On currency mismatch.
	 */
	private function assert_same_currency( Money $other ): void {
		if ( $this->currency !== $other->currency ) {
			throw new \InvalidArgumentException( 'Currency mismatch.' );
		}
	}
}
