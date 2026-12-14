<?php
/**
 * Donation form markup.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

use DonateCZ\Core\Settings;
use DonateCZ\Appearance\Appearance;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Donations\DonationService;
use DonateCZ\Forms\CustomFields;
use DonateCZ\Forms\FormBlock;
use DonateCZ\Forms\FormFields;
use DonateCZ\Forms\FormOffer;
use DonateCZ\Forms\FormSchema;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\PayPalGateway;
use DonateCZ\Payments\MethodRouting;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the multi-step (or single-step) form (spec 6).
 *
 * The HTML is safe for page caches: it contains no nonce, token or personal
 * data. Every value is escaped for its context here, at output.
 * Each instance gets unique element IDs, so several forms can share a page.
 */
final class FormRenderer {

	/**
	 * Instance counter for unique IDs.
	 *
	 * @var int
	 */
	private static int $instance = 0;

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings Settings.
	 * @param MethodRouting    $routing  Methods.
	 * @param GatewayRegistry  $gateways Gateways.
	 * @param ProgressRenderer $progress Progress bar.
	 * @param string           $api_base REST base URL (…/wp-json/donate-cz/v1/).
	 * @param bool|\Closure    $preview  Editor preview (no submissions); a closure is asked at
	 *                                    render time (the block editor renders over REST, after init).
	 * @param bool             $test_badge Show the test mode label (administrators only).
	 * @param Appearance|null  $appearance Appearance presets (theme attribute).
	 */
	public function __construct(
		private Settings $settings,
		private MethodRouting $routing,
		private GatewayRegistry $gateways,
		private ProgressRenderer $progress,
		private string $api_base,
		private bool|\Closure $preview,
		private bool $test_badge = false,
		private ?Appearance $appearance = null,
	) {
	}

	/**
	 * Root classes of an appearance preset ('' without presets).
	 *
	 * @param string $theme Preset ID from the theme attribute.
	 */
	public function theme_classes( string $theme ): string {
		return null === $this->appearance ? '' : $this->appearance->classes( $theme );
	}

	/**
	 * Whether this render is an editor preview.
	 */
	private function is_preview(): bool {
		return $this->preview instanceof \Closure ? (bool) ( $this->preview )() : $this->preview;
	}

	/**
	 * Next unique instance prefix.
	 */
	public static function next_id(): string {
		return 'dcz-' . ( ++self::$instance );
	}

	/**
	 * Parses the [donate_form] attributes.
	 *
	 * @param array<string, string> $atts Repaired attributes.
	 * @return array<string, mixed>
	 */
	public function parse_args( array $atts ): array {
		$args = array(
			'id'               => ShortcodeAtts::int( $atts, 'id' ),
			'layout'           => ShortcodeAtts::enum( $atts, 'layout', array( 'stepper', 'single' ), (string) $this->settings->get( 'form_layout' ) ),
			'amounts'          => isset( $atts['amounts'] ) ? Campaign::parse_amount_list( $atts['amounts'] ) : array(),
			'default_amount'   => isset( $atts['default_amount'] ) ? ( Campaign::parse_amount_list( $atts['default_amount'] )[0] ?? 0 ) : 0,
			'frequency'        => ShortcodeAtts::enum( $atts, 'frequency', array( 'once', 'monthly', 'both', 'monthly_default' ), 'both' ),
			'methods'          => ShortcodeAtts::list( $atts, 'methods', \DonateCZ\Domain\PaymentMethod::ids() ),
			'show_goal'        => ShortcodeAtts::bool( $atts, 'show_goal', true ),
			'show_title'       => ShortcodeAtts::bool( $atts, 'show_title', true ),
			'show_description' => ShortcodeAtts::bool( $atts, 'show_description', false ),
			'button_text'      => ShortcodeAtts::text( $atts, 'button_text', 60 ),
			'class'            => ShortcodeAtts::classes( $atts ),
			'redirect'         => isset( $atts['redirect'] ) ? esc_url_raw( $atts['redirect'], array( 'http', 'https' ) ) : '',
			// Appearance preset (spec 13.2); unknown IDs use the default preset.
			'theme'            => sanitize_key( $atts['theme'] ?? '' ),
		);
		if ( 0 === $args['id'] ) {
			$args['id'] = (int) $this->settings->get( 'default_campaign' );
		}

		/**
		 * Filters the form arguments.
		 *
		 * @param array<string, mixed>  $args Arguments.
		 * @param array<string, string> $atts Raw attributes.
		 */
		return (array) apply_filters( 'dcz_form_args', $args, $atts );
	}

