<?php
/**
 * Installs, activates, deactivates and updates the official add-ons.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Addons;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Logger;
use DonateCZ\Http\HttpError;
use DonateCZ\Updates\ReleaseSource;
use DonateCZ\Updates\ReleaseVerifier;

defined( 'ABSPATH' ) || exit;

/**
 * Add-on manager (M12, point 5).
 *
 * Installing and updating download the newest release of the add-on's own
 * GitHub repository and check its SHA-256 and Ed25519 signature
 * (ReleaseVerifier) before WordPress unpacks it; an unverified package is
 * never installed. The callers check the nonce and the capabilities.
 */
final class AddonManager {

	/**
	 * Constructor.
	 *
	 * @param \Closure(string, string): ReleaseSource $source    Release source of a repository and slug.
	 * @param ReleaseVerifier                         $verifier  Package check.
	 * @param \Closure(string): string                $installer Installs a verified ZIP file (overwriting); returns '' or an error.
	 * @param \Closure(string): bool                  $in_use    Whether the site has secrets of a gateway ID.
	 * @param Logger                                  $logger    Log.
	 * @param AuditLog                                $audit     Audit log.
	 */
	public function __construct(
		private \Closure $source,
		private ReleaseVerifier $verifier,
		private \Closure $installer,
		private \Closure $in_use,
		private Logger $logger,
		private AuditLog $audit,
	) {
	}

	/**
	 * State of every catalog add-on.
	 *
	 * @return list<array{slug: string, name: string, description: string, repository: string, file: string, gateways: list<string>, license: string, installed: bool, active: bool, version: string, available: string, in_use: bool}>
	 */
	public function states(): array {
		self::load_plugin_api();
		$plugins = get_plugins();
		$out     = array();
		foreach ( AddonCatalog::all() as $addon ) {
			$installed = isset( $plugins[ $addon['file'] ] );
			$release   = null;
			try {
				$release = ( $this->source )( $addon['repository'], $addon['slug'] )->cached( false );
			} catch ( \InvalidArgumentException $e ) {
				$release = null;
			}
			$out[] = $addon + array(
				'installed' => $installed,
				'active'    => $installed && is_plugin_active( $addon['file'] ),
				'version'   => $installed ? (string) ( $plugins[ $addon['file'] ]['Version'] ?? '' ) : '',
				'available' => null === $release ? '' : $release['version'],
				'in_use'    => $this->used( $addon ),
			);
		}
		return $out;
	}

	/**
	 * Add-ons whose gateway the site has set up (it has its keys) but that
	 * are not active: payments and notifications of that gateway fail
	 * until the add-on is installed and activated.
	 *
	 * @return list<array{slug: string, name: string, description: string, repository: string, file: string, gateways: list<string>, license: string}>
	 */
	public function missing(): array {
		self::load_plugin_api();
		$out = array();
		foreach ( AddonCatalog::all() as $addon ) {
			if ( $this->used( $addon ) && ! is_plugin_active( $addon['file'] ) ) {
				$out[] = $addon;
			}
		}
		return $out;
	}

