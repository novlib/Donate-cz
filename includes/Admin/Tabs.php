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
	 * A tab may carry a state dot ("status": ready, partial or none) with a
	 * short text for screen readers ("status_label") and a tooltip with the
	 * details ("status_title"); the dot differs in shape too, so the colour
	 * is never the only sign. Tabs with "row" 1 start a second row.
	 *
	 * @param string                                                                                                                                       $label Accessible name of the tab list.
	 * @param array<string, array{label: string, badge?: string, tone?: string, status?: string, status_label?: string, status_title?: string, row?: int}> $tabs  Tabs by key ([a-z0-9-]).
	 */
	public static function open( string $label, array $tabs ): void {
		echo '<div class="dcz-intabs" data-dcz-tabs data-dcz-unsaved="' . esc_attr__( 'unsaved changes', 'donate-cz' ) . '">';
		if ( count( $tabs ) < 2 ) {
			return;
		}
		$rows = array();
		foreach ( $tabs as $key => $tab ) {
			$second                          = isset( $tab['row'] ) && 1 === $tab['row'];
			$rows[ $second ? 1 : 0 ][ $key ] = $tab;
		}
		ksort( $rows );
		$split = count( $rows ) > 1;
		echo '<div class="dcz-intabs__list' . ( $split ? ' dcz-intabs__list--rows' : '' ) . '" role="tablist" aria-label="' . esc_attr( $label ) . '" data-dcz-tablist hidden>';
		foreach ( $rows as $row ) {
			if ( $split ) {
				echo '<div class="dcz-intabs__row" role="none">';
			}
			foreach ( $row as $key => $tab ) {
				self::tab( (string) $key, $tab );
			}
			if ( $split ) {
				echo '</div>';
			}
		}
		echo '</div>';
	}

	/**
	 * One tab button.
	 *
	 * @param string                                                                                                             $key Tab key.
	 * @param array{label: string, badge?: string, tone?: string, status?: string, status_label?: string, status_title?: string} $tab Tab.
	 */
	private static function tab( string $key, array $tab ): void {
		$key    = self::key( $key );
		$status = in_array( $tab['status'] ?? '', array( 'ready', 'partial', 'none' ), true ) ? (string) $tab['status'] : '';
		$title  = '' !== $status && '' !== ( $tab['status_title'] ?? '' ) ? ' title="' . esc_attr( (string) $tab['status_title'] ) . '"' : '';
		echo '<button type="button" class="dcz-intabs__tab" role="tab" id="dcz-tab-' . esc_attr( $key ) . '-button" aria-controls="dcz-tab-' . esc_attr( $key ) . '" aria-selected="false" tabindex="-1"' . $title . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $title is escaped above.
		if ( '' !== $status ) {
			echo '<span class="dcz-state-dot dcz-state-dot--' . esc_attr( $status ) . '" aria-hidden="true"></span>';
		}
		echo '<span>' . esc_html( $tab['label'] ) . '</span>';
		if ( '' !== $status && '' !== ( $tab['status_label'] ?? '' ) ) {
			echo '<span class="screen-reader-text">' . esc_html( '(' . (string) $tab['status_label'] . ')' ) . '</span>';
		}
		if ( '' !== ( $tab['badge'] ?? '' ) ) {
			echo ' <span class="dcz-badge dcz-badge--' . esc_attr( self::tone( $tab['tone'] ?? '' ) ) . '">' . esc_html( (string) $tab['badge'] ) . '</span>';
		}
		echo '<span class="dcz-intabs__dot" aria-hidden="true"></span></button>';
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