	/**
	 * Renders the form.
	 *
	 * @param Campaign|null        $campaign Campaign (null renders a notice).
	 * @param array<string, mixed> $args     Arguments from parse_args().
	 * @param int                  $now      Unix time.
	 */
	public function render( ?Campaign $campaign, array $args, int $now ): string {
		if ( null === $campaign ) {
			return current_user_can( 'edit_posts' )
				? '<div class="dcz-root dcz-notice">' . esc_html__( 'Donate CZ: choose a campaign (attribute id) or set the default campaign in the settings.', 'donate-cz' ) . '</div>'
				: '';
		}

		$uid            = self::next_id();
		$offer          = FormOffer::of( $campaign );
		$amounts        = $this->amounts( $offer, $args );
		$preselected    = $this->default_amount( $offer, $args, $amounts );
		$override       = array_values( array_intersect( (array) $campaign->get( 'methods_override' ), \DonateCZ\Domain\PaymentMethod::ids() ) );
		$limit          = (array) $args['methods'];
		$allowed        = static fn( array $m ): bool => $offer->allows_method( $m['id'], $override ) && ( array() === $limit || in_array( $m['id'], $limit, true ) );
		$once           = array_values( array_filter( $this->routing->available( $this->gateways ), $allowed ) );
		$monthly        = array_values( array_filter( $this->routing->available( $this->gateways, true ), $allowed ) );
		$frequency      = $this->frequencies( $campaign, $offer, (string) $args['frequency'], array() !== $monthly );
		$paypal_monthly = array_column( array_filter( $monthly, static fn( array $m ): bool => PayPalGateway::ID === $m['gateway'] ), 'id' );
		// Monthly donations paid by hand: the donor is told before choosing (spec 8.3).
		$reminder = array_column(
			array_filter(
				$monthly,
				function ( array $m ): bool {
					$gateway = $this->gateways->get( $m['gateway'] );
					return null !== $gateway && RenewalMode::Reminder === $gateway->renewal_mode();
				}
			),
			'id'
		);
		$methods  = self::merge_methods( in_array( 'once', $frequency, true ) ? $once : array(), in_array( 'monthly', $frequency, true ) ? $monthly : array() );
		$accepts  = $campaign->accepts_donations( $now );
		$stepper  = 'stepper' === $args['layout'];

		$config = array(
			'campaign'   => $campaign->id,
			'min'        => $offer->min,
			'max'        => $offer->max,
			// Fixed amount or one taken from an own field (F7c).
			'amountType' => $offer->amount_type,
			'fixed'      => $offer->fixed,
			'field'      => $offer->amount_field,
			'cardMin'    => (int) $this->settings->get( 'card_min_amount' ) * 100,
			'custom'     => $offer->custom,
			'currency'   => Money::DEFAULT_CURRENCY,
			'layout'     => $stepper ? 'stepper' : 'single',
			'preview'    => $this->is_preview(),
			// Language of the page: e-mails to the donor are sent in it (spec 16).
			'locale'     => determine_locale(),
			// ARES lookup by IČO (company and address), when enabled.
			'ares'       => (bool) $this->settings->get( 'ares_lookup' ),
			'redirect'   => (string) $args['redirect'],
			'sourcePage' => (int) get_queried_object_id(),
			'methods'    => array_map(
				static fn( array $m ): array => array(
					'id'          => $m['id'],
					'feeBp'       => $m['fee_bp'],
					'feeFixed'    => $m['fee_fixed'],
					'min'         => $m['min'],
					'max'         => $m['max'],
					'once'        => $m['once'],
					'monthly'     => $m['monthly'],
					// Display only: the server rounds monthly PayPal amounts itself.
					'monthlyStep' => in_array( $m['id'], $paypal_monthly, true ) ? DonationService::PAYPAL_MONTHLY_STEP : 0,
				),
				$methods
			),
			'i18n'       => $this->js_strings(),
		);

		$classes = trim( 'dcz-root dcz-form-wrap dcz-type-' . sanitize_html_class( (string) $campaign->get( 'type' ) ) . ' dcz-layout-' . $config['layout'] . ' ' . $this->theme_classes( (string) $args['theme'] ) . ' ' . $args['class'] );

		$html  = '<div class="' . esc_attr( $classes ) . '" id="' . esc_attr( $uid ) . '" data-dcz-form data-dcz-api="' . esc_url( $this->api_base ) . '" data-dcz-config="' . esc_attr( (string) wp_json_encode( $config ) ) . '">';
		$html .= self::critical_css();
		if ( $this->test_badge ) {
			// Only rendered for administrators (logged-in pages are not cached), spec 2.5.
			$html .= '<p class="dcz-test-badge">' . esc_html__( 'Test mode: no real payments are made.', 'donate-cz' ) . '</p>';
		}

		ob_start();
		/**
		 * Fires before the form markup (output is captured).
		 *
		 * @param Campaign $campaign Campaign.
		 */
		do_action( 'dcz_before_form', $campaign );
		$html .= (string) ob_get_clean();

		if ( $args['show_title'] && '' !== $campaign->title ) {
			$html .= '<h2 class="dcz-title" id="' . esc_attr( $uid ) . '-title">' . esc_html( $campaign->title ) . '</h2>';
		}
		if ( $args['show_description'] && '' !== $campaign->description ) {
			$html .= '<div class="dcz-description">' . wp_kses_post( wpautop( $campaign->description ) ) . '</div>';
		}
		if ( $args['show_goal'] && $campaign->get( 'show_progress' ) && 'none' !== $campaign->get( 'goal_type' ) ) {
			$html .= $this->progress->render( $campaign, array(), $now );
		}

		$html .= '<div class="dcz-result" data-dcz-result role="status" aria-live="polite" tabindex="-1" hidden></div>';

		if ( ! $accepts ) {
			$html .= '<p class="dcz-notice">' . esc_html__( 'This campaign does not accept donations at the moment.', 'donate-cz' ) . '</p></div>';
			return $html;
		}
		if ( array() === $methods ) {
			$html .= '<p class="dcz-notice">' . esc_html__( 'Online donations are not available at the moment.', 'donate-cz' ) . '</p>';
			if ( current_user_can( 'manage_options' ) ) {
				$html .= '<p class="dcz-notice dcz-notice-admin">' . esc_html__( 'Administrator: no payment method is active. Configure a gateway in Donate CZ → Settings.', 'donate-cz' ) . '</p>';
			}
			return $html . '</div>';
		}

		$html .= $this->body( $uid, $campaign, $args, $stepper, $amounts, $preselected, $frequency, $methods, $reminder, $offer );

		$html .= '<p class="dcz-status" id="' . esc_attr( $uid ) . '-status" role="alert" data-dcz-status></p>';
		$html .= '</form>';

		ob_start();
		/**
		 * Fires after the form markup (output is captured).
		 *
		 * @param Campaign $campaign Campaign.
		 */
		do_action( 'dcz_after_form', $campaign );
		$html .= (string) ob_get_clean();

		return $html . '</div>';
	}

	/**
	 * The form from the campaign's blocks (M12 F7): one fieldset per step
	 * (page breaks), each block in its own wrapper with width, classes and
	 * custom CSS.
	 *
	 * @param string                                                                                                                              $uid         Instance ID.
	 * @param Campaign                                                                                                                            $campaign    Campaign.
	 * @param array<string, mixed>                                                                                                                $args        Arguments.
	 * @param bool                                                                                                                                $stepper     Multi-step layout.
	 * @param list<int>                                                                                                                           $amounts     Suggested amounts.
	 * @param int                                                                                                                                 $preselected Preselected amount.
	 * @param list<string>                                                                                                                        $frequency   Allowed frequencies (first = default).
	 * @param list<array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int, once: bool, monthly: bool}> $methods     Methods.
	 * @param list<string>                                                                                                                        $reminder    Methods whose monthly donations are paid by hand.
	 * @param FormOffer                                                                                                                           $offer       What the form offers.
	 */
	private function body( string $uid, Campaign $campaign, array $args, bool $stepper, array $amounts, int $preselected, array $frequency, array $methods, array $reminder, FormOffer $offer ): string {
		$form  = $campaign->form();
		$steps = $form->steps();
		$count = count( $steps );
		$css   = '';
		$index = 0;
		$html  = '';

		$labels = array();
		foreach ( $steps as $i => $step ) {
			$labels[] = $this->step_labels( $form, $step );
		}

		$html .= '<form class="dcz-form" novalidate data-dcz-step-count="' . ( $stepper ? $count : 1 ) . '" aria-describedby="' . esc_attr( $uid ) . '-status">';
		$html .= '<noscript><p class="dcz-notice">' . esc_html__( 'Please enable JavaScript to donate.', 'donate-cz' ) . '</p></noscript>';
		if ( $stepper && $count > 1 ) {
			$html .= $this->stepper_nav( array_column( $labels, 'label' ) );
		}

		$context = array(
			'uid'         => $uid,
			'campaign'    => $campaign,
			'form'        => $form,
			'args'        => $args,
			'stepper'     => $stepper && $count > 1,
			'amounts'     => $amounts,
			'preselected' => $preselected,
			'frequency'   => $frequency,
			'methods'     => $methods,
			'reminder'    => $reminder,
			'offer'       => $offer,
		);
		foreach ( $steps as $i => $step ) {
			$number = $i + 1;
			$html  .= '<fieldset class="dcz-step" data-dcz-step="' . $number . '"' . ( $context['stepper'] && $i > 0 ? ' hidden' : '' ) . '><legend class="dcz-step__title">' . esc_html( $labels[ $i ]['title'] ) . '</legend><div class="dcz-blocks">';
			foreach ( $step['blocks'] as $block ) {
				$context['first'] = 0 === $i;
				$inner            = $this->block( $block, $context );
				if ( '' === $inner ) {
					continue;
				}
				$id    = $uid . '-b' . ( ++$index );
				$width = (int) $block->attr( 'width', 100 );
				$class = 'dcz-block dcz-block--' . $block->type . ( 100 !== $width ? ' dcz-w-' . $width : '' ) . ( '' !== $block->text( 'className' ) ? ' ' . $block->text( 'className' ) : '' );
				$html .= '<div class="' . esc_attr( $class ) . '" id="' . esc_attr( $id ) . '">' . $inner . '</div>';
				if ( '' !== $block->text( 'customCss' ) ) {
					// Declarations only (FormFields::css()): they cannot leave the rule.
					$css .= '#' . $id . '{' . $block->text( 'customCss' ) . '}';
				}
			}
			$html .= '</div>';
			if ( $context['stepper'] && $number < $count ) {
				$html .= '<div class="dcz-nav">'
					. ( $i > 0 ? '<button type="button" class="dcz-button dcz-button--ghost" data-dcz-back>' . esc_html__( 'Back', 'donate-cz' ) . '</button>' : '' )
					. '<button type="button" class="dcz-button dcz-button--primary" data-dcz-next>' . esc_html__( 'Continue', 'donate-cz' ) . '</button></div>';
			}
			$html .= '</fieldset>';
		}
		if ( '' !== $css ) {
			$html .= '<style>' . wp_strip_all_tags( $css ) . '</style>';
		}
		return $html;
	}

