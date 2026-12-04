<?php
/**
 * Monthly donations in the administration.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * List of subscriptions with a status filter and cancellation (spec 8.5,
 * 13). Viewing needs dcz_view_donations; cancelling needs
 * dcz_manage_donations and a nonce bound to the subscription.
 */
final class SubscriptionsPage {

	public const SLUG          = 'donate-cz-subscriptions';
	public const CANCEL_ACTION = 'dcz_cancel_subscription';
	public const PER_PAGE      = 30;

	/**
	 * Constructor.
	 *
	 * @param DonationStore       $store         Subscriptions and donors.
	 * @param CampaignSource      $campaigns     Campaign titles.
	 * @param SubscriptionService $subscriptions Cancellation.
	 */
	public function __construct(
		private DonationStore $store,
		private CampaignSource $campaigns,
		private SubscriptionService $subscriptions,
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
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::CANCEL_ACTION, array( $this, 'handle_cancel' ) );
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::VIEW_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$notice = isset( $_GET['dcz_notice'] ) ? sanitize_key( wp_unslash( $_GET['dcz_notice'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$status = null === SubscriptionStatus::tryFrom( $status ) ? '' : $status;
		$page   = $this->store->subscription_page( $status, $paged, self::PER_PAGE );

		echo '<div class="wrap"><h1>' . esc_html__( 'Monthly donations', 'donate-cz' ) . '</h1>';
		if ( 'cancelled' === $notice ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The monthly donation has been cancelled.', 'donate-cz' ) . '</p></div>';
		} elseif ( 'cancel_failed' === $notice ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The gateway did not cancel the monthly donation. Please try again or cancel it in the gateway administration.', 'donate-cz' ) . '</p></div>';
		}

		echo '<ul class="subsubsub">';
		$links = array( '' => __( 'All', 'donate-cz' ) );
		foreach ( SubscriptionStatus::cases() as $case ) {
			$links[ $case->value ] = $case->label();
		}
		$items = array();
		foreach ( $links as $value => $label ) {
			$url     = add_query_arg(
				array_filter(
					array(
						'page'   => self::SLUG,
						'status' => $value,
					)
				),
				admin_url( 'admin.php' )
			);
			$current = $value === $status ? ' class="current" aria-current="page"' : '';
			$items[] = '<li><a href="' . esc_url( $url ) . '"' . $current . '>' . esc_html( $label ) . '</a></li>';
		}
		echo implode( ' | ', $items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		echo '</ul>';

		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach ( array( __( 'Donor', 'donate-cz' ), __( 'Amount', 'donate-cz' ), __( 'Campaign', 'donate-cz' ), __( 'Gateway', 'donate-cz' ), __( 'Status', 'donate-cz' ), __( 'Payments', 'donate-cz' ), __( 'Next payment', 'donate-cz' ), __( 'Created', 'donate-cz' ), '' ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( array() === $page['items'] ) {
			echo '<tr><td colspan="9">' . esc_html__( 'No monthly donations found.', 'donate-cz' ) . '</td></tr>';
		}
		foreach ( $page['items'] as $subscription ) {
			$this->render_row( $subscription );
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $page['total'] / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * One table row.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	private function render_row( Subscription $subscription ): void {
		$donor    = $this->store->find_donor( $subscription->donor_id );
		$name     = trim( (string) ( $donor['first_name'] ?? '' ) . ' ' . (string) ( $donor['last_name'] ?? '' ) );
		$campaign = $this->campaigns->find( $subscription->campaign_id );
		$total    = null === $subscription->installments_total ? '' : ' / ' . $subscription->installments_total;

		echo '<tr><td>' . esc_html( $name ) . '<br><span class="description">' . esc_html( (string) ( $donor['email'] ?? '' ) ) . '</span></td>';
		echo '<td>' . esc_html( $subscription->amount->format() ) . '</td>';
		echo '<td>' . esc_html( null === $campaign ? '' : $campaign->title ) . '</td>';
		echo '<td>' . esc_html( $subscription->gateway ) . '<br><code>' . esc_html( (string) $subscription->gateway_subscription_id ) . '</code></td>';
		echo '<td>' . esc_html( $subscription->status->label() ) . ( '' !== $subscription->cancel_reason ? '<br><span class="description">' . esc_html( $subscription->cancel_reason ) . '</span>' : '' );
		if ( $this->subscriptions->needs_attention( $subscription ) ) {
			echo '<br><strong class="dcz-attention">' . esc_html__( 'Requires action', 'donate-cz' ) . '</strong> <span class="description">' . esc_html__( 'The gateway refused to cancel it. Cancel it in the gateway administration.', 'donate-cz' ) . '</span>';
		}
		echo '</td>';
		echo '<td>' . esc_html( $subscription->installments_paid . $total ) . ( $subscription->failed_attempts > 0 ? '<br><span class="description">' . esc_html( sprintf( /* translators: %d: number of failed payments. */ _n( '%d failed', '%d failed', $subscription->failed_attempts, 'donate-cz' ), $subscription->failed_attempts ) ) . '</span>' : '' ) . '</td>';
		echo '<td>' . esc_html( null === $subscription->next_payment_at ? '–' : self::local_date( $subscription->next_payment_at ) ) . '</td>';
		echo '<td>' . esc_html( self::local_date( $subscription->created_at ) ) . '</td><td>';
		if ( ! $subscription->status->is_final() && current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::CANCEL_ACTION ) . '">';
			echo '<input type="hidden" name="subscription" value="' . esc_attr( $subscription->public_id ) . '">';
			wp_nonce_field( self::CANCEL_ACTION . '_' . $subscription->public_id );
			echo '<label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'Confirm', 'donate-cz' ) . '</label> ';
			echo '<button type="submit" class="button">' . esc_html__( 'Cancel monthly donation', 'donate-cz' ) . '</button></form>';
		}
		echo '</td></tr>';
	}

	/**
	 * Handles the cancel form.
	 */
	public function handle_cancel(): void {
		// Capability first: no lookup for users who may not manage donations.
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$public_id    = isset( $_POST['subscription'] ) ? sanitize_text_field( wp_unslash( $_POST['subscription'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below, bound to this subscription.
		$subscription = '' === $public_id ? null : $this->store->find_subscription( $public_id );
		if ( null === $subscription ) {
			wp_die( esc_html__( 'The monthly donation does not exist.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}
		check_admin_referer( self::CANCEL_ACTION . '_' . $subscription->public_id );
		if ( '1' !== ( isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
			exit;
		}
		$ok = $this->subscriptions->cancel( $subscription, SubscriptionService::REASON_ADMIN );
		wp_safe_redirect( add_query_arg( 'dcz_notice', $ok ? 'cancelled' : 'cancel_failed', admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * UTC datetime in the site's time zone.
	 *
	 * @param string $utc UTC datetime.
	 */
	private static function local_date( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );
		return false === $time ? $utc : (string) wp_date( (string) get_option( 'date_format' ), $time );
	}
}
