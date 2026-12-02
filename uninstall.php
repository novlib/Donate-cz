<?php
/**
 * Runs when the plugin is deleted from the WordPress Plugins screen.
 *
 * The plugin does not store any data yet, so there is nothing to remove.
 * Future options, transients, tables, etc. should be deleted here.
 *
 * @package Donate_Cz
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Cached GitHub release data used by the updater.
delete_site_transient( 'donate_cz_github_release' );