	/**
	 * Installs or updates an add-on from its newest verified release.
	 *
	 * @param string $slug Add-on slug.
	 * @return string '' on success, else the reason.
	 */
	public function install( string $slug ): string {
		$addon = AddonCatalog::get( $slug );
		if ( null === $addon ) {
			return __( 'Unknown add-on.', 'donate-cz' );
		}
		if ( ! LicenseGate::updates_allowed( $slug ) ) {
			return __( 'The add-on needs a valid licence for downloads.', 'donate-cz' );
		}
		$source = ( $this->source )( $addon['repository'], $addon['slug'] );
		try {
			$release = $source->latest( false, true );
			if ( null === $release ) {
				return __( 'No release of the add-on was found on GitHub.', 'donate-cz' );
			}
			$zip      = $source->download( $release['zip'] );
			$checksum = $source->download( $release['sha256'], 4096 );
			$sig      = $source->download( $release['sig'], 4096 );
		} catch ( HttpError $e ) {
			$this->logger->warning(
				'addons',
				'Add-on download failed.',
				array(
					'addon' => $slug,
					'error' => $e->getMessage(),
				)
			);
			return __( 'The add-on could not be downloaded from GitHub. Try again later.', 'donate-cz' );
		}
		$problem = $this->verifier->check( $zip, $checksum, $sig, $release['zip_digest'] );
		if ( '' !== $problem ) {
			$this->logger->error(
				'addons',
				'Add-on package refused: ' . $problem,
				array(
					'addon'   => $slug,
					'version' => $release['version'],
				)
			);
			/* translators: %s: reason in English. */
			return sprintf( __( 'The add-on was not installed because its package could not be verified: %s', 'donate-cz' ), $problem );
		}
		$file = wp_tempnam( $slug . '-' . $release['version'] . '.zip' );
		if ( '' === $file || false === file_put_contents( $file, $zip ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary file for the upgrader.
			return __( 'The add-on could not be saved to a temporary file.', 'donate-cz' );
		}
		$error = ( $this->installer )( $file );
		wp_delete_file( $file );
		if ( '' !== $error ) {
			return $error;
		}
		$source->clear();
		$this->audit->record( 'addon.installed', 'addon', $slug, array( 'version' => $release['version'] ) );
		return '';
	}

	/**
	 * Makes an add-on work: installs it when it is missing, then activates it.
	 *
	 * @param string $slug Add-on slug.
	 * @return string '' on success, else the reason.
	 */
	public function enable( string $slug ): string {
		$addon = AddonCatalog::get( $slug );
		if ( null === $addon ) {
			return __( 'Unknown add-on.', 'donate-cz' );
		}
		self::load_plugin_api();
		if ( ! isset( get_plugins()[ $addon['file'] ] ) ) {
			$error = $this->install( $slug );
			if ( '' !== $error ) {
				return $error;
			}
			wp_clean_plugins_cache();
		}
		return $this->activate( $slug );
	}

	/**
	 * Asks GitHub for the newest release of every add-on (errors are logged).
	 *
	 * @return string Always '' (a failed check keeps the cached versions).
	 */
	public function check(): string {
		foreach ( AddonCatalog::all() as $addon ) {
			try {
				( $this->source )( $addon['repository'], $addon['slug'] )->latest( false, true );
			} catch ( HttpError $e ) {
				$this->logger->warning(
					'addons',
					'Add-on version check failed.',
					array(
						'addon' => $addon['slug'],
						'error' => $e->getMessage(),
					)
				);
			}
		}
		return '';
	}

	/**
	 * Activates an installed add-on.
	 *
	 * @param string $slug Add-on slug.
	 * @return string '' on success, else the reason.
	 */
	public function activate( string $slug ): string {
		$addon = AddonCatalog::get( $slug );
		if ( null === $addon ) {
			return __( 'Unknown add-on.', 'donate-cz' );
		}
		self::load_plugin_api();
		$result = activate_plugin( $addon['file'] );
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		$this->audit->record( 'addon.activated', 'addon', $slug );
		return '';
	}

	/**
	 * Deactivates an add-on (its settings and keys stay).
	 *
	 * @param string $slug Add-on slug.
	 * @return string '' on success, else the reason.
	 */
	public function deactivate( string $slug ): string {
		$addon = AddonCatalog::get( $slug );
		if ( null === $addon ) {
			return __( 'Unknown add-on.', 'donate-cz' );
		}
		self::load_plugin_api();
		deactivate_plugins( $addon['file'] );
		$this->audit->record( 'addon.deactivated', 'addon', $slug );
		return '';
	}

	/**
	 * Whether the site has keys of a gateway of the add-on.
	 *
	 * @param array{gateways: list<string>} $addon Add-on.
	 */
	private function used( array $addon ): bool {
		foreach ( $addon['gateways'] as $gateway ) {
			if ( ( $this->in_use )( $gateway ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Loads get_plugins(), is_plugin_active() and friends outside the admin.
	 */
	private static function load_plugin_api(): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	/**
	 * Installs a ZIP file with the WordPress upgrader, replacing an
	 * installed copy (update). No output; filesystem credentials that
	 * WordPress would have to ask for make it fail with a message.
	 *
	 * @param string $file Verified ZIP file.
	 * @return string '' on success, else the reason.
	 */
	public static function wordpress_installer( string $file ): string {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $file, array( 'overwrite_package' => true ) );
		if ( true === $result ) {
			return '';
		}
		$errors = $skin->get_errors();
		if ( is_wp_error( $result ) ) {
			return $result->get_error_message();
		}
		if ( $errors->has_errors() ) {
			return $errors->get_error_message();
		}
		return __( 'WordPress could not install the add-on. If it asks for FTP details, upload the ZIP from GitHub in Plugins → Add New instead.', 'donate-cz' );
	}
}
