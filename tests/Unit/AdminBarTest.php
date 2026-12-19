<?php
/**
 * Tests for where the environment label sits in the admin bar.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Admin\AdminBar;

final class AdminBarTest extends TestCase {

	public function test_the_label_comes_after_cores_menu_toggle_and_before_the_logo(): void {
		$bar = ( new \ReflectionClass( AdminBar::class ) )->newInstanceWithoutConstructor();

		$bar->register();

		// Core adds the menu toggle at priority 0 (always first on phones) and the WordPress logo at 10.
		$priority = has_action( 'admin_bar_menu', array( $bar, 'add_node' ) );
		$this->assertGreaterThan( 0, $priority );
		$this->assertLessThan( 10, $priority );
	}
}
