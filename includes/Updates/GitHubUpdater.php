<?php
/**
 * Plugin updates from GitHub Releases.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Updates;

use WP_Error;
use WP_Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Feeds the native WordPress plugin update system with the latest stable
 * GitHub Release of the plugin.
 *
 * The main plugin file declares an "Update URI" header pointing to GitHub,
 * so WordPress core never asks WordPress.org about this plugin and instead
 * calls the `update_plugins_github.com` filter, handled here.
 *
 * The repository is public, so no credentials are used or needed.
 *
 * TODO(donate-cz): M10 replaces this with the verified updater from spec 22.3
 * (SHA-256 + Ed25519 signature check, beta channel, ETag caching).
 */
final class GitHubUpdater {

	/**
	 * GitHub repository in "owner/name" form.
	 */
	const REPOSITORY = 'novlib/Donate-cz';

	/**
	 * Plugin slug (directory name inside the release ZIP).
	 */
	const SLUG = 'donate-cz';

	/**
	 * Exact name of the release asset WordPress installs.
	 */
	const ASSET_NAME = 'donate-cz.zip';

	/**
	 * Transient holding the sanitized latest release data.
	 */
	const CACHE_KEY = 'dcz_github_release';

	/**
	 * Cache lifetime for a successful API response.
	 */
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Cache lifetime after a failed request, to avoid hammering the API
	 * (unauthenticated GitHub API limit is 60 requests per hour per IP).
	 */
	const ERROR_CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Plugin basename, e.g. "donate-cz/donate-cz.php".
	 *
	 * @var string
	 */
	private string $plugin_file;

	/**
	 * Latest release, memoized for the current request.
	 *
	 * @var array<string, string>|false|null Null when not loaded yet, false when unavailable.
	 */
	private array|false|null $release = null;

	/**
	 * Constructor.
	 *
	 * @param string $plugin_main_file Absolute path to the main plugin file.
	 */
	public function __construct( string $plugin_main_file ) {
		$this->plugin_file = plugin_basename( $plugin_main_file );
	}

	/**
	 * Registers the WordPress hooks.
	 */
	public function register_hooks(): void {
		add_filter( 'update_plugins_github.com', array( $this, 'filter_update' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'filter_plugin_information' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( $this, 'clear_cache_after_upgrade' ), 10, 2 );
	}

	/**
	 * Provides update data for this plugin to wp_update_plugins().
	 *
	 * @param array<string, mixed>|false $update      Update data, false if none yet.
	 * @param array<string, mixed>       $plugin_data Installed plugin header data.
	 * @param string                     $plugin_file Plugin basename.
	 * @return array<string, mixed>|false
	 */
	public function filter_update( $update, $plugin_data, $plugin_file ) {
		if ( $plugin_file !== $this->plugin_file ) {
			return $update;
		}

		$release = $this->get_latest_release();
		if ( ! $release ) {
			return $update;
		}

		$installed_version = isset( $plugin_data['Version'] ) ? (string) $plugin_data['Version'] : '';
		$is_newer          = version_compare( $release['version'], $installed_version, '>' );

		$data = array(
			'slug'         => self::SLUG,
			'url'          => $release['html_url'],
			'requires_php' => isset( $plugin_data['RequiresPHP'] ) ? $plugin_data['RequiresPHP'] : '',
			'requires'     => isset( $plugin_data['RequiresWP'] ) ? $plugin_data['RequiresWP'] : '',
		);

		if ( $is_newer ) {
			$data['version'] = $release['version'];
			$data['package'] = $release['package'];
		} else {
			// Listed under "no_update": keeps the auto-update toggle available
			// without offering a reinstall or downgrade.
			$data['version'] = $installed_version;
			$data['package'] = '';
		}

		return $data;
	}

	/**
	 * Supplies the "View details" modal content for this plugin.
	 *
	 * @param false|object|array<string, mixed> $result The result object or array. Default false.
	 * @param string                            $action The API action being performed.
	 * @param mixed                             $args   Plugin API arguments.
	 * @return false|object|array<string, mixed>
	 */
	public function filter_plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}

		$release = $this->get_latest_release();
		if ( ! $release ) {
			return $result;
		}

		$headers = get_file_data(
			DCZ_FILE,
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

		$changelog .= sprintf(
			'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
			esc_url( $release['html_url'] ),
			esc_html__( 'View the release on GitHub', 'donate-cz' )
		);

		return (object) array(
			'name'          => $headers['Name'],
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => esc_html( $headers['Author'] ),
			'homepage'      => esc_url( $headers['PluginURI'] ),
			'requires'      => $headers['RequiresWP'],
			'requires_php'  => $headers['RequiresPHP'],
			'last_updated'  => $release['published_at'],
			'download_link' => $release['package'],
			'sections'      => array(
				'description' => '<p>' . esc_html( $headers['Description'] ) . '</p>',
				'changelog'   => $changelog,
			),
		);
	}

