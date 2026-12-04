<?php
/**
 * WordPress multisite.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Every site of a network runs the plugin on its own, with its own tables
 * (spec 7). Network activation installs the existing sites (Activator);
 * this class installs sites created later while the plugin is network
 * active and drops a site's tables when the site is deleted (WordPress
 * drops only its own tables). There is no network-wide administration.
 */
final class Multisite {

	/**
	 * Constructor.
	 *
	 * @param \Closure(): void      $install Installs the current site (Activator::install_site).
	 * @param \Closure(int): string $prefix  Table prefix of a site.
	 * @param \Closure(): bool      $network Whether the plugin is network active.
	 */
	public function __construct(
		private \Closure $install,
		private \Closure $prefix,
		private \Closure $network
	) {
	}

	/**
	 * Instance for the running WordPress.
	 */
	public static function for_wordpress(): self {
		return new self(
			static function (): void {
				Activator::install_site();
			},
			static fn( int $site_id ): string => $GLOBALS['wpdb']->get_blog_prefix( $site_id ),
			static function (): bool {
				$active = get_site_option( 'active_sitewide_plugins', array() );
				return is_array( $active ) && isset( $active[ plugin_basename( DCZ_FILE ) ] );
			}
		);
	}

	/**
	 * Hooks (multisite only).
	 */
	public function register(): void {
		if ( ! is_multisite() ) {
			return;
		}
		// After WordPress has created the new site's own tables (priority 10 and 100).
		add_action( 'wp_initialize_site', array( $this, 'initialize_site' ), 200 );
		add_filter( 'wpmu_drop_tables', array( $this, 'drop_tables' ), 10, 2 );
	}

	/**
	 * Installs a new site of the network.
	 *
	 * @param \WP_Site $site New site.
	 */
	public function initialize_site( \WP_Site $site ): void {
		if ( ! ( $this->network )() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		try {
			( $this->install )();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Adds the plugin's tables of a deleted site.
	 *
	 * @param mixed $tables  Tables WordPress drops.
	 * @param int   $site_id Site being deleted.
	 * @return mixed
	 */
	public function drop_tables( mixed $tables, int $site_id = 0 ): mixed {
		if ( ! is_array( $tables ) || $site_id <= 0 ) {
			return $tables;
		}
		$prefix = ( $this->prefix )( $site_id );
		foreach ( Schema::TABLES as $name ) {
			$tables[] = Schema::table( $prefix, $name );
		}
		return $tables;
	}
}
