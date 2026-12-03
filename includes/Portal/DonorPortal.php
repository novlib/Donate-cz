<?php
/**
 * The [donate_portal] page.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Portal;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Emails\Notifications;
use DonateCZ\Frontend\Assets;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Donor portal (spec 9): sign-in by e-mail link, donation history, monthly
 * donations with cancellation, sign-out. Works without a WordPress account.
 *
 * Security (spec 23.1):
 * - links are single use and expire; the token leaves the URL right away
 *   (redirect) and pages are sent with no-referrer and no-cache headers;
 * - the session cookie is HttpOnly, Secure on https and SameSite=Lax;
 * - every state change carries an HMAC of the session (CSRF) and checks
 *   that the subscription belongs to the signed-in donor (IDOR);
 * - a request for a link always gets the same answer.
 */
final class DonorPortal {

	public const COOKIE = 'dcz_portal';
	public const ACTION = 'dcz_portal';

	public const HISTORY_LIMIT = 50;

	/**
	 * Notices shown after a redirect (fixed keys, never free text).
	 */
	private const NOTICES = array( 'sent', 'invalid_link', 'cancelled', 'cancel_failed', 'logged_out', 'expired', 'denied' );

	/**
	 * Constructor.
	 *
	 * @param PortalAuth               $auth          Authentication.
	 * @param DonationStore            $store         Donations and subscriptions.
	 * @param SubscriptionService      $subscriptions Cancellation.
	 * @param Notifications            $notifications Sign-in e-mail.
	 * @param CampaignSource           $campaigns     Campaign titles.
	 * @param \Closure(): string       $ip_hash       Hashed client IP.
	 * @param \Closure(): string       $portal_url    URL of the portal page.
	 * @param \Closure(string): string $format_date   UTC datetime → local date.
	 * @param Assets|null              $assets        Front-end styles (null in tests).
	 */
	public function __construct(
		private PortalAuth $auth,
		private DonationStore $store,
		private SubscriptionService $subscriptions,
		private Notifications $notifications,
		private CampaignSource $campaigns,
		private \Closure $ip_hash,
		private \Closure $portal_url,
		private \Closure $format_date,
		private ?Assets $assets = null,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_shortcode( 'donate_portal', array( $this, 'shortcode' ) );
		add_action( 'template_redirect', array( $this, 'template_redirect' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle_post' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_post' ) );
	}

