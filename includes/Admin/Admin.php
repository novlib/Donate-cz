<?php
/**
 * Administration bootstrap.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

defined( 'ABSPATH' ) || exit;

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
use DonateCZ\Http\HttpClient;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\StripeConnect;
use DonateCZ\Payments\Gateways\StripeGateway;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Payments\RefundService;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Addons\AddonManager;
use DonateCZ\Core\Logger;
use DonateCZ\Updates\ReleaseSource;
use DonateCZ\Updates\ReleaseVerifier;
use DonateCZ\Receipts\AnnualReceipts;
use DonateCZ\Receipts\PdfRenderer;
use DonateCZ\Receipts\ReceiptFiles;
use DonateCZ\Receipts\ReceiptTemplate;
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
use DonateCZ\Reports\TotalsRecalculation;

use DonateCZ\Security\CardGuard;

/**
 * Registers the "Donate CZ" menu and its pages (spec 5).
 */
final class Admin {

	public const MENU_SLUG     = 'donate-cz';
	public const SETTINGS_SLUG = 'donate-cz-settings';
	public const TOOLS_SLUG    = 'donate-cz-tools';

	/**
	 * Registered pages left out of the side menu.
	 */
	public const HIDDEN_PAGES = array( BankPage::SLUG, ReceiptTemplatePage::SLUG, AddonsPage::SLUG );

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
	 * Header and app screens.
	 *
	 * @var AdminShell|null
	 */
	private ?AdminShell $shell = null;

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
		( new CampaignEditor( $this->container->get( CampaignRepository::class ), $this->container->get( ProgressService::class ), $this->container->get( AuditLog::class ), $this->container->get( DonationStore::class ), $this->container->get( Settings::class )->mode() ) )->register();

		$this->donations_page()->register();
		$this->gateways_page()->register();
		$this->emails_page()->register();
		$this->receipt_template_page()->register();
		$this->addons_page()->register();
		$this->appearance_page()->register();
		$this->bank_page()->register();
		$this->receipts_page()->register();
		$this->donors_page()->register();
		$this->csv_export()->register();
		$this->reports_page()->register();
		$this->overview_page()->register( (bool) $this->container->get( Settings::class )->get( 'dashboard_widget' ) );
		( new PageSetup( $this->container->get( Settings::class ) ) )->register();
		$this->protection_page()->register();

