<?php
/**
 * Statement import and resolving movements by hand.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Banking\BankTransaction;
use DonateCZ\Banking\Import\CsvParser;
use DonateCZ\Banking\Import\ImportError;
use DonateCZ\Banking\Import\Statement;
use DonateCZ\Banking\Import\StatementImport;
use DonateCZ\Banking\Reconciliation;
use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\OptionStore;

defined( 'ABSPATH' ) || exit;

/**
 * Part of the bank transfers screen (owner decision 4. 12. 2026, points
 * 2 and 5): upload a statement (GPC, camt.053 or CSV with a column
 * mapping; read in memory, never stored) and resolve the movements the
 * matcher left open. All actions need dcz_manage_donations and a nonce;
 * the resolving forms have a nonce per movement.
 */
final class BankBoard {

	public const IMPORT_ACTION  = 'dcz_bank_import';
	public const RESOLVE_ACTION = 'dcz_bank_resolve';

	public const OPERATIONS = array( 'assign', 'accept', 'ignore', 'create' );

	/**
	 * Constructor.
	 *
	 * @param StatementImport                $import         Import.
	 * @param Reconciliation                 $reconciliation Actions.
	 * @param TransferInstructions           $instructions   Our account.
	 * @param OptionStore                    $options        CSV mapping.
	 * @param AuditLog                       $audit          Audit log.
	 * @param \Closure(): array<int, string> $campaigns      Campaign choices (ID => title).
	 * @param \Closure(mixed): string        $read_upload    Bytes of an uploaded file entry.
	 */
	public function __construct(
		private StatementImport $import,
		private Reconciliation $reconciliation,
		private TransferInstructions $instructions,
		private OptionStore $options,
		private AuditLog $audit,
		private \Closure $campaigns,
		private \Closure $read_upload,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::IMPORT_ACTION, array( $this, 'handle_import' ) );
		add_action( 'admin_post_' . self::RESOLVE_ACTION, array( $this, 'handle_resolve' ) );
	}

	/**
	 * Upload form with the CSV mapping.
	 */
	public function render_import(): void {
		$mapping = CsvParser::mapping( (array) $this->options->get( CsvParser::MAPPING_OPTION, array() ) );
		echo '<h2>' . esc_html__( 'Import a bank statement', 'donate-cz' ) . '</h2>';
		echo '<p>' . esc_html__( 'For banks without an API: upload a statement exported from internet banking. The file is read once and not stored. Importing the same statement again is safe: movements already known are skipped.', 'donate-cz' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::IMPORT_ACTION ) . '">';
		wp_nonce_field( self::IMPORT_ACTION );
		echo '<input type="hidden" name="MAX_FILE_SIZE" value="' . esc_attr( (string) Statement::MAX_BYTES ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="dcz-import-format">' . esc_html__( 'Format', 'donate-cz' ) . '</label></th><td><select id="dcz-import-format" name="format">';
		foreach ( array(
			'gpc'  => __( 'GPC (ABO)', 'donate-cz' ),
			'camt' => __( 'camt.053 (XML)', 'donate-cz' ),
			'csv'  => __( 'CSV', 'donate-cz' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="dcz-import-file">' . esc_html__( 'File', 'donate-cz' ) . '</label></th><td><input type="file" id="dcz-import-file" name="statement" accept=".gpc,.abo,.txt,.xml,.csv" required>';
		/* translators: %d: megabytes. */
		echo '<p class="description">' . esc_html( sprintf( __( 'At most %d MB.', 'donate-cz' ), (int) ( Statement::MAX_BYTES / 1048576 ) ) ) . '</p></td></tr>';
		echo '</tbody></table>';

		echo '<details><summary>' . esc_html__( 'CSV columns', 'donate-cz' ) . '</summary>';
		echo '<p class="description">' . esc_html__( 'Enter the number of the column (1 = first) for each value, 0 if the file does not have it. Date and amount are required. The mapping is remembered.', 'donate-cz' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="dcz-csv-delimiter">' . esc_html__( 'Separator', 'donate-cz' ) . '</label></th><td><select id="dcz-csv-delimiter" name="csv[delimiter]">';
		foreach ( array(
			';'   => __( 'Semicolon (;)', 'donate-cz' ),
			','   => __( 'Comma (,)', 'donate-cz' ),
			'tab' => __( 'Tab', 'donate-cz' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $mapping['delimiter'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="dcz-csv-encoding">' . esc_html__( 'Encoding', 'donate-cz' ) . '</label></th><td><select id="dcz-csv-encoding" name="csv[encoding]">';
		foreach ( array(
			'auto'         => __( 'Detect', 'donate-cz' ),
			'utf-8'        => 'UTF-8',
			'windows-1250' => 'Windows-1250',
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $mapping['encoding'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="dcz-csv-header">' . esc_html__( 'Rows to skip at the top', 'donate-cz' ) . '</label></th><td><input type="number" min="0" max="20" id="dcz-csv-header" name="csv[header_rows]" value="' . esc_attr( (string) $mapping['header_rows'] ) . '" class="small-text"></td></tr>';
		foreach ( self::column_labels() as $key => $label ) {
			echo '<tr><th scope="row"><label for="dcz-csv-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input type="number" min="0" max="100" id="dcz-csv-' . esc_attr( $key ) . '" name="csv[columns][' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $mapping['columns'][ $key ] ) . '" class="small-text"></td></tr>';
		}
		echo '</tbody></table></details>';
		submit_button( __( 'Import', 'donate-cz' ) );
		echo '</form>';
	}

	/**
	 * Labels of the CSV columns.
	 *
	 * @return array<string, string>
	 */
	private static function column_labels(): array {
		return array(
			'date'                 => __( 'Booking date', 'donate-cz' ),
			'amount'               => __( 'Amount', 'donate-cz' ),
			'currency'             => __( 'Currency', 'donate-cz' ),
			'variable_symbol'      => __( 'Variable symbol', 'donate-cz' ),
			'constant_symbol'      => __( 'Constant symbol', 'donate-cz' ),
			'specific_symbol'      => __( 'Specific symbol', 'donate-cz' ),
			'message'              => __( 'Message', 'donate-cz' ),
			'counterparty_name'    => __( 'Payer name', 'donate-cz' ),
			'counterparty_account' => __( 'Payer account', 'donate-cz' ),
			'counterparty_bank'    => __( 'Payer bank code', 'donate-cz' ),
			'id'                   => __( 'Movement ID', 'donate-cz' ),
		);
	}

	/**
	 * The resolving forms of an open movement.
	 *
	 * @param BankTransaction $tx Movement.
	 */
	public function render_actions( BankTransaction $tx ): void {
		if ( ! $tx->is_open() || null === $tx->id ) {
			return;
		}
		$open = static function ( string $operation ) use ( $tx ): void {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-bank-action">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::RESOLVE_ACTION ) . '"><input type="hidden" name="transaction" value="' . esc_attr( (string) $tx->id ) . '"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '">';
			wp_nonce_field( self::RESOLVE_ACTION . '_' . $tx->id );
		};
		echo '<details class="dcz-bank-resolve"><summary>' . esc_html__( 'Resolve', 'donate-cz' ) . '</summary>';
		if ( BankTransaction::STATUS_AMOUNT_MISMATCH === $tx->status ) {
			$open( 'accept' );
			echo '<p>' . esc_html__( 'Record the payment with the amount that arrived.', 'donate-cz' ) . '</p>';
			submit_button( __( 'Accept this amount', 'donate-cz' ), 'secondary', 'submit', false );
			echo '</form>';
		}

		$open( 'assign' );
		echo '<p><label>' . esc_html__( 'Donation number or monthly donation ID', 'donate-cz' ) . ' <input type="text" name="target" class="regular-text" required></label></p>';
		echo '<p><label><input type="checkbox" name="accept_amount" value="1"> ' . esc_html__( 'Accept a different amount', 'donate-cz' ) . '</label></p>';
		submit_button( __( 'Assign', 'donate-cz' ), 'secondary', 'submit', false );
		echo '</form>';

		$open( 'create' );
		echo '<p><label>' . esc_html__( 'Campaign', 'donate-cz' ) . ' <select name="campaign" required>';
		foreach ( ( $this->campaigns )() as $id => $title ) {
			echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $title ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label>' . esc_html__( 'First name', 'donate-cz' ) . ' <input type="text" name="first_name" maxlength="100"></label> ';
		echo '<label>' . esc_html__( 'Last name', 'donate-cz' ) . ' <input type="text" name="last_name" maxlength="100" value="' . esc_attr( $tx->counterparty_name ) . '"></label></p>';
		echo '<p><label>' . esc_html__( 'E-mail (optional)', 'donate-cz' ) . ' <input type="email" name="email" maxlength="191"></label></p>';
		echo '<p class="description">' . esc_html__( 'With an e-mail the donor gets the usual thank-you e-mail. Without one, add the donor later on the donation.', 'donate-cz' ) . '</p>';
		submit_button( __( 'Create a paid donation', 'donate-cz' ), 'secondary', 'submit', false );
		echo '</form>';

		$open( 'ignore' );
		submit_button( __( 'Not a donation (ignore)', 'donate-cz' ), 'secondary', 'submit', false );
		echo '</form></details>';
	}

	/**
	 * Uploads and imports a statement.
	 */
	public function handle_import(): void {
		check_admin_referer( self::IMPORT_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$format = isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : '';
		$csv    = isset( $_POST['csv'] ) && is_array( $_POST['csv'] ) ? map_deep( wp_unslash( $_POST['csv'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by map_deep and then CsvParser::mapping().
		$file   = $_FILES['statement'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The upload entry is validated by StatementImport::uploaded_bytes().
		BankPage::notify( $this->import_file( $format, $file, is_array( $csv ) ? $csv : array() ) );
	}

	/**
	 * Imports an upload; returns the notice.
	 *
	 * @param string       $format Format.
	 * @param mixed        $file   Upload entry.
	 * @param array<mixed> $csv    CSV mapping input.
	 * @return array{0: string, 1: string}
	 */
	public function import_file( string $format, mixed $file, array $csv ): array {
		if ( ! in_array( $format, StatementImport::FORMATS, true ) ) {
			return array( 'error', __( 'Choose the format of the statement.', 'donate-cz' ) );
		}
		$mapping = CsvParser::mapping( $csv );
		if ( CsvParser::PROVIDER === $format ) {
			$this->options->set( CsvParser::MAPPING_OPTION, $mapping, false );
		}
		try {
			$bytes = ( $this->read_upload )( $file );
		} catch ( ImportError $e ) {
			return array( 'error', self::error_text( $e->reason ) );
		}
		$account = $this->instructions->default_account();
		$result  = $this->import->import( $format, $bytes, $mapping, null === $account ? '' : $account->local() );
		$this->audit->record(
			'bank.statement_imported',
			'bank_import',
			$format,
			array_intersect_key( $result, array_flip( array( 'downloaded', 'new', 'duplicates', 'skipped', 'matched', 'amount_mismatch', 'unmatched' ) ) )
		);
		if ( ! $result['ok'] && '' !== $result['reason'] && 'storage' !== $result['reason'] ) {
			return array( 'error', self::error_text( $result['reason'] ) );
		}
		if ( 'storage' === $result['reason'] ) {
			return array( 'error', __( 'Some movements could not be saved. Import the file again; movements already saved are skipped.', 'donate-cz' ) );
		}
		return array(
			$result['amount_mismatch'] > 0 || $result['skipped'] > 0 ? 'warning' : 'success',
			sprintf(
				/* translators: 1: incoming movements in the file, 2: new, 3: already known, 4: matched, 5: different amount, 6: unmatched, 7: unreadable rows. */
				__( 'Imported %1$d incoming payments: %2$d new, %3$d already known. Matched %4$d, different amount %5$d, unmatched %6$d. Unreadable rows: %7$d.', 'donate-cz' ),
				$result['downloaded'],
				$result['new'],
				$result['duplicates'],
				$result['matched'],
				$result['amount_mismatch'],
				$result['unmatched'],
				$result['skipped']
			),
		);
	}

	/**
	 * Text of an import error.
	 *
	 * @param string $reason ImportError reason.
	 */
	public static function error_text( string $reason ): string {
		return match ( $reason ) {
			ImportError::EMPTY_FILE   => __( 'The file is empty.', 'donate-cz' ),
			/* translators: %d: megabytes. */
			ImportError::TOO_LARGE    => sprintf( __( 'The file is larger than %d MB.', 'donate-cz' ), (int) ( Statement::MAX_BYTES / 1048576 ) ),
			ImportError::UNSAFE_XML   => __( 'The XML file contains a document type declaration, which is not allowed in a bank statement.', 'donate-cz' ),
			ImportError::BAD_MAPPING  => __( 'No row could be read with these CSV columns. Check the separator and the column numbers of the date and the amount.', 'donate-cz' ),
			ImportError::TOO_MANY     => __( 'The file has too many movements. Export a shorter period.', 'donate-cz' ),
			ImportError::NOT_UPLOADED => __( 'The file was not uploaded. Please try again.', 'donate-cz' ),
			default                   => __( 'The file is not a statement in the chosen format.', 'donate-cz' ),
		};
	}

	/**
	 * Resolves a movement.
	 */
	public function handle_resolve(): void {
		$id = isset( $_POST['transaction'] ) ? absint( wp_unslash( $_POST['transaction'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below with the movement ID.
		check_admin_referer( self::RESOLVE_ACTION . '_' . $id );
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		BankPage::notify( $this->resolve( $id, wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every field is sanitized in resolve().
	}

	/**
	 * Runs a resolving operation; returns the notice.
	 *
	 * @param int          $id    Movement.
	 * @param array<mixed> $input Form input (unslashed).
	 * @return array{0: string, 1: string}
	 */
	public function resolve( int $id, array $input ): array {
		$text      = static fn( string $key ): string => is_string( $input[ $key ] ?? null ) ? sanitize_text_field( $input[ $key ] ) : '';
		$operation = $text( 'operation' );
		$result    = match ( $operation ) {
			'assign' => $this->reconciliation->assign( $id, $text( 'target' ), '1' === $text( 'accept_amount' ) ),
			'accept' => $this->reconciliation->accept( $id ),
			'ignore' => $this->reconciliation->ignore( $id ),
			'create' => $this->reconciliation->create(
				$id,
				absint( $text( 'campaign' ) ),
				array(
					'email'      => sanitize_email( $text( 'email' ) ),
					'first_name' => mb_substr( $text( 'first_name' ), 0, 100 ),
					'last_name'  => mb_substr( $text( 'last_name' ), 0, 100 ),
				)
			),
			default  => Reconciliation::INVALID,
		};
		return match ( $result ) {
			Reconciliation::OK          => array( 'success', 'ignore' === $operation ? __( 'The movement is marked as not a donation.', 'donate-cz' ) : __( 'The payment is recorded.', 'donate-cz' ) ),
			Reconciliation::NOT_FOUND   => array( 'error', __( 'No such donation or monthly donation.', 'donate-cz' ) ),
			Reconciliation::NOT_OPEN    => array( 'error', __( 'The movement has already been resolved.', 'donate-cz' ) ),
			Reconciliation::NOT_ALLOWED => array( 'error', __( 'Only a bank transfer donation that is still waiting for its money, or a monthly donation by standing order, can be paid with a bank movement.', 'donate-cz' ) ),
			Reconciliation::AMOUNT      => array( 'error', __( 'The amount differs. Tick "Accept a different amount" if the payment is right.', 'donate-cz' ) ),
			Reconciliation::INVALID     => array( 'error', __( 'Please check the campaign and the e-mail address.', 'donate-cz' ) ),
			default                     => array( 'error', __( 'The payment could not be recorded. Please try again.', 'donate-cz' ) ),
		};
	}
}
