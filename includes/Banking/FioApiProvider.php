<?php
/**
 * Fio banka API (read-only movements).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Core\Lock;
use DonateCZ\Core\OptionStore;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;

defined( 'ABSPATH' ) || exit;

/**
 * Movements from the Fio banka API (OPEN-QUESTIONS 92, official manual
 * API_Bankovnictvi.pdf, version 16. 10. 2025).
 *
 * - "last/{token}/transactions.json" returns the movements since the last
 *   download; the bank moves its cursor (zarážka) by itself whenever the
 *   answer has movements. If saving them fails, the plugin moves the
 *   cursor back with "set-last-id" (or "set-last-date" before the first
 *   cursor exists) in the next run, so no movement is lost; repeated
 *   movements are dropped by the unique key (provider, account, ID).
 * - One request per 30 seconds per token (HTTP 409 otherwise): every
 *   request, including failed ones, is recorded per token before it is
 *   sent, and a lock keeps cron and the "Download now" button apart.
 * - HTTP 500 = nonexistent or inactive token, 413 = more than 50 000
 *   movements, 422 = data older than 90 days. The token is part of the
 *   URL, so URLs are never logged or put into error messages.
 */
final class FioApiProvider implements BankProviderInterface {

	public const ID = 'fio';

	public const BASE_URL = 'https://fioapi.fio.cz/v1/rest/';

	/**
	 * Seconds between two requests with one token (30 by the manual, plus a margin for clock drift).
	 */
	public const INTERVAL = 31;

	/**
	 * Option with the state: last request per token, cursor, pending rewind, token problems.
	 */
	public const STATE_OPTION = 'dcz_fio_state';

	public const TOKEN_SECRET = 'fio_token';

	/**
	 * Constructor.
	 *
	 * @param HttpClient                  $http    HTTP client.
	 * @param OptionStore                 $options State.
	 * @param \Closure(): string          $token   Token reader (encrypted secret or DCZ_FIO_TOKEN).
	 * @param \Closure(string): Lock|null $lock    Lock factory.
	 * @param \Closure(): int             $clock   Unix time.
	 */
	public function __construct(
		private HttpClient $http,
		private OptionStore $options,
		private \Closure $token,
		private ?\Closure $lock,
		private \Closure $clock,
	) {
	}

	/**
	 * Provider ID.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * A token in a URL-safe form is stored.
	 */
	public function is_configured(): bool {
		return self::valid_token( $this->token() );
	}