	/**
	 * Indicator label and legend of a step: from its page break (or the
	 * form block for the first step), else from what the step contains.
	 *
	 * @param FormSchema                                            $form Form.
	 * @param array{break: FormBlock|null, blocks: list<FormBlock>} $step Step.
	 * @return array{label: string, title: string}
	 */
	private function step_labels( FormSchema $form, array $step ): array {
		$types = array_map( static fn( FormBlock $b ): string => $b->type, $step['blocks'] );
		if ( in_array( 'amount', $types, true ) ) {
			$label = __( 'Amount', 'donate-cz' );
			$title = __( 'Choose your gift', 'donate-cz' );
		} elseif ( in_array( 'payment-methods', $types, true ) ) {
			$label = __( 'Payment', 'donate-cz' );
			$title = $label;
		} else {
			$label = __( 'Your details', 'donate-cz' );
			$title = $label;
		}
		$own_label = null === $step['break'] ? $form->wrapper( 'firstLabel' ) : $step['break']->text( 'label' );
		$own_title = null === $step['break'] ? $form->wrapper( 'firstTitle' ) : $step['break']->text( 'title' );
		return array(
			'label' => '' !== $own_label ? $own_label : $label,
			'title' => '' !== $own_title ? $own_title : ( '' !== $own_label ? $own_label : $title ),
		);
	}

	/**
	 * Step indicator.
	 *
	 * @param list<string> $labels Step labels.
	 */
	private function stepper_nav( array $labels ): string {
		$html = '<ol class="dcz-steps" aria-label="' . esc_attr__( 'Donation steps', 'donate-cz' ) . '">';
		foreach ( $labels as $i => $label ) {
			$html .= '<li class="dcz-steps__item" data-dcz-step-indicator="' . ( $i + 1 ) . '"' . ( 0 === $i ? ' aria-current="step"' : '' ) . '><span class="dcz-steps__num" aria-hidden="true">' . ( $i + 1 ) . '</span> <span class="dcz-steps__label">' . esc_html( $label ) . '</span></li>';
		}
		return $html . '</ol>';
	}

