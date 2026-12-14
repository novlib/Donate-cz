<?php
/**
 * Shared state and helper classes behind the WordPress shims.
 *
 * @package DonateCZ
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting, Generic.Commenting.DocComment.MissingShort, WordPress.NamingConventions.PrefixAllGlobals

declare(strict_types=1);

/**
 * Shared mutable state of the shims, reset between tests by WpTestCase.
 */
final class DczWpState {
	/** @var array<string, mixed> */
	public static array $options = array();
	/** @var array<string, bool> */
	public static array $user_caps = array();
	public static int $user_id     = 0;
	/** @var array<string, \DczFakeRole> */
	public static array $roles = array();
	/** @var array<string, list<callable>> */
	public static array $filters = array();
	/** @var list<string> */
	public static array $redirects    = array();
	public static string $valid_nonce = 'valid-nonce';
	/** @var array<string, mixed> */
	public static array $transients = array();
	/** @var array<int, \WP_Post> */
	public static array $posts = array();
	/** @var array<int, array<string, mixed>> */
	public static array $meta = array();
	/** @var array<string, array<string, mixed>> */
	public static array $rest_routes = array();
	/**
	 * Installed plugins: basename => header data (get_plugins()).
	 *
	 * @var array<string, array<string, string>>
	 */
	public static array $plugins = array();
	/** @var list<string> Active plugin basenames. */
	public static array $active_plugins = array();
	/**
	 * Whether $wp_rewrite exists. WordPress creates it after plugins_loaded;
	 * the shims of functions that need it throw while this is false.
	 */
	public static bool $rewrite_ready = true;
	/** @var list<array{0: string, 1: array<string, mixed>, 2: string}> HTTP calls: url, args, function. */
	public static array $http = array();
	/** @var array<string, mixed>|\WP_Error Next HTTP response. */
	public static array|\WP_Error $http_response = array();
	/** @var array<string, callable> */
	public static array $shortcodes = array();
	/** @var list<string> */
	public static array $enqueued = array();
	/** @var array<string, array<string, mixed>> Registered blocks. */
	public static array $blocks = array();
	/** @var array<string, list<string>> Inline scripts by handle. */
	public static array $inline_scripts = array();
	/** @var object|null Current admin screen (get_current_screen()). */
	public static ?object $screen = null;

	/** @var array<string, list<string>> */
	public static array $inline_styles = array();

	/** @var list<string> Locale stack (switch_to_locale), bottom = site locale. */
	public static array $locales = array( 'cs_CZ' );

	/** @var list<string> Every switch_to_locale() call. */
	public static array $switch_log = array();

	public static bool $multisite = false;
	public static bool $is_admin  = false;
	/** @var array<string, int> How often each action ran (did_action). */
	public static array $actions = array();

	/** @var list<string> Actions running now (doing_action()). */
	public static array $running = array();
	/** @var array<string, array<string, mixed>> Registered post types. */
	public static array $post_types = array();

	/** @var list<int> switch_to_blog() stack. */
	public static array $blogs = array();

	/** @var list<string> Installed languages. */
	public static array $available_languages = array( 'cs_CZ' );

	/** Theme directory for template overrides ('' = none). */
	public static string $theme_dir = '';

	/** Registers a fake post for get_post() and friends. */
	public static function add_post( int $id, string $type, string $status = 'publish', string $title = '', string $content = '' ): \WP_Post {
		$post = new \WP_Post(
			(object) array(
				'ID'           => $id,
				'post_type'    => $type,
				'post_status'  => $status,
				'post_title'   => $title,
				'post_content' => $content,
			)
		);

		self::$posts[ $id ] = $post;
		return $post;
	}

	public static function reset(): void {
		self::$plugins             = array();
		self::$active_plugins      = array();
		self::$http                = array();
		self::$rewrite_ready       = true;
		self::$is_admin            = false;
		self::$actions             = array();
		self::$running             = array();
		self::$post_types          = array();
		self::$http_response       = array();
		self::$transients          = array();
		self::$posts               = array();
		self::$meta                = array();
		self::$rest_routes         = array();
		self::$shortcodes          = array();
		self::$enqueued            = array();
		self::$blocks              = array();
		self::$inline_scripts      = array();
		self::$screen              = null;
		self::$inline_styles       = array();
		self::$locales             = array( 'cs_CZ' );
		self::$switch_log          = array();
		self::$available_languages = array( 'cs_CZ' );
		self::$multisite           = false;
		self::$blogs               = array();
		self::$theme_dir           = '';
		self::$options             = array();
		self::$user_caps           = array();
		self::$user_id             = 0;
		self::$roles               = array();
		self::$filters             = array();
		self::$redirects           = array();
	}
}

/** Thrown by wp_die() so tests can assert on it. */
final class DczWpDieException extends \RuntimeException {
	public function __construct( string $message, public readonly int $status = 500 ) {
		parent::__construct( $message );
	}
}

/** Thrown by the exit-replacing helpers after a redirect. */
final class DczRedirectException extends \RuntimeException {
}

final class DczFakeRole {
	/** @param array<string, bool> $capabilities */
	public function __construct( public string $name, public array $capabilities = array() ) {
	}
	public function add_cap( string $cap, bool $grant = true ): void {
		$this->capabilities[ $cap ] = $grant;
	}
	public function remove_cap( string $cap ): void {
		unset( $this->capabilities[ $cap ] );
	}
	public function has_cap( string $cap ): bool {
		return ! empty( $this->capabilities[ $cap ] );
	}
}
