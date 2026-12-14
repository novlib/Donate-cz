<?php
/**
 * Minimal stand-ins for WordPress functions used by unit tests.
 *
 * Only what the tested classes call. Behaviour follows WordPress closely
 * enough for the tests; anything WordPress-specific beyond that belongs in
 * integration tests against a real WordPress.
 *
 * @package DonateCZ
 */

// phpcs:disable

declare(strict_types=1);

namespace {

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', sys_get_temp_dir() . '/dcz-wp/' );
	}
	if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
		define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/dcz-wp/wp-content/plugins' );
	}
	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
		define( 'MINUTE_IN_SECONDS', 60 );
	}
	if ( ! defined( 'DB_NAME' ) ) {
		define( 'DB_NAME', 'dcz_test' );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
		define( 'DAY_IN_SECONDS', 86400 );
	}
	if ( ! defined( 'DCZ_FILE' ) ) {
		define( 'DCZ_FILE', dirname( __DIR__, 2 ) . '/donate-cz.php' );
	}
	if ( ! defined( 'DCZ_PATH' ) ) {
		define( 'DCZ_PATH', dirname( __DIR__, 2 ) . '/' );
	}
	if ( ! defined( 'DCZ_VERSION' ) ) {
		define( 'DCZ_VERSION', '0.0.0-test' );
	}

	if ( ! class_exists( 'WP_Role' ) ) {
		class_alias( 'DczFakeRole', 'WP_Role' );
	}

	if ( ! class_exists( 'WP_REST_Request' ) ) {
		/**
		 * Small subset of WP_REST_Request.
		 *
		 * @template T
		 */
		class WP_REST_Request {
			/** @var array<string, mixed> */
			private array $params = array();
			/** @var array<string, string> */
			private array $headers = array();
			private string $body = '';

			public function __construct( private string $method = 'GET', private string $route = '' ) {
			}
			public function get_method(): string {
				return $this->method;
			}
			public function get_route(): string {
				return $this->route;
			}
			public function set_param( string $key, mixed $value ): void {
				$this->params[ $key ] = $value;
			}
			public function get_param( string $key ): mixed {
				return $this->params[ $key ] ?? null;
			}
			/** @return array<string, mixed> */
			public function get_params(): array {
				return $this->params;
			}
			public function set_header( string $key, string $value ): void {
				$this->headers[ strtolower( str_replace( '-', '_', $key ) ) ] = $value;
			}
			public function get_header( string $key ): ?string {
				return $this->headers[ strtolower( str_replace( '-', '_', $key ) ) ] ?? null;
			}
			public function set_body( string $body ): void {
				$this->body = $body;
			}
			public function get_body(): string {
				return $this->body;
			}
		}
	}

	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
	function esc_html__( string $text, string $domain = 'default' ): string {
		return htmlspecialchars( $text, ENT_QUOTES );
	}
	function esc_html_e( string $text, string $domain = 'default' ): void {
		echo htmlspecialchars( $text, ENT_QUOTES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
	function esc_attr_e( string $text, string $domain = 'default' ): void {
		echo htmlspecialchars( $text, ENT_QUOTES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES );
	}
	function esc_attr( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES );
	}
	function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
		return 1 === $number ? $single : $plural;
	}
	function _x( string $text, string $context, string $domain = 'default' ): string {
		return $text;
	}
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		foreach ( DczWpState::$filters[ $hook ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		DczWpState::$filters[ $hook ][] = $callback;
		return true;
	}
	function do_action( string $hook, mixed ...$args ): void {
		DczWpState::$actions[ $hook ] = ( DczWpState::$actions[ $hook ] ?? 0 ) + 1;
		DczWpState::$running[]        = $hook;
		try {
			// Like WP_Hook, callbacks added while the hook runs also run.
			for ( $i = 0; $i < count( DczWpState::$filters[ $hook ] ?? array() ); $i++ ) {
				( DczWpState::$filters[ $hook ][ $i ] )( ...$args );
			}
		} finally {
			array_pop( DczWpState::$running );
		}
	}
	function doing_action( ?string $hook = null ): bool {
		return null === $hook ? array() !== DczWpState::$running : in_array( $hook, DczWpState::$running, true );
	}
	function delete_site_transient( string $key ): bool {
		unset( DczWpState::$transients[ 'site:' . $key ] );
		DczWpState::$actions[ 'delete_site_transient:' . $key ] = ( DczWpState::$actions[ 'delete_site_transient:' . $key ] ?? 0 ) + 1;
		return true;
	}
	function wp_update_plugins(): void {
		DczWpState::$actions['wp_update_plugins'] = ( DczWpState::$actions['wp_update_plugins'] ?? 0 ) + 1;
	}
	/**
	 * Throws like WordPress fatals when $wp_rewrite does not exist yet.
	 *
	 * @param string $function Function that needs $wp_rewrite.
	 */
	function dcz_test_require_rewrite( string $function ): void {
		if ( ! DczWpState::$rewrite_ready ) {
			throw new \LogicException( $function . '() needs $wp_rewrite, which does not exist before init.' );
		}
	}
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		return add_filter( $hook, $callback, $priority, $accepted_args );
	}
	function get_option( string $name, mixed $fallback = false ): mixed {
		return array_key_exists( $name, DczWpState::$options ) ? DczWpState::$options[ $name ] : $fallback;
	}
	function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
		DczWpState::$options[ $name ] = $value;
		return true;
	}
	function delete_option( string $name ): bool {
		unset( DczWpState::$options[ $name ] );
		return true;
	}
	function wp_salt( string $scheme = 'auth' ): string {
		return 'test-salt-' . $scheme . str_repeat( 'x', 48 );
	}
	function sanitize_text_field( string $str ): string {
		$str = strip_tags( $str );
		$str = (string) preg_replace( '/[\r\n\t ]+/', ' ', $str );
		return trim( $str );
	}
	function sanitize_textarea_field( string $str ): string {
		return trim( strip_tags( $str ) );
	}
	function sanitize_email( string $email ): string {
		return (string) filter_var( trim( $email ), FILTER_SANITIZE_EMAIL );
	}
	function is_email( string $email ): string|false {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}
	function sanitize_key( string $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
	function absint( mixed $value ): int {
		return abs( (int) $value );
	}
	function wp_unslash( mixed $value ): mixed {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
	function current_user_can( string $cap, mixed ...$args ): bool {
		return ! empty( DczWpState::$user_caps[ $cap ] );
	}
	function get_current_user_id(): int {
		return DczWpState::$user_id;
	}
	function check_admin_referer( string $action = '-1', string $query_arg = '_wpnonce' ): int {
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( ( $_REQUEST[ $query_arg ] ?? '' ) !== DczWpState::$valid_nonce . ':' . $action ) {
			throw new DczWpDieException( 'The link you followed has expired.', 403 );
		}
		return 1;
	}
	function wp_die( string $message = '', string $title = '', mixed $args = array() ): never {
		$status = is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 500;
		throw new DczWpDieException( $message, $status );
	}
	function wp_safe_redirect( string $location, int $status = 302 ): bool {
		DczWpState::$redirects[] = $location;
		throw new DczRedirectException( $location );
	}
	function admin_url( string $path = '' ): string {
		return 'https://example.org/wp-admin/' . ltrim( $path, '/' );
	}
	function add_query_arg( mixed ...$args ): string {
		if ( is_array( $args[0] ) ) {
			$url = (string) ( $args[1] ?? '' );
			foreach ( $args[0] as $key => $value ) {
				$url = add_query_arg( (string) $key, (string) $value, $url );
			}
			return $url;
		}
		return $args[2] . ( str_contains( $args[2], '?' ) ? '&' : '?' ) . $args[0] . '=' . $args[1];
	}
	function get_role( string $role ): ?DczFakeRole {
		return DczWpState::$roles[ $role ] ?? null;
	}
	/** @param array<string, bool> $caps */
	function add_role( string $role, string $display_name, array $caps = array() ): DczFakeRole {
		return DczWpState::$roles[ $role ] = new DczFakeRole( $role, $caps );
	}
	function remove_role( string $role ): void {
		unset( DczWpState::$roles[ $role ] );
	}
	function wp_roles(): object {
		return (object) array( 'role_objects' => DczWpState::$roles );
	}
	if ( ! class_exists( 'WP_REST_Response' ) ) {
		/** Small subset of WP_REST_Response. */
		class WP_REST_Response {
			/** @var array<string, string> */
			private array $headers = array();

			public function __construct( private mixed $data = null, private int $status = 200 ) {
			}
			public function header( string $key, string $value ): void {
				$this->headers[ $key ] = $value;
			}
			/** @return array<string, string> */
			public function get_headers(): array {
				return $this->headers;
			}
			public function get_status(): int {
				return $this->status;
			}
			public function get_data(): mixed {
				return $this->data;
			}
		}
	}

	if ( ! class_exists( 'WP_Post' ) ) {
		/** Small subset of WP_Post. */
		class WP_Post {
			public int $ID              = 0;
			public string $post_type    = 'post';
			public string $post_status  = 'publish';
			public string $post_title   = '';
			public string $post_content = '';
			public string $post_excerpt = '';
			public string $post_name    = '';
			public int $post_parent     = 0;

			/** Same signature as core: copies the given fields. */
			public function __construct( object $post ) {
				foreach ( get_object_vars( $post ) as $key => $value ) {
					$this->$key = $value;
				}
			}
		}
	}

	function strip_shortcodes( string $content ): string {
		return (string) preg_replace( '/\[\/?[a-z_-]+[^\]]*\]/i', '', $content );
	}
	function wp_rand( int $min = 0, int $max = 0 ): int {
		return random_int( $min, $max );
	}
	/**
	 * Children of a post (revisions, attachments) by parent and type.
	 *
	 * @param array<string, mixed> $args Query.
	 * @return array<int, WP_Post>
	 */
	function get_children( array $args = array() ): array {
		$out = array();
		foreach ( DczWpState::$posts as $id => $post ) {
			if ( $post->post_parent === (int) ( $args['post_parent'] ?? 0 ) && ( ! isset( $args['post_type'] ) || $post->post_type === $args['post_type'] ) ) {
				$out[ $id ] = $post;
			}
		}
		return $out;
	}
	function wp_delete_post_revision( int $id ): ?WP_Post {
		$post = DczWpState::$posts[ $id ] ?? null;
		unset( DczWpState::$posts[ $id ] );
		return $post;
	}
	function get_post( int $id ): ?WP_Post {
		return DczWpState::$posts[ $id ] ?? null;
	}
	function get_post_thumbnail_id( mixed $post = null ): int|false {
		$id = $post instanceof WP_Post ? $post->ID : (int) $post;
		return (int) ( DczWpState::$meta[ $id ]['_thumbnail_id'] ?? 0 );
	}
	function wp_dropdown_pages( array $args = array() ): string {
		$html = '<select name="' . esc_attr( (string) ( $args['name'] ?? '' ) ) . '" id="' . esc_attr( (string) ( $args['id'] ?? '' ) ) . '"></select>';
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test shim, escaped above.
		return $html;
	}
	function get_posts( array $args = array() ): array {
		$out = array();
		$statuses = (array) ( $args['post_status'] ?? 'publish' );
		foreach ( array_reverse( DczWpState::$posts, true ) as $id => $post ) {
			$meta_ok = ! isset( $args['meta_key'] ) || ( DczWpState::$meta[ $id ][ $args['meta_key'] ] ?? null ) === ( $args['meta_value'] ?? null );
			if ( ( $args['post_type'] ?? 'post' ) === $post->post_type && in_array( $post->post_status, $statuses, true ) && $meta_ok ) {
				$out[] = 'ids' === ( $args['fields'] ?? '' ) ? $id : $post;
			}
		}
		$limit = (int) ( $args['numberposts'] ?? 5 );
		return $limit < 0 ? $out : array_slice( $out, 0, $limit );
	}
	function get_post_status_object( string $status ): ?object {
		$labels = array(
			'publish' => 'Published',
			'draft'   => 'Draft',
			'pending' => 'Pending',
			'private' => 'Private',
			'future'  => 'Scheduled',
			'trash'   => 'Trash',
		);
		return isset( $labels[ $status ] ) ? (object) array( 'label' => $labels[ $status ] ) : null;
	}
	function wp_get_attachment_image( int $id, mixed $size = 'thumbnail', bool $icon = false, mixed $attr = '' ): string {
		$class = is_array( $attr ) ? (string) ( $attr['class'] ?? '' ) : '';
		return $id > 0 ? '<img src="https://example.org/image-' . $id . '.jpg" class="' . htmlspecialchars( $class, ENT_QUOTES ) . '" alt="">' : '';
	}
	function register_block_type( string $name, array $args = array() ): object {
		DczWpState::$blocks[ $name ] = $args;
		return (object) array( 'name' => $name );
	}
	function wp_register_script( string $handle, string|false $src, array $deps = array(), mixed $ver = false, mixed $args = array() ): bool {
		return true;
	}
	if ( ! function_exists( 'get_current_screen' ) ) {
		function get_current_screen(): ?object {
			return DczWpState::$screen;
		}
	}
	function wp_add_inline_script( string $handle, string $data, string $position = 'after' ): bool {
		DczWpState::$inline_scripts[ $handle ][] = $data;
		return true;
	}
	function wp_set_script_translations( string $handle, string $domain = 'default', string $path = '' ): bool {
		return true;
	}
	function plugins_url( string $path = '', string $plugin = '' ): string {
		return 'https://example.org/wp-content/plugins/donate-cz/' . ltrim( $path, '/' );
	}
	function get_post_status( int $id ): string|false {
		return isset( DczWpState::$posts[ $id ] ) ? DczWpState::$posts[ $id ]->post_status : false;
	}
	function get_permalink( int $id ): string|false {
		dcz_test_require_rewrite( __FUNCTION__ );
		return isset( DczWpState::$posts[ $id ] ) ? 'https://example.org/?p=' . $id : false;
	}
	function get_post_meta( int $id, string $key = '', bool $single = false ): mixed {
		return DczWpState::$meta[ $id ][ $key ] ?? ( $single ? '' : array() );
	}
	function update_post_meta( int $id, string $key, mixed $value ): bool {
		DczWpState::$meta[ $id ][ $key ] = is_string( $value ) ? stripslashes( $value ) : $value;
		return true;
	}
	function wp_slash( mixed $value ): mixed {
		return is_string( $value ) ? addslashes( $value ) : $value;
	}
	function wp_json_encode( mixed $data, int $options = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $options, $depth );
	}
	function get_transient( string $key ): mixed {
		return DczWpState::$transients[ $key ] ?? false;
	}
	function set_transient( string $key, mixed $value, int $ttl = 0 ): bool {
		DczWpState::$transients[ $key ] = $value;
		return true;
	}
	function delete_transient( string $key ): bool {
		unset( DczWpState::$transients[ $key ] );
		return true;
	}
	function home_url( string $path = '' ): string {
		return 'https://example.org' . ( '' === $path ? '' : '/' . ltrim( $path, '/' ) );
	}
	function rest_url( string $path = '' ): string {
		dcz_test_require_rewrite( __FUNCTION__ );
		return 'https://example.org/wp-json/' . ltrim( $path, '/' );
	}
	function wp_parse_url( string $url, int $component = -1 ): mixed {
		return parse_url( $url, $component );
	}
	function esc_url( string $url ): string {
		return 1 === preg_match( '#^(https?://|mailto:|/|\?)#i', $url ) ? htmlspecialchars( $url, ENT_QUOTES ) : '';
	}
	function esc_url_raw( string $url, ?array $protocols = null ): string {
		return 1 === preg_match( '#^https?://#i', $url ) ? $url : '';
	}
	function esc_attr__( string $text, string $domain = 'default' ): string {
		return htmlspecialchars( $text, ENT_QUOTES );
	}
	function esc_textarea( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES );
	}
	function wp_strip_all_tags( string $text ): string {
		return trim( strip_tags( $text ) );
	}
	function wp_kses_post( string $html ): string {
		// Good enough for tests: drop script/style blocks and event handlers.
		$html = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $html );
		return (string) preg_replace( '#\s+on\w+\s*=\s*("[^"]*"|\'[^\']*\'|\S+)#i', '', $html );
	}
	function wp_tempnam( string $filename = '' ): string {
		return (string) tempnam( sys_get_temp_dir(), 'dcz' );
	}
	function self_admin_url( string $path = '' ): string {
		return 'https://example.org/wp-admin/' . ltrim( $path, '/' );
	}
	function get_file_data( string $file, array $headers ): array {
		return array_map( static fn(): string => '', $headers );
	}
	function wpautop( string $text ): string {
		return '<p>' . $text . '</p>';
	}
	function sanitize_html_class( string $class ): string {
		return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $class );
	}
	function get_queried_object_id(): int {
		return 0;
	}
	function determine_locale(): string {
		return DczWpState::$locales[ count( DczWpState::$locales ) - 1 ] ?? 'cs_CZ';
	}
	function get_locale(): string {
		return determine_locale();
	}
	function get_available_languages(): array {
		return DczWpState::$available_languages;
	}
	function switch_to_locale( string $locale ): bool {
		DczWpState::$locales[]    = $locale;
		DczWpState::$switch_log[] = $locale;
		return true;
	}
	function restore_previous_locale(): string|false {
		array_pop( DczWpState::$locales );
		return determine_locale();
	}
	function get_bloginfo( string $show = '' ): string {
		return 'Test site';
	}
	function wp_create_nonce( string $action = '-1' ): string {
		return DczWpState::$valid_nonce . ':' . $action;
	}
	function wp_verify_nonce( string $nonce, string $action = '-1' ): int|false {
		return DczWpState::$valid_nonce . ':' . $action === $nonce ? 1 : false;
	}
	function wp_is_post_revision( int $id ): bool {
		return false;
	}
	function wp_is_post_autosave( int $id ): bool {
		return false;
	}
	function delete_post_meta( int $id, string $key, mixed $value = '' ): bool {
		unset( DczWpState::$meta[ $id ][ $key ] );
		return true;
	}
	function clean_post_cache( int $id ): void {
	}
	/**
	 * Block parser for tests: the block comment grammar of WordPress
	 * (<!-- wp:name {json} /--> and paired blocks, nested), enough for
	 * the form builder. Free HTML between blocks is ignored.
	 *
	 * @return list<array{blockName: string, attrs: array<string, mixed>, innerBlocks: list<array<string, mixed>>}>
	 */
	function parse_blocks( string $content ): array {
		$stack = array( array( 'innerBlocks' => array() ) );
		preg_match_all( '#<!--\s+(/)?wp:([a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)\s+(\{(?:(?!-->).)*?\}\s+)?(/)?-->#s', $content, $m, PREG_SET_ORDER );
		foreach ( $m as $token ) {
			$name = false === strpos( $token[2], '/' ) ? 'core/' . $token[2] : $token[2];
			if ( '/' === $token[1] ) {
				$block = array_pop( $stack );
				$stack[ count( $stack ) - 1 ]['innerBlocks'][] = $block;
				continue;
			}
			$attrs = isset( $token[3] ) && '' !== trim( $token[3] ) ? json_decode( trim( $token[3] ), true ) : array();
			$block = array(
				'blockName'   => $name,
				'attrs'       => is_array( $attrs ) ? $attrs : array(),
				'innerBlocks' => array(),
			);
			if ( isset( $token[4] ) && '/' === $token[4] ) {
				$stack[ count( $stack ) - 1 ]['innerBlocks'][] = $block;
			} else {
				$stack[] = $block;
			}
		}
		return $stack[0]['innerBlocks'];
	}
	function register_rest_route( string $namespace, string $route, array $args = array() ): bool {
		DczWpState::$rest_routes[ $namespace . $route ] = $args;
		return true;
	}
	function add_shortcode( string $tag, callable $callback ): void {
		DczWpState::$shortcodes[ $tag ] = $callback;
	}
	function remove_accents( string $text ): string {
		return strtr(
			$text,
			array(
				'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n', 'ó' => 'o', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z',
				'Á' => 'A', 'Č' => 'C', 'Ď' => 'D', 'É' => 'E', 'Ě' => 'E', 'Í' => 'I', 'Ň' => 'N', 'Ó' => 'O', 'Ř' => 'R', 'Š' => 'S', 'Ť' => 'T', 'Ú' => 'U', 'Ů' => 'U', 'Ý' => 'Y', 'Ž' => 'Z',
			)
		);
	}
	function do_shortcode( string $content ): string {
		return (string) preg_replace_callback(
			'/\[([a-z_]+)((?:\s+[a-z_]+="[^"]*")*)\]/',
			static function ( array $m ): string {
				if ( ! isset( DczWpState::$shortcodes[ $m[1] ] ) ) {
					return $m[0];
				}
				preg_match_all( '/([a-z_]+)="([^"]*)"/', $m[2], $pairs, PREG_SET_ORDER );
				$atts = array();
				foreach ( $pairs as $pair ) {
					$atts[ $pair[1] ] = $pair[2];
				}
				return (string) ( DczWpState::$shortcodes[ $m[1] ] )( $atts );
			},
			$content
		);
	}
	function remove_filter( string $hook, callable $callback, int $priority = 10 ): bool {
		foreach ( DczWpState::$filters[ $hook ] ?? array() as $i => $registered ) {
			if ( $registered === $callback ) {
				unset( DczWpState::$filters[ $hook ][ $i ] );
				return true;
			}
		}
		return false;
	}
	function wp_register_style( string $handle, string|false $src, array $deps = array(), mixed $ver = false ): bool {
		return true;
	}
	function wp_add_inline_style( string $handle, string $data ): bool {
		DczWpState::$inline_styles[ $handle ][] = $data;
		return true;
	}
	function wp_print_styles( array $handles = array() ): array {
		foreach ( $handles as $handle ) {
			echo '<style id="' . esc_attr( $handle ) . '-inline">' . implode( '', DczWpState::$inline_styles[ $handle ] ?? array() ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test shim.
		}
		return $handles;
	}
	function wp_print_scripts( array $handles = array() ): array {
		return $handles;
	}
	function get_stylesheet_directory(): string {
		return DczWpState::$theme_dir;
	}
	function get_template_directory(): string {
		return DczWpState::$theme_dir;
	}
	function checked( mixed $checked, mixed $current = true, bool $display = true ): string {
		$result = (string) $checked === (string) $current ? ' checked=\'checked\'' : '';
		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute.
		}
		return $result;
	}
	function settings_errors(): void {
	}
	function settings_fields( string $group ): void {
		echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test shim.
	}
	if ( ! class_exists( 'WP_Site' ) ) {
		/** Small subset of WP_Site. */
		class WP_Site {
			public string $blog_id = '0';
			public function __construct( object $site ) {
				$this->blog_id = (string) ( $site->blog_id ?? '0' );
			}
		}
	}
	if ( ! class_exists( 'wpdb' ) ) {
		/** Empty stand-in: booting the plugin only stores it in factories. */
		class wpdb {
			public string $prefix = 'wp_';
		}
	}
	if ( ! class_exists( 'WP_Error' ) ) {
		/** Small subset of WP_Error. */
		class WP_Error {
			public function __construct( private string $code = '', private string $message = '', private mixed $data = '' ) {
			}
			public function get_error_code(): string {
				return $this->code;
			}
			public function get_error_message(): string {
				return $this->message;
			}
			public function get_error_data(): mixed {
				return $this->data;
			}
		}
	}
	function did_action( string $hook ): int {
		return DczWpState::$actions[ $hook ] ?? 0;
	}
	function register_activation_hook( string $file, callable $callback ): void {
		add_action( 'activate_' . plugin_basename( $file ), $callback );
	}
	// Booting the whole plugin (tests/unit/Core/BootTest.php).
	function register_setting( string $group, string $name, array $args = array() ): void {
	}
	function add_settings_section( string $id, string $title, mixed $callback, string $page, array $args = array() ): void {
	}
	function add_settings_field( string $id, string $title, mixed $callback, string $page, string $section = 'default', array $args = array() ): void {
	}
	function load_plugin_textdomain( string $domain, string|false $deprecated = false, string|false $path = false ): bool {
		return true;
	}
	function plugin_basename( string $file ): string {
		return 'donate-cz/' . basename( $file );
	}
	function wp_next_scheduled( string $hook, array $args = array() ): int|false {
		return false;
	}
	function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = array(), bool $wp_error = false ): bool {
		return true;
	}
	function is_admin(): bool {
		return DczWpState::$is_admin;
	}
	function wp_doing_cron(): bool {
		return false;
	}
	function get_plugins(): array {
		return DczWpState::$plugins;
	}
	function is_plugin_active( string $plugin ): bool {
		return in_array( $plugin, DczWpState::$active_plugins, true );
	}
	function activate_plugin( string $plugin ): mixed {
		if ( ! isset( DczWpState::$plugins[ $plugin ] ) ) {
			return new WP_Error( 'plugin_not_found', 'Plugin file does not exist.' );
		}
		DczWpState::$active_plugins[] = $plugin;
		return null;
	}
	function deactivate_plugins( string|array $plugins ): void {
		DczWpState::$active_plugins = array_values( array_diff( DczWpState::$active_plugins, (array) $plugins ) );
	}
	function wp_clean_plugins_cache(): void {
	}
	function wp_delete_file( string $file ): void {
		if ( is_file( $file ) ) {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test shim.
		}
	}
	function wp_specialchars_decode( string $text, mixed $quote_style = ENT_NOQUOTES ): string {
		return htmlspecialchars_decode( $text, ENT_QUOTES );
	}
	/**
	 * @return array{basedir: string, baseurl: string}
	 */
	function wp_upload_dir( ?string $time = null, bool $create_dir = true, bool $refresh_cache = false ): array {
		return array(
			'basedir' => ABSPATH . 'wp-content/uploads',
			'baseurl' => 'https://example.org/wp-content/uploads',
		);
	}
	function wp_timezone(): \DateTimeZone {
		return new \DateTimeZone( 'Europe/Prague' );
	}
	/**
	 * @param array<string, mixed> $args Arguments.
	 */
	function register_post_type( string $post_type, array $args = array() ): object {
		DczWpState::$post_types[ $post_type ] = $args;
		return (object) array( 'name' => $post_type );
	}
	function is_multisite(): bool {
		return DczWpState::$multisite;
	}
	function switch_to_blog( int $site_id ): bool {
		DczWpState::$blogs[] = $site_id;
		return true;
	}
	function restore_current_blog(): bool {
		array_pop( DczWpState::$blogs );
		return true;
	}
	function get_current_blog_id(): int {
		return DczWpState::$blogs[ count( DczWpState::$blogs ) - 1 ] ?? 1;
	}
	function wp_insert_post( array $data, bool $wp_error = false ): int {
		unset( $wp_error );
		$id = max( array_merge( array( 100 ), array_keys( DczWpState::$posts ) ) ) + 1;
		DczWpState::add_post( $id, (string) ( $data['post_type'] ?? 'post' ), (string) ( $data['post_status'] ?? 'draft' ), (string) ( $data['post_title'] ?? '' ), (string) ( $data['post_content'] ?? '' ) );
		return $id;
	}
	function wp_get_referer(): string|false {
		return false;
	}
	function wp_nonce_url( string $url, string $action = '-1' ): string {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . '_wpnonce=' . rawurlencode( DczWpState::$valid_nonce . ':' . $action );
	}
	function wp_style_is( string $handle, string $status = 'enqueued' ): bool {
		return true;
	}
	function wp_enqueue_style( string $handle ): void {
		DczWpState::$enqueued[] = 'style:' . $handle;
	}
	function wp_enqueue_script( string $handle ): void {
		DczWpState::$enqueued[] = 'script:' . $handle;
	}
	function map_deep( mixed $value, callable $callback ): mixed {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = map_deep( $item, $callback );
			}
			return $value;
		}
		return $callback( $value );
	}
	function selected( mixed $selected, mixed $current = true, bool $display = true ): string {
		$result = (string) $selected === (string) $current ? ' selected=\'selected\'' : '';
		if ( $display ) {
			echo $result; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Fixed attribute.
		}
		return $result;
	}
	function submit_button( string $text = 'Save', string $type = 'primary', string $name = 'submit', bool $wrap = true, array|string $other = array() ): void {
		unset( $type, $name, $wrap );
		$attributes = '';
		foreach ( is_array( $other ) ? $other : array() as $key => $value ) {
			$attributes .= ' ' . $key . '="' . esc_attr( (string) $value ) . '"';
		}
		echo '<button type="submit"' . $attributes . '>' . esc_html( $text ) . '</button>';
	}
	function wp_nonce_field( string $action = '-1', string $name = '_wpnonce', bool $referer = true, bool $display = true ): string {
		unset( $referer );
		$field = '<input type="hidden" name="' . $name . '" value="' . DczWpState::$valid_nonce . ':' . $action . '">';
		if ( $display ) {
			echo $field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test shim.
		}
		return $field;
	}
	function get_userdata( int $user_id ): object|false {
		return $user_id > 0 ? (object) array( 'display_name' => 'User ' . $user_id ) : false;
	}
	function wp_date( string $format, ?int $timestamp = null ): string {
		return gmdate( $format, $timestamp ?? time() );
	}
	function paginate_links( array $args = array() ): string {
		return '';
	}
	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( mixed $thing ): bool {
			return $thing instanceof WP_Error;
		}
	}
	/**
	 * Records the call; answers with DczWpState::$http_response.
	 *
	 * @param array<string, mixed> $args Arguments.
	 * @return array<string, mixed>|WP_Error
	 */
	function wp_safe_remote_request( string $url, array $args = array() ): array|WP_Error {
		DczWpState::$http[] = array( $url, $args, 'wp_safe_remote_request' );
		return DczWpState::$http_response;
	}
	/**
	 * Records the call; answers with DczWpState::$http_response.
	 *
	 * @param array<string, mixed> $args Arguments.
	 * @return array<string, mixed>|WP_Error
	 */
	function wp_remote_request( string $url, array $args = array() ): array|WP_Error {
		DczWpState::$http[] = array( $url, $args, 'wp_remote_request' );
		return DczWpState::$http_response;
	}
	/**
	 * @param array<string, mixed> $response Response.
	 * @return array<string, string>
	 */
	function wp_remote_retrieve_headers( array $response ): array {
		return (array) ( $response['headers'] ?? array() );
	}
	/**
	 * @param array<string, mixed> $response Response.
	 */
	function wp_remote_retrieve_response_code( array $response ): int {
		return (int) ( $response['response']['code'] ?? 0 );
	}
	/**
	 * @param array<string, mixed> $response Response.
	 */
	function wp_remote_retrieve_body( array $response ): string {
		return (string) ( $response['body'] ?? '' );
	}
}
