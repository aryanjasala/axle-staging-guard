<?php
/**
 * Tests that a copy never writes to the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Http\Guard;
use AryanX\Axle\StagingGuard\Http\Log;
use AryanX\Axle\StagingGuard\Mail\Log as MailLog;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class HttpLiveWriteTest extends TestCase {

	/**
	 * Posts written through wp_insert_post().
	 *
	 * @var array[]
	 */
	private array $logged = array();

	protected function setUp(): void {
		parent::setUp();

		$this->logged = array();
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $post ) {
				$this->logged[] = $post;
				return count( $this->logged );
			}
		);
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'home_url' )->justReturn( 'https://staging.example.test' );
		Functions\when( 'site_url' )->justReturn( 'https://staging.example.test' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_normalize_path' )->alias( static fn( $path ) => str_replace( '\\', '/', $path ) );
		Functions\when( 'trailingslashit' )->alias( static fn( $path ) => rtrim( $path, '/' ) . '/' );
		Functions\when( 'get_theme_root' )->justReturn( '/var/www/wp-content/themes' );
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', '/var/www/wp-content/plugins' );
		}
	}

	private function guard( array $settings = array() ): Guard {
		$this->options[ Settings::OPTION ] = $settings + array( 'production_hash' => Environment::hash( 'live.example.com' ) );
		$store                             = new Settings();

		return new Guard( $store, new Environment( $store ), new Log( new MailLog( $store ) ) );
	}

	private function request( Guard $guard, string $url, string $method ) {
		return $guard->pre_request( false, array( 'method' => $method ), $url );
	}

	public function test_a_write_to_the_live_site_is_blocked_in_every_mode_even_when_allowed(): void {
		foreach ( array( 'block', 'log', 'allow' ) as $mode ) {
			$guard = $this->guard(
				array(
					'http_mode'      => $mode,
					'http_allowlist' => array( 'live.example.com' ),
				)
			);

			foreach ( array( 'POST', 'put', 'PATCH', 'DELETE' ) as $method ) {
				$result = $this->request( $guard, 'https://live.example.com/wp-json/wc/v3/orders', $method );

				$this->assertInstanceOf( \WP_Error::class, $result, "$mode $method" );
				$this->assertStringContainsString( 'live site', $result->get_error_message() );
			}
		}

		$this->assertSame( 'blocked', $this->logged[0]['meta_input']['_axle_staging_guard_action'] );
		$this->assertSame( 'live.example.com', $this->logged[0]['meta_input']['_axle_staging_guard_host'] );
	}

	public function test_the_www_pair_and_a_port_count_as_the_live_site(): void {
		$guard = $this->guard( array( 'http_mode' => 'allow' ) );

		$this->assertInstanceOf( \WP_Error::class, $this->request( $guard, 'https://www.live.example.com/hook', 'POST' ) );
		$this->assertSame( 'live_site', $guard->evaluate( 'https://www.live.example.com/hook', 'POST' )['reason'] );

		$this->options[ Settings::OPTION ]['production_hash'] = Environment::hash( 'live.example.com:8443' );
		$this->assertSame( 'live_site', $guard->evaluate( 'https://live.example.com:8443/hook', 'POST' )['reason'] );
		$this->assertNotSame( 'live_site', $guard->evaluate( 'https://live.example.com/hook', 'POST' )['reason'] );
	}

	public function test_reading_from_the_live_site_still_follows_the_normal_rules(): void {
		$guard = $this->guard( array( 'http_mode' => 'allow' ) );

		foreach ( array( 'GET', 'HEAD', 'OPTIONS' ) as $method ) {
			$this->assertFalse( $this->request( $guard, 'https://live.example.com/feed', $method ), $method );
		}

		$guard = $this->guard( array( 'http_mode' => 'block' ) );
		$this->assertSame( 'mode_block', $guard->evaluate( 'https://live.example.com/feed', 'GET' )['reason'] );
	}

	public function test_a_write_to_another_host_is_not_touched(): void {
		$guard = $this->guard( array( 'http_mode' => 'allow' ) );

		$this->assertFalse( $this->request( $guard, 'https://api.example.org/v1', 'POST' ) );
		$this->assertFalse( $this->request( $guard, 'https://staging.example.test/wp-admin/admin-ajax.php', 'POST' ) );
	}

	public function test_the_production_hosts_name_the_live_site_when_the_lock_is_not_set(): void {
		Filters\expectApplied( 'axle_staging_guard_production_hosts' )->andReturn( array( 'shop.example.com' ) );
		$guard = $this->guard( array( 'production_hash' => '' ) );

		$this->assertSame( 'live_site', $guard->evaluate( 'https://shop.example.com/api', 'POST' )['reason'] );
	}

	public function test_with_no_lock_and_no_hosts_nothing_is_known(): void {
		$guard = $this->guard( array( 'production_hash' => '', 'http_mode' => 'allow' ) );

		$this->assertFalse( $this->request( $guard, 'https://live.example.com/api', 'POST' ) );
	}

	public function test_a_filter_can_allow_writes_to_the_live_site(): void {
		Filters\expectApplied( 'axle_staging_guard_http_block_live_writes' )->andReturn( false );
		$guard = $this->guard( array( 'http_mode' => 'allow' ) );

		$this->assertFalse( $this->request( $guard, 'https://live.example.com/api', 'POST' ) );
	}

	public function test_a_blocked_write_fires_the_blocked_action_with_its_reason(): void {
		Actions\expectDone( 'axle_staging_guard_http_blocked' )->once()->with(
			\Mockery::on( static fn( $entry ): bool => 'live_site' === $entry['reason'] && 'live.example.com' === $entry['host'] )
		);

		$this->request( $this->guard( array( 'http_mode' => 'allow' ) ), 'https://live.example.com/api', 'POST' );
	}
}
