<?php
/**
 * Fio banka API provider (M6).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Banking;

use DonateCZ\Banking\BankProviderError;
use DonateCZ\Banking\BankTransaction;
use DonateCZ\Banking\FioApiProvider;
use DonateCZ\Http\HttpResponse;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class FioApiProviderTest extends WpTestCase {

	public const NOW = 1_800_000_000;

	private FakeHttpClient $http;
	private ArrayOptionStore $options;
	private int $clock = self::NOW;
	private string $token;

	protected function setUp(): void {
		parent::setUp();
		MemoryLock::$held = array();
		$this->http       = new FakeHttpClient();
		$this->options    = new ArrayOptionStore();
		// Generated per run: never a real-looking secret in the repository.
		$this->token = substr( str_repeat( bin2hex( random_bytes( 16 ) ), 2 ), 0, 64 );
	}

	private function provider( ?string $token = null ): FioApiProvider {
		$value = $token ?? $this->token;
		return new FioApiProvider(
			$this->http,
			$this->options,
			static fn(): string => $value,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			fn(): int => $this->clock
		);
	}

	/**
	 * A column as Fio sends it.
	 *
	 * @param int   $id    Column number.
	 * @param mixed $value Value.
	 * @return array{value: mixed, name: string, id: int}
	 */
	private static function col( int $id, mixed $value ): array {
		return array(
			'value' => $value,
			'name'  => 'column ' . $id,
			'id'    => $id,
		);
	}

	/**
	 * A statement shaped like the JSON example of the Fio manual.
	 *
	 * @param list<array<string, mixed>> $transactions Transactions.
	 * @param mixed                      $last         idLastDownload.
	 * @return array<string, mixed>
	 */
	public static function statement( array $transactions, mixed $last = 1149190192 ): array {
		return array(
			'accountStatement' => array(
				'info'            => array(
					'accountId'      => '2400222222',
					'bankId'         => '2010',
					'currency'       => 'CZK',
					'iban'           => 'CZ7920100000002400222222',
					'bic'            => 'FIOBCZPPXXX',
					'openingBalance' => 195.00,
					'closingBalance' => 195.01,
					'dateStart'      => 1340661600000,
					'dateEnd'        => 1341007200000,
					'yearList'       => null,
					'idList'         => null,
					'idFrom'         => 1148734530,
					'idTo'           => 1149190193,
					'idLastDownload' => $last,
				),
				'transactionList' => array( 'transaction' => $transactions ),
			),
		);
	}

	/**
	 * An incoming payment.
	 *
	 * @param int    $id     Movement ID.
	 * @param float  $amount Amount in crowns.
	 * @param string $vs     Variable symbol.
	 * @param mixed  $date   Column 0.
	 * @return array<string, mixed>
	 */
	public static function payment( int $id, float $amount, string $vs = '', mixed $date = 1340661600000 ): array {
		return array(
			'column22' => self::col( 22, $id ),
			'column0'  => self::col( 0, $date ),
			'column1'  => self::col( 1, $amount ),
			'column14' => self::col( 14, 'CZK' ),
			'column2'  => self::col( 2, '2900233333' ),
			'column10' => self::col( 10, 'Pavel, Novák' ),
			'column3'  => self::col( 3, '2010' ),
			'column12' => self::col( 12, 'Fio banka, a.s.' ),
			'column4'  => self::col( 4, '0558' ),
			'column5'  => '' === $vs ? null : self::col( 5, $vs ),
			'column6'  => null,
			'column7'  => null,
			'column16' => self::col( 16, "Dar\nStřecha" ),
			'column8'  => self::col( 8, 'Příjem převodem uvnitř banky' ),
			'column9'  => null,
			'column17' => self::col( 17, 2105685816 ),
		);
	}

	/**
	 * Downloads and returns the stored movements.
	 *
	 * @return list<BankTransaction>
	 */
	private function fetch( FioApiProvider $provider ): array {
		$stored = array();
		$provider->fetch(
			static function ( array $movements ) use ( &$stored ): void {
				$stored = array_merge( $stored, $movements );
			}
		);
		return $stored;
	}

	public function test_movements_follow_the_manual(): void {
		$this->http->reply(
			self::statement(
				array(
					self::payment( 1148734530, 1.00, '0001234567' ),
					self::payment( 1148734781, -1.00, '42' ),
					self::payment( 1149190193, 1500.5, '', '2012-06-30+0200' ),
				)
			)
		);
		$list = $this->fetch( $this->provider() );

		$this->assertCount( 2, $list, 'Outgoing movements are dropped.' );
		$this->assertSame( 'GET', $this->http->requests[0]['method'] );
		$this->assertSame( FioApiProvider::BASE_URL . 'last/' . $this->token . '/transactions.json', $this->http->requests[0]['url'] );

		$first = $list[0];
		$this->assertSame( 'fio', $first->provider );
		$this->assertSame( '2400222222/2010', $first->account );
		$this->assertSame( '1148734530', $first->external_id );
		$this->assertSame( '2012-06-26 00:00:00', $first->booked_at, 'Milliseconds are a Prague date.' );
		$this->assertSame( 100, $first->amount );
		$this->assertSame( '1234567', $first->variable_symbol );
		$this->assertSame( '0558', $first->constant_symbol );
		$this->assertSame( 'Dar Střecha', $first->message );
		$this->assertSame( 'Pavel, Novák', $first->counterparty_name );
		$this->assertSame( '2900233333/2010', $first->counterparty_account );
		$this->assertSame( '…3333/2010', $first->masked_counterparty() );

		$this->assertSame( '2012-06-30 00:00:00', $list[1]->booked_at, 'The rrrr-mm-dd+GMT form of the table.' );
		$this->assertSame( 150050, $list[1]->amount );
		$this->assertSame( '', $list[1]->variable_symbol );
		$this->assertSame( '1149190193', $this->provider()->state()['cursor'] );
	}

	public function test_one_request_per_30_seconds_per_token(): void {
		$this->http->reply( self::statement( array() ) );
		$this->fetch( $this->provider() );
		$this->assertCount( 1, $this->http->requests );

		$this->clock += 10;
		try {
			$this->fetch( $this->provider() );
			$this->fail( 'A second request within 30 seconds must not be sent.' );
		} catch ( BankProviderError $e ) {
			$this->assertSame( BankProviderError::RATE_LIMITED, $e->reason );
			$this->assertSame( FioApiProvider::INTERVAL - 10, $e->retry_after );
		}
		$this->assertCount( 1, $this->http->requests, 'Nothing was sent to Fio.' );
		$this->assertSame( FioApiProvider::INTERVAL - 10, $this->provider()->wait_seconds() );

		$this->clock += FioApiProvider::INTERVAL - 10;
		$this->http->reply( self::statement( array() ) );
		$this->fetch( $this->provider() );
		$this->assertCount( 2, $this->http->requests );
	}

	public function test_failed_requests_count_for_the_limit(): void {
		$this->http->fail();
		try {
			$this->fetch( $this->provider() );
		} catch ( BankProviderError $e ) {
			$this->assertSame( BankProviderError::UNAVAILABLE, $e->reason );
		}
		$this->assertGreaterThan( 0, $this->provider()->wait_seconds() );
	}

	public function test_http_409_is_reported_as_rate_limited(): void {
		$this->http->queue[] = new HttpResponse( 409, '' );
		try {
			$this->fetch( $this->provider() );
			$this->fail( 'Expected a rate limit.' );
		} catch ( BankProviderError $e ) {
			$this->assertSame( BankProviderError::RATE_LIMITED, $e->reason );
			$this->assertSame( FioApiProvider::INTERVAL, $e->retry_after );
		}
	}

	public function test_error_codes_and_no_token_in_messages(): void {
		$cases = array(
			500 => BankProviderError::INVALID_TOKEN,
			413 => BankProviderError::TOO_MANY,
			422 => BankProviderError::TOO_OLD,
			404 => BankProviderError::UNAVAILABLE,
		);
		foreach ( $cases as $status => $reason ) {
			$this->clock        += 60;
			$this->http->queue[] = new HttpResponse( $status, 'error for ' . $this->token );
			try {
				$this->fetch( $this->provider() );
				$this->fail( 'Expected an error for HTTP ' . $status );
			} catch ( BankProviderError $e ) {
				$this->assertSame( $reason, $e->reason );
				$this->assertStringNotContainsString( $this->token, $e->getMessage() );
			}
		}
		$this->assertTrue( $this->provider()->state()['token_invalid'] );
		$this->assertStringNotContainsString( $this->token, (string) wp_json_encode( $this->options->get( FioApiProvider::STATE_OPTION ) ), 'The state keeps only a hash of the token.' );

		$this->clock        += 60;
		$this->http->queue[] = new HttpResponse( 200, '<html>maintenance</html>' );
		try {
			$this->fetch( $this->provider() );
			$this->fail( 'Expected a bad response.' );
		} catch ( BankProviderError $e ) {
			$this->assertSame( BankProviderError::BAD_RESPONSE, $e->reason );
		}
	}

	public function test_failed_save_rewinds_the_bank_cursor_so_nothing_is_lost(): void {
		$this->http->reply( self::statement( array( self::payment( 1148734530, 500.0, '1234567890' ) ), 1147608196 ) );
		try {
			$this->provider()->fetch(
				static function (): void {
					throw new \RuntimeException( 'Database is down.' );
				}
			);
			$this->fail( 'The storage error must surface.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Database is down.', $e->getMessage() );
		}

		$this->clock        += FioApiProvider::INTERVAL;
		$this->http->queue[] = new HttpResponse( 200, '' );
		$this->assertSame( 0, $this->provider()->fetch( static function (): void {} ) );
		$this->assertSame( FioApiProvider::BASE_URL . 'set-last-id/' . $this->token . '/1147608196/', $this->http->requests[1]['url'] );

		$this->clock += FioApiProvider::INTERVAL;
		$this->http->reply( self::statement( array( self::payment( 1148734530, 500.0, '1234567890' ) ), 1147608196 ) );
		$this->assertCount( 1, $this->fetch( $this->provider() ), 'The movement comes again.' );
		$this->assertArrayNotHasKey( 'rewind', $this->provider()->state() );
	}

	public function test_first_download_rewinds_by_date(): void {
		$this->http->reply( self::statement( array( self::payment( 1, 10.0, '', '2026-11-30+0100' ), self::payment( 2, 10.0, '', '2026-11-28+0100' ) ), null ) );
		try {
			$this->provider()->fetch(
				static function (): void {
					throw new \RuntimeException( 'fail' );
				}
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$this->clock        += FioApiProvider::INTERVAL;
		$this->http->queue[] = new HttpResponse( 200, '' );
		$this->provider()->fetch( static function (): void {} );
		$this->assertSame( FioApiProvider::BASE_URL . 'set-last-date/' . $this->token . '/2026-11-28/', $this->http->requests[1]['url'] );
	}

	public function test_concurrent_download_is_refused(): void {
		MemoryLock::$held['fio_fetch'] = true;
		try {
			$this->fetch( $this->provider() );
			$this->fail( 'Expected busy.' );
		} catch ( BankProviderError $e ) {
			$this->assertSame( BankProviderError::BUSY, $e->reason );
		}
		$this->assertSame( array(), $this->http->requests );
	}

	public function test_token_validation(): void {
		$this->assertTrue( FioApiProvider::valid_token( $this->token ) );
		$this->assertFalse( FioApiProvider::valid_token( '' ) );
		$this->assertFalse( FioApiProvider::valid_token( str_repeat( 'a', 63 ) . '/' ), 'No path characters in the URL.' );
		$this->assertFalse( FioApiProvider::valid_token( str_repeat( 'a', 20 ) ) );
		$this->assertFalse( $this->provider( '../x' )->is_configured() );
		try {
			$this->fetch( $this->provider( '' ) );
			$this->fail( 'Expected not configured.' );
		} catch ( BankProviderError $e ) {
			$this->assertSame( BankProviderError::NOT_CONFIGURED, $e->reason );
		}
	}

	public function test_incomplete_movements_are_skipped(): void {
		$this->assertNull( FioApiProvider::transaction( array( 'column1' => self::col( 1, 10.0 ) ), 'a' ), 'No ID.' );
		$this->assertNull(
			FioApiProvider::transaction(
				array(
					'column22' => self::col( 22, 1 ),
					'column0'  => self::col( 0, '2026-01-01' ),
					'column1'  => self::col( 1, 'x' ),
				),
				'a'
			)
		);
		$this->assertNull(
			FioApiProvider::transaction(
				array(
					'column22' => self::col( 22, 1 ),
					'column0'  => self::col( 0, 'yesterday' ),
					'column1'  => self::col( 1, 5 ),
				),
				'a'
			)
		);
		$tx = FioApiProvider::transaction(
			array(
				'column22' => self::col( 22, 1 ),
				'column0'  => self::col( 0, '2026-01-01+0100' ),
				'column1'  => self::col( 1, 0.1 + 0.2 ),
				'column5'  => self::col( 5, 'ABC' ),
			),
			'a'
		);
		$this->assertNotNull( $tx );
		$this->assertSame( 30, $tx->amount, 'Floating point amounts are rounded to haléře.' );
		$this->assertSame( '', $tx->variable_symbol, 'Invalid symbols are dropped.' );
	}
}