	/**
	 * Markup of one block ('' when it shows nothing here).
	 *
	 * @param FormBlock            $block   Block.
	 * @param array<string, mixed> $context Render context (see body()).
	 */
	private function block( FormBlock $block, array $context ): string {
		$uid      = (string) $context['uid'];
		$campaign = $context['campaign'];
		$form     = $context['form'];
		$offer    = $context['offer'];
		if ( ! $campaign instanceof Campaign || ! $form instanceof FormSchema || ! $offer instanceof FormOffer ) {
			return '';
		}
		$label = static fn( string $fallback ): string => '' !== $block->text( 'label' ) ? $block->text( 'label' ) : $fallback;

		switch ( $block->type ) {
			case 'amount':
				return $this->amount_block( $uid, $offer, (array) $context['amounts'], (int) $context['preselected'], (array) $context['frequency'] );
			case 'donor-name':
				// Only the error message goes to each input; the help is shown once.
				$message = new FormBlock( 'donor-name', array( 'errorMessage' => $block->text( 'errorMessage' ) ) );
				return '<div class="dcz-row">'
					. $this->input( $uid, 'first_name', '' !== $block->text( 'firstLabel' ) ? $block->text( 'firstLabel' ) : __( 'First name', 'donate-cz' ), 'text', 'given-name', true, 100, '', $message )
					. $this->input( $uid, 'last_name', '' !== $block->text( 'lastLabel' ) ? $block->text( 'lastLabel' ) : __( 'Last name', 'donate-cz' ), 'text', 'family-name', true, 100, '', $message )
					. '</div>' . $this->help( $uid . '-name', $block );
			case 'email':
				return $this->input( $uid, 'email', $label( __( 'E-mail', 'donate-cz' ) ), 'email', 'email', true, 191, '', $block );
			case 'phone':
				$required = (bool) $block->attr( 'required', false );
				return $this->input( $uid, 'phone', $label( $required ? __( 'Phone', 'donate-cz' ) : __( 'Phone (optional)', 'donate-cz' ) ), 'tel', 'tel', $required, 20, '', $block );
			case 'address':
				return $this->address( $uid, (bool) $block->attr( 'required', false ) ) . $this->help( $uid . '-address', $block );
			case 'tax-receipt':
				return $this->receipt_block( $uid, $campaign, $form, $block );
			case 'anonymous':
				return $this->checkbox( $uid, 'anonymous', $label( __( 'Do not show my name publicly', 'donate-cz' ) ), '', false, $block );
			case 'comment':
				$required = (bool) $block->attr( 'required', false );
				$max      = (int) $block->attr( 'maxLength', 0 );
				return '<div class="dcz-field"><label for="' . esc_attr( $uid ) . '-message">' . esc_html( $label( $required ? __( 'Message', 'donate-cz' ) : __( 'Message (optional)', 'donate-cz' ) ) ) . ( $required ? ' <span class="dcz-required" aria-hidden="true">*</span>' : '' ) . '</label>'
					. '<textarea id="' . esc_attr( $uid ) . '-message" name="message" rows="3" maxlength="' . ( $max > 0 ? $max : 1000 ) . '"' . $this->field_attributes( $block, $required ) . ' aria-describedby="' . esc_attr( $uid ) . '-message-error' . ( '' !== $block->text( 'help' ) ? ' ' . esc_attr( $uid ) . '-message-help' : '' ) . '"></textarea>'
					. $this->help( $uid . '-message', $block ) . self::error_slot( $uid, 'message' ) . '</div>';
			case 'dedication':
				return '<div class="dcz-field"><label for="' . esc_attr( $uid ) . '-dedication_type">' . esc_html( $label( __( 'Dedicate this gift (optional)', 'donate-cz' ) ) ) . '</label>'
					. '<select id="' . esc_attr( $uid ) . '-dedication_type" name="dedication_type" data-dcz-toggle-select="' . esc_attr( $uid ) . '-dedication">'
					. '<option value="">' . esc_html__( 'No dedication', 'donate-cz' ) . '</option>'
					. '<option value="in_honor">' . esc_html__( 'In honor of', 'donate-cz' ) . '</option>'
					. '<option value="in_memory">' . esc_html__( 'In memory of', 'donate-cz' ) . '</option>'
					. '</select></div>'
					. $this->help( $uid . '-dedication_type', $block )
					. '<div class="dcz-group" id="' . esc_attr( $uid ) . '-dedication" hidden>' . $this->input( $uid, 'dedication_name', __( 'Name', 'donate-cz' ), 'text', 'off', true, 191 ) . '</div>';
			case 'payment-methods':
				$choice = 'payment' === $offer->look['recurringPlace'] ? $this->frequency_choice( $uid, (array) $context['frequency'], $offer ) : '';
				return $choice . $this->methods_block( $uid, (array) $context['methods'], (array) $context['reminder'], $label( __( 'Payment method', 'donate-cz' ) ) ) . $this->help( $uid . '-method', $block );
			case 'cover-fees':
				$methods = (array) $context['methods'];
				$fees    = array() !== array_filter( $methods, static fn( array $m ): bool => $m['fee_bp'] > 0 || $m['fee_fixed'] > 0 );
				return $fees ? $this->checkbox( $uid, 'cover_fees', $label( __( 'I will cover the payment fee so that the full amount goes to the cause', 'donate-cz' ) ), '', false, $block ) : '';
			case 'consent':
				return $this->checkbox( $uid, 'consent', $this->consent_label( $block->text( 'label' ) ), 'required' . $this->message_attribute( $block ), true, $block, false );
			case 'marketing':
				if ( ! $this->settings->get( 'marketing_consent' ) ) {
					return '';
				}
				$text = '' !== $block->text( 'label' ) ? $block->text( 'label' ) : $this->settings->text( 'marketing_text' );
				return $this->checkbox( $uid, 'marketing', '' !== $text ? esc_html( $text ) : esc_html__( 'Send me news about the organization’s work by e-mail', 'donate-cz' ), '', true, $block, false );
			case 'donate-button':
				return $this->submit_block( $uid, (array) $context['args'], (bool) $context['stepper'] && ! $context['first'], $block->text( 'text' ) );
			case 'heading':
				$level = (int) $block->attr( 'level', 3 );
				return '' === $block->text( 'text' ) ? '' : '<h' . $level . ' class="dcz-form-heading">' . esc_html( $block->text( 'text' ) ) . '</h' . $level . '>';
			case 'paragraph':
				return '' === $block->text( 'text' ) ? '' : '<p class="dcz-form-text">' . nl2br( esc_html( $block->text( 'text' ) ), false ) . '</p>';
			case 'html':
				return wp_kses_post( $block->text( 'content' ) );
			case 'image':
				return $this->image( $block );
		}
		return $block->is_custom() ? $this->custom_field( $uid, $block ) : '';
	}

	/**
	 * Frequency, suggested amounts and the custom amount, as the Amount and
	 * Payment methods blocks set them (F7c).
	 *
	 * @param string       $uid         Instance ID.
	 * @param FormOffer    $offer       What the form offers.
	 * @param list<int>    $amounts     Suggested amounts.
	 * @param int          $preselected Preselected amount.
	 * @param list<string> $frequency   Allowed frequencies (first = default).
	 */
	private function amount_block( string $uid, FormOffer $offer, array $amounts, int $preselected, array $frequency ): string {
		$html = 'payment' === $offer->look['recurringPlace'] ? '' : $this->frequency_choice( $uid, $frequency, $offer );

		if ( 'fixed' === $offer->amount_type ) {
			/* translators: %s: amount, e.g. "500 Kč". */
			$html .= '<p class="dcz-amount-fixed">' . esc_html( sprintf( __( 'Amount: %s', 'donate-cz' ), Money::of( $offer->fixed )->format() ) ) . '</p>';
		} elseif ( $offer->donor_chooses() ) {
			$classes = array( 'dcz-amounts' );
			if ( 'list' === $offer->look['layout'] ) {
				$classes[] = 'dcz-amounts--list';
			}
			if ( '0' !== $offer->look['columns'] ) {
				$classes[] = 'dcz-amounts--cols-' . $offer->look['columns'];
			}
			if ( 'icon' === $offer->look['optionType'] ) {
				$classes[] = 'dcz-amounts--icon dcz-amounts--icon-' . ( '' !== $offer->look['icon'] ? $offer->look['icon'] : 'check' );
			}
			$html .= '<div class="' . esc_attr( implode( ' ', $classes ) ) . '" role="radiogroup" aria-label="' . esc_attr__( 'Amount', 'donate-cz' ) . '">';
			foreach ( $amounts as $amount ) {
				$label = $offer->labels[ $amount ] ?? '';
				$image = 'image' === $offer->look['optionType'] ? ( $offer->images[ $amount ] ?? '' ) : '';
				$html .= '<label class="dcz-amount' . ( '' !== $label || '' !== $image ? ' dcz-amount--rich' : '' ) . '"><input type="radio" name="amount_choice" value="' . esc_attr( (string) $amount ) . '"' . ( $amount === $preselected ? ' checked' : '' ) . '> '
					. ( '' !== $image ? '<img class="dcz-amount__image" src="' . esc_url( $image ) . '" alt="" loading="lazy">' : '' )
					. '<span>' . esc_html( Money::of( $amount )->format() ) . '</span>'
					. ( '' !== $label ? '<small class="dcz-amount__label">' . esc_html( $label ) . '</small>' : '' )
					. '</label>';
			}
			$html .= '</div>';

			if ( $offer->custom ) {
				$custom_default = in_array( $preselected, $amounts, true ) ? '' : (string) intdiv( $preselected, 100 );
				$html          .= '<div class="dcz-field dcz-field--custom">'
					. '<label for="' . esc_attr( $uid ) . '-custom">' . esc_html__( 'Other amount (CZK)', 'donate-cz' ) . '</label>'
					. '<input type="text" id="' . esc_attr( $uid ) . '-custom" name="amount_custom" inputmode="numeric" pattern="[0-9 ]*" autocomplete="off" value="' . esc_attr( $custom_default ) . '" aria-describedby="' . esc_attr( $uid ) . '-amount-error ' . esc_attr( $uid ) . '-amount-hint">'
					/* translators: 1: minimum amount, 2: maximum amount. */
					. '<p class="dcz-hint" id="' . esc_attr( $uid ) . '-amount-hint">' . esc_html( sprintf( __( 'From %1$s to %2$s.', 'donate-cz' ), Money::of( $offer->min )->format(), Money::of( $offer->max )->format() ) ) . '</p>'
					. '</div>';
			}
		}
		$html .= self::error_slot( $uid, 'amount' ) . ( 'payment' === $offer->look['recurringPlace'] ? '' : self::error_slot( $uid, 'frequency' ) );
		return $html . '<p class="dcz-summary" aria-live="polite" data-dcz-summary></p>';
	}

