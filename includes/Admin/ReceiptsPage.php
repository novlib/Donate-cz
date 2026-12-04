<?php
/**
 * Donation receipts screen.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Receipt;
use DonateCZ\Domain\ReceiptType;
use DonateCZ\Receipts\AnnualReceipts;
use DonateCZ\Receipts\ReceiptDelivery;
use DonateCZ\Receipts\ReceiptDownload;
use DonateCZ\Receipts\ReceiptError;
use DonateCZ\Receipts\ReceiptService;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Repositories\ReceiptStore;

defined( 'ABSPATH' ) || exit;

/**
 * List of receipts, download, sending, cancelling, corrections, receipts
 * for single donations and the annual run (spec 7, item 7; spec 10).
 *
 * Viewing and downloading need dcz_view_donations, every change needs
 * dcz_manage_donations and a nonce. Cancelling asks for a confirmation.
 * Receipts are looked up by their public ID only.
 */
final class ReceiptsPage {

	public const SLUG     = 'donate-cz-receipts';
	public const ACTION   = 'dcz_receipt';
	public const DOWNLOAD = 'dcz_receipt_download';

	private const PER_PAGE = 50;

	/**
	 * Seconds one annual run may take in a request.
	 */
	private const ANNUAL_SECONDS = 20;

	/**
	 * Constructor.
	 *
	 * @param ReceiptService  $service   Receipts.
	 * @param ReceiptDelivery $delivery  Sending.
	 * @param AnnualReceipts  $annual    Annual run.
	 * @param ReceiptStore    $receipts  Listing.
	 * @param DonationStore   $donations Donors and donations.
	 * @param \Closure(): int $clock     Unix time.
	 */
	public function __construct(
		private ReceiptService $service,
		private ReceiptDelivery $delivery,
		private AnnualReceipts $annual,
		private ReceiptStore $receipts,
		private DonationStore $donations,
		private \Closure $clock
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_' . self::DOWNLOAD, array( $this, 'handle_download' ) );
		add_action( 'dcz_admin_donation_detail', array( $this, 'render_donation' ) );
		add_action( 'admin_notices', array( $this, 'annual_notice' ) );
	}

