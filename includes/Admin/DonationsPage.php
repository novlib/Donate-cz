<?php
/**
 * Donations in the administration.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Banking\TransferPayments;
use DonateCZ\Payments\RefundService;
use DonateCZ\Repositories\DonationList;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * List of donations, detail and refunds (spec 11, 14.1).
 *
 * Viewing requires dcz_view_donations, refunds dcz_refund plus a nonce and
 * an explicit confirmation. Donor texts are escaped on output.
 */
final class DonationsPage {

	public const SLUG          = 'donate-cz-donations';
	public const REFUND_ACTION = 'dcz_refund_donation';
	public const PAID_ACTION   = 'dcz_mark_transfer_paid';
	public const DONOR_ACTION  = 'dcz_add_donation_donor';

	/**
	 * Constructor.
	 *
	 * @param \Closure(): DonationList  $listing Listing (built only on the list screen).
	 * @param DonationStore             $store     Donations and donors.
	 * @param CampaignSource            $campaigns Campaigns.
	 * @param RefundService             $refunds   Refunds.
	 * @param TransferPayments|null     $transfers Bank transfers marked paid by hand.
	 * @param AuditLog|null             $audit     Audit log (donor added later).
	 * @param (\Closure(): string)|null $clock    UTC datetime.
	 */
	public function __construct(
		private \Closure $listing,
		private DonationStore $store,
		private CampaignSource $campaigns,
		private RefundService $refunds,
		private ?TransferPayments $transfers = null,
		private ?AuditLog $audit = null,
		private ?\Closure $clock = null,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::REFUND_ACTION, array( $this, 'handle_refund' ) );
		add_action( 'admin_post_' . self::PAID_ACTION, array( $this, 'handle_mark_paid' ) );
		add_action( 'admin_post_' . self::DONOR_ACTION, array( $this, 'handle_add_donor' ) );
	}

	/**
	 * URL of a donation detail.
	 *
	 * @param int $donation_id Donation ID.
	 */
	public static function detail_url( int $donation_id ): string {
		return add_query_arg(
			array(
				'page'     => self::SLUG,
				'donation' => $donation_id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Renders the list or a detail.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		$id = isset( $_GET['donation'] ) ? absint( wp_unslash( $_GET['donation'] ) ) : 0;
		if ( $id > 0 ) {
			$this->render_detail( $id );
			return;
		}
		$this->render_list();
	}

	/**
	 * The list with filters.
	 */
	private function render_list(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters, validated by DonationList::filters().
		$filters = DonationList::filters( wp_unslash( $_GET ) );
		$page    = ( $this->listing )()->page( $filters );

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Donations', 'donate-cz' ) . '</h1><hr class="wp-header-end">';

		echo '<form method="get" class="dcz-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<p class="search-box"><label class="screen-reader-text" for="dcz-search">' . esc_html__( 'Search donations', 'donate-cz' ) . '</label>';
		echo '<input type="search" id="dcz-search" name="s" value="' . esc_attr( $filters['search'] ) . '" placeholder="' . esc_attr__( 'E-mail, name or ID', 'donate-cz' ) . '"> ';
		submit_button( __( 'Search', 'donate-cz' ), '', '', false );
		echo '</p><div class="tablenav top"><div class="alignleft actions">';

		echo '<label class="screen-reader-text" for="dcz-status">' . esc_html__( 'Status', 'donate-cz' ) . '</label><select id="dcz-status" name="status"><option value="">' . esc_html__( 'All statuses', 'donate-cz' ) . '</option>';
		foreach ( DonationStatus::cases() as $status ) {
			echo '<option value="' . esc_attr( $status->value ) . '"' . selected( $filters['status'], $status->value, false ) . '>' . esc_html( $status->label() ) . '</option>';
		}
		echo '</select> <label class="screen-reader-text" for="dcz-mode">' . esc_html__( 'Mode', 'donate-cz' ) . '</label><select id="dcz-mode" name="mode"><option value="">' . esc_html__( 'Test and live', 'donate-cz' ) . '</option>';
		echo '<option value="live"' . selected( $filters['mode'], 'live', false ) . '>' . esc_html__( 'Live', 'donate-cz' ) . '</option>';
		echo '<option value="test"' . selected( $filters['mode'], 'test', false ) . '>' . esc_html__( 'Test', 'donate-cz' ) . '</option></select> ';
		if ( $filters['campaign'] > 0 ) {
			echo '<input type="hidden" name="campaign" value="' . esc_attr( (string) $filters['campaign'] ) . '">';
		}
		submit_button( __( 'Filter', 'donate-cz' ), '', '', false );
		echo '</div></div></form>';
		if ( current_user_can( Capabilities::EXPORT ) ) {
			echo CsvExport::form( 'donations', $filters ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in CsvExport::form().
		}

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		echo '<th scope="col">' . $this->sort_link( 'date', __( 'Date', 'donate-cz' ), $filters ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sort_link().
		echo '<th scope="col">' . esc_html__( 'Donor', 'donate-cz' ) . '</th>';
		echo '<th scope="col">' . $this->sort_link( 'amount', __( 'Amount', 'donate-cz' ), $filters ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sort_link().
		echo '<th scope="col">' . esc_html__( 'Campaign', 'donate-cz' ) . '</th>';
		echo '<th scope="col">' . $this->sort_link( 'status', __( 'Status', 'donate-cz' ), $filters ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sort_link().
		echo '<th scope="col">' . esc_html__( 'Payment method', 'donate-cz' ) . '</th></tr></thead><tbody>';

		if ( array() === $page['rows'] ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No donations found.', 'donate-cz' ) . '</td></tr>';
		}
		foreach ( $page['rows'] as $row ) {
			$this->render_row( $row );
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $page['total'] / DonationList::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav bottom"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $filters['page'],
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * One table row.
	 *
	 * @param array<string, string|null> $row Row.
	 */
	private function render_row( array $row ): void {
		$amount = Money::of( (int) $row['amount'] + (int) $row['fee_covered_amount'], (string) $row['currency'] );
		$status = DonationStatus::tryFrom( (string) $row['status'] );
		$name   = trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );

		echo '<tr><td><a href="' . esc_url( self::detail_url( (int) $row['id'] ) ) . '">' . esc_html( $this->local_date( (string) $row['created_at'] ) ) . '</a>';
		if ( Mode::Test->value === $row['mode'] ) {
			echo ' <span class="dcz-badge">' . esc_html__( 'Test', 'donate-cz' ) . '</span>';
		}
		echo '</td><td>' . esc_html( '' !== $name ? $name : '—' ) . '<br><span class="description">' . esc_html( (string) $row['email'] ) . '</span></td>';
		echo '<td>' . esc_html( $amount->format() ) . ( (int) $row['refunded_amount'] > 0 ? '<br><span class="description">' . esc_html( sprintf( /* translators: %s: amount. */ __( 'refunded %s', 'donate-cz' ), Money::of( (int) $row['refunded_amount'], (string) $row['currency'] )->format() ) ) . '</span>' : '' ) . '</td>';
		echo '<td>' . esc_html( $this->campaign_title( (int) $row['campaign_id'] ) ) . '</td>';
		echo '<td>' . esc_html( null === $status ? (string) $row['status'] : $status->label() ) . '</td>';
		echo '<td>' . esc_html( $this->method_label( (string) $row['gateway_method'], (string) $row['gateway'] ) ) . '</td></tr>';
	}

	/**
	 * Detail of one donation.
	 *
	 * @param int $id Donation ID.
	 */
	private function render_detail( int $id ): void {
		$donation = $this->store->find_donation_by_id( $id );
		if ( null === $donation ) {
			wp_die( esc_html__( 'The donation does not exist.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}
		$donor = null === $donation->donor_id ? null : $this->store->find_donor( $donation->donor_id );

		echo '<div class="wrap"><h1>' . esc_html__( 'Donation', 'donate-cz' ) . ' <code>' . esc_html( $donation->public_id ) . '</code></h1>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( '← Back to donations', 'donate-cz' ) . '</a></p>';
		$this->render_notice();

		$rows = array(
			__( 'Status', 'donate-cz' )             => $donation->status->label(),
			__( 'Amount', 'donate-cz' )             => $donation->amount->format(),
			__( 'Covered fee', 'donate-cz' )        => Money::of( $donation->fee_covered_amount, $donation->amount->currency )->format(),
			__( 'Charged', 'donate-cz' )            => $donation->charged_amount()->format(),
			__( 'Refunded', 'donate-cz' )           => Money::of( $donation->refunded_amount, $donation->amount->currency )->format(),
			__( 'Campaign', 'donate-cz' )           => $this->campaign_title( $donation->campaign_id ),
			__( 'Payment method', 'donate-cz' )     => $this->method_label( $donation->gateway_method, $donation->gateway ),
			__( 'Gateway payment ID', 'donate-cz' ) => (string) $donation->gateway_payment_id,
			__( 'Variable symbol', 'donate-cz' )    => $this->variable_symbol( $donation ),
			__( 'Mode', 'donate-cz' )               => Mode::Live === $donation->mode ? __( 'Live', 'donate-cz' ) : __( 'Test', 'donate-cz' ),
			__( 'Created', 'donate-cz' )            => $this->local_date( $donation->created_at ),
			__( 'Paid', 'donate-cz' )               => null === $donation->paid_at ? '—' : $this->local_date( $donation->paid_at ),
			__( 'Donor', 'donate-cz' )              => null === $donor ? '—' : trim( ( $donor['first_name'] ?? '' ) . ' ' . ( $donor['last_name'] ?? '' ) ),
			__( 'E-mail', 'donate-cz' )             => (string) ( $donor['email'] ?? '' ),
			__( 'Anonymous', 'donate-cz' )          => $donation->is_anonymous ? __( 'Yes', 'donate-cz' ) : __( 'No', 'donate-cz' ),
			__( 'Tax receipt', 'donate-cz' )        => $donation->tax_receipt_requested ? __( 'Requested', 'donate-cz' ) : __( 'No', 'donate-cz' ),
			__( 'Dedication', 'donate-cz' )         => '' === $donation->dedication_name ? '—' : $donation->dedication_name,
			__( 'Message', 'donate-cz' )            => '' === $donation->message ? '—' : $donation->message,
		);
		if ( '' !== $donation->failure_code ) {
			$rows[ __( 'Reason of the failure', 'donate-cz' ) ] = ReportsPage::reason_label( $donation->failure_code ) . ( '' === $donation->failure_message ? '' : ' – ' . $donation->failure_message );
		}
		echo '<table class="widefat striped dcz-detail"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . nl2br( esc_html( (string) $value ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$this->render_mark_paid_form( $donation );
		$this->render_donor_form( $donation );
		$this->render_refund_form( $donation );
		/**
		 * Fires in the donation detail before its events (the receipt box).
		 *
		 * @param Donation $donation Donation.
		 */
		do_action( 'dcz_admin_donation_detail', $donation );
		$this->render_events( $donation );
		echo '</div>';
	}

	/**
	 * Refund form (only for users with dcz_refund and refundable donations).
	 *
	 * @param Donation $donation Donation.
	 */
	private function render_refund_form( Donation $donation ): void {
		if ( ! current_user_can( Capabilities::REFUND ) || ! in_array( $donation->status, array( DonationStatus::Paid, DonationStatus::PartiallyRefunded ), true ) ) {
			return;
		}
		$remaining = Money::of( $donation->charged_amount()->amount - $donation->refunded_amount, $donation->amount->currency );

		echo '<h2>' . esc_html__( 'Refund', 'donate-cz' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::REFUND_ACTION ) . '"><input type="hidden" name="donation" value="' . esc_attr( (string) $donation->id ) . '">';
		wp_nonce_field( self::REFUND_ACTION . '_' . $donation->public_id );
		echo '<p><label for="dcz-refund-amount">' . esc_html__( 'Amount (CZK)', 'donate-cz' ) . '</label><br>';
		echo '<input type="text" inputmode="decimal" id="dcz-refund-amount" name="amount" placeholder="' . esc_attr( $remaining->format() ) . '" aria-describedby="dcz-refund-help"> ';
		/* translators: %s: amount that can still be refunded. */
		echo '<span id="dcz-refund-help" class="description">' . esc_html( sprintf( __( 'Leave empty to refund everything that is left (%s).', 'donate-cz' ), $remaining->format() ) ) . '</span></p>';
		echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'I confirm the refund. The money will be returned to the donor and this cannot be undone.', 'donate-cz' ) . '</label></p>';
		submit_button( __( 'Refund', 'donate-cz' ), 'delete', 'submit', false );
		echo '</form>';
	}

	/**
	 * Variable symbol of the donation or of its standing order.
	 *
	 * @param Donation $donation Donation.
	 */
	private function variable_symbol( Donation $donation ): string {
		if ( null !== $donation->variable_symbol && '' !== $donation->variable_symbol ) {
			return $donation->variable_symbol;
		}
		$subscription = null === $donation->subscription_id ? null : $this->store->find_subscription_by_id( $donation->subscription_id );
		return null === $subscription || null === $subscription->variable_symbol ? '—' : $subscription->variable_symbol;
	}

	/**
	 * "Mark as paid" for a bank transfer (dcz_manage_donations).
	 *
	 * @param Donation $donation Donation.
	 */
	private function render_mark_paid_form( Donation $donation ): void {
		if ( null === $this->transfers || ! current_user_can( Capabilities::MANAGE_DONATIONS ) || ! TransferPayments::can_mark_paid( $donation ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Bank transfer', 'donate-cz' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::PAID_ACTION ) . '"><input type="hidden" name="donation" value="' . esc_attr( (string) $donation->id ) . '">';
		wp_nonce_field( self::PAID_ACTION . '_' . $donation->public_id );
		/* translators: %s: expected amount. */
		echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html( sprintf( __( 'I confirm that %s arrived in the bank account for this donation.', 'donate-cz' ), $donation->charged_amount()->format() ) ) . '</label></p>';
		submit_button( __( 'Mark as paid', 'donate-cz' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Donor details for a donation without a donor (e.g. created from a
	 * bank movement), so a receipt can be issued (owner decision
	 * 4. 12. 2026, point 5).
	 *
	 * @param Donation $donation Donation.
	 */
	private function render_donor_form( Donation $donation ): void {
		if ( null !== $donation->donor_id || null === $this->audit || ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Add the donor', 'donate-cz' ) . '</h2>';
		echo '<p>' . esc_html__( 'This donation has no donor yet. Add the e-mail and address, for example to issue a donation receipt. No e-mail is sent.', 'donate-cz' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::DONOR_ACTION ) . '"><input type="hidden" name="donation" value="' . esc_attr( (string) $donation->id ) . '">';
		wp_nonce_field( self::DONOR_ACTION . '_' . $donation->public_id );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( self::donor_fields() as $key => $label ) {
			echo '<tr><th scope="row"><label for="dcz-donor-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input type="' . ( 'email' === $key ? 'email' : 'text' ) . '" class="regular-text" id="dcz-donor-' . esc_attr( $key ) . '" name="donor[' . esc_attr( $key ) . ']"' . ( 'email' === $key ? ' required' : '' ) . '></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( __( 'Save the donor', 'donate-cz' ) );
		echo '</form>';
	}

	/**
	 * Donor fields of the form.
	 *
	 * @return array<string, string>
	 */
	private static function donor_fields(): array {
		return array(
			'email'      => __( 'E-mail', 'donate-cz' ),
			'first_name' => __( 'First name', 'donate-cz' ),
			'last_name'  => __( 'Last name', 'donate-cz' ),
			'street'     => __( 'Street', 'donate-cz' ),
			'city'       => __( 'City', 'donate-cz' ),
			'zip'        => __( 'Postal code', 'donate-cz' ),
		);
	}

	/**
	 * Handles the donor form.
	 */
	public function handle_add_donor(): void {
		// Capability first: no donation lookup for users who may not see donations.
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$id       = isset( $_POST['donation'] ) ? absint( wp_unslash( $_POST['donation'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below with the donation's public ID.
		$donation = $id > 0 ? $this->store->find_donation_by_id( $id ) : null;
		if ( null === $donation ) {
			wp_die( esc_html__( 'The donation does not exist.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}
		check_admin_referer( self::DONOR_ACTION . '_' . $donation->public_id );
		if ( null === $this->audit ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$input  = isset( $_POST['donor'] ) && is_array( $_POST['donor'] ) ? map_deep( wp_unslash( $_POST['donor'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by map_deep.
		$saved  = $this->add_donor( $donation, is_array( $input ) ? $input : array() );
		$notice = $saved ? array( 'success', __( 'The donor is saved.', 'donate-cz' ) ) : array( 'error', __( 'Enter a valid e-mail address. A donation that already has a donor cannot be changed here.', 'donate-cz' ) );
		set_transient( self::notice_key(), $notice, 120 );
		wp_safe_redirect( self::detail_url( $donation->id ) );
		exit;
	}

	/**
	 * Adds a donor to a donation without one.
	 *
	 * @param Donation     $donation Donation.
	 * @param array<mixed> $input    Sanitized input.
	 */
	public function add_donor( Donation $donation, array $input ): bool {
		$email = sanitize_email( is_string( $input['email'] ?? null ) ? $input['email'] : '' );
		if ( null !== $donation->donor_id || '' === $email || ! is_email( $email ) || null === $this->audit ) {
			return false;
		}
		$donor = array( 'email' => $email );
		foreach ( array_keys( self::donor_fields() ) as $key ) {
			if ( 'email' !== $key && is_string( $input[ $key ] ?? null ) ) {
				$donor[ $key ] = mb_substr( trim( $input[ $key ] ), 0, 'zip' === $key ? 20 : 100 );
			}
		}
		$now                  = null === $this->clock ? gmdate( 'Y-m-d H:i:s' ) : ( $this->clock )();
		$donation->donor_id   = $this->store->find_or_create_donor( $donor, $now );
		$donation->updated_at = $now;
		$this->store->update_donation( $donation );
		$this->audit->record( 'donation.donor_added', 'donation', $donation->public_id );
		return true;
	}

	/**
	 * Handles the "Mark as paid" form.
	 */
	public function handle_mark_paid(): void {
		// Capability first: no donation lookup for users who may not see donations.
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$id       = isset( $_POST['donation'] ) ? absint( wp_unslash( $_POST['donation'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below with the donation's public ID.
		$donation = $id > 0 ? $this->store->find_donation_by_id( $id ) : null;
		if ( null === $donation ) {
			wp_die( esc_html__( 'The donation does not exist.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}
		check_admin_referer( self::PAID_ACTION . '_' . $donation->public_id );
		if ( null === $this->transfers ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$paid = false;
		if ( '1' !== ( isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '' ) ) {
			$message = __( 'Please confirm that the money arrived.', 'donate-cz' );
		} else {
			$paid    = $this->transfers->mark_paid( $donation );
			$message = $paid ? __( 'The donation is marked as paid.', 'donate-cz' ) : __( 'The donation could not be marked as paid. It may have been paid or cancelled in the meantime.', 'donate-cz' );
		}
		set_transient( self::notice_key(), array( $paid ? 'success' : 'error', $message ), 120 );
		wp_safe_redirect( self::detail_url( $donation->id ) );
		exit;
	}

	/**
	 * Gateway events of the donation.
	 *
	 * @param Donation $donation Donation.
	 */
	private function render_events( Donation $donation ): void {
		$events = $this->store->donation_events( $donation->id );
		echo '<h2>' . esc_html__( 'Payment events', 'donate-cz' ) . '</h2>';
		if ( array() === $events ) {
			echo '<p>' . esc_html__( 'No events yet.', 'donate-cz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Received', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Event', 'donate-cz' ) . '</th><th scope="col">' . esc_html__( 'Result', 'donate-cz' ) . '</th></tr></thead><tbody>';
		foreach ( $events as $event ) {
			echo '<tr><td>' . esc_html( $this->local_date( $event['received_at'] ) ) . '</td><td><code>' . esc_html( $event['event_type'] ) . '</code><br><span class="description">' . esc_html( $event['gateway'] . ' · ' . $event['event_id'] ) . '</span></td>';
			echo '<td>' . esc_html( $event['status'] ) . ( '' !== $event['error'] ? '<br><span class="description">' . esc_html( $event['error'] ) . '</span>' : '' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Handles the refund form.
	 */
	public function handle_refund(): void {
		// Capability first: no donation lookup for users who may not refund.
		if ( ! current_user_can( Capabilities::REFUND ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$id       = isset( $_POST['donation'] ) ? absint( wp_unslash( $_POST['donation'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below with the donation's public ID.
		$donation = $id > 0 ? $this->store->find_donation_by_id( $id ) : null;
		if ( null === $donation ) {
			wp_die( esc_html__( 'The donation does not exist.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}
		check_admin_referer( self::REFUND_ACTION . '_' . $donation->public_id );

		$result = null;
		if ( '1' !== ( isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '' ) ) {
			$message = __( 'Please confirm the refund.', 'donate-cz' );
		} else {
			$raw    = isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '';
			$amount = self::parse_amount( $raw );
			if ( '' !== trim( $raw ) && null === $amount ) {
				$message = __( 'The refund amount is not valid.', 'donate-cz' );
			} else {
				$result  = $this->refunds->refund( $donation, $amount );
				$message = $result->success
					/* translators: %s: refunded amount. */
					? sprintf( __( 'Refunded %s.', 'donate-cz' ), Money::of( $result->refunded_amount, $donation->amount->currency )->format() )
					: $result->error_message;
			}
		}

		set_transient( self::notice_key(), array( null !== $result && $result->success ? 'success' : 'error', $message ), 120 );
		wp_safe_redirect( self::detail_url( $donation->id ) );
		exit;
	}

	/**
	 * Parses a refund amount in crowns ("250", "250,50", "1 000").
	 *
	 * @param string $raw Input.
	 * @return int|null Haléře, null when empty or invalid.
	 */
	public static function parse_amount( string $raw ): ?int {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}
		try {
			$amount = Money::parse( $raw )->amount;
		} catch ( \InvalidArgumentException $e ) {
			unset( $e );
			return null;
		}
		return $amount > 0 ? $amount : null;
	}

	/**
	 * Shows and clears the notice of the last action.
	 */
	private function render_notice(): void {
		$notice = get_transient( self::notice_key() );
		if ( ! is_array( $notice ) || 2 !== count( $notice ) ) {
			return;
		}
		delete_transient( self::notice_key() );
		echo '<div class="notice notice-' . ( 'success' === $notice[0] ? 'success' : 'error' ) . '"><p>' . esc_html( (string) $notice[1] ) . '</p></div>';
	}

	/**
	 * Per-user notice key.
	 */
	private static function notice_key(): string {
		return 'dcz_notice_' . get_current_user_id();
	}

	/**
	 * Sortable column header.
	 *
	 * @param string                                $key     Sort key.
	 * @param string                                $label   Label.
	 * @param array{orderby: string, order: string} $filters Current filters.
	 */
	private function sort_link( string $key, string $label, array $filters ): string {
		$order = $filters['orderby'] === $key && 'desc' === $filters['order'] ? 'asc' : 'desc';
		$url   = add_query_arg(
			array(
				'orderby' => $key,
				'order'   => $order,
				'paged'   => 1,
			)
		);
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Campaign title (cached by WordPress).
	 *
	 * @param int $id Campaign ID.
	 */
	private function campaign_title( int $id ): string {
		$campaign = $this->campaigns->find( $id );
		return null === $campaign ? '—' : $campaign->title;
	}

	/**
	 * Payment method label.
	 *
	 * @param string $method  Method ID.
	 * @param string $gateway Gateway ID.
	 */
	private function method_label( string $method, string $gateway ): string {
		$label = '' === $method ? '' : PaymentMethod::label( $method );
		return trim( $label . ( '' !== $gateway ? ' (' . $gateway . ')' : '' ) );
	}

	/**
	 * UTC datetime in the site's time zone.
	 *
	 * @param string $utc UTC datetime.
	 */
	private function local_date( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? $utc : (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $time );
	}
}