	/**
	 * Choice between a one-time and a monthly donation: two tiles, or one
	 * checkbox "monthly" (the Payment methods block decides).
	 *
	 * @param string       $uid       Instance ID.
	 * @param list<string> $frequency Allowed frequencies (first = default).
	 * @param FormOffer    $offer     What the form offers.
	 */
	private function frequency_choice( string $uid, array $frequency, FormOffer $offer ): string {
		if ( count( $frequency ) < 2 ) {
			return '<input type="hidden" name="frequency" value="' . esc_attr( $frequency[0] ?? 'once' ) . '">';
		}
		$slot = 'payment' === $offer->look['recurringPlace'] ? self::error_slot( $uid, 'frequency' ) : '';
		if ( 'checkbox' === $offer->look['recurringStyle'] ) {
			$label = '' !== $offer->look['recurringLabel'] ? $offer->look['recurringLabel'] : __( 'Make it a monthly donation', 'donate-cz' );
			return '<div class="dcz-field dcz-field--check dcz-frequency-check"><input type="checkbox" id="' . esc_attr( $uid ) . '-monthly" name="frequency" value="monthly"' . ( 'monthly' === $frequency[0] ? ' checked' : '' ) . '><label for="' . esc_attr( $uid ) . '-monthly">' . esc_html( $label ) . '</label></div>' . $slot;
		}
		$html = '<div class="dcz-frequency" role="radiogroup" aria-label="' . esc_attr__( 'Frequency', 'donate-cz' ) . '">';
		foreach ( $frequency as $i => $value ) {
			$html .= '<label class="dcz-chip"><input type="radio" name="frequency" value="' . esc_attr( $value ) . '"' . ( 0 === $i ? ' checked' : '' ) . '> <span>' . esc_html( 'monthly' === $value ? __( 'Monthly', 'donate-cz' ) : __( 'One-time', 'donate-cz' ) ) . '</span></label>';
		}
		return $html . '</div>' . $slot;
	}

	/**
	 * Street, city and postal code.
	 *
	 * @param string $uid      Instance ID.
	 * @param bool   $required Required.
	 */
	private function address( string $uid, bool $required ): string {
		return $this->input( $uid, 'street', __( 'Street and number', 'donate-cz' ), 'text', 'street-address', $required, 200 )
			. '<div class="dcz-row">'
			. $this->input( $uid, 'city', __( 'City', 'donate-cz' ), 'text', 'address-level2', $required, 100 )
			. $this->input( $uid, 'zip', __( 'Postal code', 'donate-cz' ), 'text', 'postal-code', $required, 6, 'numeric' )
			. '</div>';
	}

	/**
	 * Receipt request with the details the receipt needs. Only when the
	 * organization issues receipts and the campaign offers them.
	 *
	 * @param string     $uid      Instance ID.
	 * @param Campaign   $campaign Campaign.
	 * @param FormSchema $form     Form.
	 * @param FormBlock  $block    Block.
	 */
	private function receipt_block( string $uid, Campaign $campaign, FormSchema $form, FormBlock $block ): string {
		if ( ! $this->settings->get( 'receipts_eligible' ) || ! $campaign->get( 'tax_receipt_enabled' ) ) {
			return '';
		}
		$label = '' !== $block->text( 'label' ) ? $block->text( 'label' ) : __( 'I want a receipt for a tax deduction', 'donate-cz' );
		$open  = self::checked_by_default( $block );
		$html  = $this->checkbox( $uid, 'tax_receipt', $label, 'data-dcz-toggle="' . esc_attr( $uid ) . '-receipt"', false, $block );
		$html .= '<div class="dcz-group" id="' . esc_attr( $uid ) . '-receipt"' . ( $open ? '' : ' hidden' ) . '>';
		$info  = trim( $this->settings->text( 'receipt_form_info' ) );
		if ( '' !== $info ) {
			$html .= '<p class="dcz-hint">' . nl2br( esc_html( $info ), false ) . '</p>';
		}
		if ( ! $form->has( 'address' ) ) {
			$html .= $this->address( $uid, true );
		}
		$html .= $this->input( $uid, 'company', __( 'Company (optional)', 'donate-cz' ), 'text', 'organization', false, 200 );
		$html .= $this->input( $uid, 'ico', __( 'Company ID (optional)', 'donate-cz' ), 'text', 'off', false, 8, 'numeric' );
		if ( $this->settings->get( 'receipt_birth_date' ) ) {
			$html .= $this->input( $uid, 'birth_date', __( 'Date of birth (optional)', 'donate-cz' ), 'date', 'bday', false, 10 );
		}
		return $html . '</div>';
	}

	/**
	 * Payment methods.
	 *
	 * @param string                                                                                                                              $uid      Instance ID.
	 * @param list<array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int, once: bool, monthly: bool}> $methods  Methods.
	 * @param list<string>                                                                                                                        $reminder Methods whose monthly donations are paid by hand.
	 * @param string                                                                                                                              $label    Group label.
	 */
	private function methods_block( string $uid, array $methods, array $reminder, string $label ): string {
		$html = '<div class="dcz-methods" role="radiogroup" aria-label="' . esc_attr( $label ) . '" aria-describedby="' . esc_attr( $uid ) . '-method-error">';
		foreach ( $methods as $i => $method ) {
			$html .= '<label class="dcz-method" data-dcz-once="' . ( $method['once'] ? '1' : '0' ) . '" data-dcz-monthly="' . ( $method['monthly'] ? '1' : '0' ) . '"><input type="radio" name="method" value="' . esc_attr( $method['id'] ) . '"' . ( 0 === $i ? ' checked' : '' ) . '> <span>' . esc_html( $method['label'] ) . '</span>'
				. ( $method['monthly'] && in_array( $method['id'], $reminder, true ) ? ' <small class="dcz-method__note" data-dcz-reminder hidden>' . esc_html__( 'Monthly donations by this method are not charged automatically: before each payment date you get an e-mail with a payment link.', 'donate-cz' ) . '</small>' : '' )
				. '</label>';
		}
		return $html . '</div>' . self::error_slot( $uid, 'method' );
	}

