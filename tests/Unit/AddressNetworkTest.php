<?php
/**
 * Tests for the list of a network's sites guarded by their address.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Admin\NetworkSites;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Functions;

final class AddressNetworkTest extends TestCase {

	public function test_lists_only_sites_guarded_by_address_where_the_plugin_is_active(): void {
		$plugin = 'axle-staging-guard/axle-staging-guard.php';
		$sites  = array(
			1 => array( 'https://shop.com', array( $plugin ) ),
			2 => array( 'https://shop.kinsta.cloud', array( $plugin ) ),
			3 => array( 'https://other.kinsta.cloud', array() ),
		);
		$blog   = 1;

		defined( 'AryanX\Axle\StagingGuard\PLUGIN_FILE' ) || define( 'AryanX\Axle\StagingGuard\PLUGIN_FILE', $plugin );
		Functions\when( 'plugin_basename' )->justReturn( $plugin );
		Functions\when( 'get_sites' )->justReturn( array( 1, 2, 3 ) );
		Functions\when( 'get_site_option' )->justReturn( array() );
		Functions\when( 'switch_to_blog' )->alias(
			function ( $id ) use ( &$blog, $sites ) {
				$blog                                         = $id;
				$this->options['active_plugins']              = $sites[ $id ][1];
				$this->options[ Environment::ADDRESS_OPTION ] = 'on';
				return true;
			}
		);
		Functions\when( 'restore_current_blog' )->justReturn( true );
		Functions\when( 'home_url' )->alias(
			function () use ( &$blog, $sites ) {
				return $sites[ $blog ][0];
			}
		);
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );

		$found = ( new NetworkSites( new Settings() ) )->guarded( 1 );

		$this->assertSame( array( 2 ), array_column( $found, 'id' ) );
		$this->assertSame( 'shop.kinsta.cloud', $found[0]['address'] );
	}
}
