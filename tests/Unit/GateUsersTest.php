<?php
/**
 * Tests for which logged-in accounts skip the gate.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Gate\Gate;
use AryanX\Axle\StagingGuard\Gate\Links;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class GateUsersTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		unset( $_SERVER['REMOTE_ADDR'] );
		$_COOKIE = array();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'home_url' )->justReturn( 'https://staging.example.test' );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_get_current_user' )->justReturn( new \WP_User( 5 ) );
	}

	private function gate( array $extra = array() ): Gate {
		$this->options[ Settings::OPTION ] = $extra + array(
			'production_hash' => Environment::hash( 'live.example.test' ),
			'gate_enabled'    => true,
			'gate_hash'       => 'hash:open sesame',
			'gate_secret'     => 'a-long-random-secret',
		);
		$settings                          = new Settings();

		return new Gate( $settings, new Environment( $settings ), new Links( $settings ) );
	}

	public function test_every_account_skips_the_gate_by_default(): void {
		Functions\when( 'user_can' )->justReturn( false );

		$this->assertSame( 'user', $this->gate()->allowed_by( '/' ) );
	}

	public function test_with_editors_only_a_customer_account_sees_the_gate(): void {
		Functions\when( 'user_can' )->justReturn( false );

		$this->assertSame( '', $this->gate( array( 'gate_users' => 'editors' ) )->allowed_by( '/' ) );
	}

	public function test_with_editors_only_a_person_who_can_edit_posts_skips_it(): void {
		Functions\when( 'user_can' )->alias( static fn( $user, $cap ) => 'edit_posts' === $cap );

		$this->assertSame( 'user', $this->gate( array( 'gate_users' => 'editors' ) )->allowed_by( '/' ) );
	}

	public function test_a_filter_changes_the_capability(): void {
		Filters\expectApplied( 'axle_staging_guard_gate_user_capability' )->andReturn( 'manage_options' );
		Functions\when( 'user_can' )->alias( static fn( $user, $cap ) => 'edit_posts' === $cap );

		$this->assertSame( '', $this->gate( array( 'gate_users' => 'editors' ) )->allowed_by( '/' ) );
	}
}
