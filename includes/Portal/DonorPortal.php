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
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Receipt;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Donations\DonationService;
use DonateCZ\Emails\Notifications;
use DonateCZ\Frontend\Assets;
use DonateCZ\Payments\Gateways\PayPalGateway;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Receipts\ReceiptDownload;
use DonateCZ\Receipts\ReceiptService;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Donor portal (spec 9): sign-in by e-mail link, donation history, monthly
 * donations with cancellation, sign-out. Works without a WordPress account.
 *
 * The management link from e-mails opens a separate page for one monthly
 * donation (owner decision, OPEN-QUESTIONS 63): it shows no personal data
 * and only allows cancelling, changing the amount, paying with another
 * card or renewing it. Everything else needs a sign-in link.
 *
 * Security (spec 23.1):
 * - links are single use and expire; the sign-in token leaves the URL right
 *   away (redirect) and pages are sent with no-referrer and no-cache headers;
 * - the session cookie is HttpOnly, Secure on https and SameSite=Lax;
 * - every portal state change carries an HMAC of the session (CSRF) and
 *   checks that the subscription belongs to the signed-in donor (IDOR);
 * - management actions carry the signed link itself, a secret a foreign
 *   site does not know (CSRF), and are rate limited;
 * - a request for a link always gets the same answer.
 */
final class DonorPortal {

	public const COOKIE = 'dcz_portal';
	public const ACTION = 'dcz_portal';

	public const HISTORY_LIMIT = 50;

	/**
	 * Query and form fields of the signed management link.
	 */
	public const MANAGE_FIELDS = array( 'dcz_manage', 'dcz_exp', 'dcz_sig' );

	/**
	 * Notices shown after a redirect (fixed keys, never free text).
	 */
	private const NOTICES = array( 'sent', 'invalid_link', 'cancelled', 'cancel_failed', 'logged_out', 'expired', 'denied', 'amount_changed', 'amount_failed', 'amount_invalid', 'unavailable', 'limited', 'annual_on', 'annual_off', 'receipt_failed', 'invalid_code' );

