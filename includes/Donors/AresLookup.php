<?php
/**
 * Company details from ARES.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Donors;

use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;

defined( 'ABSPATH' ) || exit;

/**
 * Looks up a company in ARES (register of economic subjects of the Czech
 * Ministry of Finance) by its IČO: name and registered address, to fill
 * the donation form (M9, OPEN-QUESTIONS 124).
 *
 * Only the IČO, validated with its check digit, goes into a fixed URL on
 * a fixed host (spec 23.1, SSRF); the request goes through
 * wp_safe_remote_request() (no redirects, no private addresses). Answers
 * are cached for a day, unknown IČO for an hour.
 *
 * API: GET https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/{ico},
 * OpenAPI "ARES: REST API - veřejné" 1.4 (schemas EkonomickySubjekt, Adresa).
 * TODO(donate-cz): usage limits and the exact error bodies are not
 * documented in the OpenAPI file (OPEN-QUESTIONS 132).
 */
final class AresLookup {

	public const BASE_URL = 'https://ares.gov.cz/ekonomicke-subjekty-v-be/rest/ekonomicke-subjekty/';

	public const CACHE_TTL = DAY_IN_SECONDS;

	public const MISS_TTL = HOUR_IN_SECONDS;

	private const NONE = 'none';

	/**
	 * Constructor.
	 *
	 * @param HttpClient                         $http  HTTP client.
	 * @param \Closure(string): mixed            $get   Cache read (get_transient).
	 * @param \Closure(string, mixed, int): void $set   Cache write (set_transient).
	 */
	public function __construct(
		private HttpClient $http,
		private \Closure $get,
		private \Closure $set
	) {
	}

	/**
	 * Instance using transients.
	 *
	 * @param HttpClient $http HTTP client.
	 */
	public static function with_transients( HttpClient $http ): self {
		return new self(
			$http,
			static fn( string $key ): mixed => get_transient( $key ),
			static function ( string $key, mixed $value, int $ttl ): void {
				set_transient( $key, $value, $ttl );
			}
		);
	}

	/**
	 * Whether an IČO is valid: 8 digits with a correct check digit.
	 *
	 * @param mixed $ico Submitted value.
	 */
	public static function valid_ico( mixed $ico ): bool {
		if ( ! is_string( $ico ) || 1 !== preg_match( '/^\d{8}$/D', $ico ) ) {
			return false;
		}
		$sum = 0;
		for ( $i = 0; $i < 7; $i++ ) {
			$sum += (int) $ico[ $i ] * ( 8 - $i );
		}
		return ( ( 11 - $sum % 11 ) % 10 ) === (int) $ico[7];
	}

	/**
	 * Company by IČO.
	 *
	 * @param string $ico IČO.
	 * @return array{name: string, street: string, city: string, zip: string}|null Null if unknown.
	 * @throws HttpError When ARES cannot be reached or answers with an error.
	 */
	public function find( string $ico ): ?array {
		if ( ! self::valid_ico( $ico ) ) {
			return null;
		}
		$key    = 'dcz_ares_' . $ico;
		$cached = ( $this->get )( $key );
		if ( self::NONE === $cached ) {
			return null;
		}
		if ( is_array( $cached ) && isset( $cached['name'], $cached['street'], $cached['city'], $cached['zip'] ) ) {
			return array(
				'name'   => (string) $cached['name'],
				'street' => (string) $cached['street'],
				'city'   => (string) $cached['city'],
				'zip'    => (string) $cached['zip'],
			);
		}

		$response = $this->http->request( 'GET', self::BASE_URL . $ico, array( 'Accept' => 'application/json' ), '', 10 );
		if ( 404 === $response->status || 400 === $response->status ) {
			( $this->set )( $key, self::NONE, self::MISS_TTL );
			return null;
		}
		if ( ! $response->ok() ) {
			throw new HttpError( 'ARES answered with HTTP ' . $response->status );
		}
		$company = self::parse( $response->json() );
		( $this->set )( $key, null === $company ? self::NONE : $company, null === $company ? self::MISS_TTL : self::CACHE_TTL );
		return $company;
	}

	/**
	 * Name and address from an EkonomickySubjekt.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @return array{name: string, street: string, city: string, zip: string}|null
	 */
	public static function parse( array $data ): ?array {
		$name = self::text( $data['obchodniJmeno'] ?? null, 200 );
		if ( '' === $name ) {
			return null;
		}
		$seat   = is_array( $data['sidlo'] ?? null ) ? $data['sidlo'] : array();
		$abroad = isset( $seat['kodStatu'] ) && 'CZ' !== $seat['kodStatu'];
		if ( $abroad ) {
			return array(
				'name'   => $name,
				'street' => '',
				'city'   => '',
				'zip'    => '',
			);
		}
		$city   = self::text( $seat['nazevObce'] ?? null, 100 );
		$street = self::text( $seat['nazevUlice'] ?? null, 150 );
		if ( '' === $street ) {
			// Villages without streets: the part of the municipality and the number.
			$street = self::text( $seat['nazevCastiObce'] ?? null, 150 );
			$street = '' === $street ? $city : $street;
		}
		$number = self::number( $seat['cisloDomovni'] ?? null );
		$orient = self::number( $seat['cisloOrientacni'] ?? null );
		if ( '' !== $orient ) {
			$letter  = self::text( $seat['cisloOrientacniPismeno'] ?? null, 1 );
			$number .= ( '' === $number ? '' : '/' ) . $orient . ( 1 === preg_match( '/^[A-Za-z]$/D', $letter ) ? $letter : '' );
		}
		$zip = self::number( $seat['psc'] ?? null );
		return array(
			'name'   => $name,
			'street' => trim( $street . ' ' . $number ),
			'city'   => $city,
			'zip'    => '' === $zip ? '' : str_pad( $zip, 5, '0', STR_PAD_LEFT ),
		);
	}

	/**
	 * A plain one-line text.
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Maximum length.
	 */
	private static function text( mixed $value, int $max ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( (string) preg_replace( '/[\x00-\x1F\x7F<>]+/u', ' ', $value ) );
		return mb_substr( $value, 0, $max );
	}

	/**
	 * A positive number (ARES sends integers; strings are accepted).
	 *
	 * @param mixed $value Value.
	 */
	private static function number( mixed $value ): string {
		if ( is_int( $value ) && $value > 0 && $value < 100000 ) {
			return (string) $value;
		}
		return is_string( $value ) && 1 === preg_match( '/^\d{1,5}$/D', $value ) ? ltrim( $value, '0' ) : '';
	}
}
