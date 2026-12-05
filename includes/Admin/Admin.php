<?php
/**
 * Administration bootstrap.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AssetUrl;
use DonateCZ\Appearance\Appearance;
use DonateCZ\Banking\BankSync;
use DonateCZ\Banking\BankTokenMonitor;
use DonateCZ\Banking\FioApiProvider;
use DonateCZ\Banking\Import\StatementImport;
use DonateCZ\Banking\Reconciliation;
use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Banking\TransferPayments;
use DonateCZ\Core\OptionStore;
use DonateCZ\Repositories\BankTransactionStore;
use DonateCZ\Campaigns\CampaignRepository;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Container;
use DonateCZ\Core\KeyStore;
use DonateCZ\Core\Migrator;
use DonateCZ\Core\SafeMode;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Campaign;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Notifications;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Payments\RefundService;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Receipts\AnnualReceipts;
use DonateCZ\Receipts\ReceiptDelivery;
use DonateCZ\Receipts\ReceiptService;
use DonateCZ\Repositories\ReceiptStore;
use DonateCZ\Repositories\DonorList;
use DonateCZ\Repositories\DonorStore;
use DonateCZ\Donors\DonorPrivacy;
use DonateCZ\Donors\DonorService;
use DonateCZ\Repositories\DonationList;
use DonateCZ\Repositories\ReportStore;
use DonateCZ\Reports\Period;
use DonateCZ\Reports\Reports;
use DonateCZ\Banking\BankTransaction;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Repositories\DonationStore;

use DonateCZ\Security\CardGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the "Donate CZ" menu and its pages (spec 5).
 */
final class Admin {

	public const MENU_SLUG     = 'donate-cz';
	public const SETTINGS_SLUG = 'donate-cz-settings';
	public const TOOLS_SLUG    = 'donate-cz-tools';

	public const RETRY_ACTION = 'dcz_retry_migrations';

	/**
	 * Constructor.
	 *
	 * @param Container $container Services.
	 */
	public function __construct( private Container $container ) {
	}

	/**
	 * Whether the screens were created on this request.
	 *
	 * @var bool
	 */
	private bool $pages_registered = false;