	/**
	 * Constructor.
	 *
	 * @param PortalAuth               $auth          Authentication.
	 * @param DonationStore            $store         Donations and subscriptions.
	 * @param SubscriptionService      $subscriptions Cancellation and amount changes.
	 * @param DonationService          $donations     New monthly donations.
	 * @param Notifications            $notifications Sign-in e-mail.
	 * @param CampaignSource           $campaigns     Campaign titles.
	 * @param \Closure(): string       $ip_hash       Hashed client IP.
	 * @param \Closure(): string       $portal_url    URL of the portal page.
	 * @param \Closure(string): string $format_date   UTC datetime → local date.
	 * @param \Closure(): int          $clock         Unix time.
	 * @param Assets|null              $assets        Front-end styles (null in tests).
	 * @param ReceiptService|null      $receipts      Donation receipts (null = not offered).
	 */
	public function __construct(
		private PortalAuth $auth,
		private DonationStore $store,
		private SubscriptionService $subscriptions,
		private DonationService $donations,
		private Notifications $notifications,
		private CampaignSource $campaigns,
		private \Closure $ip_hash,
		private \Closure $portal_url,
		private \Closure $format_date,
		private \Closure $clock,
		private ?Assets $assets = null,
		private ?ReceiptService $receipts = null,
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
	 * Sign-in links; private headers for the portal and management pages.
	 */
	public function template_redirect(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The token itself authenticates the link.
		$login  = isset( $_GET['dcz_login'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['dcz_login'] ) ) : null;
		$manage = isset( $_GET['dcz_manage'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( null !== $login ) {
			self::private_headers();
			$session = $this->auth->login( $login );
			if ( null === $session ) {
				$this->redirect( 'invalid_link' );
			}
			$this->set_cookie( $session, time() + PortalAuth::SESSION_TTL );
			$this->redirect( '' );
		}

		$page = get_queried_object_id();
		if ( $manage || ( $page > 0 && untrailingslashit( (string) get_permalink( $page ) ) === untrailingslashit( ( $this->portal_url )() ) ) ) {
			self::private_headers();
		}
	}

	/**
	 * Form posts (admin-post.php).
	 */
	public function handle_post(): void {
		self::private_headers();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by process() with the session HMAC or the signed link.
		$post   = wp_unslash( $_POST );
		$cookie = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) ) : null;
		if ( 'receipt' === ( $post['dcz_do'] ?? '' ) ) {
			$this->download( $post, $cookie );
		}
		$result = $this->process( $post, $cookie );
		if ( $result['clear_cookie'] ) {
			$this->set_cookie( '', time() - YEAR_IN_SECONDS );
		}
		if ( '' !== $result['session'] ) {
			$this->set_cookie( $result['session'], time() + PortalAuth::SESSION_TTL );
		}
		if ( '' !== $result['redirect'] ) {
			// A gateway payment page, checked by the gateway adapter (its own hosts only).
			wp_redirect( $result['redirect'], 303 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- External gateway URL validated by the adapter.
			exit;
		}
		$this->redirect( $result['notice'], $result['manage'] );
	}

	/**
	 * Handles a submitted portal form.
	 *
	 * @param array<string, mixed> $post   Unslashed POST data.
	 * @param string|null          $cookie Session cookie.
	 * @return array{notice: string, clear_cookie: bool, manage: array<string, string>, redirect: string, session: string}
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
					$this->notifications->send_portal_link( $link['donor_id'], add_query_arg( 'dcz_login', $link['token'], ( $this->portal_url )() ), $link['code'] );
				}
			}
			return self::result( 'sent' );
		}

		if ( 'code' === $action ) {
			$login = $this->auth->login_with_code( $post['email'] ?? null, $post['code'] ?? null, ( $this->ip_hash )() );
			if ( '' === $login['session'] ) {
				return self::result( 'limited' === $login['error'] ? 'limited' : 'invalid_code' );
			}
			$result            = self::result( '' );
			$result['session'] = $login['session'];
			return $result;
		}

		if ( str_starts_with( $action, 'm_' ) ) {
			return $this->process_manage( $action, $post );
		}

		$donor = $this->auth->donor( $cookie );
		if ( null === $donor || null === $cookie ) {
			return self::result( 'expired', null !== $cookie );
		}

		if ( 'logout' === $action && $this->auth->verify_csrf( $cookie, 'logout', $post['dcz_csrf'] ?? null ) ) {
			$this->auth->logout( $cookie );
			return self::result( 'logged_out', true );
		}

		if ( 'annual' === $action && null !== $this->receipts && $this->auth->verify_csrf( $cookie, 'annual', $post['dcz_csrf'] ?? null ) ) {
			$wanted = '1' === ( $post['annual'] ?? '' );
			$this->receipts->choose_annual( $donor, $wanted );
			return self::result( $wanted ? 'annual_on' : 'annual_off' );
		}

		if ( 'cancel' === $action ) {
			$public_id    = is_string( $post['subscription'] ?? null ) ? $post['subscription'] : '';
			$subscription = '' === $public_id ? null : $this->store->find_subscription( $public_id );
			if ( null === $subscription || $subscription->donor_id !== $donor || ! $this->auth->verify_csrf( $cookie, 'cancel|' . $public_id, $post['dcz_csrf'] ?? null ) ) {
				return self::result( 'denied' );
			}
			return self::result( $this->subscriptions->cancel( $subscription, SubscriptionService::REASON_DONOR ) ? 'cancelled' : 'cancel_failed' );
		}

		return self::result( 'denied' );
	}

	/**
	 * Actions of the management page (signed link, no session).
	 *
	 * @param string               $action m_cancel, m_amount, m_restart or m_login.
	 * @param array<string, mixed> $post   Unslashed POST data.
	 * @return array{notice: string, clear_cookie: bool, manage: array<string, string>, redirect: string, session: string}
	 */
	private function process_manage( string $action, array $post ): array {
		$args         = self::manage_fields( $post );
		$subscription = $this->auth->managed_subscription( $args['dcz_manage'], $args['dcz_exp'], $args['dcz_sig'] );
		if ( null === $subscription ) {
			return self::result( 'invalid_link' );
		}
		$ip = ( $this->ip_hash )();
		if ( ! $this->auth->manage_hit( $subscription, $ip ) ) {
			return self::result( 'limited', false, $args );
		}

		switch ( $action ) {
			case 'm_cancel':
				if ( ! self::can_cancel( $subscription ) ) {
					return self::result( 'denied', false, $args );
				}
				return self::result( $this->subscriptions->cancel( $subscription, SubscriptionService::REASON_DONOR ) ? 'cancelled' : 'cancel_failed', false, $args );

			case 'm_amount':
				$amount = self::amount( $post['amount'] ?? null );
				if ( null === $amount || ! $subscription->status->is_running() || null !== $this->donations->monthly_amount_error( $subscription, $amount ) ) {
					return self::result( 'amount_invalid', false, $args );
				}
				$changed = $this->subscriptions->change_amount( $subscription, Money::of( $amount, $subscription->amount->currency ), SubscriptionService::REASON_DONOR );
				if ( SubscriptionService::AMOUNT_NEEDS_NEW === $changed ) {
					return $this->restart( $subscription, $amount, $args );
				}
				return self::result( SubscriptionService::AMOUNT_FAILED === $changed ? 'amount_failed' : 'amount_changed', false, $args );

			case 'm_restart':
				if ( ! self::can_restart( $subscription ) ) {
					return self::result( 'denied', false, $args );
				}
				$amount = null;
				if ( isset( $post['amount'] ) && '' !== $post['amount'] ) {
					$amount = self::amount( $post['amount'] );
					if ( null === $amount ) {
						return self::result( 'amount_invalid', false, $args );
					}
				}
				return $this->restart( $subscription, $amount, $args );

			case 'm_login':
				$link = $this->auth->link_for_subscription( $subscription, $ip );
				if ( null !== $link ) {
					$this->notifications->send_portal_link( $link['donor_id'], add_query_arg( 'dcz_login', $link['token'], ( $this->portal_url )() ), $link['code'] );
				}
				return self::result( 'sent', false, $args );
		}
		return self::result( 'denied', false, $args );
	}

	/**
	 * Starts a new monthly donation and sends the donor to the gateway.
	 *
	 * @param Subscription          $subscription Old monthly donation.
	 * @param int|null              $amount       New amount in haléře (null = the same).
	 * @param array<string, string> $args         Signed link.
	 * @return array{notice: string, clear_cookie: bool, manage: array<string, string>, redirect: string, session: string}
	 */
	private function restart( Subscription $subscription, ?int $amount, array $args ): array {
		$outcome  = $this->donations->restart( $subscription, $amount, ( $this->ip_hash )(), determine_locale(), ( $this->clock )() );
		$redirect = $outcome->body['redirect'] ?? '';
		if ( 200 !== $outcome->status || ! is_string( $redirect ) || '' === $redirect ) {
			$code = $outcome->body['code'] ?? '';
			return self::result( 'invalid' === $code ? 'amount_invalid' : 'unavailable', false, $args );
		}
		$result             = self::result( '', false, $args );
		$result['redirect'] = $redirect;
		return $result;
	}

	/**
	 * [donate_portal] shortcode.
	 *
	 * @param mixed $atts Attributes (none).
	 */
	public function shortcode( mixed $atts = array() ): string {
		unset( $atts );
		$this->assets?->enqueue();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display only; the signed link is verified.
		$notice = isset( $_GET['dcz_portal'] ) ? sanitize_key( wp_unslash( (string) $_GET['dcz_portal'] ) ) : '';
		$manage = array();
		foreach ( self::MANAGE_FIELDS as $field ) {
			if ( isset( $_GET[ $field ] ) ) {
				$manage[ $field ] = sanitize_text_field( wp_unslash( (string) $_GET[ $field ] ) );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( array() !== $manage ) {
			return $this->render_manage( self::manage_fields( $manage ), $notice );
		}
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
			return $html . ( in_array( $notice, array( 'sent', 'invalid_code', 'limited' ), true ) ? $this->code_form() : '' ) . $this->login_form() . '</div>';
		}

		$html .= $this->subscriptions_html( $donor, $cookie );
		$html .= $this->history_html( $donor );
		$html .= $this->receipts_html( $donor, $cookie );
		$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-portal__logout">'
			. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', 'logout' ) . self::hidden( 'dcz_csrf', $this->auth->csrf( $cookie, 'logout' ) )
			. '<button type="submit" class="dcz-button dcz-button--secondary">' . esc_html__( 'Sign out', 'donate-cz' ) . '</button></form>';
		return $html . '</div>';
	}

	/**
	 * Management page of one monthly donation (signed link). Shows no
	 * personal data.
	 *
	 * @param array<string, string> $args   Signed link.
	 * @param string                $notice Notice key.
	 */
	public function render_manage( array $args, string $notice ): string {
		$subscription = $this->auth->managed_subscription( $args['dcz_manage'], $args['dcz_exp'], $args['dcz_sig'] );
		$html         = '<div class="dcz-root dcz-portal dcz-portal--manage">';
		if ( null === $subscription ) {
			return $html . self::notice( 'invalid_link' ) . $this->login_form() . '</div>';
		}
		$html .= self::notice( $notice ) . '<h2>' . esc_html__( 'Your monthly donation', 'donate-cz' ) . '</h2>'
			. '<dl class="dcz-portal__summary">'
			. '<dt>' . esc_html__( 'Campaign', 'donate-cz' ) . '</dt><dd>' . esc_html( $this->campaign( $subscription->campaign_id ) ) . '</dd>'
			. '<dt>' . esc_html__( 'Amount', 'donate-cz' ) . '</dt><dd>' . esc_html( $subscription->amount->format() ) . '</dd>'
			. '<dt>' . esc_html__( 'Status', 'donate-cz' ) . '</dt><dd>' . esc_html( $subscription->status->label() ) . '</dd>'
			. '<dt>' . esc_html__( 'Next payment', 'donate-cz' ) . '</dt><dd>' . esc_html( null === $subscription->next_payment_at ? '–' : ( $this->format_date )( $subscription->next_payment_at ) ) . '</dd>'
			. '</dl>';

		$paypal = PayPalGateway::ID === $subscription->gateway;
		$note   = $paypal ? '<p class="dcz-portal__note">' . esc_html__( 'PayPal asks you to approve the new amount, and monthly PayPal amounts are rounded to whole tens of crowns.', 'donate-cz' ) . '</p>' : '';

		if ( $subscription->status->is_running() ) {
			$html .= $this->manage_form( $args, 'm_amount', __( 'Change amount', 'donate-cz' ), $this->amount_field( $subscription ) . $note );
		}
		if ( SubscriptionStatus::PastDue === $subscription->status ) {
			$html .= $this->manage_form( $args, 'm_restart', __( 'Pay with another card', 'donate-cz' ), '<p>' . esc_html__( 'The last payment did not go through. You can start the monthly donation again with another card; the current one ends once the new one is paid.', 'donate-cz' ) . '</p>' );
		}
		if ( self::can_restart( $subscription ) && ! $subscription->status->is_running() ) {
			$html .= $this->manage_form( $args, 'm_restart', __( 'Renew monthly donation', 'donate-cz' ), $this->amount_field( $subscription ) . $note );
		}
		if ( self::can_cancel( $subscription ) ) {
			$html .= $this->manage_form( $args, 'm_cancel', __( 'Cancel monthly donation', 'donate-cz' ), '', 'dcz-button--secondary' );
		}
		$html .= $this->manage_form( $args, 'm_login', __( 'Send me a sign-in link', 'donate-cz' ), '<p>' . esc_html__( 'Your other donations and personal details are shown after you sign in with a link we send to your e-mail.', 'donate-cz' ) . '</p>', 'dcz-button--secondary' );
		return $html . '</div>';
	}

	/**
	 * A form of the management page.
	 *
	 * @param array<string, string> $args   Signed link.
	 * @param string                $action Action.
	 * @param string                $label  Button label.
	 * @param string                $inner  Escaped HTML before the button.
	 * @param string                $button Extra button class.
	 */
	private function manage_form( array $args, string $action, string $label, string $inner, string $button = '' ): string {
		$html = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-portal__action">'
			. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', $action );
		foreach ( self::MANAGE_FIELDS as $field ) {
			$html .= self::hidden( $field, $args[ $field ] );
		}
		return $html . $inner . '<p><button type="submit" class="' . esc_attr( trim( 'dcz-button ' . $button ) ) . '">' . esc_html( $label ) . '</button></p></form>';
	}

	/**
	 * Amount input (whole crowns).
	 *
	 * @param Subscription $subscription Subscription.
	 */
	private function amount_field( Subscription $subscription ): string {
		$id = 'dcz-manage-amount-' . substr( $subscription->public_id, 0, 8 );
		return '<p><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Monthly amount (CZK)', 'donate-cz' ) . '</label> '
			. '<input type="number" id="' . esc_attr( $id ) . '" name="amount" min="1" step="1" inputmode="numeric" required value="' . esc_attr( (string) intdiv( $subscription->amount->amount, 100 ) ) . '"></p>';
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
	 * Form for the 6-digit code from the sign-in e-mail.
	 */
	private function code_form(): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-portal__code">'
			. '<p>' . esc_html__( 'You can also sign in with the 6-digit code from the e-mail.', 'donate-cz' ) . '</p>'
			. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', 'code' )
			. '<p><label for="dcz-portal-code-email">' . esc_html__( 'E-mail', 'donate-cz' ) . '</label> '
			. '<input type="email" id="dcz-portal-code-email" name="email" required maxlength="191" autocomplete="email"></p>'
			. '<p><label for="dcz-portal-code">' . esc_html__( 'Code', 'donate-cz' ) . '</label> '
			. '<input type="text" id="dcz-portal-code" name="code" required inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code"></p>'
			. '<p><button type="submit" class="dcz-button">' . esc_html__( 'Sign in', 'donate-cz' ) . '</button></p></form>';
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
			$actions = '';
			if ( self::can_cancel( $subscription ) || self::can_restart( $subscription ) ) {
				$actions = '<a href="' . esc_url( add_query_arg( $this->auth->manage_args( $subscription ), ( $this->portal_url )() ) ) . '">' . esc_html__( 'Manage', 'donate-cz' ) . '</a>';
			}
			if ( self::can_cancel( $subscription ) ) {
				$actions .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
					. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', 'cancel' ) . self::hidden( 'subscription', $subscription->public_id )
					. self::hidden( 'dcz_csrf', $this->auth->csrf( $cookie, 'cancel|' . $subscription->public_id ) )
					. '<button type="submit" class="dcz-button dcz-button--secondary">' . esc_html__( 'Cancel monthly donation', 'donate-cz' ) . '</button></form>';
			}
			$html .= '<tr><td>' . esc_html( $this->campaign( $subscription->campaign_id ) ) . '</td>'
				. '<td>' . esc_html( $subscription->amount->format() ) . '</td>'
				. '<td>' . esc_html( $subscription->status->label() ) . '</td>'
				. '<td>' . esc_html( null === $subscription->next_payment_at ? '–' : ( $this->format_date )( $subscription->next_payment_at ) ) . '</td>'
				. '<td>' . $actions . '</td></tr>';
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
	 * The donor's own valid receipt for a portal download form, or null
	 * (no session, someone else's receipt, cancelled, bad CSRF token).
	 *
	 * @param array<string, mixed> $post   Unslashed POST data.
	 * @param string|null          $cookie Session cookie.
	 */
	public function receipt_for( array $post, ?string $cookie ): ?Receipt {
		$donor = $this->auth->donor( $cookie );
		if ( null === $this->receipts || null === $donor || null === $cookie ) {
			return null;
		}
		$public_id = is_string( $post['receipt'] ?? null ) ? $post['receipt'] : '';
		$receipt   = $this->receipts->find( $public_id );
		if ( null === $receipt || $receipt->donor_id !== $donor || ! $receipt->is_valid() || ! $this->auth->verify_csrf( $cookie, 'receipt|' . $public_id, $post['dcz_csrf'] ?? null ) ) {
			return null;
		}
		return $receipt;
	}

	/**
	 * Streams the donor's receipt, or returns to the portal with an error.
	 *
	 * @param array<string, mixed> $post   Unslashed POST data.
	 * @param string|null          $cookie Session cookie.
	 */
	private function download( array $post, ?string $cookie ): never {
		$receipt = $this->receipt_for( $post, $cookie );
		if ( null === $receipt || null === $this->receipts ) {
			$this->redirect( null === $this->auth->donor( $cookie ) ? 'expired' : 'denied' );
		}
		try {
			$pdf = $this->receipts->pdf( $receipt );
		} catch ( \Throwable $e ) {
			$this->redirect( 'receipt_failed' );
		}
		$this->receipts->downloaded( $receipt, 'donor' );
		ReceiptDownload::send( $pdf, ReceiptService::file_name( $receipt ) );
	}

	/**
	 * Receipts of the donor with download buttons and the annual choice.
	 *
	 * @param int    $donor  Donor.
	 * @param string $cookie Session.
	 */
	private function receipts_html( int $donor, string $cookie ): string {
		if ( null === $this->receipts || ! $this->receipts->enabled() ) {
			return '';
		}
		$html  = '<h2>' . esc_html__( 'Donation receipts', 'donate-cz' ) . '</h2>';
		$valid = array_values( array_filter( $this->receipts->for_donor( $donor ), static fn( Receipt $r ): bool => $r->is_valid() ) );
		if ( array() === $valid ) {
			$html .= '<p>' . esc_html__( 'No donation receipts yet.', 'donate-cz' ) . '</p>';
		} else {
			$html .= '<table class="dcz-portal__table"><thead><tr><th>' . esc_html__( 'Number', 'donate-cz' ) . '</th><th>' . esc_html__( 'Year', 'donate-cz' ) . '</th><th>' . esc_html__( 'Amount', 'donate-cz' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Download', 'donate-cz' ) . '</span></th></tr></thead><tbody>';
			foreach ( $valid as $receipt ) {
				$html .= '<tr><td>' . esc_html( $receipt->number ) . '</td><td>' . esc_html( (string) $receipt->year ) . '</td>'
					. '<td>' . esc_html( Money::of( $receipt->total_amount, $receipt->currency )->format() ) . '</td>'
					. '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
					. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', 'receipt' ) . self::hidden( 'receipt', $receipt->public_id )
					. self::hidden( 'dcz_csrf', $this->auth->csrf( $cookie, 'receipt|' . $receipt->public_id ) )
					. '<button type="submit" class="dcz-button dcz-button--secondary">' . esc_html__( 'Download PDF', 'donate-cz' ) . '</button></form></td></tr>';
			}
			$html .= '</tbody></table>';
		}

		$wanted = $this->receipts->wants_annual( $donor );
		return $html . '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dcz-portal__annual">'
			. self::hidden( 'action', self::ACTION ) . self::hidden( 'dcz_do', 'annual' ) . self::hidden( 'annual', $wanted ? '0' : '1' )
			. self::hidden( 'dcz_csrf', $this->auth->csrf( $cookie, 'annual' ) )
			. '<p>' . esc_html( $wanted ? __( 'You receive an annual donation receipt every January.', 'donate-cz' ) : __( 'Would you like an annual donation receipt for all your donations every January?', 'donate-cz' ) ) . '</p>'
			. '<button type="submit" class="dcz-button dcz-button--secondary">' . esc_html( $wanted ? __( 'Stop annual receipts', 'donate-cz' ) : __( 'Send me annual receipts', 'donate-cz' ) ) . '</button></form>';
	}

	/**
	 * Whether a monthly donation can still be cancelled.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	private static function can_cancel( Subscription $subscription ): bool {
		return SubscriptionStatus::Pending === $subscription->status || $subscription->status->is_running();
	}

	/**
	 * Whether a new monthly donation can be started from this one: after a
	 * failed payment (another card), or to renew a cancelled or expired one.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	private static function can_restart( Subscription $subscription ): bool {
		return in_array( $subscription->status, array( SubscriptionStatus::PastDue, SubscriptionStatus::Cancelled, SubscriptionStatus::Expired ), true );
	}

	/**
	 * Whole crowns from a form field, in haléře.
	 *
	 * @param mixed $value Submitted value.
	 */
	private static function amount( mixed $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{1,9}$/D', trim( $value ) ) ) {
			return null;
		}
		$crowns = (int) trim( $value );
		return $crowns > 0 ? $crowns * 100 : null;
	}

	/**
	 * The signed link fields from request data (strings only).
	 *
	 * @param array<string, mixed> $data Request data.
	 * @return array<string, string>
	 */
	private static function manage_fields( array $data ): array {
		$out = array();
		foreach ( self::MANAGE_FIELDS as $field ) {
			$value         = $data[ $field ] ?? '';
			$out[ $field ] = is_string( $value ) && strlen( $value ) <= 128 ? $value : '';
		}
		return $out;
	}

	/**
	 * A process() result.
	 *
	 * @param string                $notice       Notice key.
	 * @param bool                  $clear_cookie Whether to clear the session cookie.
	 * @param array<string, string> $manage       Signed link to return to.
	 * @return array{notice: string, clear_cookie: bool, manage: array<string, string>, redirect: string, session: string}
	 */
	private static function result( string $notice, bool $clear_cookie = false, array $manage = array() ): array {
		return array(
			'notice'       => $notice,
			'clear_cookie' => $clear_cookie,
			'manage'       => $manage,
			'redirect'     => '',
			'session'      => '',
		);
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
			'sent'           => __( 'If the address belongs to a donor, we have sent a sign-in link and code to it. Both are valid for 30 minutes.', 'donate-cz' ),
			'invalid_code'   => __( 'The code is wrong, expired or has already been used. Check it or ask for a new e-mail below.', 'donate-cz' ),
			'invalid_link'   => __( 'The link is invalid, expired or has already been used. Ask for a new one below.', 'donate-cz' ),
			'cancelled'      => __( 'The monthly donation has been cancelled. Thank you for your support.', 'donate-cz' ),
			'cancel_failed'  => __( 'The monthly donation could not be cancelled. Please try again later or contact us.', 'donate-cz' ),
			'logged_out'     => __( 'You have been signed out.', 'donate-cz' ),
			'expired'        => __( 'Your session has expired. Please sign in again.', 'donate-cz' ),
			'denied'         => __( 'The request could not be verified. Please try again.', 'donate-cz' ),
			'amount_changed' => __( 'The monthly amount has been changed. The new amount applies from the next payment.', 'donate-cz' ),
			'amount_failed'  => __( 'The amount could not be changed. Please try again later or contact us.', 'donate-cz' ),
			'amount_invalid' => __( 'This amount is not possible for this monthly donation. Please choose another one.', 'donate-cz' ),
			'unavailable'    => __( 'This monthly donation cannot be started again online. Please use the donation form.', 'donate-cz' ),
			'limited'        => __( 'Too many attempts. Please try again later.', 'donate-cz' ),
			'annual_on'      => __( 'You will receive an annual donation receipt every January.', 'donate-cz' ),
			'annual_off'     => __( 'You will no longer receive annual donation receipts.', 'donate-cz' ),
			'receipt_failed' => __( 'The receipt could not be prepared. Please try again later or contact us.', 'donate-cz' ),
		);
		$class    = in_array( $key, array( 'cancel_failed', 'invalid_link', 'invalid_code', 'denied', 'expired', 'amount_failed', 'amount_invalid', 'unavailable', 'limited', 'receipt_failed' ), true ) ? 'dcz-notice dcz-notice--error' : 'dcz-notice';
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
	 * Redirects to the portal page (without any sign-in token) and stops.
	 *
	 * @param string                $notice Notice key.
	 * @param array<string, string> $manage Signed management link to return to.
	 */
	private function redirect( string $notice, array $manage = array() ): never {
		$url = ( $this->portal_url )();
		if ( array() !== $manage ) {
			$url = add_query_arg( array_map( 'rawurlencode', $manage ), $url );
		}
		wp_safe_redirect( '' === $notice ? $url : add_query_arg( 'dcz_portal', $notice, $url ), 303 );
		exit;
	}
}