	/**
	 * Honeypot, summary and the submit button (always the last block).
	 *
	 * @param string               $uid  Instance ID.
	 * @param array<string, mixed> $args Arguments.
	 * @param bool                 $back Show the Back button.
	 * @param string               $text Button text from the block.
	 */
	private function submit_block( string $uid, array $args, bool $back, string $text ): string {
		// Honeypot: hidden from people and assistive technology; bots fill it.
		$html  = '<div class="dcz-hp" aria-hidden="true"><label for="' . esc_attr( $uid ) . '-website">' . esc_html__( 'Leave this field empty', 'donate-cz' ) . '</label><input type="text" id="' . esc_attr( $uid ) . '-website" name="website" tabindex="-1" autocomplete="off" value=""></div>';
		$html .= '<p class="dcz-summary" aria-live="polite" data-dcz-summary></p>';

		// The shortcode attribute wins over the block, as it did before the builder.
		$button = '' !== $args['button_text'] ? (string) $args['button_text'] : ( '' !== $text ? $text : __( 'Donate', 'donate-cz' ) );
		$html  .= '<div class="dcz-nav">';
		if ( $back ) {
			$html .= '<button type="button" class="dcz-button dcz-button--ghost" data-dcz-back>' . esc_html__( 'Back', 'donate-cz' ) . '</button>';
		}
		$html .= '<button type="submit" class="dcz-button dcz-button--primary dcz-submit" data-dcz-submit' . ( $this->is_preview() ? ' disabled' : '' ) . '>' . esc_html( $button ) . '</button></div>';
		if ( $this->is_preview() ) {
			$html .= '<p class="dcz-notice">' . esc_html__( 'Preview: the form cannot be submitted in the editor.', 'donate-cz' ) . '</p>';
		}
		return $html;
	}

	/**
	 * Image block.
	 *
	 * @param FormBlock $block Block.
	 */
	private function image( FormBlock $block ): string {
		$id  = (int) $block->attr( 'id', 0 );
		$alt = $block->text( 'alt' );
		if ( $id > 0 ) {
			$img = wp_get_attachment_image(
				$id,
				'large',
				false,
				array(
					'class' => 'dcz-form-image',
					'alt'   => $alt,
				)
			);
			if ( '' !== $img ) {
				return $img;
			}
		}
		$url = $block->text( 'url' );
		return '' === $url ? '' : '<img class="dcz-form-image" src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" loading="lazy">';
	}

	/**
	 * A custom field of the form. Its value is sent in "fields" under its key.
	 *
	 * @param string    $uid   Instance ID.
	 * @param FormBlock $block Field.
	 */
	private function custom_field( string $uid, FormBlock $block ): string {
		$key      = $block->key();
		$name     = 'field_' . $key;
		$id       = $uid . '-' . $name;
		$required = (bool) $block->attr( 'required', false );
		$label    = '' !== $block->text( 'label' ) ? $block->text( 'label' ) : $key;
		$default  = $block->text( 'defaultValue' );
		$describe = ' aria-describedby="' . esc_attr( $id ) . '-error' . ( '' !== $block->text( 'help' ) ? ' ' . esc_attr( $id ) . '-help' : '' ) . '"';
		$common   = ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" data-dcz-custom="' . esc_attr( $key ) . '"' . $this->field_attributes( $block, $required ) . $describe;

		if ( 'checkbox' === $block->type ) {
			$checked = in_array( strtolower( $default ), array( '1', 'yes', 'true', 'ano' ), true );
			return '<div class="dcz-field dcz-field--check"><input type="checkbox" value="1"' . $common . ( $checked ? ' checked' : '' ) . '>'
				. '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( $required ? ' <span class="dcz-required" aria-hidden="true">*</span>' : '' ) . '</label>'
				. $this->help( $id, $block ) . self::error_slot( $uid, $name ) . '</div>';
		}

		$html = '<div class="dcz-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( $required ? ' <span class="dcz-required" aria-hidden="true">*</span>' : '' ) . '</label>';
		$max  = (int) $block->attr( 'maxLength', 0 );
		$max  = $max > 0 ? $max : ( 'textarea' === $block->type ? CustomFields::MAX_TEXTAREA : CustomFields::MAX_LENGTH );
		if ( 'textarea' === $block->type ) {
			$html .= '<textarea rows="3" maxlength="' . $max . '"' . $common . $this->placeholder( $block ) . '>' . esc_textarea( $default ) . '</textarea>';
		} elseif ( 'select' === $block->type ) {
			$html .= '<select' . $common . '><option value="">' . esc_html( '' !== $block->text( 'placeholder' ) ? $block->text( 'placeholder' ) : __( '— Choose —', 'donate-cz' ) ) . '</option>';
			foreach ( (array) $block->attr( 'options', array() ) as $option ) {
				if ( is_array( $option ) ) {
					$value = (string) ( $option['value'] ?? '' );
					$html .= '<option value="' . esc_attr( $value ) . '"' . ( $value === $default ? ' selected' : '' ) . '>' . esc_html( (string) ( $option['label'] ?? '' ) ) . '</option>';
				}
			}
			$html .= '</select>';
		} else {
			$type  = 'date' === $block->type ? (string) $block->attr( 'mode', 'date' ) : FormFields::CUSTOM[ $block->type ];
			$extra = '';
			if ( 'number' === $block->type ) {
				foreach ( array( 'min', 'max', 'step' ) as $attr ) {
					$extra .= '' !== $block->text( $attr ) ? ' ' . $attr . '="' . esc_attr( $block->text( $attr ) ) . '"' : '';
				}
				$extra .= '' === $block->text( 'step' ) ? ' step="any"' : '';
			}
			if ( in_array( $block->type, array( 'text', 'url', 'number' ), true ) ) {
				$extra .= ' maxlength="' . $max . '"';
			}
			if ( '' !== $block->text( 'pattern' ) && in_array( $block->type, array( 'text', 'url' ), true ) ) {
				$extra .= ' pattern="' . esc_attr( $block->text( 'pattern' ) ) . '"';
			}
			$html .= '<input type="' . esc_attr( $type ) . '"' . $common . $extra . $this->placeholder( $block ) . ' value="' . esc_attr( $default ) . '">';
		}
		return $html . $this->help( $id, $block ) . self::error_slot( $uid, $name ) . '</div>';
	}

