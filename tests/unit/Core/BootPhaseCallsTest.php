<?php
/**
 * Static check: no URL functions in code that may run on plugins_loaded.
 *
 * 1.0.0 crashed with "Call to a member function using_index_permalinks() on
 * null" because rest_url() ran before WordPress created $wp_rewrite: in a
 * register() method and in container factories that built the gateways.
 * Constructors, register() methods and the container factories may run
 * that early, so they must not call these functions directly; a closure
 * they pass on (or LazyUrl) is fine, it runs later.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BootPhaseCallsTest extends TestCase {

	/** Functions that need $wp_rewrite or build site URLs. */
	private const FORBIDDEN = array(
		'rest_url',
		'get_rest_url',
		'get_permalink',
		'get_post_permalink',
		'get_page_link',
		'get_post_type_archive_link',
		'get_term_link',
		'get_pagenum_link',
		'paginate_links',
		'url_to_postid',
		'home_url',
		'get_home_url',
		'site_url',
		'get_site_url',
		'admin_url',
		'get_admin_url',
		'self_admin_url',
		'network_admin_url',
		'network_home_url',
		'network_site_url',
		'wp_login_url',
		'add_rewrite_rule',
		'flush_rewrite_rules',
	);

	/**
	 * Methods that run during boot, and the closure depth that runs with
	 * them: 0 = the method body only; 1 = also closures defined directly in
	 * it (container factories run on the first get()).
	 */
	private const BOOT_METHODS = array(
		'__construct'      => 0,
		'register'         => 0,
		'boot'             => 0,
		'create_gateways'  => 0,
		'create_container' => 1,
	);

	/**
	 * @return array<string, array{string}>
	 */
	public static function files(): array {
		$root = dirname( __DIR__, 3 );
		$out  = array( 'donate-cz.php' => array( $root . '/donate-cz.php' ) );
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			/** @var \SplFileInfo $file */
			if ( 'php' === $file->getExtension() ) {
				$out[ substr( str_replace( '\\', '/', $file->getPathname() ), strlen( str_replace( '\\', '/', $root ) ) + 1 ) ] = array( $file->getPathname() );
			}
		}
		ksort( $out );
		return $out;
	}

	#[DataProvider( 'files' )]
	public function test_boot_code_calls_no_url_functions( string $file ): void {
		$this->assertSame( array(), self::violations( (string) file_get_contents( $file ) ) );
	}

	public function test_scanner_finds_the_1_0_0_mistakes(): void {
		$code = <<<'PHP'
<?php
final class Sample {
	public function __construct() { $this->url = home_url( '/' ); }
	public function register(): void {
		$api = rest_url( 'donate-cz/v1/' );
		add_action( 'init', static fn() => rest_url( 'later' ) );
		add_action( 'init', function () { echo get_permalink( 1 ); } );
	}
	public static function create_container(): object {
		$c->set( 'a', static fn(): object => new PayLink( rest_url( 'donate-cz/v1/pay' ) ) );
		$c->set( 'b', static function () { return new X( static fn() => rest_url( 'lazy' ) ); } );
		$c->set( 'c', static function () { return new Y( admin_url( 'x' ) ); } );
	}
	private static function create_gateways(): void {
		$r->register( new ThePay( rest_url( 'donate-cz/v1/webhook/thepay' ) ) );
		$r->register( new Pays( LazyUrl::rest( '/return/pays' ) ) );
	}
	public function render(): void { echo admin_url( 'ok' ); }
}
PHP;
		$this->assertSame(
			array(
				'__construct: home_url()',
				'register: rest_url()',
				'create_container: rest_url()',
				'create_container: admin_url()',
				'create_gateways: rest_url()',
			),
			self::violations( $code )
		);
	}

	/**
	 * Forbidden calls in boot methods, as "method: function()".
	 *
	 * @param string $code PHP source.
	 * @return list<string>
	 */
	private static function violations( string $code ): array {
		$tokens = array_values(
			array_filter(
				token_get_all( $code ),
				static fn( $t ): bool => ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
			)
		);
		$found  = array();
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			// A named method: "function" followed by its name.
			if ( ! self::is( $tokens[ $i ], T_FUNCTION ) || ! isset( $tokens[ $i + 1 ] ) || ! self::is( $tokens[ $i + 1 ], T_STRING ) ) {
				continue;
			}
			$name = $tokens[ $i + 1 ][1];
			if ( ! array_key_exists( $name, self::BOOT_METHODS ) ) {
				continue;
			}
			$open = $i + 2;
			while ( $open < $count && '{' !== $tokens[ $open ] && ';' !== $tokens[ $open ] ) {
				++$open;
			}
			if ( $open >= $count || ';' === $tokens[ $open ] ) {
				continue; // Abstract or interface method.
			}
			foreach ( self::calls_in_body( $tokens, $open, self::BOOT_METHODS[ $name ] ) as $call ) {
				$found[] = $name . ': ' . $call . '()';
			}
		}
		return $found;
	}

	/**
	 * Forbidden calls in a body, up to a closure depth.
	 *
	 * @param list<mixed> $tokens    Tokens without whitespace and comments.
	 * @param int         $open      Index of the body's "{".
	 * @param int         $max_depth Closure depth still checked.
	 * @return list<string>
	 */
	private static function calls_in_body( array $tokens, int $open, int $max_depth ): array {
		$calls = array();
		$brace = 0;
		// Open closures: brace level for "function" bodies, or paren/bracket level for "fn" bodies.
		$closures = array();
		$paren    = 0;
		$count    = count( $tokens );
		for ( $i = $open; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( '{' === $t || self::is( $t, T_CURLY_OPEN ) || self::is( $t, T_DOLLAR_OPEN_CURLY_BRACES ) ) {
				++$brace;
			} elseif ( '}' === $t ) {
				--$brace;
				while ( array() !== $closures && 'function' === end( $closures )[0] && $brace < end( $closures )[1] ) {
					array_pop( $closures );
				}
				if ( 0 === $brace ) {
					break;
				}
			} elseif ( '(' === $t || '[' === $t ) {
				++$paren;
			} elseif ( ')' === $t || ']' === $t || ',' === $t || ';' === $t ) {
				// An arrow function ends at the first of these on its own level.
				while ( array() !== $closures && 'fn' === end( $closures )[0] && end( $closures )[1] === $paren ) {
					array_pop( $closures );
				}
				if ( ')' === $t || ']' === $t ) {
					--$paren;
				}
			} elseif ( self::is( $t, T_FUNCTION ) && isset( $tokens[ $i + 1 ] ) && ( '(' === $tokens[ $i + 1 ] || '&' === $tokens[ $i + 1 ] ) ) {
				// Closure: its body is the next "{"; it closes when the brace level drops back.
				$closures[] = array( 'function', $brace + 1 );
			} elseif ( self::is( $t, T_FN ) ) {
				$closures[] = array( 'fn', $paren );
			} elseif ( self::is( $t, T_STRING ) && in_array( strtolower( $t[1] ), self::FORBIDDEN, true ) && isset( $tokens[ $i + 1 ] ) && '(' === $tokens[ $i + 1 ] ) {
				$prev             = $tokens[ $i - 1 ] ?? null;
				$is_function_call = ! self::is( $prev, T_OBJECT_OPERATOR ) && ! self::is( $prev, T_DOUBLE_COLON ) && ! self::is( $prev, T_NULLSAFE_OBJECT_OPERATOR ) && ! self::is( $prev, T_FUNCTION );
				if ( $is_function_call && count( $closures ) <= $max_depth ) {
					$calls[] = strtolower( $t[1] );
				}
			}
		}
		return $calls;
	}

	/**
	 * Whether a token has the given type.
	 *
	 * @param mixed $token Token.
	 * @param int   $type  Token type.
	 */
	private static function is( mixed $token, int $type ): bool {
		return is_array( $token ) && $type === $token[0];
	}
}
