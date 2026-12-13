<?php
/**
 * Plugin bootstrap.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

use DonateCZ\Admin\Admin;
use DonateCZ\Admin\DonationsPage;
use DonateCZ\Campaigns\CampaignPostType;
use DonateCZ\Campaigns\CampaignRepository;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Reports\TotalsRecalculation;
use DonateCZ\Donations\DonationService;
use DonateCZ\Appearance\Appearance;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Frontend\Assets;
use DonateCZ\Frontend\FormRenderer;
use DonateCZ\Frontend\MockCheckout;
use DonateCZ\Frontend\Preview;
use DonateCZ\Frontend\ProgressRenderer;
use DonateCZ\Frontend\Shortcodes;
use DonateCZ\Frontend\CampaignShortcodes;
use DonateCZ\Frontend\Blocks;
use DonateCZ\Frontend\Templates;
use DonateCZ\I18n\Multilingual;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\TokenCache;
use DonateCZ\Http\TransientTokenCache;
use DonateCZ\Http\WpHttpClient;
use DonateCZ\Payments\CancellationQueue;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\ComgateGateway;
use DonateCZ\Payments\Gateways\CsobGateway;
use DonateCZ\Payments\Gateways\GoPayGateway;
use DonateCZ\Payments\Gateways\GpWebpayGateway;
use DonateCZ\Payments\Gateways\MockGateway;
use DonateCZ\Payments\Gateways\PayPalGateway;
use DonateCZ\Payments\Gateways\PaysGateway;
use DonateCZ\Payments\Gateways\StripeGateway;
use DonateCZ\Payments\Gateways\ThePayGateway;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Payments\OrderNumbers;
use DonateCZ\Payments\PayLink;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\PendingPayments;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Banking\BankSync;
use DonateCZ\Banking\BankTokenMonitor;
use DonateCZ\Banking\FioApiProvider;
use DonateCZ\Banking\Import\StatementImport;
use DonateCZ\Banking\Matcher;
use DonateCZ\Banking\Reconciliation;
use DonateCZ\Banking\StandingOrderMonitor;
use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Repositories\BankTransactionStore;
use DonateCZ\Repositories\WpdbBankTransactionStore;
use DonateCZ\Banking\TransferPayments;
use DonateCZ\Banking\TransferScheduler;
use DonateCZ\Banking\VariableSymbols;
use DonateCZ\Payments\RefundService;
use DonateCZ\Payments\ReminderScheduler;
use DonateCZ\Payments\RenewalScheduler;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Payments\WpdbOrderNumbers;
use DonateCZ\Portal\DonorPortal;
use DonateCZ\Portal\PortalAuth;
use DonateCZ\Portal\TokenStore;
use DonateCZ\Portal\WpdbTokenStore;
use DonateCZ\Repositories\DonationList;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Repositories\WpdbDonationStore;
use DonateCZ\Repositories\ReceiptStore;
use DonateCZ\Repositories\WpdbReceiptStore;
use DonateCZ\Receipts\LocalTime;
use DonateCZ\Addons\AddonCatalog;
use DonateCZ\Addons\GatewayContext;
use DonateCZ\Addons\LicenseGate;
use DonateCZ\Receipts\PdfRenderer;
use DonateCZ\Receipts\ReceiptTemplate;
use DonateCZ\Receipts\ReceiptFiles;
use DonateCZ\Receipts\ReceiptService;
use DonateCZ\Donors\DonorPrivacy;
use DonateCZ\Donors\AresLookup;
use DonateCZ\Donors\DonorService;
use DonateCZ\Donors\DonorSummaries;
use DonateCZ\Repositories\DonorStore;
use DonateCZ\Repositories\DonorList;
use DonateCZ\Repositories\WpdbDonorStore;
use DonateCZ\Repositories\ReportStore;
use DonateCZ\Repositories\WpdbReportStore;
use DonateCZ\Reports\Reports;
use DonateCZ\Payments\SubscriptionHistory;
use DonateCZ\Receipts\ReceiptDelivery;
use DonateCZ\Receipts\AnnualReceipts;
use DonateCZ\Rest\PayLinkController;
use DonateCZ\Admin\CardProtectionPage;
use DonateCZ\Payments\WebhookQueue;
use DonateCZ\Emails\MailQueue;
use DonateCZ\Core\OptionQueue;
use DonateCZ\Rest\AresController;
use DonateCZ\Security\CardGuard;
use DonateCZ\Security\SecurityMonitor;
use DonateCZ\Security\Turnstile;
use DonateCZ\Rest\RestApi;
use DonateCZ\Rest\Admin\DashboardController;
use DonateCZ\Rest\Admin\ListsController;
use DonateCZ\Admin\SystemAlerts;
use DonateCZ\Rest\WebhookController;
use DonateCZ\Security\RateLimiter;
use DonateCZ\Security\RedirectGuard;
use DonateCZ\Security\SessionToken;
use DonateCZ\Security\WpdbCounterStore;
use DonateCZ\Updates\GitHubUpdater;

/**
 * Wires services and hooks. Runs on plugins_loaded.
 */
final class Plugin {

	public const VERSION_OPTION = 'dcz_version';

	/**
	 * The booted instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Constructor.
	 *
	 * @param Container $container Services.
	 */
	private function __construct( private Container $container ) {
	}

	/**
	 * Boots the plugin once (plugins_loaded).
	 */
	public static function boot(): void {
		if ( null !== self::$instance ) {
			return;
		}
		self::$instance = new self( self::create_container() );
		self::$instance->register();
	}