	/**
	 * Required and error message attributes of a field.
	 *
	 * @param FormBlock $block    Block.
	 * @param bool      $required Required.
	 */
	private function field_attributes( FormBlock $block, bool $required ): string {
		return ( $required ? ' required aria-required="true"' : '' ) . $this->message_attribute( $block );
	}

	/**
	 * The block's own error message for the script (data-dcz-message).
	 *
	 * @param FormBlock $block Block.
	 */
	private function message_attribute( FormBlock $block ): string {
		return '' !== $block->text( 'errorMessage' ) ? ' data-dcz-message="' . esc_attr( $block->text( 'errorMessage' ) ) . '"' : '';
	}

	/**
	 * Placeholder attribute.
	 *
	 * @param FormBlock $block Block.
	 */
	private function placeholder( FormBlock $block ): string {
		return '' !== $block->text( 'placeholder' ) ? ' placeholder="' . esc_attr( $block->text( 'placeholder' ) ) . '"' : '';
	}

	/**
	 * Help text below a field ('' when the block has none).
	 *
	 * @param string    $id    Field element ID.
	 * @param FormBlock $block Block.
	 */
	private function help( string $id, FormBlock $block ): string {
		$help = $block->text( 'help' );
		return '' === $help ? '' : '<p class="dcz-hint" id="' . esc_attr( $id ) . '-help">' . nl2br( esc_html( $help ), false ) . '</p>';
	}