	/**
	 * Whether a token looks like a Fio token. The manual says 64
	 * characters; letters and digits only keep it safe in the URL path.
	 * TODO(donate-cz): the manual does not state the character set and its
	 * examples are shorter, so 32 to 128 letters and digits are accepted
	 * (OPEN-QUESTIONS 95).
	 *
	 * @param string $token Token.
	 */
	public static function valid_token( string $token ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9]{32,128}$/D', $token );
	}

	/**
	 * Seconds until the next request with the current token is allowed (0 = now).
	 */
	public function wait_seconds(): int {
		$last = (int) ( $this->state()['requests'][ $this->token_key() ] ?? 0 );
		return max( 0, $last + self::INTERVAL - ( $this->clock )() );
	}

	/**
	 * The state for the administration (no token).
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$state = $this->options->get( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Downloads new movements (or first rewinds the cursor after a failed save).
	 *
	 * @param \Closure(list<BankTransaction>): void $store Saves the movements.
	 * @throws BankProviderError When the bank refused or could not be reached; a storage error from $store passes through (the cursor is rewound next time).
	 */
	public function fetch( \Closure $store ): int {
		if ( ! $this->is_configured() ) {
			throw new BankProviderError( BankProviderError::NOT_CONFIGURED, 'No Fio token.' );
		}
		$lock = null === $this->lock ? null : ( $this->lock )( 'fio_fetch' );
		if ( null !== $lock && ! $lock->acquire() ) {
			throw new BankProviderError( BankProviderError::BUSY, 'Another download is running.', self::INTERVAL );
		}
		try {
			$wait = $this->wait_seconds();
			if ( $wait > 0 ) {
				throw new BankProviderError( BankProviderError::RATE_LIMITED, 'Fio allows one request per 30 seconds.', $wait );
			}
			$state = $this->state();
			if ( isset( $state['rewind'] ) && is_array( $state['rewind'] ) ) {
				$this->rewind( $state['rewind'] );
				return 0;
			}
			$response = $this->request( 'last/' . rawurlencode( $this->token() ) . '/transactions.json' );
			$data     = json_decode( $response, true );
			if ( ! is_array( $data ) || ! is_array( $data['accountStatement']['info'] ?? null ) ) {
				throw new BankProviderError( BankProviderError::BAD_RESPONSE, 'Unexpected Fio response.' );
			}
			$info         = $data['accountStatement']['info'];
			$list         = $data['accountStatement']['transactionList']['transaction'] ?? array();
			$list         = is_array( $list ) ? array_values( $list ) : array();
			$account      = self::account_of( $info );
			$transactions = array();
			$earliest     = '';
			foreach ( $list as $item ) {
				$tx  = is_array( $item ) ? self::transaction( $item, $account, (string) ( $info['currency'] ?? 'CZK' ) ) : null;
				$day = is_array( $item ) ? self::day( $item['column0']['value'] ?? null ) : '';
				if ( '' !== $day && ( '' === $earliest || $day < $earliest ) ) {
					$earliest = $day;
				}
				if ( null !== $tx ) {
					$transactions[] = $tx;
				}
			}
			if ( array() !== $list ) {
				// The bank has moved its cursor: remember how to move it back until the movements are saved.
				$previous = $info['idLastDownload'] ?? null;
				$this->update_state(
					array(
						'rewind' => is_int( $previous ) || ( is_string( $previous ) && ctype_digit( $previous ) )
							? array( 'id' => (string) $previous )
							: array( 'date' => '' !== $earliest ? $earliest : gmdate( 'Y-m-d', ( $this->clock )() ) ),
					)
				);
				$store( $transactions );
			}
			$this->update_state(
				array(
					'rewind'        => null,
					'cursor'        => is_scalar( $info['idTo'] ?? null ) ? (string) $info['idTo'] : (string) ( $this->state()['cursor'] ?? '' ),
					'token_invalid' => false,
					'last_success'  => ( $this->clock )(),
					'account'       => $account,
				)
			);
			return count( $transactions );
		} finally {
			$lock?->release();
		}
	}

	/**
	 * Moves the bank's cursor back after movements could not be saved.
	 *
	 * @param array<string, mixed> $rewind {id} or {date}.
	 * @throws BankProviderError When the bank refused.
	 */
	private function rewind( array $rewind ): void {
		$id   = is_string( $rewind['id'] ?? null ) && ctype_digit( $rewind['id'] ) ? $rewind['id'] : '';
		$date = is_string( $rewind['date'] ?? null ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $rewind['date'] ) ? $rewind['date'] : '';
		if ( '' === $id && '' === $date ) {
			$this->update_state( array( 'rewind' => null ) );
			return;
		}
		$token = rawurlencode( $this->token() );
		$this->request( '' !== $id ? 'set-last-id/' . $token . '/' . $id . '/' : 'set-last-date/' . $token . '/' . $date . '/' );
		$this->update_state( array( 'rewind' => null ) );
	}

	/**
	 * One request, recorded for the 30-second limit before it is sent.
	 *
	 * @param string $path Path after the base URL (contains the token).
	 * @return string Body.
	 * @throws BankProviderError For every failure, without the URL.
	 */
	private function request( string $path ): string {
		$requests                       = is_array( $this->state()['requests'] ?? null ) ? $this->state()['requests'] : array();
		$requests[ $this->token_key() ] = ( $this->clock )();
		$this->update_state( array( 'requests' => $requests ) );
		try {
			$response = $this->http->request( 'GET', self::BASE_URL . $path, array( 'Accept' => 'application/json' ), '', 60 );
		} catch ( HttpError $e ) {
			unset( $e );
			throw new BankProviderError( BankProviderError::UNAVAILABLE, 'Fio could not be reached.' );
		}
		switch ( $response->status ) {
			case 200:
				return $response->body;
			case 409:
				throw new BankProviderError( BankProviderError::RATE_LIMITED, 'Fio: HTTP 409, the 30-second interval was not respected.', self::INTERVAL );
			case 500:
				$this->update_state( array( 'token_invalid' => true ) );
				throw new BankProviderError( BankProviderError::INVALID_TOKEN, 'Fio: HTTP 500, nonexistent or inactive token.' );
			case 413:
				throw new BankProviderError( BankProviderError::TOO_MANY, 'Fio: HTTP 413, more than 50 000 movements.' );
			case 422:
				throw new BankProviderError( BankProviderError::TOO_OLD, 'Fio: HTTP 422, data older than 90 days need authorization.' );
			default:
				throw new BankProviderError( BankProviderError::UNAVAILABLE, 'Fio: HTTP ' . $response->status . '.' );
		}
	}

	/**
	 * Our account from the statement header.
	 *
	 * @param array<mixed> $info accountStatement.info.
	 */
	private static function account_of( array $info ): string {
		$id   = is_scalar( $info['accountId'] ?? null ) ? (string) $info['accountId'] : '';
		$bank = is_scalar( $info['bankId'] ?? null ) ? (string) $info['bankId'] : '';
		return 1 === preg_match( '/^[\d-]{1,17}$/D', $id ) && 1 === preg_match( '/^\d{4}$/D', $bank ) ? $id . '/' . $bank : '';
	}

	/**
	 * One movement, or null when it is outgoing or incomplete.
	 *
	 * @param array<mixed> $item     Transaction with columnN entries.
	 * @param string       $account  Our account.
	 * @param string       $currency Account currency.
	 */
	public static function transaction( array $item, string $account, string $currency = 'CZK' ): ?BankTransaction {
		$value = static fn( int $column ): mixed => is_array( $item[ 'column' . $column ] ?? null ) ? ( $item[ 'column' . $column ]['value'] ?? null ) : null;
		$text  = static fn( int $column, int $max ): string => is_scalar( $value( $column ) ) ? mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $value( $column ) ) ), 0, $max ) : '';

		$id     = $value( 22 );
		$id     = is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ? (string) $id : '';
		$amount = $value( 1 );
		$day    = self::day( $value( 0 ) );
		if ( '' === $id || ! is_numeric( $amount ) || '' === $day ) {
			return null;
		}
		$halere = (int) round( (float) $amount * 100 );
		if ( $halere <= 0 ) {
			return null; // Outgoing movements are not kept.
		}
		$movement_currency = strtoupper( $text( 14, 3 ) );
		if ( 1 !== preg_match( '/^[A-Z]{3}$/D', $movement_currency ) ) {
			$movement_currency = strtoupper( substr( $currency, 0, 3 ) );
		}
		$counter = $text( 2, 40 );
		$bank    = $text( 3, 10 );
		$symbol  = static fn( int $column ): string => 1 === preg_match( '/^\d{1,10}$/D', $text( $column, 10 ) ) ? $text( $column, 10 ) : '';
		return new BankTransaction(
			self::ID,
			$account,
			$id,
			$day . ' 00:00:00',
			$halere,
			$movement_currency,
			VariableSymbols::normalize( $text( 5, 10 ) ),
			$symbol( 4 ),
			$symbol( 6 ),
			$text( 16, 255 ),
			$text( 10, 191 ),
			'' !== $counter ? $counter . ( '' !== $bank ? '/' . $bank : '' ) : ''
		);
	}

	/**
	 * Booking day: the manual's table says "rrrr-mm-dd+GMT", its JSON
	 * example has milliseconds since 1970 (OPEN-QUESTIONS 92); both are
	 * accepted, milliseconds as a Prague date.
	 *
	 * @param mixed $value Column 0 value.
	 */
	public static function day( mixed $value ): string {
		if ( is_string( $value ) && 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})/', $value, $m ) ) {
			return $m[1];
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			$date = ( new \DateTimeImmutable( '@' . intdiv( (int) $value, 1000 ) ) )->setTimezone( new \DateTimeZone( 'Europe/Prague' ) );
			return $date->format( 'Y-m-d' );
		}
		return '';
	}

	/**
	 * Current token.
	 */
	private function token(): string {
		return trim( ( $this->token )() );
	}

	/**
	 * Key of the token in the request times (never the token itself).
	 */
	private function token_key(): string {
		return substr( hash( 'sha256', $this->token() ), 0, 16 );
	}

	/**
	 * Merges values into the state option (null removes a key).
	 *
	 * @param array<string, mixed> $values Values.
	 */
	private function update_state( array $values ): void {
		$state = $this->state();
		foreach ( $values as $key => $value ) {
			if ( null === $value ) {
				unset( $state[ $key ] );
			} else {
				$state[ $key ] = $value;
			}
		}
		$this->options->set( self::STATE_OPTION, $state, false );
	}
}
