<?php
/**
 * @package TwentyOnePress\Sigma\Tests
 */

declare( strict_types=1 );

namespace TwentyOnePress\Sigma\Tests\Integration;

use TwentyOnePress\Sigma\Admin\Admin_Page;
use TwentyOnePress\Sigma\Plugin;
use TwentyOnePress\Sigma\Tests\Support\Integration_Test_Case;

/**
 * §21.10: Sigma → MCP Access is its own page (sigma-mcp, manage_options), last in the Sigma menu; the old
 * Providers page (sigma-providers) is gone, and API Providers is a Settings tab instead.
 *
 * @covers \TwentyOnePress\Sigma\Admin\Admin_Page
 */
final class Mcp_Menu_Test extends Integration_Test_Case {

	/**
	 * The Sigma submenu slugs for the current user, in menu order.
	 *
	 * @return list<string>
	 */
	private function sigma_submenu(): array {
		global $menu, $submenu, $_wp_real_parent_file, $_registered_pages, $admin_page_hooks;
		$menu                 = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh admin menu per call.
		$submenu              = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_wp_real_parent_file = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_registered_pages    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$admin_page_hooks     = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Admin_Page::menu();
		$items = array();
		foreach ( $submenu as $children ) {
			foreach ( $children as $item ) {
				if ( str_starts_with( (string) $item[2], 'sigma' ) && current_user_can( (string) $item[1] ) ) {
					$items[] = (string) $item[2];
				}
			}
		}
		return array_values( array_unique( $items ) );
	}

	public function test_an_admin_gets_mcp_access_last_and_no_providers_page(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$items = $this->sigma_submenu();
		$this->assertContains( Admin_Page::MCP, $items );
		$this->assertSame( Admin_Page::MCP, end( $items ), 'MCP Access is last, after Conversations' );
		$this->assertContains( Admin_Page::CONVERSATIONS, $items );
		$this->assertNotContains( 'sigma-providers', $items, 'API Providers is a Settings tab, not a page' );
	}

	public function test_an_editor_with_the_view_capability_gets_conversations_but_not_mcp_access(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $editor )->add_cap( Plugin::CAP_VIEW );
		wp_set_current_user( $editor );
		$items = $this->sigma_submenu();
		$this->assertContains( Admin_Page::CONVERSATIONS, $items );
		$this->assertNotContains( Admin_Page::MCP, $items );
		$this->assertFalse( current_user_can( 'manage_options' ) );
	}

	public function test_the_mcp_page_refuses_a_user_without_manage_options(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $editor )->add_cap( Plugin::CAP_VIEW );
		wp_set_current_user( $editor );
		$_GET['page'] = Admin_Page::MCP;
		$this->expectException( \WPDieException::class );
		try {
			Admin_Page::render();
		} finally {
			unset( $_GET['page'] );
		}
	}
}
