<?php
/**
 * Tests for the gate on admin-post.php.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Gate\Gate;
use AryanX\Axle\StagingGuard\Gate\Links;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class GateAdminPostTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		$_COOKIE = array();
		unset( $_SERVER['REMOTE_ADDR'] );
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin-post.php';

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'home_url' )->justReturn( 'https://staging.example.test' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'wp_die' )->alias(
			static function ( $message, $title = '', $args = array() ) {
				throw new \RuntimeException( 'died:' . ( $args['response'] ?? 0 ) );
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['pagenow'] );
		$_COOKIE = array();
		parent::tearDown();
	}

	private function gate( array $extra = array() ): Gate {
		$this->options[ Settings::OPTION ] = $extra + array(
			'production_hash' => Environment::hash( 'live.example.test' ),
			'gate_enabled'    => true,
			'gate_hash'       => 'hash:open sesame',
		);
		$settings                          = new Settings();

		return new Gate( $settings, new Environment( $settings ), new Links( $settings ) );
	}

	public function test_admin_post_is_stopped_for_an_anonymous_visitor(): void {
		$GLOBALS['pagenow'] = 'admin-post.php';
		Actions\expectDone( 'axle_staging_guard_gate_denied' )->once()->with(
			\Mockery::on( static fn( $context ) => 'admin-post' === $context['error'] && '/wp-admin/admin-post.php' === $context['path'] )
		);

		$this->expectExceptionMessage( 'died:401' );
		$this->gate()->guard_ajax();
	}

	public function test_admin_post_passes_when_the_path_is_opened_or_the_site_is_live(): void {
		$GLOBALS['pagenow'] = 'admin-post.php';

		$this->gate( array( 'gate_paths' => array( '/wp-admin/admin-post.php' ) ) )->guard_ajax();

		$this->options[ Settings::OPTION ] = array(
			'production_hash' => Environment::hash( 'staging.example.test' ),
			'gate_enabled'    => true,
			'gate_hash'       => 'hash:open sesame',
		);
		$settings                          = new Settings();
		( new Gate( $settings, new Environment( $settings ), new Links( $settings ) ) )->guard_ajax();
		$this->addToAssertionCount( 1 );
	}

	public function test_other_admin_screens_are_not_touched(): void {
		$GLOBALS['pagenow'] = 'index.php';

		$this->gate()->guard_ajax();
		$this->addToAssertionCount( 1 );
	}
}
