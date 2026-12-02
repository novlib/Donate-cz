<?php
/**
 * Plugin bootstrap.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

use DonateCZ\Admin\Admin;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\MockGateway;
use DonateCZ\Updates\GitHubUpdater;

defined( 'ABSPATH' ) || exit;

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
		$c->set( Settings::class, static fn( Container $c ): Settings => new Settings( $c->get( OptionStore::class ), $c->get( Crypto::class ) ) );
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
					static fn(): string => $ip->hash( ClientIp::detect( $_SERVER ) )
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

		return $c;
	}

	/**
	 * Registers gateways. Third parties can add theirs with "dcz_gateways".
	 *
	 * @param Container $c Services.
	 */
	private static function create_gateways( Container $c ): GatewayRegistry {
		$registry = new GatewayRegistry();
		$settings = $c->get( Settings::class );

		if ( self::mock_gateway_enabled() ) {
			$secret = $settings->get_secret( 'mock_webhook_secret' );
			if ( '' === $secret ) {
				$secret = bin2hex( random_bytes( 32 ) );
				$settings->set_secret( 'mock_webhook_secret', $secret );
			}
			$registry->register( new MockGateway( $secret, rest_url( 'donate-cz/v1/mock/checkout' ), $settings->mode() ) );
		}

		/**
		 * Lets extensions register additional gateway adapters.
		 *
		 * @param GatewayRegistry $registry Registry.
		 */
		do_action( 'dcz_gateways', $registry );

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
			}
		}
		if ( DCZ_VERSION !== $stored ) {
			$options->set( self::VERSION_OPTION, DCZ_VERSION );
		}

		( new Cron( $this->container ) )->register();
		( new GitHubUpdater( DCZ_FILE ) )->register_hooks();

		if ( is_admin() ) {
			( new Admin( $this->container ) )->register();
		}

		if ( $this->container->get( SafeMode::class )->is_active() ) {
			// Safe mode: no new features until migrations succeed. Webhooks are
			// still queued (registered by the REST layer from M3 on).
			return;
		}

		/**
		 * Fires when Donate CZ is fully loaded (not in safe mode).
		 *
		 * @param Plugin $plugin The plugin.
		 */
		do_action( 'dcz_loaded', $this );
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
