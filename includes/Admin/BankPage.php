<?php
/**
 * Bank transfers screen.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Banking\BankProviderError;
use DonateCZ\Banking\BankSync;
use DonateCZ\Banking\BankTokenMonitor;
use DonateCZ\Banking\BankTransaction;
use DonateCZ\Banking\FioApiProvider;
use DonateCZ\Banking\Matcher;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\OptionStore;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Money;
use DonateCZ\Repositories\BankTransactionStore;

defined( 'ABSPATH' ) || exit;

/**
 * Bank movements and the Fio connection (spec 7.10, 11).
 *
 * Viewing and "Download now" need dcz_manage_donations, the token needs
 * dcz_manage_settings; every form has a nonce. The token is never shown
 * (only its last 4 characters) and never logged. Movements show the
 * payer's account shortened.
 */
final class BankPage {

	public const SLUG         = 'donate-cz-bank';
	public const FETCH_ACTION = 'dcz_bank_fetch';
	public const TOKEN_ACTION = 'dcz_bank_token';

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings     Settings and the token secret.
	 * @param OptionStore          $options      Last run.
	 * @param FioApiProvider       $provider     Fio connection.
	 * @param \Closure(): BankSync $sync         Download and matching (built on demand).
	 * @param BankTokenMonitor     $monitor      Token expiry.
	 * @param BankTransactionStore $transactions Movements.
	 * @param AuditLog             $audit        Audit log.
	 * @param \Closure(): int      $clock        Unix time.
	 * @param BankBoard|null       $board        Import and resolving.
	 */
	public function __construct(
		private Settings $settings,
		private OptionStore $options,
		private FioApiProvider $provider,
		private \Closure $sync,
		private BankTokenMonitor $monitor,
		private BankTransactionStore $transactions,
		private AuditLog $audit,
		private \Closure $clock,
		private ?BankBoard $board = null,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::FETCH_ACTION, array( $this, 'handle_fetch' ) );
		add_action( 'admin_post_' . self::TOKEN_ACTION, array( $this, 'handle_token' ) );
		add_action( 'admin_notices', array( $this, 'token_notice' ) );
		$this->board?->register();
	}

	/**
	 * URL of the screen.
	 */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/**
	 * Title of the screen, a part of Settings → Payments (OPEN-QUESTIONS 181).
	 */
	public static function title(): string {
		return __( 'Fio – Bank transfer', 'donate-cz' );
	}

	/**
	 * Renders the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html( self::title() ) . '</h1>';
		GatewaysPage::render_views( self::SLUG );
		$this->render_notice();
		$this->render_status();
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$this->render_token_form();
		}
		$this->render_movements();
		$this->board?->render_import();
		echo '</div>';
	}

	/**
	 * Connection status and the "Download now" button.
	 */
	private function render_status(): void {
		$state = $this->provider->state();
		$last  = $this->options->get( BankSync::LAST_RUN_OPTION, array() );
		$last  = is_array( $last ) ? $last : array();
		$days  = $this->monitor->days_left();

		echo '<h2>' . esc_html__( 'Fio banka API', 'donate-cz' ) . '</h2><table class="widefat striped dcz-detail"><tbody>';
		$rows = array(
			__( 'Token', 'donate-cz' )             => $this->provider->is_configured() ? $this->settings->masked_secret( FioApiProvider::TOKEN_SECRET ) : __( 'Not set', 'donate-cz' ),
			__( 'Token expires', 'donate-cz' )     => null === $days ? '—' : sprintf(
				/* translators: 1: date, 2: number of days left. */
				_n( '%1$s (%2$d day left)', '%1$s (%2$d days left)', max( 0, $days ), 'donate-cz' ),
				(string) $this->settings->get( 'fio_token_expires' ),
				max( 0, $days )
			),
			__( 'Account', 'donate-cz' )           => is_string( $state['account'] ?? null ) && '' !== $state['account'] ? $state['account'] : '—',
			__( 'Last download', 'donate-cz' )     => isset( $last['time'] ) ? $this->local_time( (int) $last['time'] ) . ' · ' . self::fetch_message( $last )[1] : '—',
			__( 'Download interval', 'donate-cz' ) => sprintf(
				/* translators: %d: minutes. */
				__( 'every %d minutes', 'donate-cz' ),
				(int) $this->settings->get( 'bank_fetch_interval' )
			),
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';

		if ( ! $this->provider->is_configured() ) {
			return;
		}
		$wait = $this->provider->wait_seconds();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::FETCH_ACTION ) . '">';
		wp_nonce_field( self::FETCH_ACTION );
		echo '<p>';
		submit_button( __( 'Download now', 'donate-cz' ), 'secondary', 'submit', false, $wait > 0 ? array( 'disabled' => 'disabled' ) : array() );
		echo ' <span class="description">';
		echo esc_html(
			$wait > 0
				/* translators: %d: seconds. */
				? sprintf( _n( 'Fio allows one download per 30 seconds. The next one is possible in %d second; reload the page then.', 'Fio allows one download per 30 seconds. The next one is possible in %d seconds; reload the page then.', $wait, 'donate-cz' ), $wait )
				: __( 'Fio allows one download per 30 seconds for each token.', 'donate-cz' )
		);
		echo '</span></p></form>';
	}

	/**
	 * Token form.
	 */
	private function render_token_form(): void {
		$source = $this->settings->secret_source( FioApiProvider::TOKEN_SECRET );
		echo '<h2>' . esc_html__( 'Fio token', 'donate-cz' ) . '</h2>';
		echo '<p>' . esc_html__( 'Create a read-only token in Fio internet banking under Settings → API (it can be used 5 minutes after authorization and is valid for at most 180 days). Enter its expiry date: the plugin warns you 14 and 3 days before.', 'donate-cz' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::TOKEN_ACTION ) . '">';
		wp_nonce_field( self::TOKEN_ACTION );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="dcz-fio-token">' . esc_html__( 'Token', 'donate-cz' ) . '</label></th><td>';
		if ( 'constant' === $source ) {
			echo '<input type="text" class="regular-text" id="dcz-fio-token" value="' . esc_attr( $this->settings->masked_secret( FioApiProvider::TOKEN_SECRET ) ) . '" disabled> ';
			echo '<p class="description">' . esc_html__( 'Set by the DCZ_FIO_TOKEN constant in wp-config.php.', 'donate-cz' ) . '</p>';
		} else {
			echo '<input type="password" class="regular-text" id="dcz-fio-token" name="token" value="" autocomplete="new-password" spellcheck="false" placeholder="' . esc_attr( $this->settings->masked_secret( FioApiProvider::TOKEN_SECRET ) ) . '">';
			echo '<p class="description">' . esc_html__( 'Leave empty to keep the stored token. It is stored encrypted and never shown again.', 'donate-cz' ) . '</p>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="dcz-fio-expires">' . esc_html__( 'Token expires', 'donate-cz' ) . '</label></th><td>';
		echo '<input type="date" id="dcz-fio-expires" name="expires" value="' . esc_attr( (string) $this->settings->get( 'fio_token_expires' ) ) . '"></td></tr>';
		if ( 'database' === $source ) {
			echo '<tr><th scope="row">' . esc_html__( 'Remove', 'donate-cz' ) . '</th><td><label><input type="checkbox" name="delete" value="1"> ' . esc_html__( 'Delete the stored token', 'donate-cz' ) . '</label></td></tr>';
		}
		echo '</tbody></table>';
		submit_button( __( 'Save token', 'donate-cz' ), 'primary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Recent movements.
	 */
	private function render_movements(): void {
		$counts = $this->transactions->counts();
		echo '<h2>' . esc_html__( 'Incoming bank movements', 'donate-cz' ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: matched count, 2: different amount count, 3: unmatched count. */
				__( 'Matched: %1$d · Different amount: %2$d · Unmatched: %3$d', 'donate-cz' ),
				$counts[ BankTransaction::STATUS_MATCHED ] ?? 0,
				$counts[ BankTransaction::STATUS_AMOUNT_MISMATCH ] ?? 0,
				$counts[ BankTransaction::STATUS_UNMATCHED ] ?? 0
			)
		) . '</p>';
		$list = $this->transactions->recent( 50 );
		if ( array() === $list ) {
			echo '<p>' . esc_html__( 'No movements yet.', 'donate-cz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped dcz-bank-table"><thead><tr>';
		foreach ( array( __( 'Date', 'donate-cz' ), __( 'Amount', 'donate-cz' ), __( 'Variable symbol', 'donate-cz' ), __( 'From account', 'donate-cz' ), __( 'Message', 'donate-cz' ), __( 'Status', 'donate-cz' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $list as $tx ) {
			$status = self::status_label( $tx );
			echo '<tr class="dcz-bank--' . esc_attr( $tx->status ) . '">';
			echo '<td>' . esc_html( substr( $tx->booked_at, 0, 10 ) ) . '</td>';
			echo '<td>' . esc_html( Money::of( $tx->amount, $tx->currency )->format() ) . '</td>';
			echo '<td>' . esc_html( '' !== $tx->variable_symbol ? $tx->variable_symbol : '—' ) . '</td>';
			echo '<td>' . esc_html( '' !== $tx->masked_counterparty() ? $tx->masked_counterparty() : '—' ) . '</td>';
			echo '<td>' . esc_html( $tx->message ) . '</td>';
			echo '<td>' . esc_html( $status );
			if ( null !== $tx->donation_id ) {
				echo ' · <a href="' . esc_url( DonationsPage::detail_url( $tx->donation_id ) ) . '">' . esc_html__( 'Donation', 'donate-cz' ) . '</a>';
			}
			$this->board?->render_actions( $tx );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Label of a movement's state.
	 *
	 * @param BankTransaction $tx Movement.
	 */
	public static function status_label( BankTransaction $tx ): string {
		switch ( $tx->status ) {
			case BankTransaction::STATUS_MATCHED:
				return Matcher::REASON_ENDED === $tx->reason ? __( 'Matched: payment for an ended standing order', 'donate-cz' ) : __( 'Matched', 'donate-cz' );
			case BankTransaction::STATUS_AMOUNT_MISMATCH:
				return __( 'Different amount', 'donate-cz' );
			case BankTransaction::STATUS_IGNORED:
				return __( 'Ignored', 'donate-cz' );
		}
		return match ( $tx->reason ) {
			Matcher::REASON_NO_SYMBOL      => __( 'Unmatched: no variable symbol', 'donate-cz' ),
			Matcher::REASON_ALREADY_PAID   => __( 'Unmatched: the donation is already paid', 'donate-cz' ),
			Matcher::REASON_CANCELLED      => __( 'Unmatched: the donation is cancelled', 'donate-cz' ),
			Matcher::REASON_STANDING_ORDER => __( 'Unmatched: standing order payment', 'donate-cz' ),
			Matcher::REASON_NOT_APPLIED    => __( 'Unmatched: the payment could not be recorded', 'donate-cz' ),
			Matcher::REASON_UNKNOWN_SYMBOL => __( 'Unmatched: unknown variable symbol', 'donate-cz' ),
			default                        => __( 'Unmatched', 'donate-cz' ),
		};
	}

	/**
	 * Notice type and text of a download result.
	 *
	 * @param array<string, mixed> $result BankSync::run() result.
	 * @return array{0: string, 1: string} success|warning|error and text.
	 */
	public static function fetch_message( array $result ): array {
		$count = static fn( string $key ): int => is_int( $result[ $key ] ?? null ) ? $result[ $key ] : 0;
		if ( ! empty( $result['ok'] ) ) {
			if ( 0 === $count( 'new' ) ) {
				return array( 'success', __( 'Downloaded. No new incoming payments.', 'donate-cz' ) );
			}
			return array(
				$count( 'amount_mismatch' ) > 0 ? 'warning' : 'success',
				sprintf(
					/* translators: 1: new movements, 2: matched, 3: different amount, 4: unmatched. */
					_n( 'Downloaded %1$d new incoming payment: %2$d matched, %3$d with a different amount, %4$d unmatched.', 'Downloaded %1$d new incoming payments: %2$d matched, %3$d with a different amount, %4$d unmatched.', $count( 'new' ), 'donate-cz' ),
					$count( 'new' ),
					$count( 'matched' ),
					$count( 'amount_mismatch' ),
					$count( 'unmatched' )
				),
			);
		}
		$wait = max( 1, $count( 'retry_after' ) );
		return match ( (string) ( $result['reason'] ?? '' ) ) {
			BankProviderError::RATE_LIMITED   => array(
				'warning',
				/* translators: %d: seconds. */
				sprintf( _n( 'Fio allows only one download per 30 seconds for each token. Please try again in %d second.', 'Fio allows only one download per 30 seconds for each token. Please try again in %d seconds.', $wait, 'donate-cz' ), $wait ),
			),
			BankProviderError::BUSY           => array( 'warning', __( 'A download is already running. Please try again in a moment.', 'donate-cz' ) ),
			BankProviderError::INVALID_TOKEN  => array( 'error', __( 'Fio refused the token: it does not exist or is no longer active. Check it in Fio internet banking and save a new one.', 'donate-cz' ) ),
			BankProviderError::NOT_CONFIGURED => array( 'error', __( 'No Fio token is set.', 'donate-cz' ) ),
			BankProviderError::TOO_MANY       => array( 'error', __( 'Fio refused the download: more than 50 000 movements. Contact Fio or set the download start in Fio internet banking.', 'donate-cz' ) ),
			BankProviderError::TOO_OLD        => array( 'error', __( 'Fio refused the download: movements older than 90 days need an extra authorization in Fio internet banking.', 'donate-cz' ) ),
			'storage'                         => array( 'error', __( 'The movements could not be saved. The download is repeated next time; nothing is lost.', 'donate-cz' ) ),
			default                           => array( 'error', __( 'Fio could not be reached. The plugin tries again automatically.', 'donate-cz' ) ),
		};
	}

	/**
	 * "Download now".
	 */
	public function handle_fetch(): void {
		check_admin_referer( self::FETCH_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		self::notify( self::fetch_message( ( $this->sync )()->run() ) );
	}

	/**
	 * Saves or deletes the token and its expiry date.
	 */
	public function handle_token(): void {
		check_admin_referer( self::TOKEN_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		self::notify( $this->save_token( wp_unslash( $_POST ) ) );
	}

	/**
	 * Applies the token form (separate from the request for tests).
	 *
	 * @param array<mixed> $input Unslashed POST fields.
	 * @return array{0: string, 1: string} Notice.
	 */
	public function save_token( array $input ): array {
		$token   = is_string( $input['token'] ?? null ) ? trim( sanitize_text_field( $input['token'] ) ) : '';
		$expires = is_string( $input['expires'] ?? null ) ? trim( sanitize_text_field( $input['expires'] ) ) : '';
		$now     = ( $this->clock )();

		if ( '1' === ( $input['delete'] ?? '' ) ) {
			$this->settings->delete_secret( FioApiProvider::TOKEN_SECRET );
			$this->settings->update( array( 'fio_token_expires' => '' ) );
			$this->audit->record( 'bank.token_deleted', 'setting', FioApiProvider::TOKEN_SECRET );
			return array( 'success', __( 'The Fio token was deleted.', 'donate-cz' ) );
		}
		if ( '' !== $token && ! FioApiProvider::valid_token( $token ) ) {
			return array( 'error', __( 'This does not look like a Fio token (64 letters and digits). Nothing was saved.', 'donate-cz' ) );
		}
		if ( ( '' !== $token || '' !== $expires ) && ! BankTokenMonitor::valid_expiry( $expires, $now ) ) {
			return array( 'error', __( 'Enter the expiry date of the token: today or up to 180 days ahead. Nothing was saved.', 'donate-cz' ) );
		}
		if ( '' !== $token ) {
			if ( ! $this->settings->set_secret( FioApiProvider::TOKEN_SECRET, $token ) ) {
				return array( 'error', __( 'The token could not be stored.', 'donate-cz' ) );
			}
			$state = $this->provider->state();
			unset( $state['token_invalid'], $state['rewind'], $state['cursor'] );
			$this->options->set( FioApiProvider::STATE_OPTION, $state, false );
			$this->audit->record( 'bank.token_saved', 'setting', FioApiProvider::TOKEN_SECRET, array( 'expires' => $expires ) );
		}
		if ( '' !== $expires ) {
			$this->settings->update( array( 'fio_token_expires' => $expires ) );
		}
		return array( 'success', __( 'Saved. The new token can be used 5 minutes after its authorization in Fio.', 'donate-cz' ) );
	}

	/**
	 * Permanent notice about the token (dcz_manage_settings only).
	 */
	public function token_notice(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		$problem = $this->monitor->problem();
		$text    = match ( $problem ) {
			BankTokenMonitor::PROBLEM_INVALID   => __( 'Donate CZ: Fio refuses the bank token, so bank transfers are not matched. Save a new token.', 'donate-cz' ),
			BankTokenMonitor::PROBLEM_EXPIRED   => __( 'Donate CZ: the Fio bank token has expired, so bank transfers are not matched. Save a new token.', 'donate-cz' ),
			BankTokenMonitor::PROBLEM_EXPIRING  => sprintf(
				/* translators: %d: days left. */
				_n( 'Donate CZ: the Fio bank token expires in %d day. Extend it in Fio internet banking or save a new one.', 'Donate CZ: the Fio bank token expires in %d days. Extend it in Fio internet banking or save a new one.', max( 0, (int) $this->monitor->days_left() ), 'donate-cz' ),
				max( 0, (int) $this->monitor->days_left() )
			),
			BankTokenMonitor::PROBLEM_NO_EXPIRY => __( 'Donate CZ: enter the expiry date of the Fio bank token, so the plugin can warn you before it expires.', 'donate-cz' ),
			default                             => '',
		};
		if ( '' === $text ) {
			return;
		}
		$class = BankTokenMonitor::PROBLEM_EXPIRING === $problem || BankTokenMonitor::PROBLEM_NO_EXPIRY === $problem ? 'notice-warning' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $text ) . ' <a href="' . esc_url( self::url() ) . '">' . esc_html( self::title() ) . '</a></p></div>';
	}

	/**
	 * Stores the notice and returns to the screen.
	 *
	 * @param array{0: string, 1: string} $notice Notice.
	 */
	public static function notify( array $notice ): void {
		set_transient( 'dcz_bank_notice_' . get_current_user_id(), $notice, 120 );
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Shows and clears the last notice.
	 */
	private function render_notice(): void {
		$key    = 'dcz_bank_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) || 2 !== count( $notice ) ) {
			return;
		}
		delete_transient( $key );
		$type = in_array( $notice[0], array( 'success', 'warning', 'error' ), true ) ? $notice[0] : 'error';
		echo '<div class="notice notice-' . esc_attr( $type ) . '" role="status"><p>' . esc_html( (string) $notice[1] ) . '</p></div>';
	}

	/**
	 * Local date and time.
	 *
	 * @param int $time Unix time.
	 */
	private function local_time( int $time ): string {
		return (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $time );
	}
}
