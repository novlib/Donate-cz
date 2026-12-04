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
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
		define( 'DAY_IN_SECONDS', 86400 );
	}
	if ( ! defined( 'DCZ_FILE' ) ) {
		define( 'DCZ_FILE', dirname( __DIR__, 2 ) . '/donate-cz.php' );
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
		foreach ( DczWpState::$filters[ $hook ] ?? array() as $callback ) {
			$callback( ...$args );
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
	function get_post( int $id ): ?WP_Post {
		return DczWpState::$posts[ $id ] ?? null;
	}
	function get_post_thumbnail_id( mixed $post = null ): int|false {
		$id = $post instanceof WP_Post ? $post->ID : (int) $post;
		return (int) ( DczWpState::$meta[ $id ]['_thumbnail_id'] ?? 0 );
	}
	function get_posts( array $args = array() ): array {
		$out = array();
		foreach ( array_reverse( DczWpState::$posts, true ) as $id => $post ) {
			if ( ( $args['post_type'] ?? 'post' ) === $post->post_type && ( $args['post_status'] ?? 'publish' ) === $post->post_status ) {
				$out[] = 'ids' === ( $args['fields'] ?? '' ) ? $id : $post;
			}
		}
		return array_slice( $out, 0, (int) ( $args['numberposts'] ?? 5 ) );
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
		return 'cs_CZ';
	}
	function get_bloginfo( string $show = '' ): string {
		return 'Test site';
	}
	function wp_verify_nonce( string $nonce, string $action = '-1' ): int|false {
		return DczWpState::$valid_nonce . ':' . $action === $nonce ? 1 : false;
	}
	function wp_is_post_revision( int $id ): bool {
		return false;
	}
	function register_rest_route( string $namespace, string $route, array $args = array() ): bool {
		DczWpState::$rest_routes[ $namespace . $route ] = $args;
		return true;
	}
	function add_shortcode( string $tag, callable $callback ): void {
		DczWpState::$shortcodes[ $tag ] = $callback;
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
}