		$this->shell()->register();
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_menu', array( $this, 'dashboard_first' ), 1000 );
		// After the access check of wp-admin/menu.php, before the menu is drawn.
		add_action( 'admin_head', array( $this, 'hide_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'safe_mode_notice' ) );
		add_action( 'admin_notices', array( $this->subscriptions_page(), 'attention_notice' ) );
		add_action( 'admin_post_' . self::RETRY_ACTION, array( $this, 'handle_retry_migrations' ) );
		add_action( 'admin_post_' . ToolsPage::CHECK_UPDATES, array( new ToolsPage( $this->container ), 'handle_check_updates' ) );
		add_action( 'admin_post_' . TotalsRecalculation::ACTION, array( new ToolsPage( $this->container ), 'handle_recalculate_totals' ) );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'audit_settings_change' ), 10, 2 );
	}

	/**
	 * Payment protection screen.
	 */
	private function protection_page(): CardProtectionPage {
		$c = $this->container;
		return new CardProtectionPage( $c->get( CardGuard::class ), $c->get( Settings::class ), $c->get( AuditLog::class ), $this->settings_page() );
	}

	/**
	 * Monthly donations screen.
	 */
	private function subscriptions_page(): SubscriptionsPage {
		$c = $this->container;
		return new SubscriptionsPage( $c->get( SubscriptionService::class ), $this->shell() );
	}

	/**
	 * Donors screen.
	 */
	private function donors_page(): DonorsPage {
		$c = $this->container;
		return new DonorsPage(
			$this->shell(),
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
			$c->get( AuditLog::class ),
			$c->get( Settings::class )->mode()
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
			static fn(): int => time(),
			wp_timezone(),
			$c->get( Settings::class )->mode(),
			$this->shell()
		);
	}

	/**
	 * Header with tabs and the admin app (one instance).
	 */
	private function shell(): AdminShell {
		$this->shell ??= new AdminShell( $this->container->get( Settings::class )->mode(), DCZ_PATH );
		return $this->shell;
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
		return new DonationsPage( $this->shell(), $c->get( DonationStore::class ), $c->get( CampaignRepository::class ), $c->get( RefundService::class ), $c->get( TransferPayments::class ), $c->get( AuditLog::class ) );
	}

	/**
	 * Gateway credentials page.
	 */
	private function gateways_page(): GatewaysPage {
		$c = $this->container;
		return new GatewaysPage( $c->get( Settings::class ), static fn(): GatewayRegistry => $c->get( GatewayRegistry::class ), $c->get( AuditLog::class ), $c->get( KeyStore::class ), $this->settings_page(), static fn(): StripeConnect => new StripeConnect( $c->get( HttpClient::class ), $c->get( Settings::class ), GatewaysPage::webhook_url( StripeGateway::ID ), substr( hash( 'sha256', home_url() ), 0, 32 ) ) );
	}

	/**
	 * E-mail settings page.
	 */
	private function emails_page(): EmailsPage {
		$c = $this->container;
		return new EmailsPage( $c->get( EmailSettings::class ), static fn(): Notifications => $c->get( Notifications::class ), $c->get( AuditLog::class ) );
	}

	/**
	 * Add-on manager.
	 */
	private function addons_page(): AddonsPage {
		$c = $this->container;
		return new AddonsPage(
			static fn(): AddonManager => new AddonManager(
				static fn( string $repository, string $slug ): ReleaseSource => new ReleaseSource(
					$c->get( HttpClient::class ),
					$c->get( OptionStore::class ),
					static fn(): string => defined( 'DCZ_GITHUB_TOKEN' ) && is_string( DCZ_GITHUB_TOKEN ) ? trim( DCZ_GITHUB_TOKEN ) : '',
					static fn(): int => time(),
					$repository,
					$slug
				),
				new ReleaseVerifier(),
				static fn( string $file ): string => AddonManager::wordpress_installer( $file ),
				static fn( string $gateway ): bool => $c->get( Settings::class )->has_gateway_secrets( $gateway ),
				$c->get( Logger::class ),
				$c->get( AuditLog::class )
			)
		);
	}

	/**
	 * Receipt PDF template editor.
	 */
	private function receipt_template_page(): ReceiptTemplatePage {
		$c = $this->container;
		return new ReceiptTemplatePage(
			$c->get( Settings::class ),
			static fn(): PdfRenderer => new PdfRenderer( ReceiptFiles::wordpress_base() . '/.cache' ),
			static fn( int $attachment ): string => ReceiptTemplate::attachment_bytes( $attachment ),
			$c->get( AuditLog::class ),
			static fn(): int => time()
		);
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
		if ( ! str_contains( $hook_suffix, 'donate-cz' ) && 'campaigns' !== AdminShell::current_page() ) {
			return;
		}
		// The design system first, so badges and cards look the same on every plugin screen.
		wp_register_style( AdminShell::STYLE, AssetUrl::url( 'assets/css/admin-ui.css' ), array(), DCZ_VERSION );
		wp_enqueue_style( 'dcz-admin', AssetUrl::url( 'assets/css/admin.css' ), array( AdminShell::STYLE ), DCZ_VERSION );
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
	 * Puts the Dashboard first in the plugin submenu, above Campaigns (added
	 * by WordPress for the post type). The top-level "Donate CZ" link opens
	 * the first item, so the Dashboard is also the default screen.
	 */
	public function dashboard_first(): void {
		global $submenu;
		if ( is_array( $submenu ) && isset( $submenu[ self::MENU_SLUG ] ) && is_array( $submenu[ self::MENU_SLUG ] ) ) {
			$submenu[ self::MENU_SLUG ] = self::dashboard_on_top( $submenu[ self::MENU_SLUG ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reordering the plugin's own submenu.
		}
	}

	/**
	 * Takes the hidden pages out of the side menu. Not on admin_menu: the
	 * access check of wp-admin/menu.php finds a plugin page through its
	 * submenu item, so a page removed before it can no longer be opened
	 * ("Sorry, you are not allowed to access this page"). admin_head runs
	 * after the check and before the menu is drawn.
	 */
	public function hide_pages(): void {
		global $submenu;
		if ( is_array( $submenu ) && isset( $submenu[ self::MENU_SLUG ] ) && is_array( $submenu[ self::MENU_SLUG ] ) ) {
			$submenu[ self::MENU_SLUG ] = self::without_hidden( $submenu[ self::MENU_SLUG ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Hiding the plugin's own submenu items.
		}
	}

	/**
	 * Submenu items without the pages that are reached from another screen:
	 * "Fio – Bank transfer" lives in Settings → Payments (OPEN-QUESTIONS 181).
	 * The page stays registered, so its address and capability are unchanged.
	 *
	 * @param array<int|string, mixed> $items Items of $submenu[ MENU_SLUG ].
	 * @return array<int|string, mixed>
	 */
	public static function without_hidden( array $items ): array {
		return array_filter( $items, static fn( mixed $item ): bool => ! ( is_array( $item ) && isset( $item[2] ) && in_array( $item[2], self::HIDDEN_PAGES, true ) ) );
	}

	/**
	 * Submenu items with the Dashboard (the menu slug) first, others in order.
	 *
	 * @param array<int|string, mixed> $items Items of $submenu[ MENU_SLUG ].
	 * @return list<mixed>
	 */
	public static function dashboard_on_top( array $items ): array {
		$first = array();
		$rest  = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item[2] ) && self::MENU_SLUG === $item[2] ) {
				$first[] = $item;
			} else {
				$rest[] = $item;
			}
		}
		return array_merge( $first, $rest );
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
		add_submenu_page( self::MENU_SLUG, __( 'Dashboard', 'donate-cz' ), __( 'Dashboard', 'donate-cz' ), Capabilities::VIEW_DONATIONS, self::MENU_SLUG, array( $overview, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Donations', 'donate-cz' ), __( 'Donations', 'donate-cz' ), Capabilities::VIEW_DONATIONS, DonationsPage::SLUG, array( $donation, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Donors', 'donate-cz' ), __( 'Donors', 'donate-cz' ), Capabilities::VIEW_DONATIONS, DonorsPage::SLUG, array( $donors, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Monthly donations', 'donate-cz' ), __( 'Monthly donations', 'donate-cz' ), Capabilities::VIEW_DONATIONS, SubscriptionsPage::SLUG, array( $monthly, 'render' ) );
		// Hidden from the menu (without_hidden()), opened from Settings → Payments.
		$hook = add_submenu_page( self::MENU_SLUG, BankPage::title(), BankPage::title(), Capabilities::MANAGE_DONATIONS, BankPage::SLUG, array( $bank, 'render' ) );
		if ( is_string( $hook ) ) {
			// Without a menu item WordPress finds no title for the browser tab.
			add_action(
				'load-' . $hook,
				static function (): void {
					$GLOBALS['title'] = BankPage::title(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Title of the plugin's own hidden page.
				}
			);
		}
		add_submenu_page( self::MENU_SLUG, __( 'Donation receipts', 'donate-cz' ), __( 'Receipts', 'donate-cz' ), Capabilities::VIEW_DONATIONS, ReceiptsPage::SLUG, array( $receipts, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Reports', 'donate-cz' ), __( 'Reports', 'donate-cz' ), Capabilities::VIEW_REPORTS, ReportsPage::SLUG, array( $reports, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Settings', 'donate-cz' ), __( 'Settings', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, self::SETTINGS_SLUG, array( $settings, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Payments', 'donate-cz' ), __( 'Payments', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, GatewaysPage::SLUG, array( $gateways, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'E-mails', 'donate-cz' ), __( 'E-mails', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, EmailsPage::SLUG, array( $emails, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Receipt settings', 'donate-cz' ), __( 'Receipt settings', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, SettingsPage::RECEIPTS_SLUG, array( $settings, 'render_receipts' ) );
		// Hidden from the menu (without_hidden()), opened from Settings → Payments.
		$addons = add_submenu_page( self::MENU_SLUG, AddonsPage::title(), AddonsPage::title(), Capabilities::MANAGE_SETTINGS, AddonsPage::SLUG, array( $this->addons_page(), 'render' ) );
		if ( is_string( $addons ) ) {
			add_action(
				'load-' . $addons,
				static function (): void {
					$GLOBALS['title'] = AddonsPage::title(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Title of the plugin's own hidden page.
				}
			);
		}
		// Hidden from the menu (without_hidden()), opened from Settings → Receipts.
		$template = add_submenu_page( self::MENU_SLUG, ReceiptTemplatePage::title(), ReceiptTemplatePage::title(), Capabilities::MANAGE_SETTINGS, ReceiptTemplatePage::SLUG, array( $this->receipt_template_page(), 'render' ) );
		if ( is_string( $template ) ) {
			add_action(
				'load-' . $template,
				static function (): void {
					$GLOBALS['title'] = ReceiptTemplatePage::title(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Title of the plugin's own hidden page.
					add_action( 'admin_enqueue_scripts', 'wp_enqueue_media' );
				}
			);
		}
		add_submenu_page( self::MENU_SLUG, __( 'Appearance', 'donate-cz' ), __( 'Appearance', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, AppearancePage::SLUG, array( $look, 'render' ) );
		add_submenu_page( self::MENU_SLUG, __( 'Security', 'donate-cz' ), __( 'Security', 'donate-cz' ), Capabilities::MANAGE_SETTINGS, CardProtectionPage::SLUG, array( $this->protection_page(), 'render' ) );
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