	/**
	 * URL of the screen.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Download link of a receipt (nonce bound to the receipt).
	 *
	 * @param Receipt $receipt Receipt.
	 */
	public static function download_url( Receipt $receipt ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => self::DOWNLOAD,
					'receipt' => $receipt->public_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::DOWNLOAD . '|' . $receipt->public_id
		);
	}

	/**
	 * Streams a receipt to a user who may see donations.
	 */
	public function handle_download(): void {
		$public_id = isset( $_GET['receipt'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['receipt'] ) ) : '';
		check_admin_referer( self::DOWNLOAD . '|' . $public_id );
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$receipt = $this->service->find( $public_id );
		if ( null === $receipt ) {
			wp_die( esc_html__( 'The receipt does not exist.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}
		try {
			$pdf = $this->service->pdf( $receipt );
		} catch ( \Throwable $e ) {
			wp_die( esc_html__( 'The receipt PDF could not be prepared. See the log in Tools.', 'donate-cz' ), '', array( 'response' => 500 ) );
		}
		$this->service->downloaded( $receipt, 'admin' );
		ReceiptDownload::send( $pdf, ReceiptService::file_name( $receipt ) );
	}

	/**
	 * Form posts.
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$input  = wp_unslash( $_POST );
		$notice = $this->act( $input );
		set_transient( 'dcz_receipt_notice_' . get_current_user_id(), $notice, 120 );
		$back = is_string( $input['back'] ?? null ) && 'donation' === $input['back'] && is_string( $input['donation'] ?? null )
			? DonationsPage::detail_url( $this->donation_id( $input['donation'] ) )
			: self::url();
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Applies an action (separate from the request for tests). The caller
	 * checked the nonce and the capability.
	 *
	 * @param array<mixed> $input Unslashed POST fields.
	 * @return array{0: string, 1: string} Notice type and text.
	 */
	public function act( array $input ): array {
		$do = is_string( $input['do'] ?? null ) ? $input['do'] : '';

		if ( 'annual' === $do ) {
			return $this->run_annual( absint( $input['year'] ?? 0 ), '1' === ( $input['restart'] ?? '' ) );
		}
		if ( 'unsent' === $do ) {
			$result = $this->delivery->send_unsent();
			if ( 0 === $result['failed'] ) {
				/* translators: %d: number of receipts. */
				return array( 'success', sprintf( _n( '%d receipt was sent.', '%d receipts were sent.', $result['sent'], 'donate-cz' ), $result['sent'] ) );
			}
			/* translators: 1: number sent, 2: number not sent. */
			return array( 'warning', sprintf( __( 'Sent: %1$d. Not sent: %2$d (the donor has no e-mail, the e-mail is switched off or sending failed; see the log in Tools).', 'donate-cz' ), $result['sent'], $result['failed'] ) );
		}
		if ( 'issue' === $do ) {
			$donation = $this->donations->find_donation( is_string( $input['donation'] ?? null ) ? $input['donation'] : '' );
			if ( null === $donation ) {
				return array( 'error', __( 'The donation does not exist.', 'donate-cz' ) );
			}
			try {
				$receipt = $this->service->issue_for_donation( $donation );
			} catch ( ReceiptError $e ) {
				return array( 'error', self::error_message( $e ) );
			}
			/* translators: %s: receipt number. */
			return array( 'success', sprintf( __( 'Receipt %s was issued.', 'donate-cz' ), $receipt->number ) );
		}

		$receipt = $this->service->find( is_string( $input['receipt'] ?? null ) ? $input['receipt'] : '' );
		if ( null === $receipt ) {
			return array( 'error', __( 'The receipt does not exist.', 'donate-cz' ) );
		}
		try {
			switch ( $do ) {
				case 'send':
					return $this->delivery->send( $receipt, true )
						/* translators: %s: receipt number. */
						? array( 'success', sprintf( __( 'Receipt %s was sent to the donor.', 'donate-cz' ), $receipt->number ) )
						: array( 'error', __( 'The receipt could not be sent (the donor has no e-mail or sending failed; see the log in Tools).', 'donate-cz' ) );
				case 'void':
					if ( '1' !== ( $input['confirm'] ?? '' ) ) {
						return array( 'error', __( 'Confirm the cancellation first. Nothing was changed.', 'donate-cz' ) );
					}
					$reason = is_string( $input['reason'] ?? null ) ? $input['reason'] : '';
					if ( ! in_array( $reason, ReceiptService::ADMIN_REASONS, true ) ) {
						return array( 'error', __( 'Choose the reason for the cancellation. Nothing was changed.', 'donate-cz' ) );
					}
					$this->service->void( $receipt, $reason, is_string( $input['note'] ?? null ) ? $input['note'] : '' );
					/* translators: %s: receipt number. */
					return array( 'success', sprintf( __( 'Receipt %s was cancelled.', 'donate-cz' ), $receipt->number ) );
				case 'correct':
					$corrected = $this->service->reissue( $receipt, ReceiptService::REASON_CORRECTION );
					return null === $corrected
						? array( 'warning', __( 'Nothing is left to confirm, so the receipt was only cancelled.', 'donate-cz' ) )
						/* translators: 1: old receipt number, 2: new receipt number. */
						: array( 'success', sprintf( __( 'Receipt %1$s was replaced by the corrected receipt %2$s with the current donor details.', 'donate-cz' ), $receipt->number, $corrected->number ) );
			}
		} catch ( ReceiptError $e ) {
			return array( 'error', self::error_message( $e ) );
		} catch ( \RuntimeException $e ) {
			return array( 'error', __( 'The receipt could not be issued. Please try again.', 'donate-cz' ) );
		}
		return array( 'error', __( 'Unknown action.', 'donate-cz' ) );
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$year = isset( $_GET['year'] ) ? absint( $_GET['year'] ) : 0;
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap"><h1>' . esc_html__( 'Donation receipts', 'donate-cz' ) . '</h1>';
		$this->render_notice();
		if ( ! $this->service->enabled() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Receipts are switched off: turn on "The recipient is eligible for tax deductions" in Settings → Donation receipts.', 'donate-cz' ) . '</p></div>';
		}
		$manage = current_user_can( Capabilities::MANAGE_DONATIONS );
		if ( $manage && $this->service->enabled() ) {
			$this->render_tools();
		}
		$this->render_list( $year, $page, $manage );
		echo '</div>';
	}

	/**
	 * January reminder on the admin screens when receipts are sent manually.
	 */
	public function annual_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) || ! $this->annual->needs_attention() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html(
			sprintf(
				/* translators: %d: year. */
				__( 'The annual donation receipts for %d have not been issued yet (receipts are sent manually).', 'donate-cz' ),
				$this->annual->previous_year()
			)
		) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Issue them now', 'donate-cz' ) . '</a></p></div>';
	}

	/**
	 * Receipt of a donation and the "Issue receipt" button (donation detail).
	 *
	 * @param Donation $donation Donation.
	 */
	public function render_donation( Donation $donation ): void {
		echo '<h2>' . esc_html__( 'Donation receipt', 'donate-cz' ) . '</h2>';
		$this->render_notice();
		$receipt = null === $donation->receipt_id ? null : $this->receipts->find( $donation->receipt_id );
		if ( null !== $receipt && $receipt->is_valid() ) {
			echo '<p>' . esc_html( $receipt->number ) . ' · <a href="' . esc_url( self::download_url( $receipt ) ) . '">' . esc_html__( 'Download PDF', 'donate-cz' ) . '</a></p>';
			return;
		}
		if ( ! $this->service->enabled() || null === ReceiptService::net( $donation ) || ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			echo '<p>' . esc_html__( 'No receipt.', 'donate-cz' ) . '</p>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'action', self::ACTION );
		self::hidden( 'do', 'issue' );
		self::hidden( 'donation', $donation->public_id );
		self::hidden( 'back', 'donation' );
		wp_nonce_field( self::ACTION );
		echo '<p class="description">' . esc_html__( 'Issues a single receipt for this donation now. The donor needs a name and an address.', 'donate-cz' ) . '</p>';
		submit_button( __( 'Issue receipt', 'donate-cz' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Annual run and sending unsent receipts.
	 */
	private function render_tools(): void {
		$year   = $this->annual->previous_year();
		$state  = $this->annual->state( $year );
		$unsent = $this->receipts->count_unsent();

		echo '<h2>' . esc_html__( 'Annual receipts', 'donate-cz' ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %d: year. */
				__( 'One receipt per donor for all paid donations of %d that are not on a receipt yet: for donors who asked for a receipt or chose annual receipts. Nothing is issued twice.', 'donate-cz' ),
				$year
			)
		) . '</p>';
		if ( $state['issued'] > 0 || $state['skipped'] > 0 || $state['done'] ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: issued, 2: skipped, 3: state. */
					__( 'Issued: %1$d, skipped (incomplete donor details): %2$d. %3$s', 'donate-cz' ),
					$state['issued'],
					$state['skipped'],
					$state['done'] ? __( 'Finished.', 'donate-cz' ) : __( 'Not finished yet.', 'donate-cz' )
				)
			) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'action', self::ACTION );
		self::hidden( 'do', 'annual' );
		self::hidden( 'year', (string) $year );
		self::hidden( 'restart', $state['done'] ? '1' : '0' );
		wp_nonce_field( self::ACTION );
		submit_button(
			$state['done']
				/* translators: %d: year. */
				? sprintf( __( 'Check %d again for new donations', 'donate-cz' ), $year )
				/* translators: %d: year. */
				: sprintf( __( 'Issue annual receipts for %d', 'donate-cz' ), $year ),
			'primary',
			'submit',
			false
		);
		echo '</form>';

		if ( $unsent > 0 ) {
			echo '<h2>' . esc_html__( 'Unsent receipts', 'donate-cz' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			self::hidden( 'action', self::ACTION );
			self::hidden( 'do', 'unsent' );
			wp_nonce_field( self::ACTION );
			/* translators: %d: number of receipts. */
			submit_button( sprintf( _n( 'Send %d unsent receipt', 'Send %d unsent receipts', $unsent, 'donate-cz' ), $unsent ), 'secondary', 'submit', false );
			echo '</form>';
		}
	}

	/**
	 * Receipts table.
	 *
	 * @param int  $year   Tax year filter (0 = all).
	 * @param int  $page   Page number.
	 * @param bool $manage Whether the user may change receipts.
	 */
	private function render_list( int $year, int $page, bool $manage ): void {
		$result = $this->receipts->page( $year, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );

		echo '<h2>' . esc_html__( 'Issued receipts', 'donate-cz' ) . '</h2>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><label for="dcz-receipt-year">' . esc_html__( 'Tax year', 'donate-cz' ) . '</label> ';
		echo '<input type="number" id="dcz-receipt-year" name="year" min="2000" max="2100" value="' . esc_attr( 0 === $year ? '' : (string) $year ) . '"> ';
		submit_button( __( 'Filter', 'donate-cz' ), 'secondary', '', false );
		echo '</form>';

		if ( array() === $result['items'] ) {
			echo '<p>' . esc_html__( 'No receipts yet.', 'donate-cz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Number', 'donate-cz' ), __( 'Type', 'donate-cz' ), __( 'Year', 'donate-cz' ), __( 'Donor', 'donate-cz' ), __( 'Amount', 'donate-cz' ), __( 'Issued', 'donate-cz' ), __( 'Status', 'donate-cz' ), __( 'Actions', 'donate-cz' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $result['items'] as $receipt ) {
			$donor = $this->donations->find_donor( $receipt->donor_id );
			$name  = trim( (string) ( $donor['first_name'] ?? '' ) . ' ' . (string) ( $donor['last_name'] ?? '' ) );
			$name  = '' !== $name ? $name : (string) ( $donor['company'] ?? '' );
			echo '<tr><td>' . esc_html( $receipt->number ) . '</td>';
			echo '<td>' . esc_html( ReceiptType::Annual === $receipt->type ? __( 'Annual', 'donate-cz' ) : __( 'Single', 'donate-cz' ) ) . '</td>';
			echo '<td>' . esc_html( (string) $receipt->year ) . '</td>';
			echo '<td>' . esc_html( $name ) . '<br><span class="description">' . esc_html( (string) ( $donor['email'] ?? '' ) ) . '</span></td>';
			echo '<td>' . esc_html( Money::of( $receipt->total_amount, $receipt->currency )->format() ) . '</td>';
			echo '<td>' . esc_html( $this->local_date( $receipt->issued_at ) ) . '</td>';
			echo '<td>' . esc_html( self::status( $receipt ) ) . '</td><td>';
			echo '<a href="' . esc_url( self::download_url( $receipt ) ) . '">' . esc_html__( 'Download PDF', 'donate-cz' ) . '</a>';
			if ( $manage && $receipt->is_valid() ) {
				$this->action_form( $receipt, 'send', null === $receipt->sent_at ? __( 'Send', 'donate-cz' ) : __( 'Send again', 'donate-cz' ) );
				$this->action_form( $receipt, 'correct', __( 'Corrected receipt', 'donate-cz' ) );
				$this->void_form( $receipt );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $result['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<p class="dcz-pagination">';
			for ( $i = 1; $i <= $pages; $i++ ) {
				$url = add_query_arg(
					array(
						'year'  => 0 === $year ? false : $year,
						'paged' => $i,
					),
					self::url()
				);
				echo $i === $page ? '<strong>' . esc_html( (string) $i ) . '</strong> ' : '<a href="' . esc_url( $url ) . '">' . esc_html( (string) $i ) . '</a> ';
			}
			echo '</p>';
		}
	}

	/**
	 * One-button form.
	 *
	 * @param Receipt $receipt   Receipt.
	 * @param string  $operation Action.
	 * @param string  $label     Button.
	 */
	private function action_form( Receipt $receipt, string $operation, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-inline-form">';
		self::hidden( 'action', self::ACTION );
		self::hidden( 'do', $operation );
		self::hidden( 'receipt', $receipt->public_id );
		wp_nonce_field( self::ACTION );
		submit_button( $label, 'link', 'submit', false );
		echo '</form>';
	}

	/**
	 * Cancel form with a confirmation checkbox.
	 *
	 * @param Receipt $receipt Receipt.
	 */
	private function void_form( Receipt $receipt ): void {
		$id = 'dcz-void-' . $receipt->public_id;
		echo '<details><summary>' . esc_html__( 'Cancel', 'donate-cz' ) . '</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		self::hidden( 'action', self::ACTION );
		self::hidden( 'do', 'void' );
		self::hidden( 'receipt', $receipt->public_id );
		wp_nonce_field( self::ACTION );
		echo '<p><label for="' . esc_attr( $id ) . '-reason">' . esc_html__( 'Reason', 'donate-cz' ) . '</label> <select name="reason" id="' . esc_attr( $id ) . '-reason" required><option value="">' . esc_html__( '— choose —', 'donate-cz' ) . '</option>';
		foreach ( ReceiptDelivery::admin_reasons() as $code => $label ) {
			echo '<option value="' . esc_attr( $code ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></p><p><label for="' . esc_attr( $id ) . '-note">' . esc_html__( 'Note (audit log only)', 'donate-cz' ) . '</label> <input type="text" name="note" id="' . esc_attr( $id ) . '-note" maxlength="' . (int) ReceiptService::NOTE_LENGTH . '" class="regular-text"></p>';
		echo '<p><input type="checkbox" name="confirm" value="1" id="' . esc_attr( $id ) . '" required> <label for="' . esc_attr( $id ) . '">' . esc_html__( 'Cancel this receipt without replacement. The donor and the administrators are informed. It cannot be undone.', 'donate-cz' ) . '</label></p>';
		submit_button( __( 'Cancel receipt', 'donate-cz' ), 'delete', 'submit', false );
		echo '</form></details>';
	}

	/**
	 * Runs annual batches for up to ANNUAL_SECONDS.
	 *
	 * @param int  $year    Tax year.
	 * @param bool $restart Check all donors again.
	 * @return array{0: string, 1: string} Notice.
	 */
	private function run_annual( int $year, bool $restart ): array {
		if ( $year < 2000 || $year > $this->annual->previous_year() + 1 ) {
			return array( 'error', __( 'Choose a valid year.', 'donate-cz' ) );
		}
		$start = ( $this->clock )();
		$state = $this->annual->step( $year, $restart );
		while ( ! $state['done'] && ( $this->clock )() - $start < self::ANNUAL_SECONDS ) {
			$state = $this->annual->step( $year );
		}
		if ( ! $state['done'] ) {
			/* translators: %d: number of receipts. */
			return array( 'warning', sprintf( __( 'Issued so far: %d. Not finished yet: click the button again to continue.', 'donate-cz' ), $state['issued'] ) );
		}
		$sending = $this->delivery->automatic() ? __( 'They are being sent to the donors.', 'donate-cz' ) : __( 'Send them with "Send unsent receipts".', 'donate-cz' );
		/* translators: 1: issued, 2: skipped, 3: sentence about sending. */
		return array( 0 === $state['skipped'] ? 'success' : 'warning', sprintf( __( 'Annual receipts finished. Issued: %1$d, skipped because of incomplete donor details: %2$d. %3$s', 'donate-cz' ), $state['issued'], $state['skipped'], $sending ) );
	}

	/**
	 * Status text.
	 *
	 * @param Receipt $receipt Receipt.
	 */
	private static function status( Receipt $receipt ): string {
		if ( ! $receipt->is_valid() ) {
			return __( 'Cancelled', 'donate-cz' );
		}
		return null === $receipt->sent_at ? __( 'Valid, not sent', 'donate-cz' ) : __( 'Valid, sent', 'donate-cz' );
	}

	/**
	 * Message of a refused receipt.
	 *
	 * @param ReceiptError $e Error.
	 */
	public static function error_message( ReceiptError $e ): string {
		return match ( $e->reason ) {
			ReceiptError::ALREADY    => __( 'The donation is already on a valid receipt.', 'donate-cz' ),
			ReceiptError::NOT_PAID   => __( 'Only paid donations can have a receipt.', 'donate-cz' ),
			ReceiptError::CAMPAIGN   => __( 'The campaign of this donation does not offer receipts.', 'donate-cz' ),
			ReceiptError::NO_DONOR,
			ReceiptError::INCOMPLETE => __( 'The donor needs a name (or company), street and city first. Add them in the donation detail.', 'donate-cz' ),
			ReceiptError::VOIDED     => __( 'The receipt is already cancelled.', 'donate-cz' ),
			default                  => __( 'Receipts are switched off in the settings.', 'donate-cz' ),
		};
	}

	/**
	 * Internal ID of a donation by its public ID (0 when unknown).
	 *
	 * @param string $public_id Public ID.
	 */
	private function donation_id( string $public_id ): int {
		return $this->donations->find_donation( $public_id )->id ?? 0;
	}

	/**
	 * Shows and clears the last notice.
	 */
	private function render_notice(): void {
		$key    = 'dcz_receipt_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || 2 !== count( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $notice[0], array( 'success', 'warning', 'error' ), true ) ? $notice[0] : 'error';
		echo '<div class="notice notice-' . esc_attr( $type ) . '" role="status"><p>' . esc_html( (string) $notice[1] ) . '</p></div>';
	}

	/**
	 * Hidden input.
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 */
	private static function hidden( string $name, string $value ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}

	/**
	 * Local date.
	 *
	 * @param string $utc UTC datetime.
	 */
	private function local_date( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ), $time );
	}
}
