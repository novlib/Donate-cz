<?php
/**
 * Plugin removal.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

use DonateCZ\Admin\PageSetup;
use DonateCZ\Banking\BankSync;
use DonateCZ\Banking\BankTokenMonitor;
use DonateCZ\Banking\FioApiProvider;
use DonateCZ\Banking\Import\CsvParser;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Domain\Campaign;
use DonateCZ\Appearance\Appearance;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Frontend\CampaignShortcodes;
use DonateCZ\Payments\CancellationQueue;
use DonateCZ\Payments\Gateways\PayPalGateway;
use DonateCZ\Payments\WpdbOrderNumbers;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Receipts\AnnualReceipts;
use DonateCZ\Reports\Reports;
use DonateCZ\Receipts\ReceiptFiles;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps all data by default: donations are accounting records. Everything is
 * deleted only when "Delete all data on uninstall" is on (spec 18).
 */
final class Uninstaller {

	/**
	 * Every option the plugin creates.
	 */
	public const OPTIONS = array(
		Settings::OPTION,
		Settings::SECRETS_OPTION,
		Settings::VERSION_OPTION,
		Migrator::VERSION_OPTION,
		Plugin::VERSION_OPTION,
		SafeMode::OPTION,
		ClientIp::SALT_OPTION,
		Cron::HEARTBEAT_OPTION,
		Cron::RENEWALS_OPTION,
		CancellationQueue::OPTION,
		Cron::PENDING_OPTION,
		WpdbOrderNumbers::BASE_OPTION,
		MethodRouting::OPTION,
		EmailSettings::OPTION,
		Appearance::OPTION,
		PageSetup::OPTION,
		\DonateCZ\Security\CardGuard::PAUSE_OPTION,
		\DonateCZ\Payments\WebhookQueue::OPTION,
		\DonateCZ\Emails\MailQueue::OPTION,
		\DonateCZ\Updates\ReleaseSource::OPTION,
		\DonateCZ\Updates\ReleaseSource::STATUS_OPTION,
		PayPalGateway::CATALOG_OPTION,
		FioApiProvider::STATE_OPTION,
		BankSync::LAST_RUN_OPTION,
		BankTokenMonitor::STATE_OPTION,
		CsvParser::MAPPING_OPTION,
		AnnualReceipts::OPTION,
		Reports::VERSION_OPTION,
		CampaignShortcodes::VERSION_OPTION,
	);

	/**
	 * Uninstalls on every site of a network or on the single site.
	 */
	public static function run(): void {
		if ( is_multisite() ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::uninstall_site();
				restore_current_blog();
			}
		} else {
			self::uninstall_site();
		}

		// Updater caches (current and 0.1.x names).
		delete_site_transient( 'dcz_github_release' );
		delete_site_transient( 'donate_cz_github_release' );
	}

	/**
	 * Uninstalls the current site.
	 */
	public static function uninstall_site(): void {
		global $wpdb;

		Cron::unschedule_all();

		if ( ! self::should_delete_data( get_option( Settings::OPTION, array() ) ) ) {
			return;
		}

		foreach ( Schema::TABLES as $table ) {
			$name = Schema::table( $wpdb->prefix, $table );
			// Whitelisted table name; DROP TABLE cannot take placeholders.
			$wpdb->query( "DROP TABLE IF EXISTS `{$name}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		( new ReceiptFiles( ReceiptFiles::wordpress_base() ) )->delete_all();
		// Cached reports, donor lists and receipts folder checks (transients
		// named dcz_report_*, dcz_donors_*, dcz_receipts_folder_check_*).
		foreach ( array( 'dcz_report_', 'dcz_donors_', 'dcz_receipts_folder_check' ) as $prefix ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_' . $prefix ) . '%', $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}

		// Campaigns (posts with their meta) and cached progress.
		$campaigns = get_posts(
			array(
				'post_type'      => Campaign::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $campaigns as $campaign_id ) {
			ProgressService::invalidate( (int) $campaign_id );
			wp_delete_post( (int) $campaign_id, true );
		}

		Capabilities::uninstall();
	}

	/**
	 * Whether the stored settings ask for data removal.
	 *
	 * @param mixed $settings Stored "dcz_settings" option.
	 */
	public static function should_delete_data( mixed $settings ): bool {
		return is_array( $settings ) && true === ( $settings['delete_data_on_uninstall'] ?? false );
	}
}