	/**
	 * Sign-in and management links; private headers for the portal page.
	 */
	public function template_redirect(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The token itself authenticates the link.
		$login  = isset( $_GET['dcz_login'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['dcz_login'] ) ) : null;
		$manage = isset( $_GET['dcz_manage'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['dcz_manage'] ) ) : null;
		$exp    = isset( $_GET['dcz_exp'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['dcz_exp'] ) ) : '';
		$sig    = isset( $_GET['dcz_sig'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['dcz_sig'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( null !== $login || null !== $manage ) {
			self::private_headers();
			$session = null !== $login ? $this->auth->login( $login ) : $this->auth->login_with_manage_link( $manage, $exp, $sig );
			if ( null === $session ) {
				$this->redirect( 'invalid_link' );
			}
			$this->set_cookie( $session, time() + PortalAuth::SESSION_TTL );
			$this->redirect( '' );
		}

		$page = get_queried_object_id();
		if ( $page > 0 && untrailingslashit( (string) get_permalink( $page ) ) === untrailingslashit( ( $this->portal_url )() ) ) {
			self::private_headers();
		}
	}

	/**
	 * Form posts (admin-post.php).
	 */
	public function handle_post(): void {
		self::private_headers();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by process() with the session HMAC.
		$post   = wp_unslash( $_POST );
		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) ) : null;
		$result = $this->process( $post, $cookie );
		if ( $result['clear_cookie'] ) {
			$this->set_cookie( '', time() - YEAR_IN_SECONDS );
		}
		$this->redirect( $result['notice'] );
	}

	/**
	 * Handles a submitted portal form.
	 *
	 * @param array<string, mixed> $post   Unslashed POST data.
	 * @param string|null          $cookie Session cookie.
	 * @return array{notice: string, clear_cookie: bool}
	 */
	public function process( array $post, ?string $cookie ): array {
		$action = is_string( $post['dcz_do'] ?? null ) ? $post['dcz_do'] : '';

		if ( 'request' === $action ) {
			// Honeypot: bots fill every field. The answer is the same as always.
			$honeypot = $post['dcz_website'] ?? '';
			if ( is_string( $honeypot ) && '' === trim( $honeypot ) ) {
				$email = is_string( $post['email'] ?? null ) ? sanitize_email( $post['email'] ) : '';
				$link  = $this->auth->request_link( $email, ( $this->ip_hash )() );
				if ( null !== $link ) {
					$this->notifications->send_portal_link( $link['donor_id'], add_query_arg( 'dcz_login', $link['token'], ( $this->portal_url )() ) );
				}
			}
			return array(
				'notice'       => 'sent',
				'clear_cookie' => false,
			);
		}

		$donor = $this->auth->donor( $cookie );
		if ( null === $donor || null === $cookie ) {
			return array(
				'notice'       => 'expired',
				'clear_cookie' => null !== $cookie,
			);
		}

		if ( 'logout' === $action && $this->auth->verify_csrf( $cookie, 'logout', $post['dcz_csrf'] ?? null ) ) {
			$this->auth->logout( $cookie );
			return array(
				'notice'       => 'logged_out',
				'clear_cookie' => true,
			);
		}

		if ( 'cancel' === $action ) {
			$public_id    = is_string( $post['subscription'] ?? null ) ? $post['subscription'] : '';
			$subscription = '' === $public_id ? null : $this->store->find_subscription( $public_id );
			if ( null === $subscription || $subscription->donor_id !== $donor || ! $this->auth->verify_csrf( $cookie, 'cancel|' . $public_id, $post['dcz_csrf'] ?? null ) ) {
				return array(
					'notice'       => 'denied',
					'clear_cookie' => false,
				);
			}
			return array(
				'notice'       => $this->subscriptions->cancel( $subscription, SubscriptionService::REASON_DONOR ) ? 'cancelled' : 'cancel_failed',
				'clear_cookie' => false,
			);
		}

		return array(
			'notice'       => 'denied',
			'clear_cookie' => false,
		);
	}

	/**
	 * [donate_portal] shortcode.
	 *
	 * @param mixed $atts Attributes (none).
	 */
	public function shortcode( mixed $atts = array() ): string {
		unset( $atts );
		$this->assets?->enqueue();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only.
		$notice = isset( $_GET['dcz_portal'] ) ? sanitize_key( wp_unslash( (string) $_GET['dcz_portal'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) ) : null;
		return $this->render( $cookie, $notice );
	}

	/**
	 * Portal HTML.
	 *
	 * @param string|null $cookie Session cookie.
	 * @param string      $notice Notice key.
	 */
	public function render( ?string $cookie, string $notice ): string {
		$donor = $this->auth->donor( $cookie );
		$html  = '<div class="dcz-root dcz-portal">' . self::notice( $notice );
		if ( null === $donor || null === $cookie ) {
			return $html . $this->login_form() . '</div>';
		}

		$html .= $this->subscriptions_html( $donor, $cookie );
		$html .= $this->history_html( $donor );
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-portal__logout">'
			. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', 'logout' ) . self::hidden( 'dcz_csrf', $this->auth->csrf( $cookie, 'logout' ) )
			. '<button type="submit" class="dcz-button dcz-button--secondary">' . esc_html__( 'Sign out', 'donate-cz' ) . '</button></form>';
		return $html . '</div>';
	}

	/**
	 * E-mail form for a sign-in link.
	 */
	private function login_form(): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-portal__login">'
			. '<p>' . esc_html__( 'Enter the e-mail address you used for your donation. We will send you a link to sign in.', 'donate-cz' ) . '</p>'
			. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', 'request' )
			. '<p class="dcz-hp" aria-hidden="true"><label for="dcz-portal-website">' . esc_html__( 'Leave this field empty', 'donate-cz' ) . '</label><input type="text" id="dcz-portal-website" name="dcz_website" value="" tabindex="-1" autocomplete="off"></p>'
			. '<p><label for="dcz-portal-email">' . esc_html__( 'E-mail', 'donate-cz' ) . '</label> '
			. '<input type="email" id="dcz-portal-email" name="email" required maxlength="191" autocomplete="email"></p>'
			. '<p><button type="submit" class="dcz-button">' . esc_html__( 'Send sign-in link', 'donate-cz' ) . '</button></p></form>';
	}

	/**
	 * Monthly donations of a donor.
	 *
	 * @param int    $donor  Donor.
	 * @param string $cookie Session.
	 */
	private function subscriptions_html( int $donor, string $cookie ): string {
		$subscriptions = $this->store->donor_subscriptions( $donor );
		$html          = '<h2>' . esc_html__( 'Monthly donations', 'donate-cz' ) . '</h2>';
		if ( array() === $subscriptions ) {
			return $html . '<p>' . esc_html__( 'You have no monthly donations.', 'donate-cz' ) . '</p>';
		}
		$html .= '<table class="dcz-portal__table"><thead><tr><th>' . esc_html__( 'Campaign', 'donate-cz' ) . '</th><th>' . esc_html__( 'Amount', 'donate-cz' ) . '</th><th>' . esc_html__( 'Status', 'donate-cz' ) . '</th><th>' . esc_html__( 'Next payment', 'donate-cz' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $subscriptions as $subscription ) {
			$cancel = '';
			if ( SubscriptionStatus::Pending === $subscription->status || $subscription->status->is_running() ) {
				$cancel = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
					. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', 'cancel' ) . self::hidden( 'subscription', $subscription->public_id )
					. self::hidden( 'dcz_csrf', $this->auth->csrf( $cookie, 'cancel|' . $subscription->public_id ) )
					. '<button type="submit" class="dcz-button dcz-button--secondary">' . esc_html__( 'Cancel monthly donation', 'donate-cz' ) . '</button></form>';
			}
			$html .= '<tr><td>' . esc_html( $this->campaign( $subscription->campaign_id ) ) . '</td>'
				. '<td>' . esc_html( $subscription->amount->format() ) . '</td>'
				. '<td>' . esc_html( $subscription->status->label() ) . '</td>'
				. '<td>' . esc_html( null === $subscription->next_payment_at ? '–' : ( $this->format_date )( $subscription->next_payment_at ) ) . '</td>'
				. '<td>' . $cancel . '</td></tr>';
		}
		return $html . '</tbody></table>';
	}

	/**
	 * Donation history of a donor.
	 *
	 * @param int $donor Donor.
	 */
	private function history_html( int $donor ): string {
		$donations = $this->store->donor_donations( $donor, self::HISTORY_LIMIT );
		$html      = '<h2>' . esc_html__( 'Your donations', 'donate-cz' ) . '</h2>';
		if ( array() === $donations ) {
			return $html . '<p>' . esc_html__( 'No donations yet.', 'donate-cz' ) . '</p>';
		}
		$html .= '<table class="dcz-portal__table"><thead><tr><th>' . esc_html__( 'Date', 'donate-cz' ) . '</th><th>' . esc_html__( 'Campaign', 'donate-cz' ) . '</th><th>' . esc_html__( 'Amount', 'donate-cz' ) . '</th><th>' . esc_html__( 'Status', 'donate-cz' ) . '</th></tr></thead><tbody>';
		foreach ( $donations as $donation ) {
			$type  = DonationType::OneTime === $donation->type ? '' : ' (' . __( 'monthly', 'donate-cz' ) . ')';
			$html .= '<tr><td>' . esc_html( ( $this->format_date )( $donation->paid_at ?? $donation->created_at ) ) . '</td>'
				. '<td>' . esc_html( $this->campaign( $donation->campaign_id ) . $type ) . '</td>'
				. '<td>' . esc_html( $donation->charged_amount()->format() ) . '</td>'
				. '<td>' . esc_html( $donation->status->label() ) . '</td></tr>';
		}
		return $html . '</tbody></table>';
	}

	/**
	 * Campaign title.
	 *
	 * @param int $id Campaign ID.
	 */
	private function campaign( int $id ): string {
		$campaign = $this->campaigns->find( $id );
		return null === $campaign ? '' : $campaign->title;
	}

	/**
	 * Notice HTML for a fixed key.
	 *
	 * @param string $key Notice key.
	 */
	private static function notice( string $key ): string {
		if ( ! in_array( $key, self::NOTICES, true ) ) {
			return '';
		}
		$messages = array(
			'sent'          => __( 'If the address belongs to a donor, we have sent a sign-in link to it. The link is valid for 30 minutes.', 'donate-cz' ),
			'invalid_link'  => __( 'The link is invalid, expired or has already been used. Ask for a new one below.', 'donate-cz' ),
			'cancelled'     => __( 'The monthly donation has been cancelled. Thank you for your support.', 'donate-cz' ),
			'cancel_failed' => __( 'The monthly donation could not be cancelled. Please try again later or contact us.', 'donate-cz' ),
			'logged_out'    => __( 'You have been signed out.', 'donate-cz' ),
			'expired'       => __( 'Your session has expired. Please sign in again.', 'donate-cz' ),
			'denied'        => __( 'The request could not be verified. Please try again.', 'donate-cz' ),
		);
		$class    = in_array( $key, array( 'cancel_failed', 'invalid_link', 'denied', 'expired' ), true ) ? 'dcz-notice dcz-notice--error' : 'dcz-notice';
		return '<p class="' . esc_attr( $class ) . '" role="status">' . esc_html( $messages[ $key ] ) . '</p>';
	}

	/**
	 * Hidden input.
	 *
	 * @param string $name  Name.
	 * @param string $value Value.
	 */
	private static function hidden( string $name, string $value ): string {
		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}

	/**
	 * No caching and no Referer (tokens must not leak to other sites).
	 */
	private static function private_headers(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page cache flag.
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
		}
	}

	/**
	 * Sets or clears the session cookie.
	 *
	 * @param string $value   Token ('' to clear).
	 * @param int    $expires Expiry.
	 */
	private function set_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$value,
			array(
				'expires'  => $expires,
				'path'     => defined( 'COOKIEPATH' ) && '' !== COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) ? (string) constant( 'COOKIE_DOMAIN' ) : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Redirects to the portal page (without any token) and stops.
	 *
	 * @param string $notice Notice key.
	 */
	private function redirect( string $notice ): never {
		$url = ( $this->portal_url )();
		wp_safe_redirect( '' === $notice ? $url : add_query_arg( 'dcz_portal', $notice, $url ), 303 );
		exit;
	}
}
