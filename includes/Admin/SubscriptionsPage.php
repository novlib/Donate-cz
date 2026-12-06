<?php
/**
 * Monthly donations in the administration.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Payments\SubscriptionService;

defined( 'ABSPATH' ) || exit;

/**
 * List of subscriptions (spec 8.5, 13). The list is the admin app (M11b):
 * data from GET donate-cz/v1/admin/subscriptions (dcz_view_donations),
 * cancellation through POST …/subscriptions/{id}/cancel
 * (dcz_manage_donations, REST nonce, explicit confirmation).
 */
final class SubscriptionsPage {

	public const SLUG = 'donate-cz-subscriptions';

	/**
	 * Constructor.
	 *
	 * @param SubscriptionService $subscriptions Monthly donations that need action.
	 * @param AdminShell          $shell         Header and admin app.
	 */
	public function __construct(
		private SubscriptionService $subscriptions,
		private AdminShell $shell,
	) {
	}

	/**
	 * Admin notice while monthly donations need action (OPEN-QUESTIONS 76).
	 */
	public function attention_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			return;
		}
		$count = $this->subscriptions->attention_count();
		if ( 0 === $count ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s <a href="%3$s">%4$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of monthly donations. */
					_n( '%d monthly donation requires action.', '%d monthly donations require action.', $count, 'donate-cz' ),
					$count
				)
			),
			esc_html__( 'A newer monthly donation replaced it, but the gateway refused to cancel it, so the donor may be charged twice. Cancel it in the gateway administration.', 'donate-cz' ),
			esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
			esc_html__( 'Monthly donations', 'donate-cz' )
		);
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$this->shell->render_app( 'subscriptions', __( 'Monthly donations', 'donate-cz' ) );
	}
}
