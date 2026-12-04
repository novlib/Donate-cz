<?php
/**
 * Campaign progress markup.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Appearance\Appearance;
use DonateCZ\Domain\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * Renders [donate_progress]. The server prints the current value; with
 * live="true" the script refreshes it from the REST API (spec 12.4).
 */
final class ProgressRenderer {

	public const SHOW = array( 'amount', 'percent', 'donors', 'days_left' );

	/**
	 * Constructor.
	 *
	 * @param ProgressService $progress   Progress data.
	 * @param string          $api_base   REST base URL.
	 * @param Appearance|null $appearance Appearance presets (theme attribute).
	 */
	public function __construct( private ProgressService $progress, private string $api_base, private ?Appearance $appearance = null ) {
	}

	/**
	 * Parses [donate_progress] attributes.
	 *
	 * @param array<string, string> $atts Repaired attributes.
	 * @return array<string, mixed>
	 */
	public static function parse_args( array $atts ): array {
		$show = ShortcodeAtts::list( $atts, 'show', self::SHOW );
		return array(
			'id'    => ShortcodeAtts::int( $atts, 'id' ),
			'show'  => array() === $show ? self::SHOW : $show,
			'style' => ShortcodeAtts::enum( $atts, 'style', array( 'bar', 'circle' ), 'bar' ),
			'live'  => ShortcodeAtts::bool( $atts, 'live', false ),
			'class' => ShortcodeAtts::classes( $atts ),
			'theme' => sanitize_key( $atts['theme'] ?? '' ),
		);
	}

	/**
	 * Renders the progress.
	 *
	 * @param Campaign             $campaign Campaign.
	 * @param array<string, mixed> $args     Arguments (parse_args()).
	 * @param int                  $now      Unix time.
	 */
	public function render( Campaign $campaign, array $args, int $now ): string {
		$args = array_merge( self::parse_args( array() ), $args );
		$data = $this->progress->progress( $campaign, $now );
		$show = (array) $args['show'];

		$show_days  = in_array( 'days_left', $show, true ) && $campaign->get( 'show_days_left' ) && null !== $data['days_left'];
		$show_donor = in_array( 'donors', $show, true ) && $campaign->get( 'show_donor_count' );
		$has_goal   = 'none' !== $data['goal_type'] && $data['goal'] > 0;
		$label      = sprintf(
			/* translators: 1: raised amount, 2: goal. */
			__( '%1$s of %2$s', 'donate-cz' ),
			'donations_count' === $data['goal_type'] ? (string) $data['donations'] : $data['raised_formatted'],
			$data['goal_formatted']
		);

		$theme   = null === $this->appearance ? '' : $this->appearance->classes( (string) $args['theme'] );
		$classes = trim( 'dcz-root dcz-progress dcz-progress--' . $args['style'] . ' ' . $theme . ' ' . $args['class'] );
		$attrs   = '';
		if ( $args['live'] ) {
			$attrs = ' data-dcz-progress-live="' . esc_url( $this->api_base . 'campaigns/' . $campaign->id . '/progress' ) . '"';
		}

		$html = '<div class="' . esc_attr( $classes ) . '"' . $attrs . ' style="--dcz-progress:' . (int) $data['percent'] . '%">';
		if ( $has_goal ) {
			$html .= '<div class="dcz-progress__track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int) $data['percent'] . '" aria-label="' . esc_attr( $label ) . '"><div class="dcz-progress__bar" data-dcz-p="bar"></div></div>';
		}
		$html .= '<ul class="dcz-progress__stats">';
		if ( in_array( 'amount', $show, true ) ) {
			$html .= '<li><strong data-dcz-p="raised">' . esc_html( $data['raised_formatted'] ) . '</strong> ' . ( $has_goal && 'amount' === $data['goal_type'] ?
				/* translators: %s: goal amount. */
				esc_html( sprintf( __( 'raised of %s', 'donate-cz' ), $data['goal_formatted'] ) ) : esc_html__( 'raised', 'donate-cz' ) ) . '</li>';
		}
		if ( $has_goal && in_array( 'percent', $show, true ) ) {
			$html .= '<li><strong data-dcz-p="percent">' . (int) $data['percent'] . '&nbsp;%</strong></li>';
		}
		if ( $show_donor ) {
			$html .= '<li><strong data-dcz-p="donors">' . (int) $data['donors'] . '</strong> ' . esc_html( _n( 'donor', 'donors', (int) $data['donors'], 'donate-cz' ) ) . '</li>';
		}
		if ( $show_days ) {
			$html .= '<li><strong data-dcz-p="days">' . (int) $data['days_left'] . '</strong> ' . esc_html( _n( 'day left', 'days left', (int) $data['days_left'], 'donate-cz' ) ) . '</li>';
		}
		return $html . '</ul></div>';
	}
}
