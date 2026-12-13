<?php
/**
 * Plugin updates from GitHub Releases.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Updates;

use DonateCZ\Core\Container;
use DonateCZ\Core\Logger;
use DonateCZ\Core\OptionStore;
use DonateCZ\Core\Settings;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;

defined( 'ABSPATH' ) || exit;

/**
 * Verified updater (spec 22.3, 22.4).
 *
 * The "Update URI" header points to GitHub, so WordPress asks the
 * `update_plugins_github.com` filter instead of WordPress.org. The package
 * offered to WordPress is the API URL of the release ZIP; when WordPress
 * downloads it, `upgrader_pre_download` fetches the ZIP, its .sha256 and
 * .sig files itself and hands over the file only after ReleaseVerifier has
 * accepted it. A failed check cancels the update with a clear error.
 *
 * Off with DCZ_DISABLE_UPDATER or the "Updates from GitHub" setting. Errors
 * only go to the log; the updater never blocks the administration. MAJOR
 * versions are never installed automatically, releases with a Security
 * section are highlighted.
 *
 * Releases are cached for 12 hours (spec 22.3). "Check again" in Dashboard,
 * Updates and "Check for updates now" in Tools, System status ask GitHub
 * at once (OPEN-QUESTIONS 177).
 */
final class GitHubUpdater {

	public const SLUG = ReleaseSource::SLUG;

	/**
	 * Constructor.
	 *
	 * @param string           $plugin_file Plugin basename, e.g. "donate-cz/donate-cz.php".
	 * @param string           $installed   Installed version.
	 * @param ReleaseSource    $source      Releases.
	 * @param ReleaseVerifier  $verifier    Integrity check.
	 * @param Logger           $logger      Log.
	 * @param \Closure(): bool $beta        Beta channel is on.
	 */
	public function __construct(
		private string $plugin_file,
		private string $installed,
		private ReleaseSource $source,
		private ReleaseVerifier $verifier,
		private Logger $logger,
		private \Closure $beta
	) {
	}

	/**
	 * The updater as the plugin runs it.
	 *
	 * @param Container $c Services.
	 */
	public static function for_container( Container $c ): self {
		$settings = $c->get( Settings::class );
		return new self(
			plugin_basename( DCZ_FILE ),
			DCZ_VERSION,
			new ReleaseSource(
				$c->get( HttpClient::class ),
				$c->get( OptionStore::class ),
				// The token lives only in wp-config.php (spec 22.3).
				static fn(): string => defined( 'DCZ_GITHUB_TOKEN' ) && is_string( DCZ_GITHUB_TOKEN ) ? trim( DCZ_GITHUB_TOKEN ) : '',
				static fn(): int => time()
			),
			new ReleaseVerifier(),
			$c->get( Logger::class ),
			static fn(): bool => (bool) $settings->get( 'updater_beta' )
		);
	}

	/**
	 * Updater of an add-on published in its own GitHub repository, signed
	 * with the same release key as Donate CZ (ReleaseVerifier).
	 *
	 * @param Container $c           Services.
	 * @param string    $plugin_file Plugin basename, e.g. "donate-cz-gopay/donate-cz-gopay.php".
	 * @param string    $installed   Installed version.
	 * @param string    $repository  GitHub "owner/name".
	 * @param string    $slug        Plugin slug.
	 */
	public static function for_addon( Container $c, string $plugin_file, string $installed, string $repository, string $slug ): self {
		$settings = $c->get( Settings::class );
		return new self(
			$plugin_file,
			$installed,
			new ReleaseSource(
				$c->get( HttpClient::class ),
				$c->get( OptionStore::class ),
				static fn(): string => defined( 'DCZ_GITHUB_TOKEN' ) && is_string( DCZ_GITHUB_TOKEN ) ? trim( DCZ_GITHUB_TOKEN ) : '',
				static fn(): int => time(),
				$repository,
				$slug
			),
			new ReleaseVerifier(),
			$c->get( Logger::class ),
			static fn(): bool => (bool) $settings->get( 'updater_beta' )
		);
	}

	/**
	 * Main file of the updated plugin.
	 */
	private function main_file(): string {
		return self::SLUG === $this->source->slug() ? DCZ_FILE : WP_PLUGIN_DIR . '/' . $this->plugin_file;
	}

	/**
	 * Releases and the stored check results.
	 */
	public function source(): ReleaseSource {
		return $this->source;
	}

	/**
	 * Newest release in the channel of the site, from the cache only.
	 *
	 * @return array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}|null
	 */
	public function cached_release(): ?array {
		return $this->source->cached( ( $this->beta )() );
	}

	/**
	 * "Check for updates now" (Tools): asks GitHub at once, verifies the
	 * newest package (SHA-256 and signature, nothing is installed) and lets
	 * WordPress rebuild its list of updates.
	 */
	public function check_now(): void {
		$release = $this->release( true );
		if ( null !== $release ) {
			$this->fetch_verified( $release );
		}
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
	}

	/**
	 * Whether the site owner pressed "Check again" in Dashboard, Updates.
	 * WordPress checks the plugins on that screen when it loads.
	 */
	public static function forced_by_wordpress(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag of a core screen; it only skips the cache.
		return doing_action( 'load-update-core.php' ) && ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' );
	}

