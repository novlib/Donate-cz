<?php
/**
 * Runs when the plugin is deleted from the WordPress Plugins screen.
 *
 * Data is kept unless "Delete all data on uninstall" is enabled in the
 * settings; see DonateCZ\Core\Uninstaller.
 *
 * @package DonateCZ
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/Core/Autoloader.php';
\DonateCZ\Core\Autoloader::register( __DIR__ . '/includes' );

\DonateCZ\Core\Uninstaller::run();
