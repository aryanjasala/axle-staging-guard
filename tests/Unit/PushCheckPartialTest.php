<?php
/**
 * Tests that putting live values back leaves a value someone changed since the push.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Cron\Queue;
use AryanX\Axle\StagingGuard\Cron\Tasks;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Live\PushCheck;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Recipe;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class PushCheckPartialTest extends TestCase {

	private const LIVE = 'live.example.test';

	private const COPY = 'staging.example.test';

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['axle_sg_cron'] = array();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_installing' )->justReturn( false );
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Filters\expectApplied( 'axle_staging_guard_test_mode_adapters' )->andReturnUsing(
			static fn() => array(
				'acme' => array(
					'label'   => 'Acme',
					'changes' => array(
						array(
							'option' => 'acme_settings',
							'path'   => array( 'mode' ),
							'test'   => 'sandbox',
						),
						array(
							'option' => 'acme_settings',
							'path'   => array( 'emails' ),
							'test'   => 'off',
						),
					),
					'mode'    => static fn() => 'sandbox' === ( get_option( 'acme_settings' )['mode'] ?? '' ) ? 'test' : 'live',
				),
			)
		);

		$this->options[ Settings::OPTION ] = array( 'production_hash' => Environment::hash( self::LIVE ) );
		$this->options['blog_public']      = '1';
		$this->options['acme_settings']    = array(
			'mode'   => 'live',
			'emails' => 'on',
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['axle_sg_cron'] );
		parent::tearDown();
	}

	private function site( string $host ): PushCheck {
		Functions\when( 'home_url' )->justReturn( 'https://' . $host );
		$settings    = new Settings();
		$environment = new Environment( $settings );

		return new PushCheck( $settings, $environment, new Recipe( $settings, $environment ), new Tasks( $settings, new Queue() ) );
	}

	public function test_restore_writes_only_the_values_that_still_read_test_mode(): void {
		$this->site( self::LIVE )->check();

		// A copy's database arrives with both values in test mode, then someone sets one by hand.
		$this->options[ Settings::OPTION ]['copy_stamp'] = array(
			'domain' => Environment::hash( self::COPY ),
			'at'     => 1,
		);
		$this->options['acme_settings']                  = array(
			'mode'   => 'sandbox',
			'emails' => 'custom',
		);

		$this->site( self::LIVE )->restore( false );

		$this->assertSame( 'live', $this->options['acme_settings']['mode'], 'The value that read test mode is put back.' );
		$this->assertSame( 'custom', $this->options['acme_settings']['emails'], 'A value someone set since is left alone.' );
	}
}
