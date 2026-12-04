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

defined( 'ABSPATH' ) || exit;

/**
 * Read-only diagnostics (spec 5 item 10).
 */
final class ToolsPage {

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
		$rows[]   = array(
			__( 'Secret encryption', 'donate-cz' ),
			defined( 'DCZ_ENCRYPTION_KEY' ) ? 'ok' : 'warning',
			( Crypto::sodium_available() ? 'libsodium' : 'OpenSSL AES-256-GCM' ) . '. '
				. ( defined( 'DCZ_ENCRYPTION_KEY' ) ? __( 'An additional key is set in wp-config.php.', 'donate-cz' ) : __( 'Recommended: define DCZ_ENCRYPTION_KEY in wp-config.php.', 'donate-cz' ) ),
		);
		if ( array() !== $unreadable ) {
			$rows[] = array( __( 'Stored secrets', 'donate-cz' ), 'error', __( 'Some stored secrets cannot be decrypted (the WordPress salts or DCZ_ENCRYPTION_KEY changed). Enter them again.', 'donate-cz' ) );
		}
		$rows[] = array_merge( array( __( 'Receipts folder', 'donate-cz' ) ), self::receipt_storage()->check() );
		$rows[] = self::templates_row( Templates::from_wordpress()->outdated() );
		$queued = $this->container->get( WebhookQueue::class )->count();
		$rows[] = array(
			__( 'Payment notifications waiting', 'donate-cz' ),
			0 === $queued ? 'ok' : 'warning',
			0 === $queued
				? __( 'None.', 'donate-cz' )
				/* translators: %d: number of notifications. */
				: sprintf( _n( '%d notification from safe mode waits for processing (every few minutes by WP-Cron).', '%d notifications from safe mode wait for processing (every few minutes by WP-Cron).', $queued, 'donate-cz' ), $queued ),
		);
		$mails  = $this->container->get( MailQueue::class )->count();
		$rows[] = array(
			__( 'E-mails waiting to be sent again', 'donate-cz' ),
			0 === $mails ? 'ok' : 'warning',
			0 === $mails
				? __( 'None.', 'donate-cz' )
				/* translators: %d: number of e-mails. */
				: sprintf( _n( '%d e-mail could not be sent and will be tried again. If this keeps happening, set up an SMTP plugin.', '%d e-mails could not be sent and will be tried again. If this keeps happening, set up an SMTP plugin.', $mails, 'donate-cz' ), $mails ),
		);
		$rows[] = array(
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
				'<tr><th scope="row">%1$s</th><td><span class="dcz-status dcz-status-%2$s">%3$s</span></td><td>%4$s</td></tr>',
				esc_html( $row[0] ),
				esc_attr( $row[1] ),
				esc_html( $labels[ $row[1] ] ),
				esc_html( $row[2] )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Check of the receipts folder with a real HTTP request (loopback).
	 */
	private static function receipt_storage(): ReceiptStorageCheck {
		return new ReceiptStorageCheck(
			ReceiptFiles::wordpress_base(),
			defined( ReceiptFiles::CONSTANT ),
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
			}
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