	/**
	 * Hooks only: the screens and the services they need (gateways, payment
	 * processor) are created on the first administration hook, admin_menu on
	 * admin screens or admin_init in admin-post.php and admin-ajax.php.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_pages' ), 0 );
		add_action( 'admin_init', array( $this, 'register_pages' ), 0 );
	}

	/**
	 * Creates the screens and adds their hooks (once).
	 *
	 * @internal Called by WordPress.
	 */
	public function register_pages(): void {
		if ( $this->pages_registered ) {
			return;
		}
		$this->pages_registered = true;

		$this->settings_page()->register();
		( new CampaignEditor( $this->container->get( CampaignRepository::class ), $this->container->get( ProgressService::class ), $this->container->get( AuditLog::class ) ) )->register();

		$this->donations_page()->register();
		$this->subscriptions_page()->register();
		$this->gateways_page()->register();
		$this->emails_page()->register();
		$this->appearance_page()->register();
		$this->bank_page()->register();
		$this->receipts_page()->register();
		$this->donors_page()->register();
		$this->csv_export()->register();
		$this->reports_page()->register();
		$this->overview_page()->register( (bool) $this->container->get( Settings::class )->get( 'dashboard_widget' ) );
		( new PageSetup( $this->container->get( Settings::class ) ) )->register();
		$this->protection_page()->register();

		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'safe_mode_notice' ) );
		add_action( 'admin_notices', array( $this->subscriptions_page(), 'attention_notice' ) );
		add_action( 'admin_post_' . self::RETRY_ACTION, array( $this, 'handle_retry_migrations' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'audit_settings_change' ), 10, 2 );
	}

	/**
	 * Payment protection screen.
	 */
	private function protection_page(): CardProtectionPage {
		$c = $this->container;
		return new CardProtectionPage( $c->get( CardGuard::class ), $c->get( Settings::class ), $c->get( AuditLog::class ) );
	}

	/**
	 * Monthly donations screen.
	 */
	private function subscriptions_page(): SubscriptionsPage {
		$c = $this->container;
		return new SubscriptionsPage( $c->get( DonationStore::class ), $c->get( CampaignRepository::class ), $c->get( SubscriptionService::class ) );
	}

	/**
	 * Donors screen.
	 */
	private function donors_page(): DonorsPage {
		$c = $this->container;
		return new DonorsPage(
			static fn(): DonorList => new DonorList( $GLOBALS['wpdb'] ),
			$c->get( DonorStore::class ),
			$c->get( DonorService::class ),
			$c->get( DonorPrivacy::class ),
			$c->get( DonationStore::class ),
			$c->get( ReceiptStore::class ),
			fn( int $id ): string => $this->campaign_title( $id )
		);
	}

	/**
	 * CSV export of the lists.
	 */
	private function csv_export(): CsvExport {
		$c = $this->container;
		return new CsvExport(
			static fn( array $filters, int $offset, int $limit ): array => $c->get( DonationList::class )->export_rows( $filters, $offset, $limit ),
			static fn( array $filters, int $offset, int $limit ): array => ( new DonorList( $GLOBALS['wpdb'] ) )->rows( $filters, $offset, $limit ),
			fn( int $id ): string => $this->campaign_title( $id ),
			static function ( string $utc ): string {
				$time = strtotime( $utc . ' UTC' );
				return false === $time ? '' : (string) wp_date( 'Y-m-d H:i', $time );
			},
			$c->get( AuditLog::class )
		);
	}

	/**
	 * Campaign title by ID.
	 *
	 * @param int $id Campaign ID.
	 */
	private function campaign_title( int $id ): string {
		$campaign = $this->container->get( CampaignRepository::class )->find( $id );
		return null === $campaign ? '' : $campaign->title;
	}

	/**
	 * Reports screen.
	 */
	private function reports_page(): ReportsPage {
		$c = $this->container;
		return new ReportsPage(
			$c->get( Reports::class ),
			function ( string $dimension, string $key ) use ( $c ): string {
				switch ( $dimension ) {
					case 'campaign':
						return $this->campaign_title( (int) $key );
					case 'page':
						return (string) get_the_title( (int) $key );
					case 'donor':
						$donor = $c->get( DonorStore::class )->find( (int) $key );
						if ( null === $donor || 'anonymized' === $donor['status'] ) {
							return __( 'Anonymized donor', 'donate-cz' );
						}
						$name = trim( $donor['first_name'] . ' ' . $donor['last_name'] );
						return '' !== $name ? $name : ( '' !== $donor['company'] ? $donor['company'] : $donor['email'] );
					case 'gateway':
						$gateways = $c->get( GatewayRegistry::class )->all();
						return isset( $gateways[ $key ] ) ? $gateways[ $key ]->label() : '';
				}
				return '';
			},
			static fn(): int => time(),
			wp_timezone(),
			$c->get( Settings::class )->mode(),
			$c->get( AuditLog::class )
		);
	}

	/**
	 * Overview screen and dashboard widget.
	 */
	private function overview_page(): OverviewPage {
		$c = $this->container;
		return new OverviewPage(
			$c->get( ReportStore::class ),
			static function () use ( $c ): array {
				$filters = DonationList::filters( array() );
				return array_slice( $c->get( DonationList::class )->page( $filters )['rows'], 0, 10 );
			},
			static fn(): int => (int) ( $c->get( BankTransactionStore::class )->counts()[ BankTransaction::STATUS_UNMATCHED ] ?? 0 ),
			fn(): array => $this->overview_warnings(),
			fn( int $id ): string => $this->campaign_title( $id ),
			static function ( string $utc ): string {
				$time = strtotime( $utc . ' UTC' );
				return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $time );
			},
			static fn(): int => time(),
			wp_timezone(),
			$c->get( Settings::class )->mode()
		);
	}

	/**
	 * Warnings on the overview: missing settings, no gateway, bank token,
	 * unsuccessful payments in the last 7 days.
	 *
	 * @return list<array{0: string, 1: string, 2: string}>
	 */
	private function overview_warnings(): array {
		$c        = $this->container;
		$settings = $c->get( Settings::class );
		$out      = array();
		$manage   = current_user_can( Capabilities::MANAGE_SETTINGS );
		if ( '' === trim( (string) $settings->get( 'organization_name' ) ) ) {
			$out[] = array( 'warning', __( 'The organization name is not filled in. It appears in e-mails and on receipts.', 'donate-cz' ), $manage ? admin_url( 'admin.php?page=' . self::SETTINGS_SLUG ) : '' );
		}
		$gateways = array_filter( $c->get( GatewayRegistry::class )->configured(), static fn( $g ): bool => 'mock' !== $g->id() );
		if ( array() === $gateways ) {
			$out[] = array( 'error', __( 'No payment gateway is set up, so donors cannot pay by card or bank button.', 'donate-cz' ), $manage ? admin_url( 'admin.php?page=' . GatewaysPage::SLUG ) : '' );
		}
		if ( null !== $c->get( BankTokenMonitor::class )->problem() ) {
			$out[] = array( 'warning', __( 'The bank API token needs attention.', 'donate-cz' ), current_user_can( Capabilities::MANAGE_DONATIONS ) ? admin_url( 'admin.php?page=' . BankPage::SLUG ) : '' );
		}
		$due = $c->get( DonorPrivacy::class )->due_count();
		if ( $due > 0 ) {
			$out[] = array(
				'warning',
				/* translators: %s: number of donors. */
				sprintf( _n( 'The archiving period of the receipts is over for %s donor. Review the donor and finish the anonymization.', 'The archiving period of the receipts is over for %s donors. Review them and finish the anonymization.', $due, 'donate-cz' ), (string) $due ),
				current_user_can( Capabilities::MANAGE_DONORS ) ? admin_url( 'admin.php?page=' . DonorsPage::SLUG . '&due=1' ) : '',
			);
		}
		$week   = Period::from_request( 'last30', '', '', time(), wp_timezone() );
		$failed = 0;
		foreach ( $c->get( ReportStore::class )->created_statuses( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ), $week->utc_to(), $settings->mode() ) as $row ) {
			$failed += DonationStatus::Failed->value === $row['status'] ? $row['count'] : 0;
		}
		if ( $failed > 0 ) {
			$out[] = array(
				'info',
				/* translators: %s: number of payments. */
				sprintf( _n( '%s payment failed in the last 7 days.', '%s payments failed in the last 7 days.', $failed, 'donate-cz' ), (string) $failed ),
				admin_url( 'admin.php?page=' . DonationsPage::SLUG . '&status=failed' ),
			);
		}
		return $out;
	}

	/**
	 * Donation receipts screen.
	 */
	private function receipts_page(): ReceiptsPage {
		$c = $this->container;
		return new ReceiptsPage(
			$c->get( ReceiptService::class ),
			$c->get( ReceiptDelivery::class ),
			$c->get( AnnualReceipts::class ),
			$c->get( ReceiptStore::class ),
			$c->get( DonationStore::class ),
			static fn(): int => time()
		);
	}

	/**
	 * Bank transfers screen.
	 */
	private function bank_page(): BankPage {
		$c = $this->container;
		return new BankPage(
			$c->get( Settings::class ),
			$c->get( OptionStore::class ),
			$c->get( FioApiProvider::class ),
			static fn(): BankSync => $c->get( BankSync::class ),
			$c->get( BankTokenMonitor::class ),
			$c->get( BankTransactionStore::class ),
			$c->get( AuditLog::class ),
			static fn(): int => time(),
			new BankBoard(
				$c->get( StatementImport::class ),
				$c->get( Reconciliation::class ),
				$c->get( TransferInstructions::class ),
				$c->get( OptionStore::class ),
				$c->get( AuditLog::class ),
				static function (): array {
					$out = array();
					foreach ( get_posts(
						array(
							'post_type'      => Campaign::POST_TYPE,
							'post_status'    => array( 'publish', 'draft', 'private' ),
							'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded admin dropdown.
							'orderby'        => 'title',
							'order'          => 'ASC',
						)
					) as $post ) {
						$out[ (int) $post->ID ] = get_the_title( $post );
					}
					return $out;
				},
				static fn( mixed $file ): string => StatementImport::uploaded_bytes(
					$file,
					static fn( string $path ): bool => is_uploaded_file( $path ),
					static fn( string $path ): string => (string) file_get_contents( $path ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local upload, read into memory and never stored.
				)
			)
		);
	}

	/**
	 * Settings screen.
	 */
	private function settings_page(): SettingsPage {
		$c = $this->container;
		return new SettingsPage( $c->get( Settings::class ), $c->get( MethodRouting::class ), static fn(): GatewayRegistry => $c->get( GatewayRegistry::class ) );
	}

	/**
	 * Donations page.
	 */
	private function donations_page(): DonationsPage {
		$c = $this->container;
		return new DonationsPage( static fn(): DonationList => $c->get( DonationList::class ), $c->get( DonationStore::class ), $c->get( CampaignRepository::class ), $c->get( RefundService::class ), $c->get( TransferPayments::class ), $c->get( AuditLog::class ) );
	}

	/**
	 * Gateway credentials page.
	 */
	private function gateways_page(): GatewaysPage {
		$c = $this->container;
		return new GatewaysPage( $c->get( Settings::class ), static fn(): GatewayRegistry => $c->get( GatewayRegistry::class ), $c->get( AuditLog::class ), $c->get( KeyStore::class ) );
	}

	/**
	 * E-mail settings page.
	 */
	private function emails_page(): EmailsPage {
		$c = $this->container;
		return new EmailsPage( $c->get( EmailSettings::class ), static fn(): Notifications => $c->get( Notifications::class ), $c->get( AuditLog::class ) );
	}

	/**
	 * Appearance presets page.
	 */
	private function appearance_page(): AppearancePage {
		$c = $this->container;
		return new AppearancePage( $c->get( Appearance::class ), $c->get( Settings::class ), $c->get( CampaignRepository::class ), $c->get( AuditLog::class ) );
	}

	/**
	 * Styles and scripts on the plugin's own screens only.
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! str_contains( $hook_suffix, 'donate-cz' ) ) {
			return;
		}
		wp_enqueue_style( 'dcz-admin', AssetUrl::url( 'assets/css/admin.css' ), array(), DCZ_VERSION );
		wp_enqueue_script(
			'dcz-admin',
			AssetUrl::url( 'assets/js/admin.js' ),
			array(),
			DCZ_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}
	/**
	 * Adds menu pages. Every page has its own capability.
	 */
	public function add_menu(): void {
		$overview = $this->overview_page();
		$reports  = $this->reports_page();
		$settings = $this->settings_page();
		$tools    = new ToolsPage( $this->container );
		$donation = $this->donations_page();
		$monthly  = $this->subscriptions_page();
		$gateways = $this->gateways_page();
		$emails   = $this->emails_page();
		$look     = $this->appearance_page();
		$bank     = $this->bank_page();
		$receipts = $this->receipts_page();
		$donors   = $this->donors_page();

		add_menu_page(
			__( 'Donate CZ', 'donate-cz' ),
			__( 'Donate CZ', 'donate-cz' ),
			Capabilities::VIEW_DONATIONS,
			self::MENU_SLUG,
			array( $overview, 'render' ),
			'dashicons-heart',
			26
		);
		add_submenu_page( self::MENU_SLUG, __( 'Overview', 'donate-cz' ), __( 'Overview', 'donate-cz' ), Capabilities::VIEW_DONATIONS, self::MENU_SLUG, array( $overview, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Donations', 'donate-cz' ), __( 'Donations', 'donate-cz' ), Capabilities::VIEW_DONATIONS, DonationsPage::SLUG, array( $donation, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Donors', 'donate-cz' ), __( 'Donors', 'donate-cz' ), Capabilities::VIEW_DONATIONS, DonorsPage::SLUG, array( $donors, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Monthly donations', 'donate-cz' ), __( 'Monthly donations', 'donate-cz' ), Capabilities::VIEW_DONATIONS, SubscriptionsPage::SLUG, array( $monthly, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Bank transfers', 'donate-cz' ), __( 'Bank transfers', 'donate-cz' ), Capabilities::MANAGE_DONATIONS, BankPage::SLUG, array( $bank, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Donation receipts', 'donate-cz' ), __( 'Receipts', 'donate-cz' ), Capabilities::VIEW_DONATIONS, ReceiptsPage::SLUG, array( $receipts, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Reports', 'donate-cz' ), __( 'Reports', 'donate-cz' ), Capabilities::VIEW_REPORTS, ReportsPage::SLUG, array( $reports, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Settings', 'donate-cz' ), __( 'Settings', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, self::SETTINGS_SLUG, array( $settings, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Payment gateways', 'donate-cz' ), __( 'Payment gateways', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, GatewaysPage::SLUG, array( $gateways, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'E-mails', 'donate-cz' ), __( 'E-mails', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, EmailsPage::SLUG, array( $emails, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Appearance', 'donate-cz' ), __( 'Appearance', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, AppearancePage::SLUG, array( $look, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Payment protection', 'donate-cz' ), __( 'Payment protection', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, CardProtectionPage::SLUG, array( $this->protection_page(), 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Tools', 'donate-cz' ), __( 'Tools', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, self::TOOLS_SLUG, array( $tools, 'render' ) );
	}

	/**
	 * Shows the safe mode error to administrators.
	 */
	public function safe_mode_notice(): void {
		$info = $this->container->get( SafeMode::class )->info();
		if ( null === $info || ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::RETRY_ACTION ), self::RETRY_ACTION );
		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p><p><code>%3$s</code></p><p><a class="button" href="%4$s">%5$s</a></p></div>',
			esc_html__( 'Donate CZ is in safe mode.', 'donate-cz' ),
			esc_html__( 'A database update failed. Payment notifications are still received and stored, but new features are disabled until the update succeeds.', 'donate-cz' ),
			esc_html( $info['message'] ),
			esc_url( $url ),
			esc_html__( 'Retry database update', 'donate-cz' )
		);
	}

	/**
	 * Re-runs migrations (nonce + capability).
	 */
	public function handle_retry_migrations(): void {
		check_admin_referer( self::RETRY_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$result = $this->container->get( Migrator::class )->run();
		$this->container->get( AuditLog::class )->record( 'migrations.retried', '', '', array( 'result' => $result ) );
		wp_safe_redirect( add_query_arg( 'dcz_migration', rawurlencode( $result ), admin_url( 'admin.php?page=' . self::TOOLS_SLUG ) ) );
		exit;
	}

	/**
	 * Records which settings changed (never their values).
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $new_value New value.
	 */
	public function audit_settings_change( mixed $old_value, mixed $new_value ): void {
		$this->container->get( Settings::class )->flush();
		$changed = self::changed_keys( is_array( $old_value ) ? $old_value : array(), is_array( $new_value ) ? $new_value : array() );
		if ( array() !== $changed ) {
			$this->container->get( AuditLog::class )->record( 'settings.updated', 'settings', '', array( 'changed' => $changed ) );
		}
	}

	/**
	 * Keys whose values differ.
	 *
	 * @param array<string, mixed> $old_value Previous settings.
	 * @param array<string, mixed> $new_value New settings.
	 * @return list<string>
	 */
	public static function changed_keys( array $old_value, array $new_value ): array {
		$keys    = array_unique( array_merge( array_keys( $old_value ), array_keys( $new_value ) ) );
		$changed = array();
		foreach ( $keys as $key ) {
			if ( ( $old_value[ $key ] ?? null ) !== ( $new_value[ $key ] ?? null ) ) {
				$changed[] = (string) $key;
			}
		}
		sort( $changed );
		return $changed;
	}
}
