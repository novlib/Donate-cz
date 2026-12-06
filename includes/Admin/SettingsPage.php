<?php
/**
 * Settings screens (General and Receipts) and the settings tabs shared with
 * the Payments and Security screens.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\MethodRouting;

defined( 'ABSPATH' ) || exit;

/**
 * The settings are grouped into branches (OPEN-QUESTIONS 148) and tabs
 * (OPEN-QUESTIONS 158). General and Receipts save through options.php,
 * which checks the nonce; the capability is dcz_manage_settings instead of
 * manage_options. Payments and Security save through their own admin-post
 * forms together with the gateway keys and the card protection
 * (save_branch()). Every save changes only the keys of its branch, so one
 * screen never resets another.
 */
final class SettingsPage {

	public const GROUP = 'dcz_settings_group';

	public const RECEIPTS_SLUG = 'donate-cz-receipt-settings';

	public const GENERAL  = 'general';
	public const PAYMENTS = 'payments';
	public const RECEIPTS = 'receipts';
	public const SECURITY = 'security';

	/**
	 * Constructor.
	 *
	 * @param Settings                    $settings Settings.
	 * @param MethodRouting               $routing  Payment method routing.
	 * @param \Closure(): GatewayRegistry $gateways Gateways (built lazily).
	 */
	public function __construct( private Settings $settings, private MethodRouting $routing, private \Closure $gateways ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( self::class, 'capability' ) );
	}

	/**
	 * Capability required to save the group.
	 */
	public static function capability(): string {
		return Capabilities::MANAGE_SETTINGS;
	}

	/**
	 * Registers the option. A checkbox is sent as a hidden 0 followed by the
	 * box, so a switched-off box is saved and keys of other screens are kept.
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => fn( $input ): array => $this->settings->sanitize( $input ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Tabs of a branch with their fields (setting key => label).
	 *
	 * @param string $branch Branch.
	 * @return array<string, array{label: string, fields: array<string, string>, methods?: bool}>
	 */
	public function tabs( string $branch ): array {
		return match ( $branch ) {
			self::GENERAL  => array(
				'organization' => array(
					'label'  => __( 'Organization', 'donate-cz' ),
					'fields' => array(
						'mode'                 => __( 'Payment mode', 'donate-cz' ),
						'organization_name'    => __( 'Organization name', 'donate-cz' ),
						'organization_ico'     => __( 'Company ID (IČO)', 'donate-cz' ),
						'organization_address' => __( 'Registered address', 'donate-cz' ),
						'contact_email'        => __( 'Contact e-mail', 'donate-cz' ),
						'default_campaign'     => __( 'Default campaign', 'donate-cz' ),
						'thank_you_page'       => __( 'Thank-you page', 'donate-cz' ),
						'portal_page'          => __( 'Donor portal page (with [donate_portal])', 'donate-cz' ),
						'privacy_page'         => __( 'Privacy policy page', 'donate-cz' ),
						'terms_page'           => __( 'Terms page', 'donate-cz' ),
					),
				),
				'form'         => array(
					'label'  => __( 'Form', 'donate-cz' ),
					'fields' => array(
						'form_layout'       => __( 'Layout', 'donate-cz' ),
						'consent_text'      => __( 'Consent text', 'donate-cz' ),
						'consent_version'   => __( 'Consent text version', 'donate-cz' ),
						'marketing_consent' => __( 'Offer a marketing consent', 'donate-cz' ),
						'marketing_text'    => __( 'Marketing consent text', 'donate-cz' ),
					),
				),
				'advanced'     => array(
					'label'  => __( 'Advanced', 'donate-cz' ),
					'fields' => array(
						'debug'                  => __( 'Debug logging', 'donate-cz' ),
						'load_assets_everywhere' => __( 'Load scripts and styles on all pages', 'donate-cz' ),
						'dashboard_widget'       => __( 'Widget on the WordPress dashboard', 'donate-cz' ),
						'updater_enabled'        => __( 'Updates from GitHub (verified signature)', 'donate-cz' ),
						'updater_beta'           => __( 'Offer test versions (beta channel)', 'donate-cz' ),
					),
				),
			),
			self::PAYMENTS => array(
				'methods' => array(
					'label'   => __( 'Payment methods', 'donate-cz' ),
					'methods' => true,
					'fields'  => array(
						'pending_check_minutes' => __( 'Check pending payments every (minutes)', 'donate-cz' ),
						'abandon_after_hours'   => __( 'Mark unpaid donations as abandoned after (hours)', 'donate-cz' ),
					),
				),
				'monthly' => array(
					'label'  => __( 'Monthly donations', 'donate-cz' ),
					'fields' => array(
						'renewal_max_attempts'  => __( 'Payment attempts before cancelling', 'donate-cz' ),
						'renewal_retry_days'    => __( 'Days between attempts', 'donate-cz' ),
						'paypal_price_override' => __( 'PayPal: price each monthly donation without a plan per amount', 'donate-cz' ),
						'csob_recurring'        => __( 'ČSOB: monthly donations (OneClick)', 'donate-cz' ),
						'reminder_days_before'  => __( 'Reminder: days before the payment date', 'donate-cz' ),
						'reminder_missed_limit' => __( 'Reminder: unpaid months before ending', 'donate-cz' ),
					),
				),
				'bank'    => array(
					'label'  => __( 'Bank transfer and matching', 'donate-cz' ),
					'fields' => array(
						'bank_account'           => __( 'Account number', 'donate-cz' ),
						'bank_name'              => __( 'Bank', 'donate-cz' ),
						'transfer_message'       => __( 'Message for the recipient', 'donate-cz' ),
						'variable_symbol_length' => __( 'Variable symbol length (digits)', 'donate-cz' ),
						'transfer_reminder_days' => __( 'Remind an unpaid transfer after (days)', 'donate-cz' ),
						'transfer_abandon_days'  => __( 'Mark an unpaid transfer as abandoned after (days)', 'donate-cz' ),
						'bank_fetch_interval'    => __( 'Download bank movements every (minutes)', 'donate-cz' ),
					),
				),
			),
			self::RECEIPTS => array(
				'receipts' => array(
					'label'  => __( 'Donation receipts', 'donate-cz' ),
					'fields' => array(
						'receipts_eligible'       => __( 'The recipient is eligible for the tax deduction', 'donate-cz' ),
						'receipts_auto_send'      => __( 'Send receipts automatically', 'donate-cz' ),
						'receipt_number_format'   => __( 'Number format', 'donate-cz' ),
						'receipt_title'           => __( 'Title', 'donate-cz' ),
						'receipt_purpose'         => __( 'Default purpose', 'donate-cz' ),
						'receipt_intro'           => __( 'Text above the details', 'donate-cz' ),
						'receipt_footer'          => __( 'Text below the details', 'donate-cz' ),
						'receipt_place'           => __( 'Place of issue', 'donate-cz' ),
						'receipt_signatory'       => __( 'Signed by', 'donate-cz' ),
						'receipt_signature_image' => __( 'Stamp or signature image (attachment ID)', 'donate-cz' ),
						'receipt_annual_day'      => __( 'Annual receipts from', 'donate-cz' ),
						'receipt_birth_date'      => __( 'Ask for the date of birth', 'donate-cz' ),
						'ares_lookup'             => __( 'Fill in company details from ARES', 'donate-cz' ),
						'receipt_form_info'       => __( 'Information for donors in the form', 'donate-cz' ),
					),
				),
			),
			self::SECURITY => array(
				'abuse'   => array(
					'label'  => __( 'Protection against abuse', 'donate-cz' ),
					'fields' => array(
						'card_min_amount'      => __( 'Minimum card payment (CZK)', 'donate-cz' ),
						'rate_limit_ip'        => __( 'Attempts per IP address in 10 minutes', 'donate-cz' ),
						'rate_limit_email'     => __( 'Attempts per e-mail in 10 minutes', 'donate-cz' ),
						'rate_limit_global'    => __( 'Attempts on the whole site per hour', 'donate-cz' ),
						'honeypot_min_seconds' => __( 'Minimum time to fill in the form (seconds)', 'donate-cz' ),
						'trusted_ip_header'    => __( 'Trusted IP header', 'donate-cz' ),
					),
				),
				'privacy' => array(
					'label'  => __( 'Privacy and data', 'donate-cz' ),
					'fields' => array(
						'log_retention_days'       => __( 'Keep the operational log (days)', 'donate-cz' ),
						'audit_retention_days'     => __( 'Keep the audit log (days)', 'donate-cz' ),
						'bank_retention_days'      => __( 'Keep payer details of bank movements (days)', 'donate-cz' ),
						'receipt_retention_years'  => __( 'Archive donation receipts (years)', 'donate-cz' ),
						'donor_retention_enabled'  => __( 'Anonymize inactive donors', 'donate-cz' ),
						'donor_retention_years'    => __( 'Anonymize after (years without a donation)', 'donate-cz' ),
						'delete_data_on_uninstall' => __( 'Delete all data on uninstall', 'donate-cz' ),
					),
				),
			),
			default        => array(),
		};
	}

	/**
	 * Setting keys of a branch.
	 *
	 * @param string $branch Branch.
	 * @return list<string>
	 */
	public function keys( string $branch ): array {
		$keys = array();
		foreach ( $this->tabs( $branch ) as $tab ) {
			$keys = array_merge( $keys, array_keys( $tab['fields'] ) );
		}
		return $keys;
	}

	/**
	 * Saves the submitted values of one branch only (Payments and Security
	 * screens; options.php saves General and Receipts). The caller checks
	 * the nonce and the capability.
	 *
	 * @param string               $branch Branch.
	 * @param array<string, mixed> $post   Unslashed POST data.
	 */
	public function save_branch( string $branch, array $post ): void {
		$input = is_array( $post[ Settings::OPTION ] ?? null ) ? $post[ Settings::OPTION ] : array();
		$input = array_intersect_key( $input, array_flip( $this->keys( $branch ) ) );
		if ( array() !== $input ) {
			$this->settings->update( $input );
		}
		if ( self::PAYMENTS === $branch && is_array( $post[ MethodRouting::OPTION ] ?? null ) ) {
			$this->routing->save( self::methods_from_form( $post[ MethodRouting::OPTION ] ) );
		}
	}

	/**
	 * Renders one tab: the method table (Payments) and its fields.
	 *
	 * @param string $branch Branch.
	 * @param string $tab    Tab key.
	 */
	public function render_tab( string $branch, string $tab ): void {
		$definition = $this->tabs( $branch )[ $tab ] ?? null;
		if ( null === $definition ) {
			return;
		}
		if ( ! empty( $definition['methods'] ) ) {
			$this->render_methods();
		}
		echo '<table class="form-table" role="presentation"><tbody>';
		foreach ( $definition['fields'] as $key => $label ) {
			echo '<tr><th scope="row"><label for="' . esc_attr( 'dcz_' . $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			$this->render_field( array( 'key' => $key ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Renders all tabs of a branch as panels (the caller opens and closes
	 * the tabs, so other screens can add their own panels).
	 *
	 * @param string $branch Branch.
	 */
	public function render_panels( string $branch ): void {
		foreach ( $this->tabs( $branch ) as $key => $tab ) {
			Tabs::panel( $key, $tab['label'] );
			$this->render_tab( $branch, $key );
			Tabs::end_panel();
		}
	}

	/**
	 * Tab list entries of a branch.
	 *
	 * @param string $branch Branch.
	 * @return array<string, array{label: string}>
	 */
	public function tab_labels( string $branch ): array {
		return array_map( static fn( array $tab ): array => array( 'label' => $tab['label'] ), $this->tabs( $branch ) );
	}


	/**
	 * Converts the method table (percent, CZK) to the stored format (basis points, haléře).
	 *
	 * @param mixed $input Submitted table.
	 * @return array<string, array<string, mixed>>
	 */
	public static function methods_from_form( mixed $input ): array {
		$out = array();
		foreach ( is_array( $input ) ? $input : array() as $method => $row ) {
			if ( ! is_string( $method ) || ! is_array( $row ) ) {
				continue;
			}
			$decimal = static function ( mixed $value, int $factor ): ?int {
				$value = is_scalar( $value ) ? str_replace( array( ' ', ',' ), array( '', '.' ), (string) $value ) : '';
				return 1 === preg_match( '/^\d{1,7}(\.\d{1,2})?$/D', $value ) ? (int) round( (float) $value * $factor ) : null;
			};
			if ( array_key_exists( 'fee_percent', $row ) ) {
				$row['fee_bp'] = $decimal( $row['fee_percent'], 100 ) ?? 0;
			}
			if ( array_key_exists( 'fee_fixed_czk', $row ) ) {
				$row['fee_fixed'] = $decimal( $row['fee_fixed_czk'], 100 ) ?? 0;
			}
			unset( $row['fee_percent'], $row['fee_fixed_czk'] );
			$out[ $method ] = $row;
		}
		return $out;
	}

	/**
	 * Renders the payment method routing table (spec 4).
	 */
	public function render_methods(): void {
		$gateways = ( $this->gateways )()->all();
		$name     = static fn( string $method, string $key ): string => MethodRouting::OPTION . '[' . $method . '][' . $key . ']';

		echo '<p>' . esc_html__( 'Donors choose a payment method, not a gateway. Choose which gateway serves each method.', 'donate-cz' ) . '</p>';
		if ( array() === $gateways ) {
			echo '<p><strong>' . esc_html__( 'No payment gateway is available yet. Gateways are configured from the next version on.', 'donate-cz' ) . '</strong></p>';
		}
		echo '<table class="widefat striped dcz-methods-table"><thead><tr>';
		foreach ( array( __( 'Method', 'donate-cz' ), __( 'Enabled', 'donate-cz' ), __( 'Gateway', 'donate-cz' ), __( 'Label', 'donate-cz' ), __( 'Order', 'donate-cz' ), __( 'Min. (CZK)', 'donate-cz' ), __( 'Max. (CZK)', 'donate-cz' ), __( 'Monthly', 'donate-cz' ), __( 'Fee %', 'donate-cz' ), __( 'Fixed fee (CZK)', 'donate-cz' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $this->routing->all() as $method => $row ) {
			echo '<tr><th scope="row">' . esc_html( PaymentMethod::label( $method ) ) . '</th>';
			printf( '<td><input type="hidden" name="%1$s" value="0" /><input type="checkbox" name="%1$s" value="1" aria-label="%2$s" %3$s /></td>', esc_attr( $name( $method, 'enabled' ) ), esc_attr__( 'Enabled', 'donate-cz' ), checked( (bool) $row['enabled'], true, false ) );
			echo '<td><select name="' . esc_attr( $name( $method, 'gateway' ) ) . '" aria-label="' . esc_attr__( 'Gateway', 'donate-cz' ) . '"><option value="">' . esc_html__( 'Automatic', 'donate-cz' ) . '</option>';
			foreach ( $gateways as $gateway ) {
				if ( in_array( $method, $gateway->methods(), true ) ) {
					echo '<option value="' . esc_attr( $gateway->id() ) . '" ' . selected( (string) $row['gateway'], $gateway->id(), false ) . '>' . esc_html( $gateway->label() ) . '</option>';
				}
			}
			echo '</select></td>';
			printf( '<td><input type="text" name="%1$s" value="%2$s" class="regular-text" maxlength="80" placeholder="%3$s" aria-label="%4$s" /></td>', esc_attr( $name( $method, 'label' ) ), esc_attr( (string) $row['label'] ), esc_attr( PaymentMethod::label( $method ) ), esc_attr__( 'Label', 'donate-cz' ) );
			printf( '<td><input type="number" name="%1$s" value="%2$d" min="0" max="99" class="small-text" aria-label="%3$s" /></td>', esc_attr( $name( $method, 'order' ) ), (int) $row['order'], esc_attr__( 'Order', 'donate-cz' ) );
			printf( '<td><input type="number" name="%1$s" value="%2$d" min="0" class="small-text" aria-label="%3$s" /></td>', esc_attr( $name( $method, 'min' ) ), (int) $row['min'], esc_attr__( 'Min. (CZK)', 'donate-cz' ) );
			printf( '<td><input type="number" name="%1$s" value="%2$d" min="0" class="small-text" aria-label="%3$s" /></td>', esc_attr( $name( $method, 'max' ) ), (int) $row['max'], esc_attr__( 'Max. (CZK)', 'donate-cz' ) );
			printf( '<td><input type="hidden" name="%1$s" value="0" /><input type="checkbox" name="%1$s" value="1" aria-label="%2$s" %3$s /></td>', esc_attr( $name( $method, 'monthly' ) ), esc_attr__( 'Monthly', 'donate-cz' ), checked( (bool) $row['monthly'], true, false ) );
			printf( '<td><input type="text" inputmode="decimal" name="%1$s" value="%2$s" class="small-text" aria-label="%3$s" /></td>', esc_attr( $name( $method, 'fee_percent' ) ), esc_attr( rtrim( rtrim( number_format( (int) $row['fee_bp'] / 100, 2, '.', '' ), '0' ), '.' ) ), esc_attr__( 'Fee %', 'donate-cz' ) );
			printf( '<td><input type="text" inputmode="decimal" name="%1$s" value="%2$s" class="small-text" aria-label="%3$s" /></td>', esc_attr( $name( $method, 'fee_fixed_czk' ) ), esc_attr( rtrim( rtrim( number_format( (int) $row['fee_fixed'] / 100, 2, '.', '' ), '0' ), '.' ) ), esc_attr__( 'Fixed fee (CZK)', 'donate-cz' ) );
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Fees are used only when the donor chooses to cover them. Min. and max. 0 mean no extra limit.', 'donate-cz' ) . '</p>';
	}


	/**
	 * Renders one field.
	 *
	 * @param array{key: string} $args Field arguments.
	 */
	public function render_field( array $args ): void {
		$key    = $args['key'];
		$field  = Settings::schema()[ $key ];
		$value  = $this->settings->get( $key );
		$id     = 'dcz_' . $key;
		$name   = Settings::OPTION . '[' . $key . ']';
		$string = is_scalar( $value ) ? (string) $value : '';

		switch ( $field['type'] ) {
			case 'bool':
				printf(
					'<input type="hidden" name="%2$s" value="0" /><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s />',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( (bool) $value, true, false )
				);
				break;

			case 'enum':
				printf( '<select id="%1$s" name="%2$s">', esc_attr( $id ), esc_attr( $name ) );
				foreach ( $field['choices'] ?? array() as $choice ) {
					printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $choice ), selected( $string, $choice, false ), esc_html( self::choice_label( $key, $choice ) ) );
				}
				echo '</select>';
				break;

			case 'page':
				if ( 'default_campaign' === $key ) {
					$campaigns = get_posts(
						array(
							'post_type'      => Campaign::POST_TYPE,
							'post_status'    => array( 'publish', 'draft', 'private' ),
							'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded admin dropdown.
							'orderby'        => 'title',
							'order'          => 'ASC',
						)
					);
					printf( '<select id="%1$s" name="%2$s"><option value="0">%3$s</option>', esc_attr( $id ), esc_attr( $name ), esc_html__( '— None —', 'donate-cz' ) );
					foreach ( $campaigns as $campaign ) {
						printf( '<option value="%1$d" %2$s>%3$s</option>', (int) $campaign->ID, selected( (int) $value, (int) $campaign->ID, false ), esc_html( get_the_title( $campaign ) ) );
					}
					echo '</select>';
					break;
				}
				wp_dropdown_pages(
					array(
						'name'              => esc_attr( $name ),
						'id'                => esc_attr( $id ),
						'selected'          => (int) $value,
						'show_option_none'  => esc_html__( '— None —', 'donate-cz' ),
						'option_none_value' => '0',
					)
				);
				break;

			case 'text':
				printf( '<textarea id="%1$s" name="%2$s" rows="3" class="large-text">%3$s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( $string ) );
				break;

			case 'int':
				printf(
					'<input type="number" id="%1$s" name="%2$s" value="%3$s" min="%4$d" max="%5$d" class="small-text" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $string ),
					(int) ( $field['min'] ?? 0 ),
					(int) ( $field['max'] ?? PHP_INT_MAX )
				);
				break;

			default:
				printf(
					'<input type="%1$s" id="%2$s" name="%3$s" value="%4$s" class="regular-text" %5$s />',
					'email' === $field['type'] ? 'email' : 'text',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $string ),
					'ico' === $field['type'] ? 'inputmode="numeric" pattern="[0-9]{8}" maxlength="8"' : ''
				);
		}

		$description = self::description( $key );
		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
	}

	/**
	 * Label of an enum choice.
	 *
	 * @param string $key    Setting key.
	 * @param string $choice Choice.
	 */
	private static function choice_label( string $key, string $choice ): string {
		return match ( $key . ':' . $choice ) {
			'mode:live'               => __( 'Live', 'donate-cz' ),
			'mode:test'               => __( 'Test', 'donate-cz' ),
			'form_layout:stepper'     => __( 'Multi-step', 'donate-cz' ),
			'form_layout:single'      => __( 'Single step', 'donate-cz' ),
			'trusted_ip_header:off'   => __( 'Off (REMOTE_ADDR only)', 'donate-cz' ),
			'trusted_ip_header:cf'    => __( 'Cloudflare (CF-Connecting-IP)', 'donate-cz' ),
			'trusted_ip_header:xff'   => __( 'Reverse proxy (X-Forwarded-For)', 'donate-cz' ),
			default                   => $choice,
		};
	}

	/**
	 * Help text under a field.
	 *
	 * @param string $key Setting key.
	 */
	private static function description( string $key ): string {
		return match ( $key ) {
			'mode'                     => __( 'In test mode, gateways use their sandbox credentials and no real money is charged.', 'donate-cz' ),
			'delete_data_on_uninstall' => __( 'Warning: donations are accounting records. When checked, deleting the plugin permanently removes all donations, donors, receipts and settings.', 'donate-cz' ),
			'debug'                    => __( 'Logs more detail. Secrets and card data are never logged.', 'donate-cz' ),
			'card_min_amount'          => __( 'Card testing bots use small amounts. Lower this value only if you understand the risk (default 100 CZK).', 'donate-cz' ),
			'trusted_ip_header'        => __( 'Choose a header only if every request passes through that proxy. Otherwise visitors can fake their IP address and bypass the limits.', 'donate-cz' ),
			'honeypot_min_seconds'     => __( 'Faster submissions are treated as bots.', 'donate-cz' ),
			'renewal_max_attempts'     => __( 'For monthly payments the plugin charges itself (GoPay) and for new PayPal plans. After this many failed payments in a row the monthly donation is cancelled. Stripe retries according to its own settings (Smart Retries).', 'donate-cz' ),
			'csob_recurring'           => __( 'Keep off until verified in the ČSOB test environment: the order of the signed fields of oneclick/init is not shown by an example in the ČSOB documentation. When off, ČSOB offers one-time donations only.', 'donate-cz' ),
			'reminder_days_before'     => __( 'For payment methods without automatic monthly payments (Pays, GP webpay, Fio) the donor gets an e-mail with a payment link before each payment date.', 'donate-cz' ),
			'reminder_missed_limit'    => __( 'After this many unpaid months in a row the monthly donation ends and the donor is informed.', 'donate-cz' ),
			'pending_check_minutes'    => __( 'The plugin asks the gateway about payments that have no result yet (between 5 minutes and 48 hours old).', 'donate-cz' ),
			'abandon_after_hours'      => __( 'Unpaid donations are then marked as abandoned; the donor gets no e-mail. A payment that arrives later is still recorded.', 'donate-cz' ),
			'paypal_price_override'    => __( 'Experimental, keep off until verified in the PayPal sandbox: PayPal does not document whether the price override applies only to the new subscription. When off, the plugin creates one PayPal plan per amount.', 'donate-cz' ),
			'renewal_retry_days'       => __( 'For monthly payments the plugin charges itself (GoPay). The donor gets an e-mail after every failed payment.', 'donate-cz' ),
			'load_assets_everywhere'   => __( 'Turn on when a page builder loads forms in popups or by AJAX and they appear unstyled.', 'donate-cz' ),
			'consent_text'             => __( 'Leave empty for the default text. Links to the privacy policy and terms pages are added automatically.', 'donate-cz' ),
			'bank_account'             => __( 'Czech account (prefix-number/bank code) or IBAN. The IBAN and the QR payment are derived from it. An invalid number is not saved.', 'donate-cz' ),
			'transfer_message'         => __( 'Shown in the donor\'s bank, at most 60 characters. Placeholders: {campaign}, {vs}. Empty: the campaign name.', 'donate-cz' ),
			'variable_symbol_length'   => __( 'Each transfer gets its own random variable symbol; a monthly donation keeps one for its standing order. Shorter symbols are easier to type but run out sooner.', 'donate-cz' ),
			'transfer_reminder_days'   => __( 'The donor gets one e-mail with the payment details again. 0 = no reminder.', 'donate-cz' ),
			'bank_fetch_interval'      => __( 'The Fio token and the "Download now" button are under Donate CZ → Bank transfers. Fio allows one request per 30 seconds; the minimum interval is 15 minutes.', 'donate-cz' ),
			'transfer_abandon_days'    => __( 'A transfer that arrives later is still matched and recorded.', 'donate-cz' ),
			'receipt_retention_years'  => __( 'Receipts are never deleted automatically. An anonymized donor keeps the name, address and e-mail for this many years after the end of the year of the latest receipt; then the administration reminds you to finish the anonymization. Ask your tax adviser (default 10).', 'donate-cz' ),
			'donor_retention_enabled'  => __( 'Off by default. When on, the daily task anonymizes donors who have not donated for the number of years below.', 'donate-cz' ),
			'donor_retention_years'    => __( 'Years since the last donation (default 10).', 'donate-cz' ),
			'bank_retention_days'      => __( 'After this time the payer name, account and message of bank movements are erased. Date, amount, symbols and the matched donation stay.', 'donate-cz' ),
			'consent_version'          => __( 'Change it whenever you change the consent text; it is stored with each donor.', 'donate-cz' ),
			'receipts_eligible'        => __( 'Only a recipient named in the Income Tax Act (§ 15 and § 20) may issue receipts for a tax deduction. Without this, the form offers no receipt. You are responsible for the content of the receipts; have them checked by a tax adviser.', 'donate-cz' ),
			'receipts_auto_send'       => __( 'A single receipt is e-mailed right after payment, annual receipts in January. When off, receipts are issued but you send them from Donate CZ → Receipts.', 'donate-cz' ),
			'receipt_number_format'    => __( 'One series for all receipts, starting at 1 every year. {YYYY} or {YY} = year of issue, {NNNN} = number padded to that many digits. Letters, digits and - / . _ only. Test receipts get the prefix TEST-.', 'donate-cz' ),
			'receipt_title'            => __( 'Empty: "Donation receipt" (annual: "Annual donation receipt for <year>").', 'donate-cz' ),
			'receipt_purpose'          => __( 'Used when the campaign has no purpose for receipts. The purpose must be one the law allows for a deduction.', 'donate-cz' ),
			'receipt_signature_image'  => __( 'ID of a JPEG image from the media library (PNG needs the GD extension). 0 = none. The image is embedded, never loaded from a URL.', 'donate-cz' ),
			'receipt_annual_day'       => __( 'Day in January from which annual receipts for the previous year are issued and sent automatically (1–31, default 10).', 'donate-cz' ),
			'dashboard_widget'         => __( 'Shows income today, this month and this year and the MRR on the WordPress dashboard to users who may see donations.', 'donate-cz' ),
			'ares_lookup'              => __( 'When a donor enters a company ID (IČO), the form fills in the empty company name and address from the public ARES register. Only the IČO is sent to ARES, from your server; the donor can change the values.', 'donate-cz' ),
			'receipt_birth_date'       => __( 'Adds an optional date of birth field to the receipt details in the form. It is printed on the receipt when filled in. Off by default (data minimisation).', 'donate-cz' ),
			'receipt_form_info'        => __( 'Shown when the donor asks for a receipt, e.g. the current conditions of the deduction. The conditions change, so they are not built into the plugin. Empty: no text.', 'donate-cz' ),
			default                    => '',
		};
	}


	/**
	 * Settings › General.
	 */
	public function render(): void {
		$this->render_page( self::GENERAL, __( 'General settings', 'donate-cz' ) );
	}

	/**
	 * Settings › Receipts.
	 */
	public function render_receipts(): void {
		$this->render_page( self::RECEIPTS, __( 'Receipt settings', 'donate-cz' ) );
	}

	/**
	 * A screen saved through options.php.
	 *
	 * @param string $branch Branch.
	 * @param string $title  Heading.
	 */
	private function render_page( string $branch, string $title ): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1>';
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		Tabs::open( $title, $this->tab_labels( $branch ) );
		$this->render_panels( $branch );
		Tabs::close();
		Tabs::save_bar();
		echo '</form></div>';
	}
}
