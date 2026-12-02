<?php
/**
 * Constants defined at runtime by donate-cz.php and wp-config.php, declared for PHPStan.
 *
 * @package DonateCZ
 */

define( 'DCZ_VERSION', '0.0.0' );
define( 'DCZ_FILE', __DIR__ . '/../donate-cz.php' );
define( 'DCZ_PATH', __DIR__ . '/../' );
define( 'DCZ_URL', 'https://example.org/wp-content/plugins/donate-cz/' );
define( 'DCZ_MIN_PHP', '8.1' );
define( 'DCZ_MIN_WP', '6.4' );
define( 'DB_NAME', 'wordpress' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.
