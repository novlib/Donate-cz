<?php
/**
 * Bank account numbers, IBAN, SPAYD and the QR encoder (M6).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Banking;

use DonateCZ\Banking\BankAccount;
use DonateCZ\Banking\QrCode;
use DonateCZ\Banking\Spayd;
use PHPUnit\Framework\TestCase;

final class BankingTest extends TestCase {

	public function test_czech_account_converts_to_iban(): void {
		$account = BankAccount::parse( '19-2000145399/0800' );
		$this->assertNotNull( $account );
		$this->assertSame( 'CZ6508000000192000145399', $account->iban(), 'Example of the Czech National Bank.' );
		$this->assertSame( '19-2000145399/0800', $account->local() );
		$this->assertSame( 'CZ65 0800 0000 1920 0014 5399', BankAccount::format_iban( $account->iban() ) );
		$this->assertSame( '…5399/0800', $account->masked() );

		$fio = BankAccount::parse( ' 2000145399 / 2010 ' );
		$this->assertNotNull( $fio );
		$this->assertTrue( BankAccount::iban_valid( $fio->iban() ) );
		$this->assertSame( 'CZ', substr( $fio->iban(), 0, 2 ) );

		$back = BankAccount::from_iban( 'CZ65 0800 0000 1920 0014 5399' );
		$this->assertNotNull( $back );
		$this->assertSame( '19-2000145399/0800', $back->local() );
	}

	public function test_invalid_accounts_are_refused(): void {
		foreach ( array( '19-2000145398/0800', '2000145399/800', 'abc/0800', '1234567-2000145399/0800', '00/0800', '' ) as $text ) {
			$this->assertNull( BankAccount::parse( $text ), $text );
		}
		$this->assertFalse( BankAccount::mod11( '2000145398' ) );
		$this->assertTrue( BankAccount::mod11( '' ) );
		$this->assertFalse( BankAccount::iban_valid( 'CZ6608000000192000145399' ), 'Wrong check digits.' );
		$this->assertTrue( BankAccount::iban_valid( 'DE89 3704 0044 0532 0130 00' ) );
		$this->assertNull( BankAccount::from_iban( 'DE89370400440532013000' ), 'Not Czech.' );
	}

	public function test_spayd_follows_the_specification(): void {
		$this->assertSame(
			'SPD*1.0*ACC:CZ6508000000192000145399*AM:450.00*CC:CZK*MSG:PLATBA ZA ZBOZI*X-VS:1234567890*',
			Spayd::build( 'CZ65 0800 0000 1920 0014 5399', 45000, '1234567890', 'Platba za zboží' )
		);
		$this->assertSame(
			'SPD*1.0*ACC:CZ6508000000192000145399*AM:0.05*CC:CZK*MSG:DAR %2A STRECHA 100%25*RN:SPOLEK STRECHA*',
			Spayd::build( 'CZ6508000000192000145399', 5, '', "Dar * Střecha\n100%", 'Spolek Střecha' )
		);
		$this->assertSame( 'SPD*1.0*ACC:CZ6508000000192000145399*CC:CZK*X-VS:42*', Spayd::build( 'CZ6508000000192000145399', 0, '0000000042' ) );
		$long = Spayd::text( str_repeat( 'Ž', 80 ), Spayd::MSG_MAX );
		$this->assertSame( 60, strlen( $long ) );
		$this->assertSame( 60, strlen( Spayd::text( str_repeat( '*', 30 ), Spayd::MSG_MAX ) ), 'Escapes are never cut in half.' );
		$this->assertNull( Spayd::build( 'CZ6608000000192000145399', 100 ) );
		$this->assertNull( Spayd::build( 'CZ6508000000192000145399', Spayd::AMOUNT_MAX + 1 ) );
		$this->assertNull( Spayd::build( 'CZ6508000000192000145399', 100, '12345678901' ) );
	}

	public function test_reed_solomon_matches_the_standard_example(): void {
		// "HELLO WORLD", version 1-M (ISO/IEC 18004 worked example).
		$data = array( 32, 91, 11, 120, 209, 114, 220, 77, 67, 64, 236, 17, 236, 17, 236, 17 );
		$this->assertSame( array( 196, 35, 39, 119, 235, 215, 231, 226, 93, 23 ), QrCode::rs_remainder( $data, QrCode::rs_divisor( 10 ) ) );
	}

	public function test_format_and_version_information(): void {
		$expected = array( '101010000010010', '101000100100101', '101111001111100', '101101101001011', '100010111111001', '100000011001110', '100111110010111', '100101010100000' );
		foreach ( $expected as $mask => $bits ) {
			$this->assertSame( $bits, str_pad( decbin( QrCode::format_bits( $mask ) ), 15, '0', STR_PAD_LEFT ), 'Level M, mask ' . $mask );
		}
		$this->assertSame( '000111110010010100', str_pad( decbin( QrCode::version_bits( 7 ) ), 18, '0', STR_PAD_LEFT ) );
		$this->assertSame( '001111100100101000', str_pad( decbin( QrCode::version_bits( 15 ) ), 18, '0', STR_PAD_LEFT ) );
	}

	public function test_codewords_and_capacity(): void {
		$this->assertSame( 1, QrCode::version_for( 14 ) );
		$this->assertSame( 2, QrCode::version_for( 15 ) );
		$this->assertSame( 15, QrCode::version_for( 412 ) );
		$this->assertNull( QrCode::version_for( 413 ) );
		$this->assertNull( QrCode::encode( str_repeat( 'A', 413 ) ) );
		foreach ( array( 1, 5, 9, 10, 15 ) as $version ) {
			$length = 8 * QrCode::data_codewords( $version );
			$this->assertCount( array( 0, 26, 44, 70, 100, 134, 172, 196, 242, 292, 346, 404, 466, 532, 581, 655 )[ $version ], QrCode::codewords( str_repeat( 'x', intdiv( $length - 28, 8 ) ), $version ) );
		}
		// Byte mode, count 5, "hello", terminator and padding.
		$words = QrCode::codewords( 'hello', 1 );
		$this->assertSame( array( 0x40, 0x56, 0x86, 0x56, 0xC6, 0xC6, 0xF0, 0xEC, 0x11 ), array_slice( $words, 0, 9 ) );
	}

	public function test_symbol_structure(): void {
		$spayd = (string) Spayd::build( 'CZ6508000000192000145399', 50000, '1234567890', 'Dar pro Spolek Strecha' );
		$qr    = QrCode::encode( $spayd );
		$this->assertNotNull( $qr );
		$size = $qr->size();
		$this->assertSame( 17 + 4 * $qr->version, $size );
		// Finder patterns: dark border, light ring, dark centre; light separator.
		foreach ( array( array( 0, 0 ), array( 0, $size - 7 ), array( $size - 7, 0 ) ) as $corner ) {
			$this->assertTrue( $qr->dark( $corner[0], $corner[1] ) );
			$this->assertFalse( $qr->dark( $corner[0] + 1, $corner[1] + 1 ) );
			$this->assertTrue( $qr->dark( $corner[0] + 3, $corner[1] + 3 ) );
		}
		$this->assertFalse( $qr->dark( 7, 7 ) );
		// Timing patterns alternate.
		for ( $i = 8; $i < $size - 8; $i++ ) {
			$this->assertSame( 0 === $i % 2, $qr->dark( 6, $i ) );
			$this->assertSame( 0 === $i % 2, $qr->dark( $i, 6 ) );
		}
		$this->assertTrue( $qr->dark( $size - 8, 8 ), 'Dark module.' );
		// Both copies of the format information agree with the chosen mask.
		$bits  = QrCode::format_bits( $qr->mask );
		$first = 0;
		for ( $i = 0; $i <= 5; $i++ ) {
			$first |= ( $qr->dark( $i, 8 ) ? 1 : 0 ) << $i;
		}
		$second = 0;
		for ( $i = 0; $i < 8; $i++ ) {
			$second |= ( $qr->dark( 8, $size - 1 - $i ) ? 1 : 0 ) << $i;
		}
		$this->assertSame( $bits & 0x3F, $first );
		$this->assertSame( $bits & 0xFF, $second );

		$svg = $qr->svg( 'QR <platba>' );
		$this->assertStringStartsWith( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . ( $size + 8 ) . ' ' . ( $size + 8 ) . '"', $svg );
		$this->assertStringContainsString( '<title>QR &lt;platba&gt;</title>', $svg );
		$this->assertDoesNotMatchRegularExpression( '/<script|on[a-z]+=/i', $svg );

		$png = $qr->png( 4 );
		$this->assertStringStartsWith( "\x89PNG\r\n\x1a\n", $png );
		$header = unpack( 'Nwidth/Nheight', substr( $png, 16, 8 ) );
		$this->assertSame( ( $size + 8 ) * 4, $header['width'] );
	}
}
