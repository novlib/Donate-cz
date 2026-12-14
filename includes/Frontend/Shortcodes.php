<?php
/**
 * Shortcodes [donate_form], [donate_progress], [donate_button].
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * Shortcodes return HTML (never echo) and work from any context: post
 * content, builder modules, widgets or do_shortcode() (spec 12.1, 12.3).
 */
final class Shortcodes {

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings  Settings.
	 * @param CampaignSource   $campaigns Campaigns.
	 * @param FormRenderer     $form      Form.
	 * @param ProgressRenderer $progress  Progress.
	 * @param Assets           $assets    Assets.
	 * @param \Closure(): int  $clock     Unix time.
	 */
	public function __construct(
		private Settings $settings,
		private CampaignSource $campaigns,
		private FormRenderer $form,
		private ProgressRenderer $progress,
		private Assets $assets,
		private \Closure $clock,
	) {
	}

	/**
	 * Registers the shortcodes.
	 */
	public function register(): void {
		add_shortcode( 'donate_cz_form', array( $this, 'campaign_form' ) );
		add_shortcode( 'donate_form', array( $this, 'form' ) );
		add_shortcode( 'donate_progress', array( $this, 'progress' ) );
		add_shortcode( 'donate_button', array( $this, 'button' ) );
	}

	/**
	 * Applies the per-shortcode attribute filter.
	 *
	 * @param string $tag  Shortcode.
	 * @param mixed  $atts Raw attributes.
	 * @return array<string, string>
	 */
	private static function atts( string $tag, mixed $atts ): array {
		$repaired = ShortcodeAtts::repair( $atts );
		/**
		 * Filters repaired shortcode attributes (dcz_shortcode_atts_donate_form, …).
		 *
		 * @param array<string, string> $repaired Attributes.
		 */
		return self::strings( apply_filters( 'dcz_shortcode_atts_' . $tag, $repaired ), $repaired );
	}

	/**
	 * Keeps scalar values of a filtered attribute array (third-party filters may return anything).
	 *
	 * @param mixed                 $value    Filtered value.
	 * @param array<string, string> $fallback Used when the value is not an array.
	 * @return array<string, string>
	 */
	private static function strings( mixed $value, array $fallback ): array {
		if ( ! is_array( $value ) ) {
			return $fallback;
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && is_scalar( $item ) ) {
				$out[ $key ] = (string) $item;
			}
		}
		return $out;
	}

	/**
	 * [donate_form].
	 *
	 * @param mixed $atts Attributes.
	 */
	public function form( mixed $atts = array() ): string {
		$this->assets->enqueue();
		$args = $this->form->parse_args( self::atts( 'donate_form', $atts ) );
		return Templates::wrap( 'form', $this->form->render( $this->campaigns->find( (int) $args['id'] ), $args, ( $this->clock )() ), $args );
	}

	/**
	 * [donate_cz_form id="a1b2c3"]: the form of one campaign by its form ID
	 * (OPEN-QUESTIONS 183). The other attributes are those of [donate_form].
	 * An unknown ID never falls back to the default campaign.
	 *
	 * @param mixed $atts Attributes.
	 */
	public function campaign_form( mixed $atts = array() ): string {
		$this->assets->enqueue();
		$atts       = self::atts( 'donate_cz_form', $atts );
		$form_id    = strtolower( trim( $atts['id'] ?? '' ) );
		$campaign   = Campaign::valid_form_id( $form_id ) ? $this->campaigns->find_by_form_id( $form_id ) : null;
		$atts['id'] = null === $campaign ? '' : (string) $campaign->id;
		$args       = $this->form->parse_args( $atts );
		return Templates::wrap( 'form', $this->form->render( $campaign, $args, ( $this->clock )() ), $args );
	}

	/**
	 * [donate_progress].
	 *
	 * @param mixed $atts Attributes.
	 */
	public function progress( mixed $atts = array() ): string {
		$args = ProgressRenderer::parse_args( self::atts( 'donate_progress', $atts ) );
		$id   = $args['id'] > 0 ? (int) $args['id'] : (int) $this->settings->get( 'default_campaign' );
		$c    = $this->campaigns->find( $id );
		if ( null === $c || ! $c->published ) {
			return '';
		}
		$this->assets->enqueue();
		return Templates::wrap( 'progress', $this->progress->render( $c, $args, ( $this->clock )() ), $args );
	}

	/**
	 * [donate_button]: opens the form in a modal dialog.
	 *
	 * @param mixed $atts Attributes.
	 */
	public function button( mixed $atts = array() ): string {
		$this->assets->enqueue();
		$atts = self::atts( 'donate_button', $atts );

		$form_atts = array(
			'id'          => (string) ShortcodeAtts::int( $atts, 'id' ),
			'show_goal'   => 'false',
			'show_title'  => 'true',
			'button_text' => '',
		);
		if ( isset( $atts['amount'] ) ) {
			$form_atts['default_amount'] = $atts['amount'];
		}
		if ( isset( $atts['frequency'] ) ) {
			$form_atts['frequency'] = $atts['frequency'];
		}
		if ( isset( $atts['theme'] ) ) {
			$form_atts['theme'] = $atts['theme'];
		}
		$args     = $this->form->parse_args( $form_atts );
		$campaign = $this->campaigns->find( (int) $args['id'] );
		if ( null === $campaign ) {
			return $this->form->render( null, $args, ( $this->clock )() );
		}

		$text  = ShortcodeAtts::text( $atts, 'text', 60 );
		$text  = '' !== $text ? $text : __( 'Donate', 'donate-cz' );
		$style = ShortcodeAtts::enum( $atts, 'style', array( 'primary', 'outline', 'link' ), 'primary' );
		$modal = FormRenderer::next_id() . '-modal';
		$form  = $this->form->render( $campaign, $args, ( $this->clock )() );
		$label = $modal . '-label';
		$class = trim( 'dcz-button dcz-button--' . $style . ' ' . ShortcodeAtts::classes( $atts ) );
		$theme = $this->form->theme_classes( (string) $args['theme'] );

		$html = '<span class="' . esc_attr( trim( 'dcz-root dcz-button-wrap ' . $theme ) ) . '">'
			. '<button type="button" class="' . esc_attr( $class ) . '" data-dcz-open="' . esc_attr( $modal ) . '" aria-haspopup="dialog">' . esc_html( $text ) . '</button>'
			. '</span>'
			. '<dialog class="' . esc_attr( trim( 'dcz-root dcz-modal ' . $theme ) ) . '" id="' . esc_attr( $modal ) . '" aria-labelledby="' . esc_attr( $label ) . '">'
			. '<div class="dcz-modal__inner">'
			. '<div class="dcz-modal__head"><span class="dcz-modal__title" id="' . esc_attr( $label ) . '">' . esc_html( $campaign->title ) . '</span>'
			. '<button type="button" class="dcz-modal__close" data-dcz-close aria-label="' . esc_attr__( 'Close', 'donate-cz' ) . '">&times;</button></div>'
			. $form
			. '</div></dialog>';
		return Templates::wrap( 'button', $html, $args );
	}
}
