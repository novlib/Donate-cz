<?php
/**
 * CSV export of the donation and donor lists.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Donors\DonorService;
use DonateCZ\Repositories\DonationList;
use DonateCZ\Repositories\DonorList;

defined( 'ABSPATH' ) || exit;

/**
 * Exports the filtered list the user is looking at (spec 5). Rows are
 * read and written in chunks, so tens of thousands of rows never sit in
 * memory and the download starts at once. Needs dcz_export and a nonce;
 * every export is recorded in the audit log (who, what, how many rows).
 */
final class CsvExport {

	public const ACTION = 'dcz_export';

	public const TYPES = array( 'donations', 'donors' );

	private const CHUNK = 500;

	/**
	 * Constructor.
	 *
	 * @param \Closure(array<string, mixed>, int, int): list<array<string, string|null>> $donations Donation rows (filters, offset, limit).
	 * @param \Closure(array<string, mixed>, int, int): list<array<string, string|null>> $donors    Donor rows (filters, offset, limit).
	 * @param \Closure(int): string                                                      $campaign  Campaign title by ID.
	 * @param \Closure(string): string                                                   $date      UTC datetime → local "Y-m-d H:i".
	 * @param AuditLog                                                                   $audit     Audit log.
	 * @param Mode                                                                       $mode      Payment mode of the site: only its donations are exported.
	 */
	public function __construct(
		private \Closure $donations,
		private \Closure $donors,
		private \Closure $campaign,
		private \Closure $date,
		private AuditLog $audit,
		private Mode $mode = Mode::Live
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Hidden form fields of an export button for the current filters.
	 *
	 * @param string               $type    donations or donors.
	 * @param array<string, mixed> $filters Validated filters.
	 */
	public static function form( string $type, array $filters ): string {
		$html = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-inline-form">'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">'
			. '<input type="hidden" name="type" value="' . esc_attr( $type ) . '">'
			. wp_nonce_field( self::ACTION, '_wpnonce', true, false );
		foreach ( $filters as $key => $value ) {
			if ( 'page' !== $key && is_scalar( $value ) ) {
				$html .= '<input type="hidden" name="' . esc_attr( 's' === $key || 'search' === $key ? 's' : (string) $key ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}
		return $html . '<button type="submit" class="button">' . esc_html__( 'Export CSV', 'donate-cz' ) . '</button></form>';
	}

	/**
	 * Streams the file.
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Capabilities::EXPORT ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$input = wp_unslash( $_POST );
		$type  = is_string( $input['type'] ?? null ) && in_array( $input['type'], self::TYPES, true ) ? $input['type'] : 'donations';
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long export.
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . CsvWriter::file_name( 'donate-cz-' . $type, gmdate( 'Y-m-d' ) ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		$this->write(
			$type,
			$input,
			static function ( string $chunk ): void {
				echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV body, cells are quoted by CsvWriter.
				flush();
			}
		);
		exit;
	}

	/**
	 * Writes the CSV (separate from the request for tests).
	 *
	 * @param string                 $type  donations or donors.
	 * @param array<mixed>           $input Unslashed filter fields.
	 * @param \Closure(string): void $out   Receives each chunk.
	 * @return int Rows written.
	 */
	public function write( string $type, array $input, \Closure $out ): int {
		$input = array_filter( $input, 'is_string', ARRAY_FILTER_USE_KEY );
		if ( 'donors' === $type ) {
			$filters = DonorList::filters( $input, $this->mode );
			$source  = $this->donors;
			$header  = array( 'ID', __( 'E-mail', 'donate-cz' ), __( 'First name', 'donate-cz' ), __( 'Last name', 'donate-cz' ), __( 'Company', 'donate-cz' ), __( 'Company ID', 'donate-cz' ), __( 'Phone', 'donate-cz' ), __( 'Street and number', 'donate-cz' ), __( 'City', 'donate-cz' ), __( 'Postal code', 'donate-cz' ), __( 'Country', 'donate-cz' ), __( 'Status', 'donate-cz' ), __( 'Tags', 'donate-cz' ), __( 'Marketing consent', 'donate-cz' ), __( 'Created', 'donate-cz' ), __( 'Donations', 'donate-cz' ), __( 'Total (CZK)', 'donate-cz' ), __( 'Last donation', 'donate-cz' ) );
			$map     = fn( array $r ): array => array(
				(string) $r['public_id'],
				(string) $r['email'],
				(string) $r['first_name'],
				(string) $r['last_name'],
				(string) $r['company'],
				(string) $r['ico'],
				(string) $r['phone'],
				(string) $r['street'],
				(string) $r['city'],
				(string) $r['zip'],
				(string) $r['country'],
				(string) $r['status'],
				implode( ', ', DonorService::column_to_tags( (string) $r['tags'] ) ),
				'1' === (string) $r['marketing_consent'] ? __( 'Yes', 'donate-cz' ) : __( 'No', 'donate-cz' ),
				( $this->date )( (string) $r['created_at'] ),
				(string) (int) $r['donations'],
				CsvWriter::amount( (int) $r['total'] ),
				null === $r['last_paid'] ? '' : ( $this->date )( (string) $r['last_paid'] ),
			);
		} else {
			$filters = DonationList::filters( $input, $this->mode );
			$source  = $this->donations;
			$header  = array( 'ID', __( 'Created', 'donate-cz' ), __( 'Paid', 'donate-cz' ), __( 'Campaign', 'donate-cz' ), __( 'Amount', 'donate-cz' ), __( 'Covered fee', 'donate-cz' ), __( 'Refunded', 'donate-cz' ), __( 'Currency', 'donate-cz' ), __( 'Status', 'donate-cz' ), __( 'Type', 'donate-cz' ), __( 'Gateway', 'donate-cz' ), __( 'Payment method', 'donate-cz' ), __( 'Variable symbol', 'donate-cz' ), __( 'Mode', 'donate-cz' ), __( 'Anonymous', 'donate-cz' ), __( 'Tax receipt', 'donate-cz' ), __( 'E-mail', 'donate-cz' ), __( 'First name', 'donate-cz' ), __( 'Last name', 'donate-cz' ), __( 'Company', 'donate-cz' ), __( 'Form fields', 'donate-cz' ) );
			$map     = fn( array $r ): array => array(
				(string) $r['public_id'],
				( $this->date )( (string) $r['created_at'] ),
				null === $r['paid_at'] ? '' : ( $this->date )( (string) $r['paid_at'] ),
				( $this->campaign )( (int) $r['campaign_id'] ),
				CsvWriter::amount( (int) $r['amount'] ),
				CsvWriter::amount( (int) $r['fee_covered_amount'] ),
				CsvWriter::amount( (int) $r['refunded_amount'] ),
				(string) $r['currency'],
				DonationStatus::tryFrom( (string) $r['status'] )?->label() ?? (string) $r['status'],
				DonationType::OneTime->value === (string) $r['type'] ? __( 'One-time', 'donate-cz' ) : __( 'Monthly', 'donate-cz' ),
				(string) $r['gateway'],
				(string) $r['gateway_method'],
				(string) $r['variable_symbol'],
				(string) $r['mode'],
				'1' === (string) $r['is_anonymous'] ? __( 'Yes', 'donate-cz' ) : __( 'No', 'donate-cz' ),
				'1' === (string) $r['tax_receipt_requested'] ? __( 'Yes', 'donate-cz' ) : __( 'No', 'donate-cz' ),
				(string) $r['email'],
				(string) $r['first_name'],
				(string) $r['last_name'],
				(string) $r['company'],
				self::form_fields( $r['form_fields'] ?? null ),
			);
		}

		$out( CsvWriter::BOM . CsvWriter::line( $header ) );
		$count  = 0;
		$offset = 0;
		do {
			$rows  = $source( $filters, $offset, self::CHUNK );
			$chunk = '';
			foreach ( $rows as $row ) {
				$chunk .= CsvWriter::line( $map( $row ) );
			}
			if ( '' !== $chunk ) {
				$out( $chunk );
			}
			$read    = count( $rows );
			$count  += $read;
			$offset += self::CHUNK;
		} while ( self::CHUNK === $read );

		$filters_log = $filters;
		unset( $filters_log['page'], $filters_log['search'] );
		$this->audit->record(
			'export.csv',
			'export',
			$type,
			array(
				'rows'    => $count,
				'filters' => $filters_log,
			)
		);
		return $count;
	}

	/**
	 * The form's own fields of a donation in one cell: "Label: value; …".
	 *
	 * @param mixed $json Column value.
	 */
	private static function form_fields( mixed $json ): string {
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		$out  = array();
		foreach ( Donation::form_fields_of( is_array( $data ) ? $data : array() ) as $field ) {
			$out[] = $field['label'] . ': ' . $field['value'];
		}
		return implode( '; ', $out );
	}
}
