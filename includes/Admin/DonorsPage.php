<?php
/**
 * Donors screen.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Money;
use DonateCZ\Donors\DonorPrivacy;
use DonateCZ\Donors\DonorService;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Repositories\DonorList;
use DonateCZ\Repositories\DonorStore;
use DonateCZ\Repositories\ReceiptStore;

defined( 'ABSPATH' ) || exit;

/**
 * List, detail (profile, lifetime value, donations, monthly donations,
 * receipts, notes, tags), editing, merging duplicates and anonymization
 * (spec 5, item 4; OPEN-QUESTIONS 109).
 *
 * Viewing needs dcz_view_donations, every change dcz_manage_donors and a
 * nonce; anonymizing and merging ask for a confirmation. Donors are
 * addressed by their public ID in every form.
 */
final class DonorsPage {

	public const SLUG   = 'donate-cz-donors';
	public const ACTION = 'dcz_donor';

	/**
	 * Constructor.
	 *
	 * @param \Closure(): DonorList $listing   List (built on demand).
	 * @param DonorStore            $donors    Donors.
	 * @param DonorService          $service   Edits and merging.
	 * @param DonorPrivacy          $privacy   Anonymization.
	 * @param DonationStore         $donations Donations and monthly donations.
	 * @param ReceiptStore          $receipts  Receipts.
	 * @param \Closure(int): string $campaign  Campaign title by ID.
	 */
	public function __construct(
		private \Closure $listing,
		private DonorStore $donors,
		private DonorService $service,
		private DonorPrivacy $privacy,
		private DonationStore $donations,
		private ReceiptStore $receipts,
		private \Closure $campaign
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'dcz_admin_donation_detail', array( $this, 'render_donation_link' ), 5 );
	}

	/**
	 * Detail URL.
	 *
	 * @param string $public_id Donor public ID.
	 */
	public static function detail_url( string $public_id ): string {
		return add_query_arg(
			array(
				'page'  => self::SLUG,
				'donor' => $public_id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Link from the donation detail to its donor.
	 *
	 * @param Donation $donation Donation.
	 */
	public function render_donation_link( Donation $donation ): void {
		$donor = null === $donation->donor_id ? null : $this->donors->find( $donation->donor_id );
		if ( null !== $donor ) {
			echo '<p><a href="' . esc_url( self::detail_url( (string) $donor['public_id'] ) ) . '">' . esc_html__( 'Open the donor', 'donate-cz' ) . '</a></p>';
		}
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		$public_id = isset( $_GET['donor'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['donor'] ) ) : '';
		$id        = '' === $public_id ? null : $this->donors->id_by_public_id( $public_id );
		if ( null !== $id ) {
			$this->render_detail( $id );
			return;
		}
		$this->render_list();
	}

	/**
	 * Form posts.
	 */
	public function handle(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_DONORS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$input  = wp_unslash( $_POST );
		$result = $this->act( $input, get_current_user_id() );
		set_transient( 'dcz_donor_notice_' . get_current_user_id(), $result['notice'], 120 );
		wp_safe_redirect( '' === $result['donor'] ? admin_url( 'admin.php?page=' . self::SLUG ) : self::detail_url( $result['donor'] ) );
		exit;
	}

	/**
	 * Applies an action (separate from the request for tests). The caller
	 * checked the nonce and the capability.
	 *
	 * @param array<mixed> $input   Unslashed POST fields.
	 * @param int          $user_id Current user.
	 * @return array{notice: array{0: string, 1: string}, donor: string} Notice and the donor to show.
	 */
	public function act( array $input, int $user_id ): array {
		$public_id = is_string( $input['donor'] ?? null ) ? $input['donor'] : '';
		$id        = '' === $public_id ? null : $this->donors->id_by_public_id( $public_id );
		$do        = is_string( $input['do'] ?? null ) ? $input['do'] : '';
		if ( null === $id ) {
			return self::result( 'error', __( 'The donor does not exist.', 'donate-cz' ), '' );
		}

		switch ( $do ) {
			case 'update':
				$errors = $this->service->update( $id, $input );
				return array() === $errors
					? self::result( 'success', __( 'The donor was saved.', 'donate-cz' ), $public_id )
					: self::result( 'error', implode( ' ', $errors ), $public_id );
			case 'note':
				return $this->service->add_note( $id, $user_id, is_string( $input['note'] ?? null ) ? $input['note'] : '' )
					? self::result( 'success', __( 'The note was added.', 'donate-cz' ), $public_id )
					: self::result( 'error', __( 'Write the note first.', 'donate-cz' ), $public_id );
			case 'merge':
				if ( '1' !== ( $input['confirm'] ?? '' ) ) {
					return self::result( 'error', __( 'Confirm the merge first. Nothing was changed.', 'donate-cz' ), $public_id );
				}
				$other    = is_string( $input['other'] ?? null ) ? trim( $input['other'] ) : '';
				$other_id = '' === $other ? null : $this->donors->id_by_public_id( $other );
				if ( null === $other_id ) {
					return self::result( 'error', __( 'Enter the ID of the duplicate donor (shown in its detail).', 'donate-cz' ), $public_id );
				}
				$error = $this->service->merge( $id, $other_id );
				return '' === $error
					? self::result( 'success', __( 'The donors were merged. The duplicate was deleted and its donations, monthly donations and receipts now belong to this donor.', 'donate-cz' ), $public_id )
					: self::result( 'error', $error, $public_id );
			case 'anonymize':
				if ( '1' !== ( $input['confirm'] ?? '' ) ) {
					return self::result( 'error', __( 'Confirm the anonymization first. Nothing was changed.', 'donate-cz' ), $public_id );
				}
				$state = $this->privacy->anonymize( $id, 'admin' );
				if ( DonorPrivacy::RESTRICTED === $state ) {
					return self::result(
						'warning',
						sprintf(
							/* translators: %s: date. */
							__( 'Everything that the receipts do not need was removed. The name, address and e-mail stay because the donation receipts must be archived until %s. Receipts are never deleted automatically: after that date you will be reminded here and can finish the anonymization.', 'donate-cz' ),
							$this->privacy->archive_end( (string) ( $this->donors->find( $id )['anonymize_after'] ?? '' ) )
						),
						$public_id
					);
				}
				return self::result( 'success', __( 'The donor was anonymized.', 'donate-cz' ), $public_id );
		}
		return self::result( 'error', __( 'Unknown action.', 'donate-cz' ), $public_id );
	}

	/**
	 * Donor list.
	 */
	private function render_list(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters, validated by DonorList::filters().
		$filters = DonorList::filters( wp_unslash( $_GET ) );
		$page    = ( $this->listing )()->page( $filters );

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Donors', 'donate-cz' ) . '</h1><hr class="wp-header-end">';
		$this->render_notice();
		$due = $this->privacy->due_count();
		if ( $due > 0 ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( /* translators: %s: number of donors. */ _n( 'The archiving period of the receipts is over for %s donor. Review the donor and finish the anonymization.', 'The archiving period of the receipts is over for %s donors. Review them and finish the anonymization.', $due, 'donate-cz' ), (string) $due ) )
				. ' <a href="' . esc_url(
					add_query_arg(
						array(
							'page' => self::SLUG,
							'due'  => '1',
						),
						admin_url( 'admin.php' )
					)
				) . '">' . esc_html__( 'Show them', 'donate-cz' ) . '</a></p></div>';
		}
		echo '<form method="get" class="dcz-filters"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<p class="search-box"><label class="screen-reader-text" for="dcz-search">' . esc_html__( 'Search donors', 'donate-cz' ) . '</label>';
		echo '<input type="search" id="dcz-search" name="s" value="' . esc_attr( $filters['search'] ) . '" placeholder="' . esc_attr__( 'E-mail, name, company or ID', 'donate-cz' ) . '"> ';
		submit_button( __( 'Search', 'donate-cz' ), '', '', false );
		echo '</p><div class="tablenav top"><div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="dcz-status">' . esc_html__( 'Status', 'donate-cz' ) . '</label><select id="dcz-status" name="status"><option value="">' . esc_html__( 'All statuses', 'donate-cz' ) . '</option>';
		foreach ( DonorList::STATUSES as $status ) {
			echo '<option value="' . esc_attr( $status ) . '"' . selected( $filters['status'], $status, false ) . '>' . esc_html( self::status_label( $status ) ) . '</option>';
		}
		echo '</select> <label class="screen-reader-text" for="dcz-tag">' . esc_html__( 'Tag', 'donate-cz' ) . '</label><input type="text" id="dcz-tag" name="tag" value="' . esc_attr( $filters['tag'] ) . '" placeholder="' . esc_attr__( 'Tag', 'donate-cz' ) . '" size="12"> ';
		submit_button( __( 'Filter', 'donate-cz' ), '', '', false );
		echo '</div></div></form>';
		if ( current_user_can( Capabilities::EXPORT ) ) {
			echo CsvExport::form( 'donors', $filters ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in CsvExport::form().
		}

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		echo '<th scope="col">' . $this->sort_link( 'name', __( 'Donor', 'donate-cz' ), $filters ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sort_link().
		echo '<th scope="col">' . esc_html__( 'Donations', 'donate-cz' ) . '</th>';
		echo '<th scope="col">' . $this->sort_link( 'total', __( 'Total given', 'donate-cz' ), $filters ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sort_link().
		echo '<th scope="col">' . $this->sort_link( 'last', __( 'Last donation', 'donate-cz' ), $filters ) . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sort_link().
		echo '<th scope="col">' . esc_html__( 'Tags', 'donate-cz' ) . '</th>';
		echo '<th scope="col">' . $this->sort_link( 'created', __( 'Status', 'donate-cz' ), $filters ) . '</th></tr></thead><tbody>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sort_link().
		if ( array() === $page['rows'] ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No donors found.', 'donate-cz' ) . '</td></tr>';
		}
		foreach ( $page['rows'] as $row ) {
			$name = trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );
			$name = '' !== $name ? $name : ( '' !== (string) $row['company'] ? (string) $row['company'] : '—' );
			echo '<tr><td><a href="' . esc_url( self::detail_url( (string) $row['public_id'] ) ) . '">' . esc_html( $name ) . '</a><br><span class="description">' . esc_html( (string) $row['email'] ) . '</span></td>';
			echo '<td>' . esc_html( (string) (int) $row['donations'] ) . '</td>';
			echo '<td>' . esc_html( Money::of( (int) $row['total'] )->format() ) . '</td>';
			echo '<td>' . esc_html( null === $row['last_paid'] ? '—' : $this->local_date( (string) $row['last_paid'] ) ) . '</td>';
			echo '<td>' . esc_html( implode( ', ', DonorService::column_to_tags( (string) $row['tags'] ) ) ) . '</td>';
			echo '<td>' . esc_html( self::status_label( (string) $row['status'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $page['total'] / DonorList::PER_PAGE );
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
	 * Donor detail.
	 *
	 * @param int $id Donor ID.
	 */
	private function render_detail( int $id ): void {
		$donor = $this->donors->find( $id );
		if ( null === $donor ) {
			return;
		}
		$public_id = (string) $donor['public_id'];
		$manage    = current_user_can( Capabilities::MANAGE_DONORS );
		$active    = 'active' === $donor['status'];
		$name      = trim( $donor['first_name'] . ' ' . $donor['last_name'] );
		$lifetime  = $this->donors->lifetime( $id );

		echo '<div class="wrap"><h1>' . esc_html( '' !== $name ? $name : __( 'Donor', 'donate-cz' ) ) . '</h1>';
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( '← All donors', 'donate-cz' ) . '</a></p>';
		$this->render_notice();

		$totals = array();
		foreach ( $lifetime['totals'] as $currency => $amount ) {
			$totals[] = Money::of( $amount, $currency )->format();
		}
		$rows = array(
			__( 'ID', 'donate-cz' )                => $public_id,
			__( 'Status', 'donate-cz' )            => self::status_label( $donor['status'] ) . ( '' !== $donor['anonymize_after'] ? ' · ' . sprintf( /* translators: %s: date. */ __( 'receipts archived until %s', 'donate-cz' ), $this->privacy->archive_end( $donor['anonymize_after'] ) ) : '' ),
			__( 'Lifetime value', 'donate-cz' )    => array() === $totals ? '—' : implode( ', ', $totals ),
			__( 'Paid donations', 'donate-cz' )    => (string) $lifetime['count'],
			__( 'First donation', 'donate-cz' )    => '' === $lifetime['first'] ? '—' : $this->local_date( $lifetime['first'] ),
			__( 'Last donation', 'donate-cz' )     => '' === $lifetime['last'] ? '—' : $this->local_date( $lifetime['last'] ),
			__( 'Annual receipt', 'donate-cz' )    => '1' === $donor['annual_receipt'] ? __( 'Yes', 'donate-cz' ) : __( 'No', 'donate-cz' ),
			__( 'Marketing consent', 'donate-cz' ) => '1' === $donor['marketing_consent'] ? sprintf( /* translators: 1: date, 2: text version. */ __( 'Yes (%1$s, text version %2$s)', 'donate-cz' ), $this->local_date( $donor['consent_at'] ), $donor['consent_text_version'] ) : __( 'No', 'donate-cz' ),
			__( 'Created', 'donate-cz' )           => $this->local_date( $donor['created_at'] ),
		);
		echo '<table class="widefat striped dcz-detail"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		$this->render_profile( $donor, $manage && $active );
		$this->render_donations( $id );
		$this->render_subscriptions( $id );
		$this->render_receipts( $id );
		$this->render_notes( $id, $public_id, $manage );
		if ( $manage && $active ) {
			$this->render_merge( $public_id );
		}
		if ( $manage && 'anonymized' !== $donor['status'] ) {
			$this->render_anonymize( $public_id );
		}
		echo '</div>';
	}

	/**
	 * Profile form (or read-only table).
	 *
	 * @param array<string, string> $donor    Donor row.
	 * @param bool                  $editable Whether the user may edit.
	 */
	private function render_profile( array $donor, bool $editable ): void {
		$labels = array(
			'email'      => __( 'E-mail', 'donate-cz' ),
			'first_name' => __( 'First name', 'donate-cz' ),
			'last_name'  => __( 'Last name', 'donate-cz' ),
			'company'    => __( 'Company', 'donate-cz' ),
			'ico'        => __( 'Company ID', 'donate-cz' ),
			'dic'        => __( 'VAT ID', 'donate-cz' ),
			'phone'      => __( 'Phone', 'donate-cz' ),
			'street'     => __( 'Street and number', 'donate-cz' ),
			'city'       => __( 'City', 'donate-cz' ),
			'zip'        => __( 'Postal code', 'donate-cz' ),
			'country'    => __( 'Country', 'donate-cz' ),
			'birth_date' => __( 'Date of birth', 'donate-cz' ),
		);
		echo '<h2>' . esc_html__( 'Profile', 'donate-cz' ) . '</h2>';
		if ( ! $editable ) {
			echo '<table class="widefat striped dcz-detail"><tbody>';
			foreach ( $labels as $field => $label ) {
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( '' === $donor[ $field ] ? '—' : $donor[ $field ] ) . '</td></tr>';
			}
			echo '</tbody></table>';
			return;
		}
		$this->form_start( $donor['public_id'], 'update' );
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $labels as $field => $label ) {
			$type = 'email' === $field ? 'email' : ( 'birth_date' === $field ? 'date' : 'text' );
			echo '<tr><th scope="row"><label for="dcz-donor-' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label></th><td><input type="' . esc_attr( $type ) . '" class="regular-text" id="dcz-donor-' . esc_attr( $field ) . '" name="' . esc_attr( $field ) . '" value="' . esc_attr( $donor[ $field ] ) . '" maxlength="' . (int) DonorService::FIELDS[ $field ] . '"></td></tr>';
		}
		echo '<tr><th scope="row"><label for="dcz-donor-tags">' . esc_html__( 'Tags', 'donate-cz' ) . '</label></th><td><input type="text" class="regular-text" id="dcz-donor-tags" name="tags" value="' . esc_attr( implode( ', ', DonorService::column_to_tags( $donor['tags'] ) ) ) . '"><p class="description">' . esc_html__( 'Separate tags with commas.', 'donate-cz' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Save donor', 'donate-cz' ) );
		echo '</form>';
	}

	/**
	 * Donation history.
	 *
	 * @param int $id Donor ID.
	 */
	private function render_donations( int $id ): void {
		echo '<h2>' . esc_html__( 'Donations', 'donate-cz' ) . '</h2>';
		$items = $this->donations->donor_donations( $id, 100 );
		if ( array() === $items ) {
			echo '<p>' . esc_html__( 'No donations yet.', 'donate-cz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Date', 'donate-cz' ) . '</th><th>' . esc_html__( 'Campaign', 'donate-cz' ) . '</th><th>' . esc_html__( 'Amount', 'donate-cz' ) . '</th><th>' . esc_html__( 'Status', 'donate-cz' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $donation ) {
			$type = DonationType::OneTime === $donation->type ? '' : ' (' . __( 'monthly', 'donate-cz' ) . ')';
			echo '<tr><td><a href="' . esc_url( DonationsPage::detail_url( $donation->id ) ) . '">' . esc_html( $this->local_date( $donation->paid_at ?? $donation->created_at ) ) . '</a></td>';
			echo '<td>' . esc_html( ( $this->campaign )( $donation->campaign_id ) . $type ) . '</td>';
			echo '<td>' . esc_html( $donation->charged_amount()->format() ) . '</td><td>' . esc_html( $donation->status->label() ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Monthly donations.
	 *
	 * @param int $id Donor ID.
	 */
	private function render_subscriptions( int $id ): void {
		$items = $this->donations->donor_subscriptions( $id );
		if ( array() === $items ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Monthly donations', 'donate-cz' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Campaign', 'donate-cz' ) . '</th><th>' . esc_html__( 'Amount', 'donate-cz' ) . '</th><th>' . esc_html__( 'Status', 'donate-cz' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $subscription ) {
			echo '<tr><td>' . esc_html( ( $this->campaign )( $subscription->campaign_id ) ) . '</td><td>' . esc_html( $subscription->amount->format() ) . '</td><td>' . esc_html( $subscription->status->label() ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Receipts.
	 *
	 * @param int $id Donor ID.
	 */
	private function render_receipts( int $id ): void {
		$items = $this->receipts->for_donor( $id );
		if ( array() === $items ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Donation receipts', 'donate-cz' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Number', 'donate-cz' ) . '</th><th>' . esc_html__( 'Year', 'donate-cz' ) . '</th><th>' . esc_html__( 'Amount', 'donate-cz' ) . '</th><th>' . esc_html__( 'Status', 'donate-cz' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $receipt ) {
			$number = $receipt->is_valid() && empty( $receipt->data['anonymized'] )
				? '<a href="' . esc_url( ReceiptsPage::download_url( $receipt ) ) . '">' . esc_html( $receipt->number ) . '</a>'
				: esc_html( $receipt->number );
			echo '<tr><td>' . $number . '</td><td>' . esc_html( (string) $receipt->year ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
			echo '<td>' . esc_html( Money::of( $receipt->total_amount, $receipt->currency )->format() ) . '</td><td>' . esc_html( $receipt->is_valid() ? __( 'Valid', 'donate-cz' ) : __( 'Cancelled', 'donate-cz' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Notes and the note form.
	 *
	 * @param int    $id        Donor ID.
	 * @param string $public_id Public ID.
	 * @param bool   $manage    Whether the user may add notes.
	 */
	private function render_notes( int $id, string $public_id, bool $manage ): void {
		echo '<h2>' . esc_html__( 'Notes', 'donate-cz' ) . '</h2>';
		$notes = $this->donors->notes( $id );
		if ( array() === $notes ) {
			echo '<p>' . esc_html__( 'No notes yet.', 'donate-cz' ) . '</p>';
		}
		foreach ( $notes as $note ) {
			$user   = get_userdata( $note['user_id'] );
			$author = false === $user ? __( 'Unknown user', 'donate-cz' ) : (string) $user->display_name;
			echo '<div class="dcz-note"><p class="description">' . esc_html( $this->local_date( $note['created_at'] ) . ' · ' . $author ) . '</p><p>' . nl2br( esc_html( $note['text'] ) ) . '</p></div>';
		}
		if ( $manage ) {
			$this->form_start( $public_id, 'note' );
			echo '<p><label for="dcz-donor-note" class="screen-reader-text">' . esc_html__( 'New note', 'donate-cz' ) . '</label><textarea id="dcz-donor-note" name="note" rows="3" class="large-text" maxlength="' . (int) DonorService::NOTE_LENGTH . '"></textarea></p>';
			submit_button( __( 'Add note', 'donate-cz' ), 'secondary' );
			echo '</form>';
		}
	}

	/**
	 * Merge form.
	 *
	 * @param string $public_id Public ID.
	 */
	private function render_merge( string $public_id ): void {
		echo '<h2>' . esc_html__( 'Merge a duplicate', 'donate-cz' ) . '</h2>';
		$this->form_start( $public_id, 'merge' );
		echo '<p class="description">' . esc_html__( 'The duplicate\'s donations, monthly donations, receipts and notes move to this donor, empty details are filled from it, and the duplicate is deleted. Details of this donor stay as they are.', 'donate-cz' ) . '</p>';
		echo '<p><label for="dcz-merge-other">' . esc_html__( 'ID of the duplicate donor', 'donate-cz' ) . '</label> <input type="text" id="dcz-merge-other" name="other" class="regular-text" maxlength="36" required></p>';
		echo '<p><input type="checkbox" id="dcz-merge-confirm" name="confirm" value="1" required> <label for="dcz-merge-confirm">' . esc_html__( 'Merge the duplicate into this donor. It cannot be undone.', 'donate-cz' ) . '</label></p>';
		submit_button( __( 'Merge donors', 'donate-cz' ), 'secondary' );
		echo '</form>';
	}

	/**
	 * Anonymization form.
	 *
	 * @param string $public_id Public ID.
	 */
	private function render_anonymize( string $public_id ): void {
		echo '<h2>' . esc_html__( 'Anonymize', 'donate-cz' ) . '</h2>';
		$this->form_start( $public_id, 'anonymize' );
		echo '<p class="description">' . esc_html__( 'Donations stay in the statistics without personal data. If the donor has donation receipts, the name, address and e-mail are kept until the archiving period of the receipts ends. After it, anonymizing here also removes the personal data from the receipts and deletes their PDF files.', 'donate-cz' ) . '</p>';
		echo '<p><input type="checkbox" id="dcz-anonymize-confirm" name="confirm" value="1" required> <label for="dcz-anonymize-confirm">' . esc_html__( 'Anonymize this donor. It cannot be undone.', 'donate-cz' ) . '</label></p>';
		submit_button( __( 'Anonymize donor', 'donate-cz' ), 'delete' );
		echo '</form>';
	}

	/**
	 * Opens an action form.
	 *
	 * @param string $public_id Donor public ID.
	 * @param string $operation Action.
	 */
	private function form_start( string $public_id, string $operation ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="' . esc_attr( $operation ) . '"><input type="hidden" name="donor" value="' . esc_attr( $public_id ) . '">';
		wp_nonce_field( self::ACTION );
	}

	/**
	 * Sort link.
	 *
	 * @param string                                $key     Column key.
	 * @param string                                $label   Label.
	 * @param array{orderby: string, order: string} $filters Filters.
	 */
	private function sort_link( string $key, string $label, array $filters ): string {
		$order = $filters['orderby'] === $key && 'desc' === $filters['order'] ? 'asc' : 'desc';
		$url   = add_query_arg(
			array(
				'orderby' => $key,
				'order'   => $order,
				'paged'   => false,
			)
		);
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	/**
	 * Status label.
	 *
	 * @param string $status Status.
	 */
	public static function status_label( string $status ): string {
		return match ( $status ) {
			'restricted' => __( 'Restricted (waiting for anonymization)', 'donate-cz' ),
			'anonymized' => __( 'Anonymized', 'donate-cz' ),
			default      => __( 'Active', 'donate-cz' ),
		};
	}

	/**
	 * Notice.
	 *
	 * @param string $type   Type.
	 * @param string $text   Text.
	 * @param string $donor  Donor public ID to show.
	 * @return array{notice: array{0: string, 1: string}, donor: string}
	 */
	private static function result( string $type, string $text, string $donor ): array {
		return array(
			'notice' => array( $type, $text ),
			'donor'  => $donor,
		);
	}

	/**
	 * Shows and clears the last notice.
	 */
	private function render_notice(): void {
		$key    = 'dcz_donor_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || 2 !== count( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $notice[0], array( 'success', 'warning', 'error' ), true ) ? $notice[0] : 'error';
		echo '<div class="notice notice-' . esc_attr( $type ) . '" role="status"><p>' . esc_html( (string) $notice[1] ) . '</p></div>';
	}

	/**
	 * Local date.
	 *
	 * @param string $utc UTC datetime.
	 */
	private function local_date( string $utc ): string {
		$time = '' === $utc ? false : strtotime( $utc . ' UTC' );
		return false === $time ? '—' : (string) wp_date( (string) get_option( 'date_format' ), $time );
	}
}