	/**
	 * Consent label with links to the terms and privacy pages (escaped HTML).
	 *
	 * @param string $own Label of the consent block ('' = the text from the settings).
	 */
	private function consent_label( string $own = '' ): string {
		$custom = '' !== $own ? $own : $this->settings->text( 'consent_text' );
		$label  = esc_html( '' !== $custom ? $custom : __( 'I agree to the processing of my personal data for the purpose of this donation.', 'donate-cz' ) );

		$links = array();
		foreach ( array(
			'privacy_page' => __( 'Privacy policy', 'donate-cz' ),
			'terms_page'   => __( 'Terms', 'donate-cz' ),
		) as $key => $text ) {
			$page = $this->settings->page( $key );
			$url  = $page > 0 && 'publish' === get_post_status( $page ) ? get_permalink( $page ) : false;
			if ( is_string( $url ) ) {
				$links[] = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $text ) . '</a>';
			}
		}
		return $label . ( array() !== $links ? ' (' . implode( ', ', $links ) . ')' : '' );
	}

	/**
	 * Text input with label and error slot.
	 *
	 * @param string         $uid          Instance ID.
	 * @param string         $name         Field name.
	 * @param string         $label        Label.
	 * @param string         $type         Input type.
	 * @param string         $autocomplete Autocomplete token.
	 * @param bool           $required     Required.
	 * @param int            $maxlength    Maximum length.
	 * @param string         $inputmode    Input mode.
	 * @param FormBlock|null $block        Block with placeholder, help and error message.
	 */
	private function input( string $uid, string $name, string $label, string $type, string $autocomplete, bool $required, int $maxlength, string $inputmode = '', ?FormBlock $block = null ): string {
		$id   = $uid . '-' . $name;
		$help = null === $block ? '' : $this->help( $id, $block );
		return '<div class="dcz-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . ( $required ? ' <span class="dcz-required" aria-hidden="true">*</span>' : '' ) . '</label>'
			. '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" autocomplete="' . esc_attr( $autocomplete ) . '" maxlength="' . (int) $maxlength . '"'
			. ( '' !== $inputmode ? ' inputmode="' . esc_attr( $inputmode ) . '"' : '' )
			. ( $required ? ' required aria-required="true"' : '' )
			. ( null === $block ? '' : $this->placeholder( $block ) . $this->message_attribute( $block ) )
			. ' aria-describedby="' . esc_attr( $id ) . '-error' . ( '' !== $help ? ' ' . esc_attr( $id ) . '-help' : '' ) . '">'
			. $help . self::error_slot( $uid, $name ) . '</div>';
	}

	/**
	 * Checkbox with label.
	 *
	 * @param string         $uid        Instance ID.
	 * @param string         $name       Field name.
	 * @param string         $label      Label (plain text, or escaped HTML when $label_html).
	 * @param string         $attributes Extra attributes (trusted, built here).
	 * @param bool           $label_html The label is already escaped HTML.
	 * @param FormBlock|null $block      Block with help text and default value.
	 * @param bool           $may_check  The block may check the box in advance (never for consents).
	 */
	private function checkbox( string $uid, string $name, string $label, string $attributes = '', bool $label_html = false, ?FormBlock $block = null, bool $may_check = true ): string {
		$id      = $uid . '-' . $name;
		$help    = null === $block ? '' : $this->help( $id, $block );
		$checked = $may_check && null !== $block && self::checked_by_default( $block );
		return '<div class="dcz-field dcz-field--check"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" aria-describedby="' . esc_attr( $id ) . '-error' . ( '' !== $help ? ' ' . esc_attr( $id ) . '-help' : '' ) . '" ' . $attributes . ( $checked ? ' checked' : '' ) . '>'
			. '<label for="' . esc_attr( $id ) . '">' . ( $label_html ? $label : esc_html( $label ) ) . '</label>'
			. $help . self::error_slot( $uid, $name ) . '</div>';
	}

	/**
	 * Whether a checkbox block is checked in advance ("Checked by default").
	 *
	 * @param FormBlock $block Block.
	 */
	private static function checked_by_default( FormBlock $block ): bool {
		return in_array( strtolower( $block->text( 'defaultValue' ) ), array( '1', 'yes', 'true', 'ano' ), true );
	}

	/**
	 * Error message container.
	 *
	 * @param string $uid  Instance ID.
	 * @param string $name Field.
	 */
	private static function error_slot( string $uid, string $name ): string {
		return '<p class="dcz-error" id="' . esc_attr( $uid . '-' . $name ) . '-error" data-dcz-error="' . esc_attr( $name ) . '" hidden></p>';
	}

	/**
	 * Suggested amounts for this form.
	 *
	 * @param FormOffer            $offer What the form offers.
	 * @param array<string, mixed> $args  Arguments.
	 * @return list<int>
	 */
	private function amounts( FormOffer $offer, array $args ): array {
		$suggested = $offer->amounts;
		$requested = array_map( 'intval', (array) $args['amounts'] );
		if ( array() === $requested ) {
			return $suggested;
		}
		$min = $offer->min;
		$max = $offer->max;
		$out = array();
		foreach ( $requested as $amount ) {
			$ok = in_array( $amount, $suggested, true ) || ( $offer->custom && $amount >= $min && $amount <= $max );
			if ( $ok && ! in_array( $amount, $out, true ) ) {
				$out[] = $amount;
			}
		}
		return array() === $out ? $suggested : array_slice( $out, 0, 8 );
	}

	/**
	 * Preselected amount.
	 *
	 * @param FormOffer            $offer   What the form offers.
	 * @param array<string, mixed> $args    Arguments.
	 * @param list<int>            $amounts Suggested amounts.
	 */
	private function default_amount( FormOffer $offer, array $args, array $amounts ): int {
		foreach ( array( (int) $args['default_amount'], $offer->default_amount ) as $candidate ) {
			if ( in_array( $candidate, $amounts, true ) || ( $candidate > 0 && $offer->custom && $candidate >= $offer->min && $candidate <= $offer->max ) ) {
				return $candidate;
			}
		}
		return $amounts[0] ?? $offer->min;
	}

	/**
	 * Methods for one-time and monthly donations in one list, each marked
	 * with the frequencies it serves (the script hides the others).
	 *
	 * @param list<array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int}> $once    One-time methods.
	 * @param list<array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int}> $monthly Monthly methods.
	 * @return list<array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int, once: bool, monthly: bool}>
	 */
	public static function merge_methods( array $once, array $monthly ): array {
		$out = array();
		foreach ( $once as $m ) {
			$out[ $m['id'] ] = $m + array(
				'once'    => true,
				'monthly' => false,
			);
		}
		foreach ( $monthly as $m ) {
			if ( isset( $out[ $m['id'] ] ) ) {
				$out[ $m['id'] ]['monthly'] = true;
			} else {
				$out[ $m['id'] ] = $m + array(
					'once'    => false,
					'monthly' => true,
				);
			}
		}
		return array_values( $out );
	}

	/**
	 * Frequencies offered, the default first.
	 *
	 * @param Campaign  $campaign  Campaign.
	 * @param FormOffer $offer     What the form offers.
	 * @param string    $attribute Shortcode "frequency".
	 * @param bool      $monthly   A payment method for monthly donations is available.
	 * @return list<string>
	 */
	private function frequencies( Campaign $campaign, FormOffer $offer, string $attribute, bool $monthly ): array {
		$allowed = $offer->frequencies;
		if ( ! $monthly ) {
			$allowed = array_values( array_diff( $allowed, array( 'monthly' ) ) );
		}
		$wanted = match ( $attribute ) {
			'once'            => array( 'once' ),
			'monthly'         => array( 'monthly' ),
			'monthly_default' => array( 'monthly', 'once' ),
			default           => 'monthly' === $campaign->get( 'default_frequency' ) ? array( 'monthly', 'once' ) : array( 'once', 'monthly' ),
		};
		$out = array_values( array_intersect( $wanted, $allowed ) );
		return array() === $out ? ( array() === $allowed ? array( 'once' ) : $allowed ) : $out;
	}

	/**
	 * Strings used by the script (translated on the server, no extra request).
	 *
	 * @return array<string, string>
	 */
	private function js_strings(): array {
		return array(
			'required'     => __( 'This field is required.', 'donate-cz' ),
			'email'        => __( 'Enter a valid e-mail address.', 'donate-cz' ),
			'invalid'      => __( 'Enter a valid value.', 'donate-cz' ),
			'amount'       => __( 'Enter the amount you want to give.', 'donate-cz' ),
			/* translators: %s: amount. */
			'amountMin'    => __( 'The minimum donation is %s.', 'donate-cz' ),
			/* translators: %s: amount. */
			'amountMax'    => __( 'The maximum donation is %s.', 'donate-cz' ),
			/* translators: %s: amount. */
			'cardMin'      => __( 'The minimum card payment is %s.', 'donate-cz' ),
			'zip'          => __( 'Enter a valid postal code (5 digits).', 'donate-cz' ),
			'consent'      => __( 'Please agree to the processing of your personal data.', 'donate-cz' ),
			'method'       => __( 'Choose a payment method.', 'donate-cz' ),
			/* translators: %s: amount. */
			'summaryOnce'  => __( 'You are giving %s.', 'donate-cz' ),
			/* translators: %s: amount. */
			'summaryMonth' => __( 'You are giving %s every month.', 'donate-cz' ),
			/* translators: %s: amount including the fee. */
			'summaryFee'   => __( 'Including the fee: %s.', 'donate-cz' ),
			/* translators: %s: rounded monthly amount, e.g. "260 Kč". */
			'summaryRound' => __( 'Monthly PayPal donations are rounded to whole tens of crowns: you will give %s every month.', 'donate-cz' ),
			'sending'      => __( 'Submitting…', 'donate-cz' ),
			'redirecting'  => __( 'Redirecting to the payment…', 'donate-cz' ),
			'network'      => __( 'The connection failed. Please check your internet connection and try again.', 'donate-cz' ),
			'generic'      => __( 'The donation could not be submitted. Please try again.', 'donate-cz' ),
			'fixErrors'    => __( 'Please check the highlighted fields.', 'donate-cz' ),
			'preview'      => __( 'Preview: the form cannot be submitted in the editor.', 'donate-cz' ),
			'checking'     => __( 'Checking the payment…', 'donate-cz' ),
		) + self::transfer_strings();
	}

	/**
	 * Texts of the bank transfer box (form and thank-you page).
	 *
	 * @return array<string, string>
	 */
	public static function transfer_strings(): array {
		return array(
			'transferTitle'    => __( 'Thank you! Please send the donation by bank transfer', 'donate-cz' ),
			'transferIntro'    => __( 'Use these details or scan the QR payment in your banking app. Please always fill in the variable symbol.', 'donate-cz' ),
			'transferStanding' => __( 'Please set up a monthly standing order with these details. The variable symbol stays the same every month.', 'donate-cz' ),
			'transferAccount'  => __( 'Account', 'donate-cz' ),
			'transferBank'     => __( 'Bank', 'donate-cz' ),
			'transferSymbol'   => __( 'Variable symbol', 'donate-cz' ),
			'transferAmount'   => __( 'Amount', 'donate-cz' ),
			'transferMessage'  => __( 'Message for the recipient', 'donate-cz' ),
			'transferQr'       => __( 'QR payment', 'donate-cz' ),
			'transferEmail'    => __( 'We have also sent these details to your e-mail.', 'donate-cz' ),
		);
	}

	/**
	 * Minimal inline CSS so the form stays usable when a builder prints the
	 * content after the stylesheet was due (spec 12.3 point 2). Printed once.
	 */
	public static function critical_css(): string {
		static $printed = false;
		if ( $printed ) {
			return '';
		}
		$printed = true;
		return '<style id="dcz-critical">.dcz-root [hidden]{display:none!important}.dcz-root .dcz-hp{position:absolute!important;left:-10000px!important;width:1px;height:1px;overflow:hidden}</style>';
	}
}