	/**
	 * Whether the updater is switched off.
	 *
	 * @param bool $setting Value of the "updater_enabled" setting.
	 */
	public static function disabled( bool $setting ): bool {
		return ! $setting || ( defined( 'DCZ_DISABLE_UPDATER' ) && DCZ_DISABLE_UPDATER );
	}

	/**
	 * Registers the WordPress hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'update_plugins_github.com', array( $this, 'filter_update' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'filter_plugin_information' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'pre_download' ), 10, 2 );
		add_filter( 'auto_update_plugin', array( $this, 'auto_update' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache_after_upgrade' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'security_notice' ) );
	}

	/**
	 * Newest release or null; errors are logged, never shown.
	 *
	 * @param bool $force Ask GitHub even when the cache is fresh.
	 * @return array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}|null
	 */
	private function release( bool $force = false ): ?array {
		try {
			return $this->source->latest( ( $this->beta )(), $force );
		} catch ( HttpError $e ) {
			$this->logger->warning( 'updater', 'Update check failed.', array( 'error' => $e->getMessage() ) );
			return $this->source->cached( ( $this->beta )() );
		}
	}

	/**
	 * Update data for wp_update_plugins().
	 *
	 * @param mixed $update      Update data, false if none yet.
	 * @param mixed $plugin_data Installed plugin header data.
	 * @param mixed $plugin_file Plugin basename.
	 * @return mixed
	 */
	public function filter_update( $update, $plugin_data, $plugin_file ) {
		if ( $plugin_file !== $this->plugin_file ) {
			return $update;
		}
		$release = $this->release( self::forced_by_wordpress() );
		if ( null === $release ) {
			return $update;
		}
		$data  = is_array( $plugin_data ) ? $plugin_data : array();
		$newer = version_compare( $release['version'], $this->installed, '>' );
		return array(
			'id'             => 'github.com/' . $this->source->repository(),
			'slug'           => $this->source->slug(),
			'plugin'         => $this->plugin_file,
			'version'        => $newer ? $release['version'] : $this->installed,
			'url'            => $release['html_url'],
			// Listed under "no_update" when not newer: keeps the auto-update toggle without a reinstall.
			'package'        => $newer ? $release['zip'] : '',
			'requires_php'   => (string) ( $data['RequiresPHP'] ?? '' ),
			'requires'       => (string) ( $data['RequiresWP'] ?? '' ),
			'upgrade_notice' => $newer ? $this->upgrade_notice( $release ) : '',
		);
	}

	/**
	 * Text shown under the plugin in the list of updates.
	 *
	 * @param array{version: string, security: bool} $release Release.
	 */
	private function upgrade_notice( array $release ): string {
		$notes = array();
		if ( $release['security'] ) {
			$notes[] = __( 'Security update: please install it soon.', 'donate-cz' );
		}
		$notes[] = self::is_major( $this->installed, $release['version'] )
			? __( 'New major version: back up the database first. It is not installed automatically.', 'donate-cz' )
			: __( 'Back up the database before updating.', 'donate-cz' );
		return implode( ' ', $notes );
	}

	/**
	 * Whether the update raises the MAJOR version.
	 *
	 * @param string $installed Installed version.
	 * @param string $candidate New version.
	 */
	public static function is_major( string $installed, string $candidate ): bool {
		return (int) explode( '.', $candidate )[0] > (int) explode( '.', $installed )[0];
	}

	/**
	 * No automatic update to a new MAJOR version (spec 22.3).
	 *
	 * @param mixed $update Whether to update.
	 * @param mixed $item   Update offer.
	 * @return mixed
	 */
	public function auto_update( $update, $item ) {
		if ( ! is_object( $item ) || ( $item->plugin ?? '' ) !== $this->plugin_file ) {
			return $update;
		}
		$new = (string) ( $item->new_version ?? '' );
		return '' !== $new && self::is_major( $this->installed, $new ) ? false : $update;
	}

