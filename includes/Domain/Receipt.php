<?php
/**
 * Receipt entity.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A donation receipt for a tax deduction, a row of dcz_receipts.
 *
 * Receipts are never deleted: a cancelled one keeps its number and gets
 * $voided_at; a correction is a new receipt with $replaces_id. $data is
 * the snapshot the PDF is drawn from (organization, donor, donations and
 * texts at the time of issue), so the PDF can be drawn again unchanged.
 */
final class Receipt {

	/**
	 * Internal database ID (0 until stored).
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Public identifier (UUID v4).
	 *
	 * @var string
	 */
	public string $public_id = '';

	/**
	 * Receipt number, e.g. DAR-2026-0001.
	 *
	 * @var string
	 */
	public string $number = '';

	/**
	 * Type.
	 *
	 * @var ReceiptType
	 */
	public ReceiptType $type = ReceiptType::Single;

	/**
	 * Year of the donations (tax period).
	 *
	 * @var int
	 */
	public int $year = 0;

	/**
	 * Year of the number series (year of issue).
	 *
	 * @var int
	 */
	public int $series_year = 0;

	/**
	 * Sequence within the series year, from 1, without gaps.
	 *
	 * @var int
	 */
	public int $sequence = 0;

	/**
	 * Live or test (test receipts have their own series and a watermark).
	 *
	 * @var Mode
	 */
	public Mode $mode = Mode::Live;

	/**
	 * Donor ID.
	 *
	 * @var int
	 */
	public int $donor_id = 0;

	/**
	 * Donations on the receipt.
	 *
	 * @var list<int>
	 */
	public array $donation_ids = array();

	/**
	 * Total in haléře.
	 *
	 * @var int
	 */
	public int $total_amount = 0;

	/**
	 * Currency.
	 *
	 * @var string
	 */
	public string $currency = Money::DEFAULT_CURRENCY;

	/**
	 * Purpose of the donation.
	 *
	 * @var string
	 */
	public string $purpose = '';

	/**
	 * PDF path relative to the receipts directory ('' until drawn).
	 *
	 * @var string
	 */
	public string $pdf_path = '';

	/**
	 * SHA-256 of the download token ('' = no link issued).
	 *
	 * @var string
	 */
	public string $token_hash = '';

	/**
	 * Receipt this one corrects.
	 *
	 * @var int|null
	 */
	public ?int $replaces_id = null;

	/**
	 * PDF snapshot.
	 *
	 * @var array<string, mixed>
	 */
	public array $data = array();

	/**
	 * UTC datetime of issue.
	 *
	 * @var string
	 */
	public string $issued_at = '';

	/**
	 * UTC datetime the receipt was last e-mailed.
	 *
	 * @var string|null
	 */
	public ?string $sent_at = null;

	/**
	 * UTC datetime of cancellation.
	 *
	 * @var string|null
	 */
	public ?string $voided_at = null;

	/**
	 * Why it was cancelled.
	 *
	 * @var string
	 */
	public string $void_reason = '';

	/**
	 * Whether the receipt is valid (not cancelled).
	 */
	public function is_valid(): bool {
		return null === $this->voided_at;
	}

	/**
	 * Builds the entity from a database row.
	 *
	 * @param array<string, mixed> $row Row from dcz_receipts.
	 */
	public static function from_row( array $row ): self {
		$r               = new self();
		$r->id           = (int) ( $row['id'] ?? 0 );
		$r->public_id    = (string) ( $row['public_id'] ?? '' );
		$r->number       = (string) ( $row['number'] ?? '' );
		$r->type         = ReceiptType::tryFrom( (string) ( $row['type'] ?? '' ) ) ?? ReceiptType::Single;
		$r->year         = (int) ( $row['year'] ?? 0 );
		$r->series_year  = (int) ( $row['series_year'] ?? 0 );
		$r->sequence     = (int) ( $row['sequence'] ?? 0 );
		$r->mode         = Mode::tryFrom( (string) ( $row['mode'] ?? '' ) ) ?? Mode::Live;
		$r->donor_id     = (int) ( $row['donor_id'] ?? 0 );
		$r->donation_ids = array_values( array_map( 'intval', array_filter( Row::json_array( $row, 'donation_ids' ), 'is_numeric' ) ) );
		$r->total_amount = (int) ( $row['total_amount'] ?? 0 );
		$r->currency     = (string) ( $row['currency'] ?? Money::DEFAULT_CURRENCY );
		$r->purpose      = (string) ( $row['purpose'] ?? '' );
		$r->pdf_path     = (string) ( $row['pdf_path'] ?? '' );
		$r->token_hash   = (string) ( $row['token_hash'] ?? '' );
		$r->replaces_id  = Row::nullable_int( $row, 'replaces_id' );
		$r->data         = Row::json_array( $row, 'data' );
		$r->issued_at    = (string) ( $row['issued_at'] ?? '' );
		$r->sent_at      = Row::nullable_string( $row, 'sent_at' );
		$r->voided_at    = Row::nullable_string( $row, 'voided_at' );
		$r->void_reason  = (string) ( $row['void_reason'] ?? '' );
		return $r;
	}

	/**
	 * Database row (without the ID).
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'public_id'    => $this->public_id,
			'number'       => $this->number,
			'type'         => $this->type->value,
			'year'         => $this->year,
			'series_year'  => $this->series_year,
			'sequence'     => $this->sequence,
			'mode'         => $this->mode->value,
			'donor_id'     => $this->donor_id,
			'donation_ids' => Row::encode_json( $this->donation_ids ) ?? '[]',
			'total_amount' => $this->total_amount,
			'currency'     => $this->currency,
			'purpose'      => $this->purpose,
			'pdf_path'     => $this->pdf_path,
			'token_hash'   => $this->token_hash,
			'replaces_id'  => $this->replaces_id,
			'data'         => Row::encode_json( $this->data ),
			'issued_at'    => $this->issued_at,
			'sent_at'      => $this->sent_at,
			'voided_at'    => $this->voided_at,
			'void_reason'  => $this->void_reason,
		);
	}
}
