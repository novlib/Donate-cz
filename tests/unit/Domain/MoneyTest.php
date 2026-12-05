<?php
/**
 * Money value object.
 *
 * Threat 23.1 "Manipulation with the amount": amounts never pass through
 * floats, negative and absurd amounts are rejected.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Domain;

use DonateCZ\Domain\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase {

	private const NBSP = "\u{00A0}";

	public function test_of_stores_minor_units_and_defaults_to_czk(): void {
		$m = Money::of( 50000 );
		$this->assertSame( 50000, $m->amount );
		$this->assertSame( 'CZK', $m->currency );
		$this->assertSame( 500, $m->major() );
	}

	public function test_from_major_multiplies_by_hundred(): void {
		$this->assertSame( 100000, Money::from_major( 1000 )->amount );
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function valid_inputs(): array {
		return array(
			'plain'              => array( '500', 50000 ),
			'comma decimals'     => array( '1000,50', 100050 ),
			'dot decimals'       => array( '1000.5', 100050 ),
			'space thousands'    => array( '1 000', 100000 ),
			'nbsp thousands'     => array( "12\u{00A0}345,67", 1234567 ),
			'narrow nbsp'        => array( "1\u{202F}000", 100000 ),
			'currency suffix'    => array( '250 Kč', 25000 ),
			'code suffix'        => array( '250 CZK', 25000 ),
			'surrounding spaces' => array( '  99  ', 9900 ),
			'zero'               => array( '0', 0 ),
			'one haler'          => array( '0,01', 1 ),
		);
	}

	#[DataProvider( 'valid_inputs' )]
	public function test_parse_accepts_czech_formats( string $input, int $expected ): void {
		$this->assertSame( $expected, Money::parse( $input )->amount );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function invalid_inputs(): array {
		return array(
			'empty'          => array( '' ),
			'negative'       => array( '-100' ),
			'three decimals' => array( '10,001' ),
			'letters'        => array( 'abc' ),
			'exponent'       => array( '1e5' ),
			'two separators' => array( '1.000,00' ),
			'too large'      => array( '99999999999999' ),
			'sql'            => array( "100' OR 1=1" ),
			'array-like'     => array( '100[]' ),
		);
	}

	#[DataProvider( 'invalid_inputs' )]
	public function test_parse_rejects_invalid_input( string $input ): void {
		$this->expectException( \InvalidArgumentException::class );
		Money::parse( $input );
	}

	public function test_negative_amount_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		Money::of( -1 );
	}

	public function test_amount_above_maximum_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		Money::of( Money::MAX_AMOUNT + 1 );
	}

	public function test_invalid_currency_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		Money::of( 100, 'czk' );
	}

	public function test_arithmetic(): void {
		$a = Money::of( 10000 );
		$b = Money::of( 2550 );
		$this->assertSame( 12550, $a->add( $b )->amount );
		$this->assertSame( 7450, $a->subtract( $b )->amount );
		$this->assertSame( 1, $a->compare( $b ) );
		$this->assertSame( -1, $b->compare( $a ) );
		$this->assertSame( 0, $a->compare( Money::of( 10000 ) ) );
		$this->assertTrue( $a->equals( Money::of( 10000 ) ) );
		$this->assertFalse( $a->equals( Money::of( 10000, 'EUR' ) ) );
		$this->assertTrue( Money::of( 0 )->is_zero() );
	}

	public function test_objects_are_immutable(): void {
		$a = Money::of( 100 );
		$a->add( Money::of( 50 ) );
		$this->assertSame( 100, $a->amount );
	}

	public function test_subtraction_below_zero_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		Money::of( 100 )->subtract( Money::of( 101 ) );
	}

	public function test_currency_mismatch_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		Money::of( 100 )->add( Money::of( 100, 'EUR' ) );
	}

	/**
	 * @return array<string, array{int, int, int}>
	 */
	public static function percentages(): array {
		return array(
			'1.5 % of 1000 Kč'       => array( 100000, 150, 1500 ),
			'round half up'          => array( 100, 150, 2 ),     // 1.5 haléře → 2.
			'round down'             => array( 100, 140, 1 ),     // 1.4 haléře → 1.
			'zero rate'              => array( 100000, 0, 0 ),
			'hundred percent'        => array( 12345, 10000, 12345 ),
			'max amount no overflow' => array( Money::MAX_AMOUNT, 10000, Money::MAX_AMOUNT ),
		);
	}

	#[DataProvider( 'percentages' )]
	public function test_percentage_in_basis_points( int $amount, int $bp, int $expected ): void {
		$this->assertSame( $expected, Money::of( $amount )->percentage( $bp )->amount );
	}

	public function test_percentage_out_of_range_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		Money::of( 100 )->percentage( 10001 );
	}

	/**
	 * @return array<string, array{int, bool, string}>
	 */
	public static function formats(): array {
		return array(
			'whole'          => array( 50000, false, '500' . self::NBSP . 'Kč' ),
			'thousands'      => array( 100000, false, '1' . self::NBSP . '000' . self::NBSP . 'Kč' ),
			'millions'       => array( 123456789, false, '1' . self::NBSP . '234' . self::NBSP . '567,89' . self::NBSP . 'Kč' ),
			'decimals shown' => array( 100050, false, '1' . self::NBSP . '000,50' . self::NBSP . 'Kč' ),
			'forced'         => array( 50000, true, '500,00' . self::NBSP . 'Kč' ),
			'zero'           => array( 0, false, '0' . self::NBSP . 'Kč' ),
			'one haler'      => array( 1, false, '0,01' . self::NBSP . 'Kč' ),
			'exactly 3'      => array( 99900, false, '999' . self::NBSP . 'Kč' ),
			'six digits'     => array( 10000000, false, '100' . self::NBSP . '000' . self::NBSP . 'Kč' ),
		);
	}

	#[DataProvider( 'formats' )]
	public function test_czech_format( int $amount, bool $force, string $expected ): void {
		$this->assertSame( $expected, Money::of( $amount )->format( $force ) );
	}

	public function test_other_currency_uses_its_code(): void {
		$this->assertSame( '10' . self::NBSP . 'EUR', Money::of( 1000, 'EUR' )->format() );
	}

	public function test_decimal_string_for_apis(): void {
		$this->assertSame( '1000.50', Money::of( 100050 )->to_decimal_string() );
		$this->assertSame( '0.05', Money::of( 5 )->to_decimal_string() );
		$this->assertSame( '341.00', Money::of( 34100 )->to_decimal_string() );
	}

	public function test_parse_and_format_round_trip(): void {
		foreach ( array( 1, 99, 100, 12345, 100000, 987654321 ) as $amount ) {
			$this->assertSame( $amount, Money::parse( Money::of( $amount )->format( true ) )->amount );
		}
	}

	/**
	 * Amounts with one or two digits before the decimal point (str_split( '' )
	 * returned array( '' ) before PHP 8.2 and left a trailing separator).
	 */
	public function test_small_amounts_have_no_stray_separator(): void {
		$nbsp = "\u{00A0}";
		$this->assertSame( '0' . $nbsp . 'Kč', Money::of( 0 )->format() );
		$this->assertSame( '5' . $nbsp . 'Kč', Money::of( 500 )->format() );
		$this->assertSame( '50' . $nbsp . 'Kč', Money::of( 5000 )->format() );
		$this->assertSame( '500' . $nbsp . 'Kč', Money::of( 50000 )->format() );
		$this->assertSame( '1' . $nbsp . '000' . $nbsp . 'Kč', Money::of( 100000 )->format() );
		$this->assertSame( '10' . $nbsp . '000' . $nbsp . 'Kč', Money::of( 1000000 )->format() );
	}
}