	/**
	 * Downloads and verifies the package before WordPress unpacks it.
	 *
	 * @param mixed $reply   False to let WordPress download.
	 * @param mixed $package Package URL.
	 * @return mixed File path, WP_Error or the unchanged reply.
	 */
	public function pre_download( $reply, $package ) {
		if ( false !== $reply || ! is_string( $package ) ) {
			return $reply;
		}
		$release = $this->source->cached( true );
		if ( null === $release || $package !== $release['zip'] ) {
			if ( str_starts_with( $package, $this->source->api() . '/' ) ) {
				return new \WP_Error( 'dcz_update_unknown', __( 'The Donate CZ update package is not known. Check for updates again.', 'donate-cz' ) );
			}
			return $reply;
		}
		[ $zip, $problem ] = $this->fetch_verified( $release );
		if ( null === $zip ) {
			return new \WP_Error( 'dcz_update_download', __( 'The Donate CZ update could not be downloaded from GitHub. Try again later.', 'donate-cz' ) );
		}
		if ( '' !== $problem ) {
			/* translators: %s: reason in English. */
			return new \WP_Error( 'dcz_update_verification', sprintf( __( 'The Donate CZ update was cancelled because the package could not be verified: %s Download the release from GitHub and check it manually.', 'donate-cz' ), $problem ) );
		}
		$file = wp_tempnam( $this->source->slug() . '-' . $release['version'] . '.zip' );
		if ( '' === $file || false === file_put_contents( $file, $zip ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary file for the upgrader.
			return new \WP_Error( 'dcz_update_write', __( 'The Donate CZ update could not be saved to a temporary file.', 'donate-cz' ) );
		}
		$this->logger->info( 'updater', 'Update package verified.', array( 'version' => $release['version'] ) );
		return $file;
	}

	/**
	 * Downloads a release with its checksum and signature and checks them;
	 * the result is stored for Tools, System status.
	 *
	 * @param array{version: string, zip: string, zip_digest: ?string, sig: string, sha256: string} $release Release.
	 * @return array{0: ?string, 1: string} ZIP bytes (null when the download failed) and the problem ('' = valid).
	 */
	private function fetch_verified( array $release ): array {
		try {
			$zip      = $this->source->download( $release['zip'] );
			$checksum = $this->source->download( $release['sha256'], 4096 );
			$sig      = $this->source->download( $release['sig'], 4096 );
		} catch ( HttpError $e ) {
			$this->logger->warning( 'updater', 'Update download failed.', array( 'error' => $e->getMessage() ) );
			$this->source->record_verification( $release['version'], 'The package could not be downloaded: ' . $e->getMessage() );
			return array( null, '' );
		}
		$problem = $this->verifier->check( $zip, $checksum, $sig, $release['zip_digest'] );
		$this->source->record_verification( $release['version'], $problem );
		if ( '' !== $problem ) {
			$this->logger->error( 'updater', 'Update refused: ' . $problem, array( 'version' => $release['version'] ) );
		}
		return array( $zip, $problem );
	}

	/**
	 * "View details" content.
	 *
	 * @param mixed $result Result.
	 * @param mixed $action API action.
	 * @param mixed $args   Arguments.
	 * @return mixed
	 */
	public function filter_plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || $this->source->slug() !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$release = $this->release();
		if ( null === $release ) {
			return $result;
		}
		$headers   = get_file_data(
			$this->main_file(),
			array(
				'Name'        => 'Plugin Name',
				'Description' => 'Description',
				'Author'      => 'Author',
				'PluginURI'   => 'Plugin URI',
				'RequiresWP'  => 'Requires at least',
				'RequiresPHP' => 'Requires PHP',
			)
		);
		$changelog = '' !== $release['body']
			? wpautop( esc_html( $release['body'] ) )
			: '<p>' . esc_html__( 'Release notes are not available.', 'donate-cz' ) . '</p>';
		$changelog = '<p><strong>' . esc_html( $this->upgrade_notice( $release ) ) . '</strong></p>' . $changelog
			. sprintf( '<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>', esc_url( $release['html_url'] ), esc_html__( 'View the release on GitHub', 'donate-cz' ) );
		return (object) array(
			'name'          => $headers['Name'],
			'slug'          => $this->source->slug(),
			'version'       => $release['version'],
			'author'        => esc_html( $headers['Author'] ),
			'homepage'      => esc_url( $headers['PluginURI'] ),
			'requires'      => $headers['RequiresWP'],
			'requires_php'  => $headers['RequiresPHP'],
			'last_updated'  => $release['published_at'],
			'download_link' => $release['zip'],
			'sections'      => array(
				'description' => '<p>' . esc_html( $headers['Description'] ) . '</p>',
				'changelog'   => $changelog,
			),
		);
	}

	/**
	 * Prominent notice when a security update is waiting (cache only, no request).
	 */
	public function security_notice(): void {
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$release = $this->source->cached( ( $this->beta )() );
		if ( null === $release || ! $release['security'] || ! version_compare( $release['version'], $this->installed, '>' ) ) {
			return;
		}
		$name = self::SLUG === $this->source->slug() ? 'Donate CZ' : (string) get_file_data( $this->main_file(), array( 'Name' => 'Plugin Name' ) )['Name'];
		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: 1: plugin name, 2: version number. */
					__( '%1$s %2$s is a security update. Back up the database and update the plugin as soon as possible.', 'donate-cz' ),
					'' !== $name ? $name : $this->source->slug(),
					$release['version']
				)
			),
			esc_url( self_admin_url( 'plugins.php' ) ),
			esc_html__( 'Plugins', 'donate-cz' )
		);
	}

	/**
	 * Drops the cache after this plugin was updated.
	 *
	 * @param mixed $upgrader Upgrader.
	 * @param mixed $options  Details.
	 */
	public function clear_cache_after_upgrade( $upgrader, $options ): void {
		if ( ! is_array( $options ) || 'plugin' !== ( $options['type'] ?? '' ) ) {
			return;
		}
		$plugins = is_array( $options['plugins'] ?? null ) ? $options['plugins'] : array( $options['plugin'] ?? '' );
		if ( in_array( $this->plugin_file, $plugins, true ) ) {
			$this->source->clear();
		}
	}
}
