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
	function add_query_arg( string $key, string $value, string $url ): string {
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value;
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
}
