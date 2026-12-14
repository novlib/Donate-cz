<?php
/**
 * Campaign settings box, list columns, duplication and bulk status.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Campaigns\CampaignRepository;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Every state-changing action checks a nonce and the capability (spec 23.4).
 */
final class CampaignEditor {

	public const NONCE_FIELD       = 'dcz_campaign_nonce';
	public const FIELD             = 'dcz_campaign';
	public const DESCRIPTION_FIELD = 'dcz_campaign_description';
	public const DUPLICATE_ACTION  = 'dcz_duplicate_campaign';

	/**
	 * Constructor.
	 *
	 * @param CampaignRepository $campaigns Campaigns.
	 * @param ProgressService    $progress  Progress.
	 * @param AuditLog           $audit     Audit log.
	 * @param DonationStore|null $donations Donations (campaign list totals).
	 * @param Mode               $mode      Site mode: only its donations count.
	 */
	public function __construct(
		private CampaignRepository $campaigns,
		private ProgressService $progress,
		private AuditLog $audit,
		private ?DonationStore $donations = null,
		private Mode $mode = Mode::Live,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		$type = Campaign::POST_TYPE;
		add_action( 'add_meta_boxes_' . $type, array( $this, 'add_meta_box' ) );
		add_action( 'save_post_' . $type, array( $this, 'assign_form_id' ), 5, 2 );
		add_action( 'save_post_' . $type, array( $this, 'save' ), 10, 2 );
		add_filter( 'manage_' . $type . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . $type . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_action( 'admin_post_' . self::DUPLICATE_ACTION, array( $this, 'handle_duplicate' ) );
		add_filter( 'bulk_actions-edit-' . $type, array( self::class, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-' . $type, array( $this, 'handle_bulk_action' ), 10, 3 );
	}

	/**
	 * Adds the settings box.
	 */
	public function add_meta_box(): void {
		add_meta_box( 'dcz-campaign-settings', __( 'Campaign settings', 'donate-cz' ), array( $this, 'render_meta_box' ), Campaign::POST_TYPE, 'normal', 'high' );
	}

	/**
	 * Renders the settings box.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function render_meta_box( \WP_Post $post ): void {
		$s = $this->campaigns->settings( (int) $post->ID );
		wp_nonce_field( 'dcz_save_campaign_' . $post->ID, self::NONCE_FIELD );

		$crowns = static fn( int $halere ): string => (string) intdiv( $halere, 100 );
		$name   = static fn( string $key ): string => self::FIELD . '[' . $key . ']';
		$local  = static fn( string $utc ): string => '' === $utc ? '' : (string) get_date_from_gmt( $utc, 'Y-m-d\TH:i' );

		// Every campaign is a donation form with its own shortcode (OPEN-QUESTIONS 183).
		$form_id = $this->campaigns->ensure_form_id( (int) $post->ID );
		echo '<p><strong>' . esc_html__( 'Form shortcode', 'donate-cz' ) . '</strong><br>' . self::shortcode_field( 'dcz-form-shortcode', $form_id, __( 'Form shortcode', 'donate-cz' ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode_field() escapes.
		echo '<p class="description">' . esc_html__( 'Paste it into any page, post or page-builder module to show this form.', 'donate-cz' ) . ' '
			. esc_html__( 'Other shortcodes:', 'donate-cz' ) . ' <code>[donate_button id="' . (int) $post->ID . '"]</code> <code>[donate_progress id="' . (int) $post->ID . '"]</code></p>';
		echo '<table class="form-table" role="presentation"><tbody>';

		$this->row_description( (string) get_post_meta( (int) $post->ID, Campaign::DESCRIPTION_META, true ) );
		$this->row_accepting( (string) $s['status'] );
		$this->row_select( __( 'Type', 'donate-cz' ), $name( 'type' ), (string) $s['type'], self::type_labels() );
		$this->row_select(
			__( 'Goal', 'donate-cz' ),
			$name( 'goal_type' ),
			(string) $s['goal_type'],
			array(
				'amount'          => __( 'Amount (CZK)', 'donate-cz' ),
				'donations_count' => __( 'Number of donations', 'donate-cz' ),
				'none'            => __( 'No goal', 'donate-cz' ),
			)
		);
		$goal = 'amount' === $s['goal_type'] ? $crowns( (int) $s['goal_value'] ) : (string) (int) $s['goal_value'];
		$this->row_input( __( 'Goal value', 'donate-cz' ), $name( 'goal_value' ), $goal, 'number', __( 'CZK for an amount goal, a count for a donations goal.', 'donate-cz' ) );
		$this->row_input( __( 'Start', 'donate-cz' ), $name( 'start_at' ), $local( (string) $s['start_at'] ), 'datetime-local', __( 'Optional. Before this time the campaign does not accept donations.', 'donate-cz' ) );
		$this->row_input( __( 'End', 'donate-cz' ), $name( 'end_at' ), $local( (string) $s['end_at'] ), 'datetime-local', __( 'Optional. After this time the campaign ends automatically.', 'donate-cz' ) );
		$this->row_checks(
			__( 'Show', 'donate-cz' ),
			$s,
			array(
				'show_progress'    => __( 'Progress bar', 'donate-cz' ),
				'show_donor_count' => __( 'Number of donors', 'donate-cz' ),
				'show_days_left'   => __( 'Days left', 'donate-cz' ),
			)
		);

		$this->row_input( __( 'Suggested amounts (CZK)', 'donate-cz' ), $name( 'suggested_amounts' ), implode( ', ', array_map( $crowns, array_map( 'intval', (array) $s['suggested_amounts'] ) ) ), 'text', __( 'Comma separated, e.g. 200, 500, 1000.', 'donate-cz' ) );
		$this->row_input( __( 'Preselected amount (CZK)', 'donate-cz' ), $name( 'default_amount' ), $crowns( (int) $s['default_amount'] ), 'number' );
		$this->row_input( __( 'Minimum amount (CZK)', 'donate-cz' ), $name( 'min_amount' ), $crowns( (int) $s['min_amount'] ), 'number' );
		$this->row_input( __( 'Maximum amount (CZK)', 'donate-cz' ), $name( 'max_amount' ), $crowns( (int) $s['max_amount'] ), 'number' );
		$this->row_checks( __( 'Amount', 'donate-cz' ), $s, array( 'allow_custom_amount' => __( 'Allow a custom amount', 'donate-cz' ) ) );

		$this->row_select(
			__( 'Monthly donations', 'donate-cz' ),
			$name( 'recurring' ),
			(string) $s['recurring'],
			array(
				'none'           => __( 'One-time only', 'donate-cz' ),
				'optional'       => __( 'One-time or monthly', 'donate-cz' ),
				'forced_monthly' => __( 'Monthly only', 'donate-cz' ),
			)
		);
		$this->row_select(
			__( 'Default frequency', 'donate-cz' ),
			$name( 'default_frequency' ),
			(string) $s['default_frequency'],
			array(
				'once'    => __( 'One-time', 'donate-cz' ),
				'monthly' => __( 'Monthly', 'donate-cz' ),
			)
		);

		$this->row_checks(
			__( 'Form options', 'donate-cz' ),
			$s,
			array(
				'tax_receipt_enabled' => __( 'Offer a receipt for a tax deduction', 'donate-cz' ),
				'allow_anonymous'     => __( 'Allow anonymous donations', 'donate-cz' ),
				'allow_message'       => __( 'Allow a message', 'donate-cz' ),
				'allow_dedication'    => __( 'Allow a dedication (in honor / in memory of)', 'donate-cz' ),
			)
		);
		$this->row_input( __( 'Purpose on the receipt', 'donate-cz' ), $name( 'tax_receipt_purpose' ), (string) $s['tax_receipt_purpose'], 'text' );

		echo '<tr><th scope="row">' . esc_html__( 'Payment methods', 'donate-cz' ) . '</th><td><fieldset>';
		foreach ( PaymentMethod::ids() as $method ) {
			printf(
				'<label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label><br />',
				esc_attr( $name( 'methods_override' ) ),
				esc_attr( $method ),
				checked( in_array( $method, (array) $s['methods_override'], true ), true, false ),
				esc_html( PaymentMethod::label( $method ) )
			);
		}
		echo '<p class="description">' . esc_html__( 'Leave all unchecked to offer every active method.', 'donate-cz' ) . '</p></fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="dcz-thank-you-page">' . esc_html__( 'Thank-you page', 'donate-cz' ) . '</label></th><td>';
		wp_dropdown_pages(
			array(
				'name'              => esc_attr( $name( 'thank_you_page_id' ) ),
				'id'                => 'dcz-thank-you-page',
				'selected'          => (int) $s['thank_you_page_id'],
				'show_option_none'  => esc_html__( '— Default from the settings —', 'donate-cz' ),
				'option_none_value' => '0',
			)
		);
		echo '</td></tr>';
		$this->row_input( __( 'Thank-you message', 'donate-cz' ), $name( 'thank_you_message' ), (string) $s['thank_you_message'], 'text' );
		$this->row_input( __( 'Redirect after donation (URL)', 'donate-cz' ), $name( 'success_redirect_url' ), (string) $s['success_redirect_url'], 'url', __( 'Optional. Only addresses on this site (or hosts allowed by the allowed_redirect_hosts filter) are used.', 'donate-cz' ) );
		$this->row_input( __( 'Bank account for this campaign', 'donate-cz' ), $name( 'bank_account_override' ), (string) $s['bank_account_override'], 'text', __( 'Optional. Used for bank transfers instead of the default account.', 'donate-cz' ) );

		echo '</tbody></table>';
	}

	/**
	 * Gives a new campaign its form ID as soon as WordPress creates the post
	 * (the auto-draft of "Add New"), so the shortcode is shown before the
	 * first save. Not a user action: no nonce, nothing from the request.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function assign_form_id( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || Campaign::POST_TYPE !== $post->post_type ) {
			return;
		}
		$this->campaigns->ensure_form_id( $post_id );
	}

	/**
	 * Shortcode of a form ([donate_cz_form id="…"]).
	 *
	 * @param string $form_id Form ID.
	 */
	public static function shortcode( string $form_id ): string {
		return Campaign::valid_form_id( $form_id ) ? '[donate_cz_form id="' . $form_id . '"]' : '';
	}

	/**
	 * Read-only shortcode field with a Copy button (assets/js/admin.js).
	 *
	 * @param string $id      Field ID.
	 * @param string $form_id Form ID.
	 * @param string $label   Accessible name of the field.
	 */
	public static function shortcode_field( string $id, string $form_id, string $label ): string {
		$code = self::shortcode( $form_id );
		if ( '' === $code ) {
			return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'The form ID is assigned when the campaign is saved.', 'donate-cz' ) . '</span>';
		}
		return '<span class="dcz-shortcode"><input type="text" class="code dcz-shortcode__input" id="' . esc_attr( $id ) . '" value="' . esc_attr( $code ) . '" size="' . (int) strlen( $code ) . '" readonly aria-label="' . esc_attr( $label ) . '" onfocus="this.select()"> '
			. '<button type="button" class="button button-small" data-dcz-copy="' . esc_attr( $id ) . '" data-dcz-copied="' . esc_attr__( 'Copied', 'donate-cz' ) . '">' . esc_html__( 'Copy', 'donate-cz' ) . '</button></span>';
	}

	/**
	 * Description row: plain HTML, shown by [donate_campaign] and by the
	 * form with show_description.
	 *
	 * @param string $description Current description.
	 */
	private function row_description( string $description ): void {
		echo '<tr><th scope="row"><label for="dcz-description">' . esc_html__( 'Campaign description', 'donate-cz' ) . '</label></th><td>'
			. '<textarea id="dcz-description" name="' . esc_attr( self::DESCRIPTION_FIELD ) . '" rows="5" class="large-text">' . esc_textarea( $description ) . '</textarea>'
			. '<p class="description">' . esc_html__( 'The story of the campaign for campaign cards and pages. The donation form itself is built from the blocks in the editor above.', 'donate-cz' ) . '</p></td></tr>';
	}

	/**
	 * Saves the settings box.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public function save( int $post_id, \WP_Post $post ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || Campaign::POST_TYPE !== $post->post_type ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'dcz_save_campaign_' . $post_id ) ) {
			return;
		}
		if ( ! current_user_can( Capabilities::MANAGE_CAMPAIGNS ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// Sanitized field by field in from_form() and Campaign::sanitize().
		$raw = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$this->campaigns->save_settings( $post_id, self::from_form( (array) $raw, static fn( string $local ): string => (string) get_gmt_from_date( $local, 'Y-m-d H:i:s' ) ) );
		if ( isset( $_POST[ self::DESCRIPTION_FIELD ] ) && is_string( $_POST[ self::DESCRIPTION_FIELD ] ) ) {
			// The editor content holds the form; the description has its own field (OPEN-QUESTIONS 189).
			update_post_meta( $post_id, Campaign::DESCRIPTION_META, wp_slash( wp_kses_post( wp_unslash( $_POST[ self::DESCRIPTION_FIELD ] ) ) ) );
		}
		ProgressService::invalidate( $post_id );
		$this->audit->record( 'campaign.updated', 'campaign', (string) $post_id );
	}

	/**
	 * Converts the submitted box (crowns, local times) to settings (haléře, UTC).
	 *
	 * @param array<mixed>             $form   Submitted fields.
	 * @param \Closure(string): string $to_utc Converts a local datetime to UTC.
	 * @return array<string, mixed>
	 */
	public static function from_form( array $form, \Closure $to_utc ): array {
		$out = array();
		foreach ( $form as $key => $value ) {
			if ( is_string( $key ) && ( is_scalar( $value ) || is_array( $value ) ) ) {
				$out[ $key ] = $value;
			}
		}

		$to_halere = static function ( mixed $value ): mixed {
			if ( is_string( $value ) ) {
				$value = str_replace( array( ' ', "\u{00A0}" ), '', $value );
			}
			return is_scalar( $value ) && 1 === preg_match( '/^\d{1,10}$/D', (string) $value ) ? (int) $value * 100 : null;
		};
		foreach ( array( 'default_amount', 'min_amount', 'max_amount' ) as $key ) {
			if ( array_key_exists( $key, $out ) ) {
				$out[ $key ] = $to_halere( $out[ $key ] );
			}
		}
		if ( array_key_exists( 'goal_value', $out ) && 'amount' === ( $out['goal_type'] ?? 'amount' ) ) {
			$out['goal_value'] = $to_halere( $out['goal_value'] );
		}
		foreach ( array( 'start_at', 'end_at' ) as $key ) {
			$value       = isset( $out[ $key ] ) && is_string( $out[ $key ] ) ? trim( $out[ $key ] ) : '';
			$out[ $key ] = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/D', $value ) ? $to_utc( str_replace( 'T', ' ', $value ) . ( str_contains( $value, 'T' ) ? ':00' : ' 00:00:00' ) ) : '';
		}
		// The "Accepting donations" switch (a hidden 0 comes first, the box sends 1).
		if ( array_key_exists( 'accepting', $out ) ) {
			$stopped       = isset( $out['stopped_status'] ) && in_array( $out['stopped_status'], array( 'paused', 'completed', 'archived' ), true ) ? $out['stopped_status'] : 'paused';
			$out['status'] = '1' === (string) ( is_scalar( $out['accepting'] ) ? $out['accepting'] : '' ) ? 'active' : $stopped;
		}
		unset( $out['accepting'], $out['stopped_status'] );
		// Unchecked checkboxes are not submitted.
		foreach ( array( 'show_progress', 'show_donor_count', 'show_days_left', 'allow_custom_amount', 'tax_receipt_enabled', 'allow_anonymous', 'allow_message', 'allow_dedication' ) as $key ) {
			$out[ $key ] = ! empty( $out[ $key ] );
		}
		$out['methods_override'] = isset( $out['methods_override'] ) && is_array( $out['methods_override'] ) ? $out['methods_override'] : array();
		return $out;
	}

	/**
	 * List table columns.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( array $columns ): array {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['dcz_shortcode']   = __( 'Shortcode', 'donate-cz' );
				$out['dcz_status']      = __( 'Status', 'donate-cz' );
				$out['dcz_fundraising'] = __( 'Fundraising', 'donate-cz' );
				$out['dcz_raised']      = __( 'Raised', 'donate-cz' );
				$out['dcz_donations']   = __( 'Donations', 'donate-cz' );
			}
		}
		return $out;
	}

	/**
	 * Totals of the campaign list by the rule of the administration
	 * (TotalsScope, test donations while the site is in test mode). The
	 * public progress bar keeps its own rule (ProgressService).
	 *
	 * @param int $campaign_id Campaign ID.
	 * @return array{amount: int, count: int, test_count: int, first: string, last: string}|null
	 */
	private function totals( int $campaign_id ): ?array {
		return null === $this->donations ? null : $this->donations->totals( TotalsScope::for_mode( $this->mode ), $campaign_id );
	}

	/**
	 * Renders a custom column (quick statistics).
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post ID.
	 */
	public function render_column( string $column, int $post_id ): void {
		if ( 'dcz_shortcode' === $column ) {
			/* translators: %s: campaign title. */
			echo self::shortcode_field( 'dcz-shortcode-' . $post_id, $this->campaigns->form_id( $post_id ), sprintf( __( 'Shortcode of %s', 'donate-cz' ), (string) get_post( $post_id )?->post_title ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode_field() escapes.
			return;
		}
		if ( 'dcz_status' === $column ) {
			// The post status is the one source of truth (published, draft, trash ...).
			echo esc_html( self::post_status_label( (string) get_post_status( $post_id ) ) );
			return;
		}
		$campaign = $this->campaigns->find( $post_id );
		if ( null === $campaign ) {
			return;
		}
		$now = time();
		switch ( $column ) {
			case 'dcz_fundraising':
				if ( ! $campaign->published ) {
					echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Only a published campaign accepts donations.', 'donate-cz' ) . '</span>';
					break;
				}
				$status = $campaign->effective_status( $now );
				echo esc_html( self::status_labels()[ $status ] ?? __( 'Not started yet', 'donate-cz' ) );
				break;
			case 'dcz_raised':
				$p      = $this->progress->progress( $campaign, $now );
				$totals = $this->totals( $post_id );
				$raised = null === $totals ? $p['raised'] : $totals['amount'];
				echo esc_html( Money::of( $raised )->format() );
				if ( 'amount' === $p['goal_type'] && $p['goal'] > 0 ) {
					/* translators: 1: goal amount, 2: percentage. */
					echo '<br /><span class="description">' . esc_html( sprintf( __( 'of %1$s (%2$d %%)', 'donate-cz' ), $p['goal_formatted'], (int) min( 100, floor( $raised * 100 / $p['goal'] ) ) ) ) . '</span>';
				}
				if ( null !== $totals && $totals['test_count'] > 0 ) {
					echo '<br /><span class="dcz-badge">' . esc_html_x( 'Test', 'badge of a test donation', 'donate-cz' ) . '</span> <span class="description">' . esc_html(
						sprintf(
							/* translators: %d: number of test donations. */
							_n( 'includes %d test donation', 'includes %d test donations', $totals['test_count'], 'donate-cz' ),
							$totals['test_count']
						)
					) . '</span>';
				}
				break;
			case 'dcz_donations':
				$totals = $this->totals( $post_id );
				echo null === $totals ? (int) $this->progress->progress( $campaign, $now )['donations'] : (int) $totals['count'];
				break;
		}
	}

	/**
	 * "Duplicate" row action.
	 *
	 * @param array<string, string> $actions Actions.
	 * @param \WP_Post              $post    Post.
	 * @return array<string, string>
	 */
	public static function row_actions( array $actions, \WP_Post $post ): array {
		if ( Campaign::POST_TYPE !== $post->post_type || ! current_user_can( Capabilities::MANAGE_CAMPAIGNS ) ) {
			return $actions;
		}
		$url                      = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DUPLICATE_ACTION . '&post=' . (int) $post->ID ), self::DUPLICATE_ACTION . '_' . $post->ID );
		$actions['dcz_duplicate'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Duplicate', 'donate-cz' ) . '</a>';
		return $actions;
	}

	/**
	 * Duplicates a campaign as a draft (nonce + capability).
	 */
	public function handle_duplicate(): void {
		$post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified right below.
		check_admin_referer( self::DUPLICATE_ACTION . '_' . $post_id );
		if ( ! current_user_can( Capabilities::MANAGE_CAMPAIGNS ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || Campaign::POST_TYPE !== $post->post_type ) {
			wp_die( esc_html__( 'The campaign does not exist.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}

		$new_id = wp_insert_post(
			array(
				'post_type'    => Campaign::POST_TYPE,
				'post_status'  => 'draft',
				/* translators: %s: campaign title. */
				'post_title'   => sprintf( __( '%s (copy)', 'donate-cz' ), $post->post_title ),
				'post_content' => $post->post_content,
				'post_excerpt' => $post->post_excerpt,
			),
			true
		);
		if ( is_wp_error( $new_id ) ) {
			wp_die( esc_html__( 'The campaign could not be duplicated.', 'donate-cz' ) );
		}
		// The copy is a draft post (not live); its fundraising settings are kept.
		$this->campaigns->save_settings( (int) $new_id, $this->campaigns->settings( $post_id ) );
		$this->campaigns->ensure_form_id( (int) $new_id ); // A new form ID, never the original's.
		$description = (string) get_post_meta( $post_id, Campaign::DESCRIPTION_META, true );
		if ( '' !== $description ) {
			update_post_meta( (int) $new_id, Campaign::DESCRIPTION_META, wp_slash( $description ) );
		}
		$thumbnail = get_post_thumbnail_id( $post_id );
		if ( $thumbnail ) {
			set_post_thumbnail( (int) $new_id, (int) $thumbnail );
		}
		$this->audit->record( 'campaign.duplicated', 'campaign', (string) $new_id, array( 'source' => $post_id ) );

		wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . (int) $new_id ) );
		exit;
	}

	/**
	 * Bulk status actions.
	 *
	 * @param array<string, string> $actions Actions.
	 * @return array<string, string>
	 */
	public static function bulk_actions( array $actions ): array {
		foreach ( array( 'active', 'paused', 'completed', 'archived' ) as $status ) {
			/* translators: %s: fundraising state, e.g. "Paused". */
			$actions[ 'dcz_status_' . $status ] = sprintf( __( 'Fundraising: %s', 'donate-cz' ), self::status_labels()[ $status ] );
		}
		return $actions;
	}

	/**
	 * Applies a bulk status change. WordPress verifies the bulk-posts nonce
	 * before this filter runs; the capability is checked per campaign.
	 *
	 * @param string    $redirect Redirect URL.
	 * @param string    $action   Action.
	 * @param list<int> $post_ids Selected posts.
	 */
	public function handle_bulk_action( string $redirect, string $action, array $post_ids ): string {
		if ( ! str_starts_with( $action, 'dcz_status_' ) ) {
			return $redirect;
		}
		$status = substr( $action, strlen( 'dcz_status_' ) );
		if ( ! in_array( $status, Campaign::STATUSES, true ) || ! current_user_can( Capabilities::MANAGE_CAMPAIGNS ) ) {
			return $redirect;
		}
		$done = 0;
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( ! current_user_can( 'edit_post', $post_id ) || null === $this->campaigns->find( $post_id ) ) {
				continue;
			}
			$settings           = $this->campaigns->settings( $post_id );
			$settings['status'] = $status;
			$this->campaigns->save_settings( $post_id, $settings );
			++$done;
		}
		if ( $done > 0 ) {
			$this->audit->record(
				'campaign.bulk_status',
				'campaign',
				'',
				array(
					'status' => $status,
					'count'  => $done,
				)
			);
		}
		return add_query_arg( 'dcz_updated', (string) $done, $redirect );
	}

	/**
	 * Campaign type labels.
	 *
	 * @return array<string, string>
	 */
	public static function type_labels(): array {
		return array(
			'general'   => __( 'General', 'donate-cz' ),
			'emergency' => __( 'Emergency appeal', 'donate-cz' ),
			'annual'    => __( 'Annual appeal', 'donate-cz' ),
			'tribute'   => __( 'Tribute', 'donate-cz' ),
			'community' => __( 'Community', 'donate-cz' ),
		);
	}

	/**
	 * Fundraising state labels (Campaign::STATUSES, separate from the post status).
	 *
	 * @return array<string, string>
	 */
	public static function status_labels(): array {
		return array(
			'active'    => __( 'Accepting donations', 'donate-cz' ),
			'paused'    => __( 'Paused', 'donate-cz' ),
			'completed' => __( 'Ended', 'donate-cz' ),
			'archived'  => __( 'Archived', 'donate-cz' ),
		);
	}

	/**
	 * Label of a post status as WordPress names it (Published, Draft, Trash ...).
	 *
	 * @param string $status Post status.
	 */
	public static function post_status_label( string $status ): string {
		$object = '' === $status ? null : get_post_status_object( $status );
		return null !== $object && is_string( $object->label ) && '' !== $object->label ? $object->label : $status;
	}

	/**
	 * Select row.
	 *
	 * @param string                $label   Label.
	 * @param string                $name    Field name.
	 * @param string                $current Current value.
	 * @param array<string, string> $choices Choices.
	 * @param string                $help    Help text.
	 */
	private function row_select( string $label, string $name, string $current, array $choices, string $help = '' ): void {
		$id = sanitize_html_class( str_replace( array( '[', ']' ), '-', $name ) );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( '' !== $help ? ' aria-describedby="' . esc_attr( $id ) . '-help"' : '' ) . '>';
		foreach ( $choices as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $current, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select>';
		if ( '' !== $help ) {
			echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * "Accepting donations" switch, set here and not tied to the Publish
	 * box: a campaign accepts donations when it is published AND the switch
	 * is on (owner decision 13. 12. 2026). When it is off, the select says
	 * why (paused, ended, archived).
	 *
	 * @param string $status Stored fundraising state.
	 */
	private function row_accepting( string $status ): void {
		$name    = self::FIELD . '[accepting]';
		$stopped = 'active' === $status ? 'paused' : $status;
		$choices = array_diff_key( self::status_labels(), array( 'active' => '' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Accepting donations', 'donate-cz' ) . '</th><td>';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0">';
		echo '<label class="dcz-switch"><input type="checkbox" id="dcz-campaign-accepting" name="' . esc_attr( $name ) . '" value="1" role="switch" aria-describedby="dcz-campaign-accepting-help" ' . checked( 'active', $status, false ) . '> ' . esc_html__( 'The form accepts donations', 'donate-cz' ) . '</label>';
		echo '<p class="description" id="dcz-campaign-accepting-help">' . esc_html__( 'Donations are accepted only when the campaign is published and this switch is on. Publishing is set in the Publish box; this switch does not change it.', 'donate-cz' ) . '</p>';
		echo '<p><label for="dcz-campaign-stopped">' . esc_html__( 'When switched off, show the campaign as', 'donate-cz' ) . '</label> <select id="dcz-campaign-stopped" name="' . esc_attr( self::FIELD . '[stopped_status]' ) . '">';
		foreach ( $choices as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $stopped, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p></td></tr>';
	}

	/**
	 * Input row.
	 *
	 * @param string $label       Label.
	 * @param string $name        Field name.
	 * @param string $value       Value.
	 * @param string $type        Input type.
	 * @param string $description Help text.
	 */
	private function row_input( string $label, string $name, string $value, string $type, string $description = '' ): void {
		$id = sanitize_html_class( str_replace( array( '[', ']' ), '-', $name ) );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" class="' . ( 'number' === $type ? 'small-text' : 'regular-text' ) . '"' . ( 'number' === $type ? ' min="0" step="1"' : '' ) . ' />';
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Checkbox group row.
	 *
	 * @param string                $label    Label.
	 * @param array<string, mixed>  $settings Settings.
	 * @param array<string, string> $boxes    Keys and labels.
	 */
	private function row_checks( string $label, array $settings, array $boxes ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><fieldset>';
		foreach ( $boxes as $key => $text ) {
			echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '" value="1" ' . checked( ! empty( $settings[ $key ] ), true, false ) . ' /> ' . esc_html( $text ) . '</label><br />';
		}
		echo '</fieldset></td></tr>';
	}
}
