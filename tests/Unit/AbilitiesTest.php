<?php
/**
 * Tests for the abilities: read-only, every one, behind a capability.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Abilities;
use AryanX\Axle\StagingGuard\Cron\Hold;
use AryanX\Axle\StagingGuard\Cron\Log as CronLog;
use AryanX\Axle\StagingGuard\Cron\Tasks;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Gate\Gate;
use AryanX\Axle\StagingGuard\Gate\Links;
use AryanX\Axle\StagingGuard\Http\Guard as HttpGuard;
use AryanX\Axle\StagingGuard\Http\Log as HttpLog;
use AryanX\Axle\StagingGuard\Mail\Guard;
use AryanX\Axle\StagingGuard\Mail\Log;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Recipe;
use Brain\Monkey\Functions;

final class AbilitiesTest extends TestCase {

	/**
	 * Abilities registered during the test, by name.
	 *
	 * @var array<string, array>
	 */
	private array $registered = array();

	protected function setUp(): void {
		parent::setUp();

		$this->registered = array();
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_register_ability' )->alias(
			function ( string $name, array $args ) {
				$this->registered[ $name ] = $args;
				return true;
			}
		);
	}

	private function abilities(): Abilities {
		$settings    = new Settings();
		$environment = new Environment( $settings );
		$mail        = new Guard( $settings, $environment, new Log( $settings ) );
		$http        = new HttpGuard( $settings, $environment, new HttpLog( $mail->log() ) );
		$gate        = new Gate( $settings, $environment, new Links( $settings ) );
		$hold        = new Hold( $settings, new Tasks( $settings ), new CronLog( $mail->log() ) );

		return new Abilities( $settings, $environment, $mail, $http, $gate, $hold, new Recipe( $settings, $environment ) );
	}

	public function test_only_read_only_abilities_are_registered(): void {
		$this->abilities()->register_abilities();

		$names = array_keys( $this->registered );
		sort( $names );
		$this->assertSame(
			array(
				'axle-staging-guard/get-environment',
				'axle-staging-guard/get-gate',
				'axle-staging-guard/list-held-tasks',
				'axle-staging-guard/list-test-mode',
				'axle-staging-guard/test-url',
			),
			$names
		);

		foreach ( $this->registered as $name => $args ) {
			$this->assertTrue( $args['meta']['annotations']['readonly'], $name . ' must be read-only.' );
			$this->assertArrayNotHasKey( 'destructive', $args['meta']['annotations'], $name );
		}
	}

	public function test_every_ability_checks_a_capability(): void {
		$this->abilities()->register_abilities();

		Functions\when( 'current_user_can' )->justReturn( false );
		foreach ( $this->registered as $name => $args ) {
			$this->assertFalse( call_user_func( $args['permission_callback'] ), $name . ' must refuse a user without the capability.' );
		}

		$asked = array();
		Functions\when( 'current_user_can' )->alias(
			static function ( string $capability ) use ( &$asked ): bool {
				$asked[] = $capability;
				return true;
			}
		);
		foreach ( $this->registered as $name => $args ) {
			$this->assertTrue( call_user_func( $args['permission_callback'] ), $name );
		}
		sort( $asked );
		$this->assertSame( array( 'edit_posts', 'manage_options', 'manage_options', 'manage_options', 'manage_options' ), $asked );
	}
}
