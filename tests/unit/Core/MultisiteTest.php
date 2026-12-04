<?php
/**
 * Multisite: new sites and deleted sites (spec 7).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Multisite;
use DonateCZ\Core\Schema;
use DonateCZ\Tests\Support\WpTestCase;

final class MultisiteTest extends WpTestCase {

	/** @var list<int> Sites installed (blog ID during install). */
	private array $installed = array();

	private bool $network = true;

	private function multisite(): Multisite {
		return new Multisite(
			function (): void {
				$this->installed[] = get_current_blog_id();
			},
			static fn( int $id ): string => 'wp_' . $id . '_',
			fn(): bool => $this->network
		);
	}

	private static function site( int $id ): \WP_Site {
		return new \WP_Site( (object) array( 'blog_id' => (string) $id ) );
	}

	public function test_new_site_is_installed_only_when_network_active(): void {
		$ms = $this->multisite();
		$ms->initialize_site( self::site( 7 ) );
		$this->assertSame( array( 7 ), $this->installed );
		$this->assertSame( 1, get_current_blog_id(), 'Switched back.' );

		$this->network = false;
		$ms->initialize_site( self::site( 8 ) );
		$this->assertSame( array( 7 ), $this->installed );
	}

	public function test_deleted_site_drops_its_own_tables_only(): void {
		$tables = $this->multisite()->drop_tables( array( 'wp_7_posts' ), 7 );
		$this->assertIsArray( $tables );
		$this->assertCount( count( Schema::TABLES ) + 1, $tables );
		$this->assertContains( 'wp_7_dcz_donations', $tables );
		foreach ( $tables as $table ) {
			$this->assertStringStartsWith( 'wp_7_', (string) $table );
		}
		$this->assertSame( 'x', $this->multisite()->drop_tables( 'x', 7 ) );
	}

	public function test_hooks_only_on_multisite(): void {
		$this->multisite()->register();
		$this->assertArrayNotHasKey( 'wp_initialize_site', \DczWpState::$filters );
		\DczWpState::$multisite = true;
		$this->multisite()->register();
		$this->assertCount( 1, \DczWpState::$filters['wp_initialize_site'] );
		$this->assertCount( 1, \DczWpState::$filters['wpmu_drop_tables'] );
	}
}
