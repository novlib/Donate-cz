<?php
/**
 * Tabs inside a settings screen (OPEN-QUESTIONS 158).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a tab list and panels for one form. Without JavaScript the tab
 * list stays hidden and every panel is shown with its heading, so nothing
 * depends on the script; assets/js/admin.js switches the panels, keeps the
 * tab in the address (#key), marks tabs with unsaved changes and opens the
 * tab of a field that fails the browser validation.
 */
final class Tabs {

	/**
	 * Starts the tabs: the container and the (hidden) tab list.
	 *
	 * @param string                                                             $label Accessible name of the tab list.
	 * @param array<string, array{label: string, badge?: string, tone?: string}> $tabs  Tabs by key ([a-z0-9-]).
	 */
	public static function open( string $label, array $tabs ): void {
		echo '<div class="dcz-intabs" data-dcz-tabs data-dcz-unsaved="' . esc_attr__( 'unsaved changes', 'donate-cz' ) . '">';
		if ( count( $tabs ) < 2 ) {
			return;
		}
		echo '<div class="dcz-intabs__list" role="tablist" aria-label="' . esc_attr( $label ) . '" data-dcz-tablist hidden>';
		foreach ( $tabs as $key => $tab ) {
			$key = self::key( $key );
			echo '<button type="button" class="dcz-intabs__tab" role="tab" id="dcz-tab-' . esc_attr( $key ) . '-button" aria-controls="dcz-tab-' . esc_attr( $key ) . '" aria-selected="false" tabindex="-1">';
			echo '<span>' . esc_html( $tab['label'] ) . '</span>';
			if ( '' !== ( $tab['badge'] ?? '' ) ) {
				echo ' <span class="dcz-badge dcz-badge--' . esc_attr( self::tone( $tab['tone'] ?? '' ) ) . '">' . esc_html( (string) $tab['badge'] ) . '</span>';
			}
			echo '<span class="dcz-intabs__dot" aria-hidden="true"></span></button>';
		}
		echo '</div>';
	}

	/**
	 * Starts one panel; its heading is visible only without the tab list.
	 *
	 * @param string $key   Tab key.
	 * @param string $label Heading.
	 */
	public static function panel( string $key, string $label ): void {
		$key = self::key( $key );
		echo '<section class="dcz-intabs__panel" id="dcz-tab-' . esc_attr( $key ) . '" role="tabpanel" aria-labelledby="dcz-tab-' . esc_attr( $key ) . '-button">';
		echo '<h2 class="dcz-intabs__title">' . esc_html( $label ) . '</h2>';
	}

	/**
	 * Ends one panel.
	 */
	public static function end_panel(): void {
		echo '</section>';
	}

	/**
	 * Ends the tabs.
	 */
	public static function close(): void {
		echo '</div>';
	}

	/**
	 * The save bar: one button for every tab of the form, kept in view, with
	 * a note that appears when something has changed.
	 *
	 * @param string $button Button text.
	 */
	public static function save_bar( string $button = '' ): void {
		echo '<div class="dcz-savebar">';
		echo '<span class="dcz-savebar__text" data-dcz-savebar-text hidden>' . esc_html__( 'You have unsaved changes.', 'donate-cz' ) . '</span>';
		echo '<button type="submit" class="button button-primary">' . esc_html( '' !== $button ? $button : __( 'Save changes', 'donate-cz' ) ) . '</button>';
		echo '</div>';
	}

	/**
	 * Safe tab key.
	 *
	 * @param string $key Key.
	 */
	public static function key( string $key ): string {
		$key = strtolower( (string) preg_replace( '/[^A-Za-z0-9-]+/', '-', $key ) );
		return '' === $key ? 'tab' : $key;
	}

	/**
	 * Allowed badge tone.
	 *
	 * @param string $tone Tone.
	 */
	private static function tone( string $tone ): string {
		return in_array( $tone, array( 'success', 'warning', 'error', 'info' ), true ) ? $tone : 'neutral';
	}
}
