<?php
/**
 * Overview (dashboard) screen.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Container;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Placeholder dashboard; statistics arrive with donations (M3) and reports (M8).
 */
final class OverviewPage {

	/**
	 * Constructor.
	 *
	 * @param Container $container Services.
	 */
	public function __construct( private Container $container ) {
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$mode = $this->container->get( Settings::class )->mode();

		echo '<div class="wrap"><h1>' . esc_html__( 'Donate CZ', 'donate-cz' ) . '</h1>';
		if ( Mode::Test === $mode ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Test mode is on. No real payments are processed.', 'donate-cz' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Donation statistics will appear here once the first donations arrive.', 'donate-cz' ) . '</p>';
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			printf(
				'<p><a class="button button-primary" href="%1$s">%2$s</a> <a class="button" href="%3$s">%4$s</a></p>',
				esc_url( admin_url( 'admin.php?page=' . Admin::SETTINGS_SLUG ) ),
				esc_html__( 'Settings', 'donate-cz' ),
				esc_url( admin_url( 'admin.php?page=' . Admin::TOOLS_SLUG ) ),
				esc_html__( 'System status', 'donate-cz' )
			);
		}
		echo '</div>';
	}
}
