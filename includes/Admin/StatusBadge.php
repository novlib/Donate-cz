<?php
/**
 * Status badge of PHP screens, the twin of src/admin/components/StatusBadge.js.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * One look for every status (donation, monthly donation, donor): an icon
 * and the text, coloured by tone (never colour alone). The map must match
 * TONES in the React component; a unit test compares the two.
 */
final class StatusBadge {

	/**
	 * Status → [tone, icon].
	 *
	 * @var array<string, array{0: string, 1: string}>
	 */
	public const TONES = array(
		'paid'               => array( 'success', 'check' ),
		'pending'            => array( 'warning', 'clock' ),
		'awaiting_transfer'  => array( 'warning', 'clock' ),
		'failed'             => array( 'error', 'cross' ),
		'abandoned'          => array( 'error', 'cross' ),
		'refunded'           => array( 'info', 'undo' ),
		'partially_refunded' => array( 'info', 'undo' ),
		'cancelled'          => array( 'neutral', 'dash' ),
		// Monthly donations.
		'active'             => array( 'success', 'check' ),
		'past_due'           => array( 'warning', 'clock' ),
		'expired'            => array( 'neutral', 'dash' ),
		'completed'          => array( 'info', 'check' ),
		// Donors.
		'restricted'         => array( 'warning', 'clock' ),
		'anonymized'         => array( 'neutral', 'dash' ),
	);

	/**
	 * Icon paths (same drawings as src/admin/components/Icon.js).
	 *
	 * @var array<string, string>
	 */
	private const ICONS = array(
		'check' => '<path d="M5 12l5 5 9-10"/>',
		'clock' => '<circle cx="12" cy="12" r="8"/><path d="M12 8v4l3 2"/>',
		'cross' => '<path d="M6 6l12 12M18 6L6 18"/>',
		'undo'  => '<path d="M9 14l-4-4 4-4M5 10h10a4 4 0 010 8h-3"/>',
		'dash'  => '<path d="M6 12h12"/>',
	);

	/**
	 * Tone and icon of a status; unknown statuses are neutral.
	 *
	 * @param string $status Status value.
	 * @return array{0: string, 1: string}
	 */
	public static function tone( string $status ): array {
		return self::TONES[ $status ] ?? array( 'neutral', 'dash' );
	}

	/**
	 * Escaped badge HTML.
	 *
	 * @param string $status Status value.
	 * @param string $label  Translated label (escaped here).
	 */
	public static function html( string $status, string $label ): string {
		[ $tone, $icon ] = self::tone( $status );
		return '<span class="dcz-badge dcz-badge--' . esc_attr( $tone ) . '" data-status="' . esc_attr( $status ) . '">'
			. '<svg class="dcz-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . self::ICONS[ $icon ] . '</svg>'
			. esc_html( $label ) . '</span>';
	}
}