	/**
	 * The booted instance.
	 *
	 * @throws \LogicException When called before plugins_loaded.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			throw new \LogicException( 'Donate CZ is not booted yet.' );
		}
		return self::$instance;
	}

	/**
	 * Service container.
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Builds the service container (also used by activation and uninstall,
	 * which run without boot()).
	 */
	public static function create_container(): Container {
		global $wpdb;
		$c = new Container();

		$c->set( OptionStore::class, static fn(): OptionStore => new WpOptionStore() );
		$c->set( Crypto::class, static fn(): Crypto => Crypto::from_wordpress() );
		$c->set( Multilingual::class, static fn(): Multilingual => Multilingual::detect() );
		$c->set( Settings::class, static fn( Container $c ): Settings => new Settings( $c->get( OptionStore::class ), $c->get( Crypto::class ), null, $c->get( Multilingual::class ) ) );
		$c->set( TableWriter::class, static fn(): TableWriter => new WpdbTableWriter( $wpdb ) );
		$c->set( ClientIp::class, static fn( Container $c ): ClientIp => ClientIp::from_options( $c->get( OptionStore::class ) ) );
		$c->set(
			Logger::class,
			static fn( Container $c ): Logger => new Logger(
				$c->get( TableWriter::class ),
				$c->get( Settings::class )->get( 'debug' ) ? Logger::DEBUG : Logger::INFO
			)
		);
		$c->set(
			AuditLog::class,
			static function ( Container $c ): AuditLog {
				$ip = $c->get( ClientIp::class );
				return new AuditLog(
					$c->get( TableWriter::class ),
					static fn(): int => get_current_user_id(),
					static fn(): string => $ip->hash( ClientIp::detect( $_SERVER, (string) $c->get( Settings::class )->get( 'trusted_ip_header' ) ) )
				);
			}
		);
		$c->set( SafeMode::class, static fn( Container $c ): SafeMode => new SafeMode( $c->get( OptionStore::class ) ) );
		$c->set(
			Migrator::class,
			static fn( Container $c ): Migrator => new Migrator(
				$c->get( OptionStore::class ),
				new DbLock( $wpdb, 'migrate' ),
				$c->get( SafeMode::class ),
				( new DatabaseMigrations( $wpdb ) )->all()
			)
		);
		$c->set( GatewayRegistry::class, static fn( Container $c ): GatewayRegistry => self::create_gateways( $c ) );
		$c->set(
			WebhookQueue::class,
			static fn( Container $c ): WebhookQueue => new WebhookQueue(
				new OptionQueue( $c->get( OptionStore::class ), WebhookQueue::OPTION, static fn( string $name ): Lock => new DbLock( $wpdb, $name, 5 ), WebhookQueue::MAX )
			)
		);
		$c->set(
			MailQueue::class,
			static fn( Container $c ): MailQueue => new MailQueue(
				new OptionQueue( $c->get( OptionStore::class ), MailQueue::OPTION, static fn( string $name ): Lock => new DbLock( $wpdb, $name, 5 ), MailQueue::MAX )
			)
		);
		$c->set(
			Mailer::class,
			static fn( Container $c ): Mailer => new Mailer(
				$c->get( EmailSettings::class ),
				$c->get( Logger::class ),
				Mailer::wp_mail_transport(),
				wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				$c->get( MailQueue::class ),
				static fn(): int => time()
			)
		);
		$c->set(
			CardGuard::class,
			static fn( Container $c ): CardGuard => new CardGuard(
				$c->get( RateLimiter::class ),
				$c->get( OptionStore::class ),
				$c->get( Settings::class ),
				static function ( string $kind, string $reason ) use ( $c ): void {
					$c->get( Logger::class )->warning( 'antispam', 'Card protection alert.', array( 'kind' => $kind ) );
					$c->get( AuditLog::class )->record( 'card_protection.' . $kind, '', '', array(), 'system' );
					$c->get( Notifications::class )->security_alert( $reason, CardProtectionPage::url() );
				},
				static fn(): int => time()
			)
		);
		$c->set( MethodRouting::class, static fn( Container $c ): MethodRouting => new MethodRouting( $c->get( OptionStore::class ) ) );
		$c->set( CampaignRepository::class, static fn( Container $c ): CampaignRepository => new CampaignRepository( $c->get( Multilingual::class ) ) );
		$c->set( DonationStore::class, static fn(): DonationStore => new WpdbDonationStore( $wpdb ) );
		$c->set( ProgressService::class, static fn( Container $c ): ProgressService => ProgressService::with_transients( $c->get( DonationStore::class ), $c->get( Settings::class )->mode() ) );
		$c->set( SessionToken::class, static fn(): SessionToken => SessionToken::from_wordpress() );
		$c->set(
			RateLimiter::class,
			static function ( Container $c ) use ( $wpdb ): RateLimiter {
				$c->get( ClientIp::class ); // Ensures the site salt exists.
				return new RateLimiter( new WpdbCounterStore( $wpdb ), (string) $c->get( OptionStore::class )->get( ClientIp::SALT_OPTION, '' ) );
			}
		);
		$c->set( HttpClient::class, static fn(): HttpClient => new WpHttpClient() );
		$c->set( TokenCache::class, static fn(): TokenCache => new TransientTokenCache() );
		$c->set( TokenStore::class, static fn(): TokenStore => new WpdbTokenStore( $wpdb ) );
		$c->set(
			PortalAuth::class,
			static fn( Container $c ): PortalAuth => new PortalAuth(
				$c->get( TokenStore::class ),
				$c->get( DonationStore::class ),
				$c->get( RateLimiter::class ),
				PortalAuth::wordpress_key(),
				static fn(): int => time()
			)
		);
		$c->set(
			PaymentProcessor::class,
			static fn( Container $c ): PaymentProcessor => new PaymentProcessor(
				$c->get( DonationStore::class ),
				$c->get( Logger::class ),
				static fn(): int => time(),
				static fn( string $name ): Lock => new DbLock( $wpdb, $name, 5 ),
				static fn(): array => array( (int) $c->get( Settings::class )->get( 'renewal_max_attempts' ), (int) $c->get( Settings::class )->get( 'renewal_retry_days' ) )
			)
		);
		$c->set(
			SubscriptionService::class,
			static fn( Container $c ): SubscriptionService => new SubscriptionService(
				$c->get( GatewayRegistry::class ),
				$c->get( PaymentProcessor::class ),
				$c->get( DonationStore::class ),
				$c->get( AuditLog::class ),
				$c->get( Logger::class ),
				static fn( string $name ): Lock => new DbLock( $wpdb, $name, 5 ),
				static fn(): int => time(),
				new CancellationQueue( $c->get( OptionStore::class ) )
			)
		);
		$c->set(
			RenewalScheduler::class,
			static fn( Container $c ): RenewalScheduler => new RenewalScheduler(
				$c->get( DonationStore::class ),
				$c->get( GatewayRegistry::class ),
				$c->get( PaymentProcessor::class ),
				$c->get( Logger::class ),
				static fn( string $name ): Lock => new DbLock( $wpdb, $name, 0 ),
				static fn(): int => time()
			)
		);
		$c->set(
			PendingPayments::class,
			static fn( Container $c ): PendingPayments => new PendingPayments(
				$c->get( DonationStore::class ),
				$c->get( GatewayRegistry::class ),
				$c->get( PaymentProcessor::class ),
				$c->get( Logger::class ),
				static fn(): int => (int) $c->get( Settings::class )->get( 'abandon_after_hours' ),
				static fn(): int => time()
			)
		);
		$c->set(
			ReminderScheduler::class,
			static fn( Container $c ): ReminderScheduler => new ReminderScheduler(
				$c->get( DonationStore::class ),
				$c->get( PaymentProcessor::class ),
				$c->get( Logger::class ),
				static fn( string $name ): Lock => new DbLock( $wpdb, $name, 0 ),
				static fn(): int => time(),
				static fn(): array => array( (int) $c->get( Settings::class )->get( 'reminder_days_before' ), (int) $c->get( Settings::class )->get( 'reminder_missed_limit' ) )
			)
		);
		$c->set( TransferInstructions::class, static fn( Container $c ): TransferInstructions => new TransferInstructions( $c->get( Settings::class ), $c->get( CampaignRepository::class ) ) );
		$c->set( BankTransactionStore::class, static fn(): BankTransactionStore => new WpdbBankTransactionStore( $wpdb ) );
		$c->set(
			FioApiProvider::class,
			static fn( Container $c ): FioApiProvider => new FioApiProvider(
				$c->get( HttpClient::class ),
				$c->get( OptionStore::class ),
				static fn(): string => $c->get( Settings::class )->get_secret( FioApiProvider::TOKEN_SECRET ),
				static fn( string $name ): Lock => new DbLock( $wpdb, $name, 0 ),
				static fn(): int => time()
			)
		);
		$c->set( Matcher::class, static fn( Container $c ): Matcher => new Matcher( $c->get( DonationStore::class ), $c->get( BankTransactionStore::class ), $c->get( PaymentProcessor::class ), $c->get( Logger::class ) ) );
		$c->set(
			BankSync::class,
			static fn( Container $c ): BankSync => new BankSync(
				$c->get( FioApiProvider::class ),
				$c->get( BankTransactionStore::class ),
				$c->get( Matcher::class ),
				$c->get( Logger::class ),
				static fn(): int => time(),
				static function ( array $result ) use ( $c ): void {
					$c->get( OptionStore::class )->set( BankSync::LAST_RUN_OPTION, $result, false );
				}
			)
		);
		$c->set( StatementImport::class, static fn( Container $c ): StatementImport => new StatementImport( $c->get( BankTransactionStore::class ), $c->get( Matcher::class ), $c->get( Logger::class ), static fn(): int => time() ) );
		$c->set( ReceiptStore::class, static fn(): ReceiptStore => new WpdbReceiptStore( $wpdb ) );
		$c->set( DonorStore::class, static fn(): DonorStore => new WpdbDonorStore( $wpdb ) );
		$c->set( ReportStore::class, static fn(): ReportStore => new WpdbReportStore( $wpdb ) );
		$c->set( SubscriptionHistory::class, static fn( Container $c ): SubscriptionHistory => new SubscriptionHistory( $c->get( DonationStore::class ), $c->get( AuditLog::class ), static fn(): int => time() ) );
		$c->set(
			Reports::class,
			static fn( Container $c ): Reports => new Reports(
				$c->get( ReportStore::class ),
				$c->get( OptionStore::class ),
				static fn( string $key ): mixed => get_transient( $key ),
				static function ( string $key, mixed $value ): void {
					set_transient( $key, $value, Reports::CACHE_TTL );
				}
			)
		);
		$c->set( DonorService::class, static fn( Container $c ): DonorService => new DonorService( $c->get( DonorStore::class ), $c->get( AuditLog::class ), static fn(): int => time() ) );
		$c->set(
			DonorPrivacy::class,
			static fn( Container $c ): DonorPrivacy => new DonorPrivacy(
				$c->get( DonorStore::class ),
				$c->get( DonationStore::class ),
				$c->get( ReceiptStore::class ),
				$c->get( ReceiptFiles::class ),
				$c->get( Settings::class ),
				$c->get( AuditLog::class ),
				static fn(): int => time(),
				static fn(): array => array_values( array_map( static fn( $g ): string => $g->label(), array_filter( $c->get( GatewayRegistry::class )->configured(), static fn( $g ): bool => 'mock' !== $g->id() ) ) ),
				wp_timezone()
			)
		);
		$c->set( ReceiptFiles::class, static fn(): ReceiptFiles => new ReceiptFiles( ReceiptFiles::wordpress_base() ) );
		$c->set(
			ReceiptService::class,
			static fn( Container $c ): ReceiptService => new ReceiptService(
				$c->get( ReceiptStore::class ),
				$c->get( DonationStore::class ),
				$c->get( CampaignRepository::class ),
				$c->get( Settings::class ),
				$c->get( ReceiptFiles::class ),
				new PdfRenderer( ReceiptFiles::wordpress_base() . '/.cache' ),
				new LocalTime( wp_timezone(), (string) get_option( 'date_format', 'j. n. Y' ) ),
				$c->get( Logger::class ),
				static fn( string $name ): Lock => new DbLock( $wpdb, $name, 10 ),
				static fn(): int => time(),
				static fn( int $attachment ): string => ReceiptTemplate::attachment_bytes( $attachment ),
				$c->get( AuditLog::class )
			)
		);
		$c->set(
			ReceiptDelivery::class,
			static fn( Container $c ): ReceiptDelivery => new ReceiptDelivery(
				$c->get( ReceiptService::class ),
				$c->get( ReceiptStore::class ),
				$c->get( Notifications::class ),
				$c->get( Settings::class ),
				$c->get( Logger::class ),
				static fn(): string => self::portal_url( $c ),
				static fn(): int => time()
			)
		);
		$c->set( AnnualReceipts::class, static fn( Container $c ): AnnualReceipts => new AnnualReceipts( $c->get( ReceiptService::class ), $c->get( ReceiptDelivery::class ), $c->get( OptionStore::class ), static fn(): int => time(), wp_timezone() ) );
		$c->set( Reconciliation::class, static fn( Container $c ): Reconciliation => new Reconciliation( $c->get( DonationStore::class ), $c->get( BankTransactionStore::class ), $c->get( Matcher::class ), $c->get( CampaignRepository::class ), $c->get( AuditLog::class ), static fn(): int => time() ) );
		$c->set( StandingOrderMonitor::class, static fn( Container $c ): StandingOrderMonitor => new StandingOrderMonitor( $c->get( DonationStore::class ), $c->get( PaymentProcessor::class )->subscriptions(), static fn(): int => time() ) );
		$c->set( BankTokenMonitor::class, static fn( Container $c ): BankTokenMonitor => new BankTokenMonitor( $c->get( Settings::class ), $c->get( OptionStore::class ), $c->get( FioApiProvider::class ), static fn(): int => time() ) );
		$c->set( TransferPayments::class, static fn( Container $c ): TransferPayments => new TransferPayments( $c->get( PaymentProcessor::class ), $c->get( AuditLog::class ) ) );
		$c->set(
			TransferScheduler::class,
			static fn( Container $c ): TransferScheduler => new TransferScheduler(
				$c->get( DonationStore::class ),
				$c->get( PaymentProcessor::class ),
				$c->get( Logger::class ),
				static fn(): array => array( (int) $c->get( Settings::class )->get( 'transfer_reminder_days' ), (int) $c->get( Settings::class )->get( 'transfer_abandon_days' ) ),
				static fn(): int => time()
			)
		);
		$c->set( PayLink::class, static fn(): PayLink => new PayLink( PayLink::wordpress_key(), LazyUrl::rest( '/pay' ), static fn(): int => time() ) );
		$c->set( KeyStore::class, static fn( Container $c ): KeyStore => new KeyStore( $c->get( Settings::class ) ) );
		$c->set( OrderNumbers::class, static fn( Container $c ): OrderNumbers => new WpdbOrderNumbers( $wpdb, $c->get( OptionStore::class ), static fn(): int => time() ) );
		$c->set( RefundService::class, static fn( Container $c ): RefundService => new RefundService( $c->get( GatewayRegistry::class ), $c->get( PaymentProcessor::class ), $c->get( AuditLog::class ) ) );
		$c->set( DonationList::class, static fn(): DonationList => new DonationList( $wpdb ) );
		$c->set( EmailSettings::class, static fn( Container $c ): EmailSettings => new EmailSettings( $c->get( OptionStore::class ), $c->get( Multilingual::class ) ) );
		$c->set( Appearance::class, static fn( Container $c ): Appearance => new Appearance( $c->get( OptionStore::class ) ) );
		$c->set(
			Notifications::class,
			static function ( Container $c ): Notifications {
				$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
				return new Notifications(
					$c->get( EmailSettings::class ),
					$c->get( Mailer::class ),
					$c->get( DonationStore::class ),
					$c->get( CampaignRepository::class ),
					$c->get( Settings::class ),
					static function ( string $utc ): string {
						$time = strtotime( $utc . ' UTC' );
						return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ), $time );
					},
					static fn( int $id ): string => DonationsPage::detail_url( $id ),
					$site,
					static fn( Subscription $subscription ): string => add_query_arg( $c->get( PortalAuth::class )->manage_args( $subscription ), self::portal_url( $c ) ),
					static fn( Donation $renewal ): string => $c->get( PayLink::class )->url( $renewal ),
					$c->get( TransferInstructions::class )
				);
			}
		);
		$c->set(
			DonationService::class,
			static function ( Container $c ): DonationService {
				$campaigns = $c->get( CampaignRepository::class );
				return new DonationService(
					$c->get( Settings::class ),
					$campaigns,
					$c->get( MethodRouting::class ),
					$c->get( GatewayRegistry::class ),
					$c->get( DonationStore::class ),
					$c->get( SessionToken::class ),
					$c->get( RateLimiter::class ),
					$c->get( Logger::class ),
					static fn( Donation $donation, array $data ): PaymentContext => self::payment_context( $donation, $data, $campaigns ),
					$c->get( CardGuard::class ),
					static fn(): Turnstile => new Turnstile(
						$c->get( HttpClient::class ),
						(string) $c->get( Settings::class )->get( 'turnstile_site_key' ),
						$c->get( Settings::class )->get_secret( CardProtectionPage::SECRET )
					)
				);
			}
		);

		return $c;
	}

	/**
	 * URL of the donor portal page (home page when none is set).
	 *
	 * @param Container $c Services.
	 */
	public static function portal_url( Container $c ): string {
		$page = $c->get( Settings::class )->page( 'portal_page' );
		$url  = $page > 0 ? get_permalink( $page ) : false;
		return is_string( $url ) && '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * Gateway context of a new donation: return, cancel and notification URLs.
	 *
	 * @param Donation             $donation  Donation.
	 * @param array<string, mixed> $data      Validated form data.
	 * @param CampaignRepository   $campaigns Campaigns.
	 */
	private static function payment_context( Donation $donation, array $data, CampaignRepository $campaigns ): PaymentContext {
		$return   = add_query_arg( 'donation', $donation->public_id, rest_url( 'donate-cz/v1/return/' . $donation->gateway ) );
		$campaign = $campaigns->find( $donation->campaign_id );
		return new PaymentContext(
			return_url: $return,
			cancel_url: add_query_arg( 'cancelled', '1', $return ),
			notification_url: rest_url( 'donate-cz/v1/webhook/' . $donation->gateway ),
			/* translators: %s: campaign title. */
			description: mb_substr( sprintf( __( 'Donation: %s', 'donate-cz' ), null === $campaign ? get_bloginfo( 'name' ) : $campaign->title ), 0, 100 ),
			email: (string) ( $data['email'] ?? '' ),
			first_name: (string) ( $data['first_name'] ?? '' ),
			last_name: (string) ( $data['last_name'] ?? '' ),
			locale: determine_locale(),
			method: $donation->gateway_method,
		);
	}

	/**
	 * Registers gateways. Third parties can add theirs with "dcz_gateways".
	 *
	 * @param Container $c Services.
	 */
	private static function create_gateways( Container $c ): GatewayRegistry {
		$registry = new GatewayRegistry();
		$settings = $c->get( Settings::class );

		$registry->register(
			new StripeGateway(
				$c->get( HttpClient::class ),
				$settings->mode(),
				static fn( string $name ): string => $settings->get_secret( $name ),
				static fn(): int => time()
			)
		);

		$registry->register(
			new PayPalGateway(
				$c->get( HttpClient::class ),
				$c->get( TokenCache::class ),
				$c->get( OptionStore::class ),
				$settings->mode(),
				static fn( string $name ): string => $settings->get_secret( $name ),
				(string) $settings->get( 'organization_name' ),
				(int) $settings->get( 'renewal_max_attempts' ),
				(bool) $settings->get( 'paypal_price_override' )
			)
		);
		$registry->register(
			new GoPayGateway(
				$c->get( HttpClient::class ),
				$c->get( TokenCache::class ),
				$settings->mode(),
				static fn( string $name ): string => $settings->get_secret( $name ),
				static fn(): int => time()
			)
		);

		$registry->register(
			new ComgateGateway(
				$c->get( HttpClient::class ),
				$c->get( OrderNumbers::class ),
				static fn( int $id ): ?string => $c->get( DonationStore::class )->find_donation_by_id( $id )?->public_id,
				$settings->mode(),
				static fn( string $name ): string => $settings->get_secret( $name ),
				static fn(): int => time()
			)
		);
		foreach ( array( GpWebpayGateway::ID, GpWebpayGateway::ID_FIO ) as $profile ) {
			$registry->register(
				new GpWebpayGateway(
					$c->get( HttpClient::class ),
					$c->get( KeyStore::class ),
					$c->get( OrderNumbers::class ),
					$settings->mode(),
					static fn( string $name ): string => $settings->get_secret( $name ),
					static fn(): int => time(),
					$profile
				)
			);
		}
		$registry->register(
			new CsobGateway(
				$c->get( HttpClient::class ),
				$c->get( KeyStore::class ),
				$c->get( OrderNumbers::class ),
				$settings->mode(),
				static fn( string $name ): string => $settings->get_secret( $name ),
				static fn(): int => time(),
				(bool) $settings->get( 'csob_recurring' )
			)
		);
		$registry->register(
			new ThePayGateway(
				$c->get( HttpClient::class ),
				$c->get( Logger::class ),
				$settings->mode(),
				static fn( string $name ): string => $settings->get_secret( $name ),
				static fn(): int => time(),
				LazyUrl::rest( '/webhook/' . ThePayGateway::ID ),
				static function ( string $public_id ) use ( $c ): ?string {
					$store    = $c->get( DonationStore::class );
					$donation = $store->find_donation( $public_id );
					return null === $donation || null === $donation->subscription_id ? null : $store->find_subscription_by_id( $donation->subscription_id )?->public_id;
				}
			)
		);
		$registry->register(
			new TransferGateway(
				$c->get( TransferInstructions::class ),
				new VariableSymbols( $c->get( DonationStore::class ), (int) $settings->get( 'variable_symbol_length' ) )
			)
		);
		$registry->register(
			new PaysGateway(
				$settings->mode(),
				static fn( string $name ): string => $settings->get_secret( $name ),
				LazyUrl::rest( '/return/' . PaysGateway::ID ),
				LazyUrl::rest( '/webhook/' . PaysGateway::ID )
			)
		);

		if ( self::mock_gateway_enabled() ) {
			$secret = $settings->get_secret( 'mock_webhook_secret' );
			if ( '' === $secret ) {
				$secret = bin2hex( random_bytes( 32 ) );
				$settings->set_secret( 'mock_webhook_secret', $secret );
			}
			$registry->register( new MockGateway( $secret, MockCheckout::url(), $settings->mode() ) );
		}

		/**
		 * Lets add-ons register additional gateway adapters (add-on API,
		 * AddonCatalog::API_VERSION).
		 *
		 * @param GatewayRegistry $registry Registry.
		 * @param GatewayContext  $context  Services of Donate CZ for gateways.
		 */
		do_action( 'dcz_gateways', $registry, new GatewayContext( $c ) );

		return $registry;
	}

	/**
	 * The mock gateway exists only in debug environments (spec 15).
	 */
	public static function mock_gateway_enabled(): bool {
		return ( defined( 'WP_DEBUG' ) && WP_DEBUG ) || ( defined( 'DCZ_ENABLE_MOCK_GATEWAY' ) && constant( 'DCZ_ENABLE_MOCK_GATEWAY' ) );
	}

	/**
	 * Registers hooks.
	 */
	private function register(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		$requirements = Requirements::for_environment();
		if ( array() !== $requirements->errors() ) {
			add_action(
				'admin_notices',
				static function () use ( $requirements ): void {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Donate CZ is inactive:', 'donate-cz' ) . '</strong></p><ul>';
					foreach ( $requirements->errors() as $error ) {
						echo '<li>' . esc_html( $error ) . '</li>';
					}
					echo '</ul></div>';
				}
			);
			return;
		}

		$options  = $this->container->get( OptionStore::class );
		$migrator = $this->container->get( Migrator::class );
		$stored   = (string) $options->get( self::VERSION_OPTION, '' );
		if ( self::should_run_migrations( $migrator->is_pending(), $this->container->get( SafeMode::class )->is_active(), $stored, DCZ_VERSION ) ) {
			$result = $migrator->run();
			if ( Migrator::FAILED === $result ) {
				$this->container->get( Logger::class )->error( 'migrations', 'Database migration failed; safe mode is on.', array( 'version' => $migrator->current_version() ) );
				// The e-mail is built on init, when links can be made.
				add_action( 'init', array( $this, 'safe_mode_alert' ), 0 );
			}
		}
		if ( DCZ_VERSION !== $stored ) {
			$options->set( self::VERSION_OPTION, DCZ_VERSION );
			// Cached totals of an older version are rebuilt once (OPEN-QUESTIONS 179).
			$container = $this->container;
			add_action(
				'init',
				static function () use ( $container ): void {
					TotalsRecalculation::for_container( $container )->run();
				},
				20
			);
		}

		// Plain filters that language plugins may read before init.
		$c = $this->container;
		$c->get( Multilingual::class )->register(
			static fn(): array => $c->get( Settings::class )->translatable_strings() + $c->get( EmailSettings::class )->translatable_strings()
		);
		Capabilities::register_role_label();

		// Everything else is registered on init: at plugins_loaded $wp_rewrite
		// does not exist yet, so rest_url(), get_permalink() and the gateway
		// and pay-link URLs built from them would end in a fatal error.
		// Priority 0 keeps the init callbacks added below (post type,
		// shortcodes, blocks) in this same init run.
		add_action( 'init', array( $this, 'register_runtime' ), 0 );
	}

	/**
	 * Hooks, routes, shortcodes and services (init, priority 0).
	 *
	 * @internal Called by WordPress.
	 */
	public function register_runtime(): void {
		( new Cron( $this->container ) )->register();
		Multisite::for_wordpress()->register();
		$this->register_updater();

		if ( is_admin() ) {
			( new Admin( $this->container ) )->register();
		}

		( new CampaignPostType() )->register();

		if ( $this->container->get( SafeMode::class )->is_active() ) {
			// Safe mode: no new features until migrations succeed. Webhooks are
			// still verified and their events queued (spec 22.1).
			$this->webhook_controller( $this->container->get( WebhookQueue::class ) )->register();
			return;
		}

		$this->register_frontend();

		/**
		 * Fires when Donate CZ is fully loaded (not in safe mode).
		 *
		 * @param Plugin $plugin The plugin.
		 */
		do_action( 'dcz_loaded', $this );
	}

	/**
	 * Verified updater from GitHub Releases (spec 22.3), also in safe mode so
	 * a fixed version can be installed.
	 */
	private function register_updater(): void {
		$c        = $this->container;
		$settings = $c->get( Settings::class );
		if ( GitHubUpdater::disabled( (bool) $settings->get( 'updater_enabled' ) ) ) {
			return;
		}
		GitHubUpdater::for_container( $c )->register_hooks();
		if ( is_admin() || wp_doing_cron() ) {
			self::register_addon_updaters( $c );
		}
	}

	/**
	 * Updates of the installed official add-ons from their own GitHub
	 * repositories, verified with the release key of Donate CZ.
	 *
	 * @param Container $c Services.
	 */
	private static function register_addon_updaters( Container $c ): void {
		foreach ( AddonCatalog::all() as $addon ) {
			$path = WP_PLUGIN_DIR . '/' . $addon['file'];
			if ( ! is_file( $path ) || ! LicenseGate::updates_allowed( $addon['slug'] ) ) {
				continue;
			}
			$version = (string) get_file_data( $path, array( 'Version' => 'Version' ) )['Version'];
			if ( '' !== $version ) {
				GitHubUpdater::for_addon( $c, $addon['file'], $version, $addon['repository'], $addon['slug'] )->register_hooks();
			}
		}
	}

	/**
	 * Webhook endpoint; with a queue it only stores verified events (safe mode).
	 *
	 * @param WebhookQueue|null $queue Safe mode queue.
	 */
	private function webhook_controller( ?WebhookQueue $queue ): WebhookController {
		$c = $this->container;
		return new WebhookController(
			$c->get( GatewayRegistry::class ),
			$c->get( PaymentProcessor::class ),
			$c->get( Logger::class ),
			$c->get( RateLimiter::class ),
			static fn(): string => $c->get( ClientIp::class )->hash( ClientIp::detect( $_SERVER, (string) $c->get( Settings::class )->get( 'trusted_ip_header' ) ) ),
			static fn(): int => time(),
			$queue
		);
	}

	/**
	 * Read-only dashboard route of the administration (M11a).
	 */
	public function dashboard_controller(): DashboardController {
		$c = $this->container;
		return new DashboardController(
			$c->get( Reports::class ),
			$c->get( ReportStore::class ),
			static fn( TotalsScope $scope ): array => $c->get( DonationList::class )->page( DonationList::filters( array( 'campaign' => (string) $scope->campaign_id ), $scope->mode ) )['rows'],
			static fn(): array => SystemAlerts::for_container( $c )->all(),
			static function ( int $id ) use ( $c ): string {
				$campaign = $id > 0 ? $c->get( CampaignRepository::class )->find( $id ) : null;
				return null === $campaign ? '' : $campaign->title;
			},
			static function ( string $utc ): string {
				$time = strtotime( $utc . ' UTC' );
				return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $time );
			},
			static fn(): int => time(),
			wp_timezone(),
			$c->get( Settings::class )->mode(),
			static fn(): array => $c->get( CampaignRepository::class )->choices()
		);
	}

	/**
	 * Routes of the administration screens: built only when the REST API runs.
	 *
	 * @internal Called by WordPress on rest_api_init.
	 */
	public function register_admin_routes(): void {
		$this->dashboard_controller()->register_routes();
		$this->lists_controller()->register_routes();
	}

	/**
	 * REST routes of the lists in the administration (M11b).
	 */
	public function lists_controller(): ListsController {
		$c = $this->container;
		return new ListsController(
			static fn( array $filters ): array => $c->get( DonationList::class )->page( $filters ),
			static fn( array $filters ): array => ( new DonorList( $GLOBALS['wpdb'] ) )->page( $filters ),
			$c->get( DonationStore::class ),
			$c->get( SubscriptionService::class ),
			static function ( int $id ) use ( $c ): string {
				$campaign = $id > 0 ? $c->get( CampaignRepository::class )->find( $id ) : null;
				return null === $campaign ? '' : $campaign->title;
			},
			static function ( string $utc, bool $with_time ): string {
				$time   = strtotime( $utc . ' UTC' );
				$format = (string) get_option( 'date_format' ) . ( $with_time ? ' ' . (string) get_option( 'time_format' ) : '' );
				return false === $time ? '' : (string) wp_date( $format, $time );
			},
			static fn(): int => $c->get( DonorPrivacy::class )->due_count(),
			$c->get( Settings::class )->mode(),
			$c->get( DonorService::class )
		);
	}

	/**
	 * E-mail to the administrator when a migration fails (OPEN-QUESTIONS 27).
	 *
	 * @internal Called by WordPress on init.
	 */
	public function safe_mode_alert(): void {
		try {
			$this->container->get( Notifications::class )->security_alert(
				__( 'The database update of Donate CZ failed, so the plugin runs in safe mode: donation forms are off. Payment notifications are still verified and kept, and they are processed once the update succeeds. Open the administration and use "Retry database update".', 'donate-cz' ),
				admin_url( 'admin.php?page=' . Admin::MENU_SLUG )
			);
		} catch ( \Throwable $e ) {
			$this->container->get( Logger::class )->error( 'migrations', 'Safe mode alert could not be sent.', array( 'error' => get_class( $e ) ) );
		}
	}

	/**
	 * Shortcodes, assets, REST API and the mock checkout.
	 */
	private function register_frontend(): void {
		$c     = $this->container;
		$clock = static fn(): int => time();
		$api   = rest_url( RestApi::ROUTE_NAMESPACE . '/' );

		$look     = $c->get( Appearance::class );
		$assets   = new Assets( $c->get( Settings::class ), static fn(): string => $look->css() );
		$progress = new ProgressRenderer( $c->get( ProgressService::class ), $api, $look );
		$assets->register();

		add_action(
			'init',
			static function () use ( $c, $clock, $api, $assets, $progress, $look ): void {
				$badge = Mode::Test === $c->get( Settings::class )->mode() && current_user_can( Capabilities::MANAGE_SETTINGS );
				$form  = new FormRenderer( $c->get( Settings::class ), $c->get( MethodRouting::class ), $c->get( GatewayRegistry::class ), $progress, $api, static fn(): bool => Preview::is_active(), $badge, $look );
				$base  = new Shortcodes( $c->get( Settings::class ), $c->get( CampaignRepository::class ), $form, $progress, $assets, $clock );
				$base->register();
				$more = new CampaignShortcodes(
					$c->get( Settings::class ),
					$c->get( CampaignRepository::class ),
					$base,
					$c->get( ProgressService::class ),
					$progress,
					$c->get( DonationStore::class ),
					$assets,
					$api,
					$c->get( Settings::class )->mode(),
					wp_timezone(),
					$clock,
					static function (): string {
						$id  = get_queried_object_id();
						$url = $id > 0 ? get_permalink( $id ) : false;
						return is_string( $url ) ? $url : home_url( '/' );
					},
					static fn( string $key ): mixed => get_transient( $key ),
					static function ( string $key, mixed $value ): void {
						set_transient( $key, $value, CampaignShortcodes::DONORS_TTL );
					},
					$look,
					Templates::from_wordpress()
				);
				$more->register();
				( new Blocks(
					array(
						'form'      => array( $base, 'form' ),
						'button'    => array( $base, 'button' ),
						'progress'  => array( $base, 'progress' ),
						'campaign'  => array( $more, 'campaign' ),
						'campaigns' => array( $more, 'campaigns' ),
						'donors'    => array( $more, 'donors' ),
						'stats'     => array( $more, 'stats' ),
						'share'     => array( $more, 'share' ),
						'thankyou'  => array( $more, 'thankyou' ),
					),
					$c->get( CampaignRepository::class ),
					static fn(): array => array_map( static fn( array $p ): string => (string) $p['name'], array_diff_key( $look->all()['presets'], array( Appearance::DEFAULT_ID => true ) ) )
				) )->register();
			}
		);
		CampaignShortcodes::register_invalidation();

		( new RestApi(
			$c->get( Settings::class ),
			$c->get( DonationService::class ),
			$c->get( DonationStore::class ),
			$c->get( CampaignRepository::class ),
			$c->get( ProgressService::class ),
			$c->get( GatewayRegistry::class ),
			$c->get( PaymentProcessor::class ),
			$c->get( SessionToken::class ),
			$c->get( RateLimiter::class ),
			$c->get( ClientIp::class ),
			$clock,
			static fn(): RedirectGuard => RedirectGuard::from_wordpress(),
			$c->get( TransferInstructions::class ),
			$c->get( Multilingual::class )
		) )->register();

		add_action(
			'dcz_donation_status_changed',
			static function ( Donation $donation ): void {
				ProgressService::invalidate( $donation->campaign_id );
			}
		);
		( new DonorSummaries( static fn(): DonorStore => $c->get( DonorStore::class ) ) )->register();
		$c->get( CardGuard::class )->register();
		( new SecurityMonitor(
			$c->get( AuditLog::class ),
			$c->get( RateLimiter::class ),
			static function ( string $reason, string $link ) use ( $c ): void {
				$c->get( Notifications::class )->security_alert( $reason, $link );
			},
			static function ( string $role ): array {
				$object = get_role( $role );
				return null === $object ? array() : array_keys( array_filter( $object->capabilities ) );
			},
			static fn(): int => time()
		) )->register();

		$this->webhook_controller( null )->register();
		add_action( 'rest_api_init', array( $this, 'register_admin_routes' ) );

		( new AresController(
			$c->get( Settings::class ),
			static fn(): AresLookup => AresLookup::with_transients( $c->get( HttpClient::class ) ),
			$c->get( RateLimiter::class ),
			static fn(): string => $c->get( ClientIp::class )->hash( ClientIp::detect( $_SERVER, (string) $c->get( Settings::class )->get( 'trusted_ip_header' ) ) ),
			$clock
		) )->register();

		( new PayLinkController(
			$c->get( PayLink::class ),
			$c->get( DonationStore::class ),
			$c->get( DonationService::class ),
			$c->get( RateLimiter::class ),
			static fn(): string => $c->get( ClientIp::class )->hash( ClientIp::detect( $_SERVER, (string) $c->get( Settings::class )->get( 'trusted_ip_header' ) ) ),
			$clock,
			home_url( '/' )
		) )->register();

		$c->get( Notifications::class )->register();
		$c->get( SubscriptionService::class )->register();
		$c->get( ReceiptService::class )->register();
		$c->get( ReceiptDelivery::class )->register();
		$c->get( DonorPrivacy::class )->register();
		$c->get( Reports::class )->register();
		$c->get( SubscriptionHistory::class )->register();

		( new DonorPortal(
			$c->get( PortalAuth::class ),
			$c->get( DonationStore::class ),
			$c->get( SubscriptionService::class ),
			$c->get( DonationService::class ),
			$c->get( Notifications::class ),
			$c->get( CampaignRepository::class ),
			static fn(): string => $c->get( ClientIp::class )->hash( ClientIp::detect( $_SERVER, (string) $c->get( Settings::class )->get( 'trusted_ip_header' ) ) ),
			static fn(): string => self::portal_url( $c ),
			static function ( string $utc ): string {
				$time = strtotime( $utc . ' UTC' );
				return false === $time ? '' : (string) wp_date( (string) get_option( 'date_format' ), $time );
			},
			static fn(): int => time(),
			$assets,
			$c->get( ReceiptService::class )
		) )->register();

		$mock = $c->get( GatewayRegistry::class )->get( MockGateway::ID );
		if ( $mock instanceof MockGateway ) {
			( new MockCheckout( $mock, $c->get( DonationStore::class ), $c->get( PaymentProcessor::class ) ) )->register();
		}
	}

	/**
	 * Whether pending migrations run automatically on this request.
	 *
	 * After a failure (safe mode) they do not retry on every page load; they
	 * retry when the plugin was updated or when an administrator presses
	 * "Retry database update".
	 *
	 * @param bool   $pending        Migrations are pending.
	 * @param bool   $safe_mode      Safe mode is on.
	 * @param string $stored_version Plugin version stored at the last run.
	 * @param string $code_version   Running plugin version.
	 */
	public static function should_run_migrations( bool $pending, bool $safe_mode, string $stored_version, string $code_version ): bool {
		return $pending && ( ! $safe_mode || $stored_version !== $code_version );
	}

	/**
	 * Loads translations.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'donate-cz', false, dirname( plugin_basename( DCZ_FILE ) ) . '/languages' );
	}
}
