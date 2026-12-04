<?php
/**
 * Statement parsers and the upload (M6).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Banking;

use DonateCZ\Banking\Import\CamtParser;
use DonateCZ\Banking\Import\CsvParser;
use DonateCZ\Banking\Import\GpcParser;
use DonateCZ\Banking\Import\ImportError;
use DonateCZ\Banking\Import\Statement;
use DonateCZ\Banking\Import\StatementImport;
use DonateCZ\Tests\Support\WpTestCase;

final class StatementImportTest extends WpTestCase {

	/**
	 * A "075" record laid out byte by byte as Fio documents it.
	 *
	 * @param array<string, string|int> $f Fields.
	 */
	public static function gpc_item( array $f ): string {
		$f   += array(
			'account'  => '2000145399',
			'counter'  => '0000192900233333',
			'document' => '1',
			'amount'   => 50000,
			'code'     => '2',
			'vs'       => '1234567',
			'bank'     => '0800',
			'ks'       => '0308',
			'ss'       => '',
			'name'     => 'NOVAK PAVEL',
			'currency' => '0203',
			'date'     => '241226',
		);
		$line = '075'
			. str_pad( (string) $f['account'], 16, '0', STR_PAD_LEFT )
			. str_pad( (string) $f['counter'], 16, '0', STR_PAD_LEFT )
			. str_pad( (string) $f['document'], 13, '0', STR_PAD_LEFT )
			. str_pad( (string) $f['amount'], 12, '0', STR_PAD_LEFT )
			. $f['code']
			. str_pad( (string) $f['vs'], 10, '0', STR_PAD_LEFT )
			. '00' . $f['bank'] . $f['ks']
			. str_pad( (string) $f['ss'], 10, '0', STR_PAD_LEFT )
			. '000000'
			. str_pad( (string) $f['name'], 20, ' ' )
			. '0'
			. $f['currency']
			. $f['date'];
		self::assertSame( 128, strlen( $line ), 'Fio: 128 characters plus CR LF.' );
		return $line . "\r\n";
	}

	/**
	 * A GPC statement.
	 *
	 * @param list<string> $items Items.
	 */
	public static function gpc( array $items ): string {
		$header = '074' . str_pad( '2000145399', 16, '0', STR_PAD_LEFT ) . str_pad( 'SPOLEK', 20 ) . '011226' . str_repeat( '0', 14 ) . '+' . str_repeat( '0', 14 ) . '+' . str_repeat( '0', 14 ) . '0' . str_repeat( '0', 14 ) . '0' . '001' . '311226' . str_repeat( ' ', 14 );
		return $header . "\r\n" . implode( '', $items );
	}

	public function test_gpc_follows_the_fio_layout(): void {
		$list = GpcParser::parse(
			self::gpc(
				array(
					self::gpc_item( array( 'name' => "NOV\xC1K PAVEL" ) ),
					self::gpc_item(
						array(
							'code'   => '1',
							'amount' => 999,
						)
					),
					self::gpc_item( array( 'code' => '5' ) ),
					self::gpc_item(
						array(
							'counter'  => '0',
							'vs'       => '0',
							'amount'   => 12345,
							'currency' => '0978',
							'date'     => '010127',
							'ks'       => '0000',
							'bank'     => '0000',
							'name'     => '',
						)
					),
				)
			)
		);
		$this->assertCount( 2, $list, 'Debits and reversals are not kept.' );
		$tx = $list[0];
		$this->assertSame( 'gpc', $tx->provider );
		$this->assertSame( '2000145399', $tx->account );
		$this->assertSame( '2026-12-24 00:00:00', $tx->booked_at );
		$this->assertSame( 50000, $tx->amount );
		$this->assertSame( 'CZK', $tx->currency );
		$this->assertSame( '1234567', $tx->variable_symbol );
		$this->assertSame( '0308', $tx->constant_symbol );
		$this->assertSame( '19-2900233333/0800', $tx->counterparty_account, 'Prefix and number, bank code from BBBBKSYM.' );
		$this->assertSame( 'NOVÁK PAVEL', $tx->counterparty_name, 'Windows-1250.' );
		$this->assertStringStartsWith( 'fp:', $tx->external_id );

		$this->assertSame( 'EUR', $list[1]->currency );
		$this->assertSame( '', $list[1]->counterparty_account );
		$this->assertSame( '', $list[1]->variable_symbol );
		$this->assertSame( '2027-01-01 00:00:00', $list[1]->booked_at );
	}

	public function test_gpc_rejects_other_files(): void {
		foreach ( array( 'hello', "075short\r\n", '' ) as $bytes ) {
			try {
				GpcParser::parse( $bytes );
				$this->fail( 'Expected an error.' );
			} catch ( ImportError $e ) {
				$this->assertContains( $e->reason, array( ImportError::BAD_FORMAT, ImportError::EMPTY_FILE ) );
			}
		}
	}

	public function test_identical_payments_in_one_file_are_both_kept(): void {
		$file  = self::gpc( array( self::gpc_item( array() ), self::gpc_item( array() ), self::gpc_item( array( 'vs' => '1' ) ) ) );
		$first = GpcParser::parse( $file );
		$this->assertCount( 3, array_unique( array_map( static fn( $tx ): string => $tx->external_id, $first ) ) );
		$this->assertStringEndsWith( '#2', $first[1]->external_id );
		$again = GpcParser::parse( $file );
		$this->assertSame( array_map( static fn( $tx ): string => $tx->external_id, $first ), array_map( static fn( $tx ): string => $tx->external_id, $again ), 'The same file gives the same IDs.' );
	}

	/**
	 * A camt.053 document.
	 *
	 * @param string $entries Ntry elements.
	 * @param string $version Schema version.
	 */
	public static function camt( string $entries, string $version = '001.08' ): string {
		return '<?xml version="1.0" encoding="UTF-8"?>'
			. '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.' . $version . '"><BkToCstmrStmt><GrpHdr><MsgId>1</MsgId></GrpHdr><Stmt><Id>1</Id>'
			. '<Acct><Id><IBAN>CZ9320100000002000145399</IBAN></Id></Acct>'
			. $entries . '</Stmt></BkToCstmrStmt></Document>';
	}

	/**
	 * An entry.
	 *
	 * @param array<string, string> $f Fields.
	 */
	public static function entry( array $f = array() ): string {
		$f += array(
			'amount' => '500.00',
			'ccy'    => 'CZK',
			'cd'     => 'CRDT',
			'ref'    => '26062519991',
			'e2e'    => '/VS1234567/SS77/KS0308',
			'strd'   => '',
			'date'   => '2026-12-24',
			'rvsl'   => '',
			'msg'    => 'Dar & podpora',
		);
		return '<Ntry><NtryRef>x</NtryRef><Amt Ccy="' . $f['ccy'] . '">' . $f['amount'] . '</Amt><CdtDbtInd>' . $f['cd'] . '</CdtDbtInd>'
			. ( '' === $f['rvsl'] ? '' : '<RvslInd>' . $f['rvsl'] . '</RvslInd>' )
			. '<Sts><Cd>BOOK</Cd></Sts><BookgDt><Dt>' . $f['date'] . '</Dt></BookgDt><AcctSvcrRef>' . $f['ref'] . '</AcctSvcrRef>'
			. '<NtryDtls><TxDtls><Refs><EndToEndId>' . $f['e2e'] . '</EndToEndId></Refs>'
			. '<RltdPties><Dbtr><Pty><Nm>Jana Nováková</Nm></Pty></Dbtr><DbtrAcct><Id><IBAN>CZ6508000000192000145399</IBAN></Id></DbtrAcct></RltdPties>'
			. '<RmtInf><Ustrd>' . htmlspecialchars( $f['msg'], ENT_XML1 ) . '</Ustrd>' . ( '' === $f['strd'] ? '' : '<Strd><CdtrRefInf><Ref>' . $f['strd'] . '</Ref></CdtrRefInf></Strd>' ) . '</RmtInf>'
			. '</TxDtls></NtryDtls></Ntry>';
	}

	public function test_camt_credits_with_czech_symbols(): void {
		$list = CamtParser::parse(
			self::camt(
				self::entry()
				. self::entry(
					array(
						'cd'  => 'DBIT',
						'ref' => '2',
					)
				)
				. self::entry(
					array(
						'rvsl' => 'true',
						'ref'  => '3',
					)
				)
				. self::entry(
					array(
						'e2e'    => 'NOTPROVIDED',
						'strd'   => '0000042',
						'ref'    => 'NOTPROVIDED',
						'amount' => '1250.5',
					)
				)
			)
		);
		$this->assertCount( 2, $list );
		$tx = $list[0];
		$this->assertSame( 'camt', $tx->provider );
		$this->assertSame( '2000145399/2010', $tx->account );
		$this->assertSame( '26062519991', $tx->external_id );
		$this->assertSame( 50000, $tx->amount );
		$this->assertSame( '1234567', $tx->variable_symbol );
		$this->assertSame( '77', $tx->specific_symbol );
		$this->assertSame( '0308', $tx->constant_symbol );
		$this->assertSame( 'Dar & podpora', $tx->message );
		$this->assertSame( 'Jana Nováková', $tx->counterparty_name );
		$this->assertSame( '19-2000145399/0800', $tx->counterparty_account );

		$this->assertSame( '42', $list[1]->variable_symbol, 'Structured creditor reference.' );
		$this->assertSame( 125050, $list[1]->amount );
		$this->assertStringStartsWith( 'fp:', $list[1]->external_id );
		$this->assertCount( 1, CamtParser::parse( self::camt( self::entry(), '001.02' ) ), 'Older schema versions too.' );
	}

	public function test_camt_refuses_entities_and_external_references(): void {
		$secret = tempnam( sys_get_temp_dir(), 'dcz' );
		file_put_contents( (string) $secret, 'TOP-SECRET-LINE' );
		$attacks = array(
			'<?xml version="1.0"?><!DOCTYPE d [<!ENTITY x SYSTEM "file://' . $secret . '">]>' . substr( self::camt( self::entry( array( 'msg' => '&x;' ) ) ), 38 ),
			'<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]>' . substr( self::camt( '' ), 38 ),
			"<?xml version=\"1.0\"?>\n<! doctype d SYSTEM \"http://127.0.0.1/x.dtd\">" . substr( self::camt( '' ), 38 ),
		);
		foreach ( $attacks as $xml ) {
			try {
				CamtParser::parse( $xml );
				$this->fail( 'A document type declaration must be refused.' );
			} catch ( ImportError $e ) {
				$this->assertSame( ImportError::UNSAFE_XML, $e->reason );
				$this->assertStringNotContainsString( 'TOP-SECRET', $e->getMessage() );
			}
		}
		unlink( (string) $secret );

		// UTF-16 could hide the declaration from the check.
		$utf16 = (string) mb_convert_encoding( $attacks[0], 'UTF-16LE', 'UTF-8' );
		try {
			CamtParser::parse( "\xFF\xFE" . $utf16 );
			$this->fail( 'UTF-16 must be refused.' );
		} catch ( ImportError $e ) {
			$this->assertSame( ImportError::BAD_FORMAT, $e->reason );
		}
		foreach ( array( '<html/>', 'not xml', '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.03"/>' ) as $other ) {
			try {
				CamtParser::parse( $other );
				$this->fail( 'Expected a format error.' );
			} catch ( ImportError $e ) {
				$this->assertSame( ImportError::BAD_FORMAT, $e->reason );
			}
		}
	}

	public function test_csv_with_a_column_mapping(): void {
		$mapping = CsvParser::mapping(
			array(
				'delimiter'   => ';',
				'header_rows' => '1',
				'columns'     => array(
					'date'                 => '1',
					'amount'               => '2',
					'variable_symbol'      => '3',
					'message'              => '4',
					'counterparty_account' => '5',
					'counterparty_bank'    => '6',
					'counterparty_name'    => '7',
					'evil'                 => '9',
				),
			)
		);
		$this->assertArrayNotHasKey( 'evil', $mapping['columns'] );
		$csv     = "Datum;Částka;VS;Zpráva;Účet;Banka;Název\n"
			. "24.12.2026;1 500,50;0001234567;\"Dar; střecha\";19-2000145399;0800;Jana Nováková\n"
			. "24. 12. 2026;-200,00;;Nájem;;;\n"
			. "2026-12-25;1.234,5;;=HYPERLINK(\"x\");;;\n"
			. "zítra;100;;;;;\n";
		$skipped = 0;
		$list    = CsvParser::parse( $csv, $mapping, '2000145399/2010', $skipped );
		$this->assertCount( 2, $list );
		$this->assertSame( 1, $skipped );
		$this->assertSame( 150050, $list[0]->amount );
		$this->assertSame( '1234567', $list[0]->variable_symbol );
		$this->assertSame( 'Dar; střecha', $list[0]->message );
		$this->assertSame( '19-2000145399/0800', $list[0]->counterparty_account );
		$this->assertSame( '2026-12-24 00:00:00', $list[0]->booked_at );
		$this->assertSame( 123450, $list[1]->amount );
		$this->assertSame( '=HYPERLINK("x")', $list[1]->message, 'Stored as text; escaped on output.' );

		// Windows-1250 export.
		$this->assertSame(
			'Nováková',
			CsvParser::parse(
				"1.1.2027;10;;;;;Nov\xE1kov\xE1\n",
				CsvParser::mapping(
					array(
						'header_rows' => 0,
						'columns'     => array(
							'date'              => 1,
							'amount'            => 2,
							'counterparty_name' => 7,
						),
					)
				),
				'a'
			)[0]->counterparty_name
		);

		try {
			CsvParser::parse(
				$csv,
				CsvParser::mapping(
					array(
						'columns' => array(
							'date'   => 4,
							'amount' => 3,
						),
					)
				),
				'a'
			);
			$this->fail( 'A mapping that reads nothing must be reported.' );
		} catch ( ImportError $e ) {
			$this->assertSame( ImportError::BAD_MAPPING, $e->reason );
		}
		try {
			CsvParser::parse( $csv, CsvParser::mapping( array() ), 'a' );
			$this->fail( 'Date and amount are required.' );
		} catch ( ImportError $e ) {
			$this->assertSame( ImportError::BAD_MAPPING, $e->reason );
		}
	}

	public function test_amounts_and_dates(): void {
		$cases = array(
			'1 234,50'     => 123450,
			'1234.5'       => 123450,
			'1.234'        => 123400,
			'1,234.56'     => 123456,
			'-100'         => -10000,
			"1\u{00A0}000" => 100000,
			'500 Kč'       => 50000,
			'12,3,4'       => 123400,
		);
		foreach ( $cases as $text => $halere ) {
			$this->assertSame( $halere, CsvParser::amount( (string) $text ), (string) $text );
		}
		foreach ( array( '', 'abc', '1e5', '1..2', '12a' ) as $bad ) {
			$this->assertNull( CsvParser::amount( $bad ), $bad );
		}
		$this->assertSame( '2026-02-01', CsvParser::day( '1.2.2026' ) );
		$this->assertSame( '2026-02-01', CsvParser::day( '01/02/26 10:00' ) );
		$this->assertNull( CsvParser::day( '30.2.2026' ) );
	}

	public function test_upload_checks(): void {
		$ok     = static fn(): bool => true;
		$read   = static fn(): string => 'data';
		$upload = array(
			'name'     => 'vypis.gpc',
			'tmp_name' => '/tmp/php123',
			'error'    => UPLOAD_ERR_OK,
			'size'     => 4,
		);
		$this->assertSame( 'data', StatementImport::uploaded_bytes( $upload, $ok, $read ) );
		$cases = array(
			ImportError::NOT_UPLOADED => array(
				null,
				array(
					'tmp_name' => '/etc/passwd',
					'error'    => UPLOAD_ERR_OK,
					'name'     => 'a.csv',
				),
			),
			ImportError::TOO_LARGE    => array( array( 'size' => Statement::MAX_BYTES + 1 ) + $upload, array( 'error' => UPLOAD_ERR_INI_SIZE ) + $upload ),
			ImportError::BAD_FORMAT   => array( array( 'name' => 'shell.php' ) + $upload, array( 'name' => 'vypis.csv.phtml' ) + $upload ),
		);
		foreach ( $cases as $reason => $files ) {
			foreach ( $files as $file ) {
				try {
					// A path that is not an upload (e.g. /etc/passwd) is refused by is_uploaded_file.
					StatementImport::uploaded_bytes( $file, static fn( string $path ): bool => '/etc/passwd' !== $path, $read );
					$this->fail( 'Expected ' . $reason );
				} catch ( ImportError $e ) {
					$this->assertSame( $reason, $e->reason );
				}
			}
		}
	}
}