	/**
	 * Drops the cached release after this plugin has been updated.
	 *
	 * @param WP_Upgrader $upgrader Upgrader instance.
	 * @param mixed       $options  Details of the completed upgrade.
	 */
	public function clear_cache_after_upgrade( $upgrader, $options ): void {
		if ( ! is_array( $options ) || empty( $options['type'] ) || 'plugin' !== $options['type'] ) {
			return;
		}

		$plugins = array();
		if ( ! empty( $options['plugins'] ) && is_array( $options['plugins'] ) ) {
			$plugins = $options['plugins'];
		} elseif ( ! empty( $options['plugin'] ) ) {
			$plugins = array( $options['plugin'] );
		}

		if ( in_array( $this->plugin_file, $plugins, true ) ) {
			self::clear_cache();
		}
	}

	/**
	 * Deletes the cached release data.
	 */
	public static function clear_cache(): void {
		delete_site_transient( self::CACHE_KEY );
	}

	/**
	 * Returns the latest stable release, from cache when possible.
	 *
	 * @return array<string, string>|false Sanitized release data, or false when unavailable.
	 */
	private function get_latest_release() {
		if ( null !== $this->release ) {
			return $this->release;
		}

		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			$this->release = empty( $cached['error'] ) ? $cached : false;
			return $this->release;
		}

		$release = $this->fetch_latest_release();

		if ( is_wp_error( $release ) ) {
			$this->log_error( $release );
			set_site_transient( self::CACHE_KEY, array( 'error' => true ), self::ERROR_CACHE_TTL );
			$this->release = false;
			return false;
		}

		set_site_transient( self::CACHE_KEY, $release, self::CACHE_TTL );
		$this->release = $release;

		return $release;
	}

	/**
	 * Requests the latest stable release from the GitHub API.
	 *
	 * @return array<string, string>|WP_Error Sanitized release data or an error.
	 */
	private function fetch_latest_release() {
		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest',
			array(
				'timeout'    => 10,
				// Generic agent on purpose: do not disclose the site URL to GitHub.
				'user-agent' => 'Donate-cz-Updater/' . DCZ_VERSION,
				'headers'    => array(
					'Accept'               => 'application/vnd.github+json',
					'X-GitHub-Api-Version' => '2022-11-28',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'dcz_http_status', sprintf( 'GitHub API returned HTTP %d.', $code ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'dcz_invalid_json', 'GitHub API returned invalid JSON.' );
		}

		return $this->parse_release( $data );
	}

	/**
	 * Validates and sanitizes a GitHub release object.
	 *
	 * @param array<mixed> $data Decoded release JSON.
	 * @return array<string, string>|WP_Error
	 */
	private function parse_release( array $data ) {
		if ( ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return new WP_Error( 'dcz_not_stable', 'Latest release is not a stable release.' );
		}

		$tag = isset( $data['tag_name'] ) && is_string( $data['tag_name'] ) ? $data['tag_name'] : '';
		if ( ! preg_match( '/^v((?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*))$/', $tag, $matches ) ) {
			return new WP_Error( 'dcz_invalid_tag', 'Release tag is not in the vMAJOR.MINOR.PATCH format.' );
		}
		$version = $matches[1];

		$package = '';
		if ( ! empty( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				if ( is_array( $asset ) && isset( $asset['name'] ) && self::ASSET_NAME === $asset['name'] ) {
					if ( isset( $asset['state'] ) && 'uploaded' !== $asset['state'] ) {
						break;
					}
					$package = isset( $asset['browser_download_url'] ) && is_string( $asset['browser_download_url'] ) ? $asset['browser_download_url'] : '';
					break;
				}
			}
		}

		// Only accept a download URL for this repository's own release asset.
		$expected_package = 'https://github.com/' . self::REPOSITORY . '/releases/download/' . $tag . '/' . self::ASSET_NAME;
		if ( $package !== $expected_package ) {
			return new WP_Error( 'dcz_missing_asset', 'Release asset ' . self::ASSET_NAME . ' not found or has an unexpected URL.' );
		}

		$html_url = isset( $data['html_url'] ) && is_string( $data['html_url'] ) ? esc_url_raw( $data['html_url'] ) : '';
		if ( 0 !== strpos( $html_url, 'https://github.com/' . self::REPOSITORY . '/' ) ) {
			$html_url = 'https://github.com/' . self::REPOSITORY . '/releases';
		}

		$published_at = '';
		if ( isset( $data['published_at'] ) && is_string( $data['published_at'] ) ) {
			$timestamp = strtotime( $data['published_at'] );
			if ( false !== $timestamp ) {
				$published_at = gmdate( 'Y-m-d H:i:s', $timestamp );
			}
		}

		$body = isset( $data['body'] ) && is_string( $data['body'] ) ? $data['body'] : '';
		$body = sanitize_textarea_field( substr( $body, 0, 20000 ) );

		return array(
			'version'      => $version,
			'package'      => esc_url_raw( $package ),
			'html_url'     => $html_url,
			'published_at' => $published_at,
			'body'         => $body,
		);
	}

	/**
	 * Logs an updater error when debugging is enabled.
	 *
	 * @param WP_Error $error The error.
	 */
	private function log_error( WP_Error $error ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only diagnostics.
			error_log( 'Donate CZ updater: ' . $error->get_error_message() );
		}
	}
}
