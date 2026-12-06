<?php
/**
 * Tools screen: system status and log.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Container;
use DonateCZ\Core\Cron;
use DonateCZ\Core\Crypto;
use DonateCZ\Core\Logger;
use DonateCZ\Core\Migrator;
use DonateCZ\Core\OptionStore;
use DonateCZ\Core\Requirements;
use DonateCZ\Core\SafeMode;
use DonateCZ\Core\Settings;
use DonateCZ\Receipts\ReceiptFiles;
use DonateCZ\Receipts\ReceiptStorageCheck;
use DonateCZ\Repositories\LogRepository;
use DonateCZ\Frontend\Templates;
use DonateCZ\Payments\WebhookQueue;
use DonateCZ\Emails\MailQueue;
use DonateCZ\Updates\GitHubUpdater;
use DonateCZ\Reports\TotalsRecalculation;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only diagnostics (spec 5 item 10).
 */
final class ToolsPage {

	/**
	 * Minimum recommended length of DCZ_ENCRYPTION_KEY.
	 */
	public const KEY_MIN_LENGTH = 32;

	/**
	 * The admin-post action of "Check for updates now".
	 */
	public const CHECK_UPDATES = 'dcz_check_updates';

	/**
	 * Constructor.
	 *
	 * @param Container $container Services.
	 */
	public function __construct( private Container $container ) {
	}

	/**
	 * Status row for template copies in the theme (OPEN-QUESTIONS 123).
	 *
	 * @param list<array{name: string, file: string, copy: string, current: string}> $outdated Outdated copies.
	 * @return array{0: string, 1: string, 2: string}
	 */
	public static function templates_row( array $outdated ): array {
		if ( array() === $outdated ) {
			return array( __( 'Template copies in the theme', 'donate-cz' ), 'ok', __( 'No outdated copies.', 'donate-cz' ) );
		}
		$items = array();
		foreach ( $outdated as $item ) {
			$items[] = sprintf(
				/* translators: 1: template name, 2: version of the copy, 3: current version. */
				__( '%1$s (copy %2$s, plugin %3$s)', 'donate-cz' ),
				$item['name'] . '.php',
				'' === $item['copy'] ? '?' : $item['copy'],
				$item['current']
			);
		}
		return array(
			__( 'Template copies in the theme', 'donate-cz' ),
			'warning',
			/* translators: %s: list of templates. */
			sprintf( __( 'These copies in the theme folder donate-cz/ are older than the plugin\'s templates; compare them with the new versions and update them: %s', 'donate-cz' ), implode( ', ', $items ) ),
		);
	}

	/**
	 * Status row of the updater: last check, newest release, signature
	 * check and last error. Shows no token, URL or package content.
	 *
	 * @param bool                                                                                                                                             $disabled  Updater switched off.
	 * @param array{checked_at: int, error: string, next_check: int, blocked_until: int, verified_version: string, verified_at: int, verified_problem: string} $status    ReleaseSource::status().
	 * @param array{version: string}|null                                                                                                                      $release   Newest cached release.
	 * @param string                                                                                                                                           $installed Installed version.
	 * @param \Closure(int): string                                                                                                                            $date      Formats a Unix time.
	 * @return array{0: string, 1: string, 2: string}
	 */
	public static function updates_row( bool $disabled, array $status, ?array $release, string $installed, \Closure $date ): array {
		$label = __( 'Updates', 'donate-cz' );
		if ( $disabled ) {
			return array( $label, 'warning', __( 'Updates from GitHub are off (the "Updates from GitHub" setting or DCZ_DISABLE_UPDATER). New versions have to be uploaded by hand.', 'donate-cz' ) );
		}
		$parts = array();
		$level = 'ok';
		if ( 0 === $status['checked_at'] ) {
			$parts[] = __( 'No check recorded yet.', 'donate-cz' );
			$level   = 'warning';
		} else {
			/* translators: %s: date and time. */
			$parts[] = sprintf( __( 'Last check: %s.', 'donate-cz' ), $date( $status['checked_at'] ) );
		}
		if ( null === $release ) {
			$parts[] = __( 'No usable release found.', 'donate-cz' );
		} elseif ( version_compare( $release['version'], $installed, '>' ) ) {
			/* translators: 1: version found, 2: installed version. */
			$parts[] = sprintf( __( 'Version %1$s is available (installed %2$s).', 'donate-cz' ), $release['version'], $installed );
		} else {
			/* translators: 1: version found, 2: installed version. */
			$parts[] = sprintf( __( 'Newest release %1$s, installed %2$s: up to date.', 'donate-cz' ), $release['version'], $installed );
		}
		if ( '' === $status['verified_version'] ) {
			$parts[] = __( 'Signature: not checked yet (it is checked before every update and by the button below).', 'donate-cz' );
		} elseif ( '' === $status['verified_problem'] ) {
			/* translators: 1: version, 2: date and time. */
			$parts[] = sprintf( __( 'Signature and SHA-256 of %1$s: valid (checked %2$s).', 'donate-cz' ), $status['verified_version'], $date( $status['verified_at'] ) );
		} else {
			/* translators: 1: version, 2: reason in English. */
			$parts[] = sprintf( __( 'Package %1$s refused: %2$s', 'donate-cz' ), $status['verified_version'], $status['verified_problem'] );
			$level   = 'error';
		}
		if ( '' !== $status['error'] ) {
			/* translators: %s: error in English. */
			$parts[] = sprintf( __( 'Last error: %s', 'donate-cz' ), $status['error'] );
			$level   = 'error' === $level ? 'error' : 'warning';
		}
		return array( $label, $level, implode( ' ', $parts ) );
	}

