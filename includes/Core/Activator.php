<?php
/**
 * Plugin activation.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Checks requirements, creates tables, roles and default options (spec 18).
 */
final class Activator {

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Whether the plugin is network-activated.
	 */
	public static function activate( bool $network_wide = false ): void {
		$errors = Requirements::for_environment()->errors();
		if ( array() !== $errors ) {
			deactivate_plugins( plugin_basename( DCZ_FILE ) );
			wp_die(
				'<p><strong>' . esc_html__( 'Donate CZ could not be activated:', 'donate-cz' ) . '</strong></p><ul><li>'
					. implode( '</li><li>', array_map( 'esc_html', $errors ) )
					. '</li></ul>',
				esc_html__( 'Plugin activation failed', 'donate-cz' ),
				array( 'back_link' => true )
			);
		}

		if ( $network_wide && is_multisite() ) {
			// Large networks: the remaining sites migrate lazily on their next
			// request (Plugin::register() runs pending migrations).
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 100,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install_site();
				restore_current_blog();
			}
			return;
		}

		self::install_site();
	}

	/**
	 * Installs the current site. Idempotent.
	 */
	public static function install_site(): void {
		$container = Plugin::create_container();
		$options   = $container->get( OptionStore::class );

		if ( null === $options->get( Settings::OPTION, null ) ) {
			$options->set( Settings::OPTION, Settings::defaults() );
		}
		$options->set( Settings::VERSION_OPTION, Settings::VERSION );
		ClientIp::from_options( $options );

		$container->get( Migrator::class )->run();
		$options->set( Plugin::VERSION_OPTION, DCZ_VERSION );
	}
}
