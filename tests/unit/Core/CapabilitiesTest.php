<?php
/**
 * Roles and capabilities.
 *
 * Threat 23.1 "Privilege escalation" and "Insider abuse of refunds and
 * exports": separate capabilities, the manager role has no settings access.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Capabilities;
use DonateCZ\Tests\Support\WpTestCase;

final class CapabilitiesTest extends WpTestCase {

	protected function setUp(): void {
		parent::setUp();
		add_role( 'administrator', 'Administrator', array( 'manage_options' => true ) );
		add_role( 'editor', 'Editor', array( 'edit_posts' => true ) );
	}

	public function test_capability_list_matches_specification(): void {
		$this->assertSame(
			array( 'dcz_manage_campaigns', 'dcz_view_donations', 'dcz_manage_donations', 'dcz_refund', 'dcz_manage_donors', 'dcz_manage_settings', 'dcz_export', 'dcz_view_reports' ),
			Capabilities::all()
		);
	}

	public function test_install_grants_admin_everything(): void {
		Capabilities::install();
		$admin = get_role( 'administrator' );
		$this->assertNotNull( $admin );
		foreach ( Capabilities::all() as $cap ) {
			$this->assertTrue( $admin->has_cap( $cap ), $cap );
		}
	}

	public function test_manager_role_cannot_manage_settings(): void {
		Capabilities::install();
		$manager = get_role( Capabilities::MANAGER_ROLE );
		$this->assertNotNull( $manager );
		$this->assertFalse( $manager->has_cap( Capabilities::MANAGE_SETTINGS ) );
		$this->assertTrue( $manager->has_cap( Capabilities::REFUND ) );
		$this->assertTrue( $manager->has_cap( 'read' ) );
		$this->assertFalse( $manager->has_cap( 'manage_options' ) );
	}

	public function test_install_repairs_a_tampered_manager_role(): void {
		add_role( Capabilities::MANAGER_ROLE, 'Donation manager', array( Capabilities::MANAGE_SETTINGS => true ) );
		Capabilities::install();
		$manager = get_role( Capabilities::MANAGER_ROLE );
		$this->assertNotNull( $manager );
		$this->assertFalse( $manager->has_cap( Capabilities::MANAGE_SETTINGS ) );
		$this->assertTrue( $manager->has_cap( Capabilities::VIEW_DONATIONS ) );
	}

	public function test_other_roles_get_nothing(): void {
		Capabilities::install();
		$editor = get_role( 'editor' );
		$this->assertNotNull( $editor );
		foreach ( Capabilities::all() as $cap ) {
			$this->assertFalse( $editor->has_cap( $cap ), $cap );
		}
	}

	public function test_install_is_idempotent_and_uninstall_removes_everything(): void {
		Capabilities::install();
		Capabilities::install();
		Capabilities::uninstall();
		$this->assertNull( get_role( Capabilities::MANAGER_ROLE ) );
		$admin = get_role( 'administrator' );
		$this->assertNotNull( $admin );
		foreach ( Capabilities::all() as $cap ) {
			$this->assertFalse( $admin->has_cap( $cap ), $cap );
		}
		$this->assertTrue( $admin->has_cap( 'manage_options' ) );
	}
}