	/**
	 * "Check for updates now".
	 */
	public function handle_check_updates(): void {
		check_admin_referer( self::CHECK_UPDATES );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		if ( ! GitHubUpdater::disabled( (bool) $this->container->get( Settings::class )->get( 'updater_enabled' ) ) ) {
			GitHubUpdater::for_container( $this->container )->check_now();
		}
		wp_safe_redirect( add_query_arg( 'dcz_updates', 'checked', admin_url( 'admin.php?page=' . Admin::TOOLS_SLUG ) ) );
		exit;
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		// Read-only navigation parameters; whitelisted below.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$tab   = isset( $_GET['tab'] ) && 'log' === $_GET['tab'] ? 'log' : 'status';
		$level = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : '';
		$paged = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		// phpcs:enable

		echo '<div class="wrap"><h1>' . esc_html__( 'Donate CZ tools', 'donate-cz' ) . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( array(
			'status' => __( 'System status', 'donate-cz' ),
			'log'    => __( 'Log', 'donate-cz' ),
		) as $id => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab %2$s">%3$s</a>',
				esc_url( admin_url( 'admin.php?page=' . Admin::TOOLS_SLUG . '&tab=' . $id ) ),
				$tab === $id ? 'nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag only.
		if ( isset( $_GET['dcz_totals'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The totals have been recalculated from the donations.', 'donate-cz' ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag only.
		if ( isset( $_GET['dcz_updates'] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'The check for updates has finished; the result is in the Updates row. An available update is listed in Dashboard, Updates.', 'donate-cz' ) . '</p></div>';
		}

		if ( 'log' === $tab ) {
			$this->render_log( $level, $paged );
		} else {
			$this->render_status();
		}
		echo '</div>';
	}

	/**
	 * System status table.
	 */
	private function render_status(): void {
		$requirements = Requirements::for_environment();
		$migrator     = $this->container->get( Migrator::class );
		$safe_mode    = $this->container->get( SafeMode::class )->info();
		$heartbeat    = (int) $this->container->get( OptionStore::class )->get( Cron::HEARTBEAT_OPTION, 0 );
		$settings     = $this->container->get( Settings::class );
		$unreadable   = $settings->unreadable_secrets();

		$rows = array();

		$errors   = $requirements->errors();
		$warnings = $requirements->warnings();
		$rows[]   = array(
			__( 'Requirements', 'donate-cz' ),
			array() === $errors ? 'ok' : 'error',
			array() === $errors ? __( 'All requirements are met.', 'donate-cz' ) : implode( ' ', $errors ),
		);
		foreach ( $warnings as $warning ) {
			$rows[] = array( __( 'Recommendation', 'donate-cz' ), 'warning', $warning );
		}
		$rows[]   = array( __( 'PHP version', 'donate-cz' ), 'ok', PHP_VERSION );
		$rows[]   = array( __( 'Plugin version', 'donate-cz' ), 'ok', DCZ_VERSION );
		$rows[]   = array(
			__( 'Database schema', 'donate-cz' ),
			$migrator->is_pending() ? 'warning' : 'ok',
			sprintf(
				/* translators: 1: installed schema version, 2: expected schema version. */
				__( 'Version %1$d of %2$d', 'donate-cz' ),
				$migrator->current_version(),
				$migrator->target_version()
			),
		);
		$rows[]   = array(
			__( 'Safe mode', 'donate-cz' ),
			null === $safe_mode ? 'ok' : 'error',
			null === $safe_mode ? __( 'Off', 'donate-cz' ) : $safe_mode['message'],
		);
		$rows[]   = array(
			__( 'HTTPS', 'donate-cz' ),
			str_starts_with( home_url(), 'https://' ) ? 'ok' : 'error',
			str_starts_with( home_url(), 'https://' ) ? __( 'The site uses HTTPS.', 'donate-cz' ) : __( 'The site does not use HTTPS. Payment gateways require it.', 'donate-cz' ),
		);
		$cron_ok  = $heartbeat > time() - 2 * DAY_IN_SECONDS;
		$rows[]   = array(
			__( 'Scheduled tasks (cron)', 'donate-cz' ),
			$cron_ok ? 'ok' : 'warning',
			$cron_ok
				? sprintf(
					/* translators: %s: date and time. */
					__( 'Last run: %s', 'donate-cz' ),
					wp_date( 'j. n. Y H:i', $heartbeat )
				)
				: __( 'Scheduled tasks have not run in the last two days. Check WP-Cron or set up a system cron job.', 'donate-cz' ),
		);
		$renewals = Cron::renewals_health(
			wp_next_scheduled( Cron::RENEWALS ),
			(int) $this->container->get( OptionStore::class )->get( Cron::RENEWALS_OPTION, 0 ),
			defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' ),
			time()
		);
		$rows[]   = array( __( 'Monthly payments task (hourly)', 'donate-cz' ), $renewals[0], $renewals[1] );
		$pending  = Cron::pending_health(
			wp_next_scheduled( Cron::PENDING ),
			(int) $this->container->get( OptionStore::class )->get( Cron::PENDING_OPTION, 0 ),
			max( 5, min( 15, (int) $this->container->get( Settings::class )->get( 'pending_check_minutes' ) ) ) * MINUTE_IN_SECONDS,
			time()
		);
		$rows[]   = array( __( 'Pending payments check', 'donate-cz' ), $pending[0], $pending[1] );
		$key_set  = defined( 'DCZ_ENCRYPTION_KEY' );
		$keygen   = EncryptionKeyHelp::offer_generator( $key_set, current_user_can( EncryptionKeyHelp::CAPABILITY ) );
		$key      = self::encryption_key_status( $key_set ? (string) constant( 'DCZ_ENCRYPTION_KEY' ) : null );
		$rows[]   = array(
			__( 'Secret encryption', 'donate-cz' ),
			$key[0],
			( Crypto::sodium_available() ? 'libsodium' : 'OpenSSL AES-256-GCM' ) . '. ' . $key[1],
			$keygen ? EncryptionKeyHelp::button() : '',
		);
		if ( array() !== $unreadable ) {
			$rows[] = array( __( 'Stored secrets', 'donate-cz' ), 'error', __( 'Some stored secrets cannot be decrypted (the WordPress salts or DCZ_ENCRYPTION_KEY changed). Enter them again.', 'donate-cz' ) );
		}
		$receipts = self::receipt_storage()->check();
		SystemAlerts::remember_receipts( $receipts );
		$rows[]      = array_merge( array( __( 'Receipts folder', 'donate-cz' ) ), $receipts );
		$rows[]      = self::templates_row( Templates::from_wordpress()->outdated() );
		$queued      = $this->container->get( WebhookQueue::class )->count();
		$rows[]      = array(
			__( 'Payment notifications waiting', 'donate-cz' ),
			0 === $queued ? 'ok' : 'warning',
			0 === $queued
				? __( 'None.', 'donate-cz' )
				/* translators: %d: number of notifications. */
				: sprintf( _n( '%d notification from safe mode waits for processing (every few minutes by WP-Cron).', '%d notifications from safe mode wait for processing (every few minutes by WP-Cron).', $queued, 'donate-cz' ), $queued ),
		);
		$mails       = $this->container->get( MailQueue::class )->count();
		$rows[]      = array(
			__( 'E-mails waiting to be sent again', 'donate-cz' ),
			0 === $mails ? 'ok' : 'warning',
			0 === $mails
				? __( 'None.', 'donate-cz' )
				/* translators: %d: number of e-mails. */
				: sprintf( _n( '%d e-mail could not be sent and will be tried again. If this keeps happening, set up an SMTP plugin.', '%d e-mails could not be sent and will be tried again. If this keeps happening, set up an SMTP plugin.', $mails, 'donate-cz' ), $mails ),
		);
		$updates_off = GitHubUpdater::disabled( (bool) $settings->get( 'updater_enabled' ) );
		$updater     = GitHubUpdater::for_container( $this->container );
		$rows[]      = self::updates_row(
			$updates_off,
			$updater->source()->status(),
			$updater->cached_release(),
			DCZ_VERSION,
			static fn( int $time ): string => (string) wp_date( 'j. n. Y H:i', $time )
		);
		$rows[]      = array(
			__( 'Payment mode', 'donate-cz' ),
			'ok',
			'live' === $settings->mode()->value ? __( 'Live', 'donate-cz' ) : __( 'Test', 'donate-cz' ),
		);

		$labels = array(
			'ok'      => __( 'OK', 'donate-cz' ),
			'warning' => __( 'Warning', 'donate-cz' ),
			'error'   => __( 'Error', 'donate-cz' ),
		);
		echo '<table class="widefat striped" style="max-width:60rem"><tbody>';
		foreach ( $rows as $row ) {
			printf(
				'<tr><th scope="row">%1$s</th><td><span class="dcz-status dcz-status-%2$s">%3$s</span></td><td>%4$s%5$s</td></tr>',
				esc_html( $row[0] ),
				esc_attr( $row[1] ),
				esc_html( $labels[ $row[1] ] ),
				esc_html( $row[2] ),
				$row[3] ?? '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with esc_* in EncryptionKeyHelp::button().
			);
		}
		echo '</tbody></table>';

		if ( ! $updates_off && current_user_can( 'update_plugins' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::CHECK_UPDATES ) . '">';
			wp_nonce_field( self::CHECK_UPDATES );
			echo '<p>';
			submit_button( __( 'Check for updates now', 'donate-cz' ), 'secondary', 'submit', false );
			echo ' <span class="description">' . esc_html__( 'Asks GitHub at once and checks the SHA-256 and signature of the newest release; nothing is installed.', 'donate-cz' ) . '</span></p></form>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( TotalsRecalculation::ACTION ) . '">';
		wp_nonce_field( TotalsRecalculation::ACTION );
		echo '<p>';
		submit_button( __( 'Recalculate totals', 'donate-cz' ), 'secondary', 'submit', false );
		echo ' <span class="description">' . esc_html__( 'Rebuilds the cached totals of donors, campaigns, the Dashboard and Reports from the donations. It also runs after every plugin update.', 'donate-cz' ) . '</span></p></form>';

		$status_url = admin_url( 'admin.php?page=' . Admin::TOOLS_SLUG );
		if ( $keygen ) {
			echo EncryptionKeyHelp::generator( $status_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built.
		} elseif ( $key_set ) {
			echo '<h2>' . esc_html__( 'Encryption key for wp-config.php', 'donate-cz' ) . '</h2>';
			echo EncryptionKeyHelp::key_is_set(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built.
		}
	}

	/**
	 * "Recalculate totals" in System status.
	 */
	public function handle_recalculate_totals(): void {
		check_admin_referer( TotalsRecalculation::ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		TotalsRecalculation::for_container( $this->container )->run();
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::TOOLS_SLUG . '&dcz_totals=recalculated' ) );
		exit;
	}

	/**
	 * Status row of the additional encryption key: [status, text]. The key
	 * itself is never shown.
	 *
	 * @param string|null $key Value of DCZ_ENCRYPTION_KEY, null when not defined.
	 * @return array{0: string, 1: string}
	 */
	public static function encryption_key_status( ?string $key ): array {
		$format = sprintf(
			/* translators: %d: minimum number of characters. */
			__( 'Format: any secret text of at least %d characters; recommended are 64 hexadecimal characters (32 random bytes), for example from: openssl rand -hex 32', 'donate-cz' ),
			self::KEY_MIN_LENGTH
		);
		if ( null === $key ) {
			return array( 'warning', __( 'Recommended: define DCZ_ENCRYPTION_KEY in wp-config.php.', 'donate-cz' ) . ' ' . $format );
		}
		if ( strlen( $key ) < self::KEY_MIN_LENGTH ) {
			return array( 'warning', __( 'DCZ_ENCRYPTION_KEY in wp-config.php is too short.', 'donate-cz' ) . ' ' . $format );
		}
		return array( 'ok', __( 'An additional key is set in wp-config.php.', 'donate-cz' ) );
	}

	/**
	 * Check of the receipts folder with a real HTTP request (loopback).
	 */
	public static function receipt_storage(): ReceiptStorageCheck {
		$value = defined( ReceiptFiles::CONSTANT ) ? constant( ReceiptFiles::CONSTANT ) : null;
		$user  = get_defined_constants( true )['user'] ?? array();
		return new ReceiptStorageCheck(
			ReceiptFiles::wordpress_base(),
			null === $value ? null : ( is_string( $value ) ? $value : '' ),
			ABSPATH,
			site_url(),
			static function ( string $url ): ?array {
				$response = wp_remote_get(
					$url,
					array(
						'timeout'     => 5,
						'redirection' => 0,
						/** This filter is documented in wp-includes/class-wp-http-streams.php. */
						'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter.
					)
				);
				if ( is_wp_error( $response ) ) {
					return null;
				}
				return array( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ) );
			},
			(string) ini_get( 'open_basedir' ),
			ReceiptStorageCheck::similar_names( array_map( 'strval', array_keys( $user ) ) )
		);
	}

	/**
	 * Log viewer (read-only).
	 *
	 * @param string $level Level filter.
	 * @param int    $paged Page.
	 */
	private function render_log( string $level, int $paged ): void {
		global $wpdb;
		$result = ( new LogRepository( $wpdb ) )->page( $level, $paged );

		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( Admin::TOOLS_SLUG ) . '" /><input type="hidden" name="tab" value="log" />';
		echo '<label for="dcz-log-level">' . esc_html__( 'Level', 'donate-cz' ) . '</label> <select id="dcz-log-level" name="level"><option value="">' . esc_html__( 'All', 'donate-cz' ) . '</option>';
		foreach ( Logger::levels() as $option ) {
			printf( '<option value="%1$s" %2$s>%1$s</option>', esc_attr( $option ), selected( $level, $option, false ) );
		}
		echo '</select> ';
		submit_button( __( 'Filter', 'donate-cz' ), 'secondary', '', false );
		echo '</form>';

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Time', 'donate-cz' ) . '</th><th>' . esc_html__( 'Level', 'donate-cz' ) . '</th><th>' . esc_html__( 'Source', 'donate-cz' ) . '</th><th>' . esc_html__( 'Message', 'donate-cz' ) . '</th></tr></thead><tbody>';
		if ( array() === $result['rows'] ) {
			echo '<tr><td colspan="4">' . esc_html__( 'The log is empty.', 'donate-cz' ) . '</td></tr>';
		}
		foreach ( $result['rows'] as $row ) {
			$time = strtotime( $row['created_at'] . ' UTC' );
			printf(
				'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s%5$s</td></tr>',
				esc_html( false === $time ? $row['created_at'] : wp_date( 'j. n. Y H:i:s', $time ) ),
				esc_html( $row['level'] ),
				esc_html( $row['source'] ),
				esc_html( $row['message'] ),
				'' !== (string) $row['context'] ? '<br /><code>' . esc_html( (string) $row['context'] ) . '</code>' : ''
			);
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $result['total'] / LogRepository::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => max( 1, $paged ),
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
	}
}
