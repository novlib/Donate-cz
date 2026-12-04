<?php
/**
 * A normalized incoming bank movement.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

defined( 'ABSPATH' ) || exit;

/**
 * One incoming movement as every bank provider returns it (spec 7.10).
 * Only incoming movements are kept (owner decision 4. 12. 2026); the
 * amount is positive, in haléře.
 */
final class BankTransaction {

	public const STATUS_UNMATCHED       = 'unmatched';
	public const STATUS_MATCHED         = 'matched';
	public const STATUS_AMOUNT_MISMATCH = 'amount_mismatch';
	public const STATUS_IGNORED         = 'ignored';

	/**
	 * Database ID (null before it is stored).
	 *
	 * @var int|null
	 */
	public ?int $id = null;

	/**
	 * Matching state.
	 *
	 * @var string
	 */
	public string $status = self::STATUS_UNMATCHED;

	/**
	 * Donation the movement paid.
	 *
	 * @var int|null
	 */
	public ?int $donation_id = null;

	/**
	 * Why the movement was not matched (shown to the administrator).
	 *
	 * @var string
	 */
	public string $reason = '';

	/**
	 * Standing order (monthly donation) the movement belongs to, kept in
	 * the raw JSON column.
	 *
	 * @var int|null
	 */
	public ?int $subscription_id = null;

	/**
	 * Constructor.
	 *
	 * @param string $provider             Provider ID (fio, csv, gpc, camt).
	 * @param string $account              Our account the money came to.
	 * @param string $external_id          The bank's movement ID (or a fingerprint).
	 * @param string $booked_at            Booking day, 'Y-m-d 00:00:00'.
	 * @param int    $amount               Amount in haléře (positive).
	 * @param string $currency             ISO currency.
	 * @param string $variable_symbol      Variable symbol without leading zeros.
	 * @param string $constant_symbol      Constant symbol.
	 * @param string $specific_symbol      Specific symbol.
	 * @param string $message              Message for the recipient.
	 * @param string $counterparty_name    Name of the payer's account.
	 * @param string $counterparty_account Payer's account (number/bank).
	 */
	public function __construct(
		public readonly string $provider,
		public readonly string $account,
		public readonly string $external_id,
		public readonly string $booked_at,
		public readonly int $amount,
		public readonly string $currency = 'CZK',
		public readonly string $variable_symbol = '',
		public readonly string $constant_symbol = '',
		public readonly string $specific_symbol = '',
		public readonly string $message = '',
		public readonly string $counterparty_name = '',
		public readonly string $counterparty_account = '',
	) {
	}

	/**
	 * Database row.
	 *
	 * @param string $now UTC datetime.
	 * @return array<string, string|int|null>
	 */
	public function to_row( string $now ): array {
		return array(
			'provider'             => substr( $this->provider, 0, 20 ),
			'account'              => substr( $this->account, 0, 64 ),
			'external_id'          => substr( $this->external_id, 0, 100 ),
			'booked_at'            => $this->booked_at,
			'amount'               => $this->amount,
			'currency'             => $this->currency,
			'variable_symbol'      => substr( $this->variable_symbol, 0, 10 ),
			'constant_symbol'      => substr( $this->constant_symbol, 0, 10 ),
			'specific_symbol'      => substr( $this->specific_symbol, 0, 10 ),
			'message'              => mb_substr( $this->message, 0, 255 ),
			'counterparty_name'    => mb_substr( $this->counterparty_name, 0, 191 ),
			'counterparty_account' => substr( $this->counterparty_account, 0, 64 ),
			'status'               => $this->status,
			'donation_id'          => $this->donation_id,
			'raw'                  => $this->raw(),
			'created_at'           => $now,
		);
	}

	/**
	 * From a database row.
	 *
	 * @param array<string, mixed> $row Row.
	 */
	public static function from_row( array $row ): self {
		$text                = static fn( string $key ): string => is_scalar( $row[ $key ] ?? null ) ? (string) $row[ $key ] : '';
		$tx                  = new self(
			$text( 'provider' ),
			$text( 'account' ),
			$text( 'external_id' ),
			$text( 'booked_at' ),
			(int) $text( 'amount' ),
			'' !== $text( 'currency' ) ? $text( 'currency' ) : 'CZK',
			$text( 'variable_symbol' ),
			$text( 'constant_symbol' ),
			$text( 'specific_symbol' ),
			$text( 'message' ),
			$text( 'counterparty_name' ),
			$text( 'counterparty_account' )
		);
		$tx->id              = '' !== $text( 'id' ) ? (int) $text( 'id' ) : null;
		$tx->status          = '' !== $text( 'status' ) ? $text( 'status' ) : self::STATUS_UNMATCHED;
		$tx->donation_id     = '' !== $text( 'donation_id' ) ? (int) $text( 'donation_id' ) : null;
		$raw                 = json_decode( $text( 'raw' ), true );
		$tx->reason          = is_array( $raw ) && is_string( $raw['reason'] ?? null ) ? $raw['reason'] : '';
		$tx->subscription_id = is_array( $raw ) && is_int( $raw['subscription'] ?? null ) ? $raw['subscription'] : null;
		return $tx;
	}

	/**
	 * The raw JSON column: matching reason and standing order.
	 */
	public function raw(): ?string {
		$raw = array();
		if ( '' !== $this->reason ) {
			$raw['reason'] = $this->reason;
		}
		if ( null !== $this->subscription_id ) {
			$raw['subscription'] = $this->subscription_id;
		}
		return array() === $raw ? null : (string) wp_json_encode( $raw );
	}

	/**
	 * Whether the administrator may still resolve the movement.
	 */
	public function is_open(): bool {
		return self::STATUS_UNMATCHED === $this->status || self::STATUS_AMOUNT_MISMATCH === $this->status;
	}

	/**
	 * Payer's account shortened for lists (owner decision 4. 12. 2026).
	 */
	public function masked_counterparty(): string {
		$account = $this->counterparty_account;
		if ( '' === $account ) {
			return '';
		}
		$parts  = explode( '/', $account, 2 );
		$number = (string) preg_replace( '/\D/', '', $parts[0] );
		return '…' . substr( $number, -4 ) . ( isset( $parts[1] ) ? '/' . $parts[1] : '' );
	}
}
