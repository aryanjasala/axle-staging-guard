<?php
/**
 * Tests that `test-mode run` fails when an item is still live.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Cli\TestModeCommand;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Recipe;
use Brain\Monkey\Functions;

require_once dirname( __DIR__ ) . '/Stubs/round8-wp-cli.php';

final class Round8TestModeExitTest extends TestCase {

	private const STRIPE = 'woocommerce_stripe_settings';

	public function test_an_item_that_stays_live_fails_the_command(): void {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'home_url' )->justReturn( 'https://staging.example.test' );
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );

		$this->options[ self::STRIPE ]     = array(
			'enabled'  => 'yes',
			'testmode' => 'no',
		);
		$this->options[ Settings::OPTION ] = array( 'production_hash' => Environment::hash( 'live.example.test' ) );
		$settings                          = new Settings();
		$environment                       = new Environment( $settings );
		$recipe                            = new Recipe( $settings, $environment );
		$recipe->save( array( 'stripe-for-woocommerce' ) );

		// Something refuses the write, so the gateway stays live.
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				if ( self::STRIPE === $name ) {
					return false;
				}
				$this->options[ $name ] = $value;
				return true;
			}
		);

		$command  = ( new \ReflectionClass( TestModeCommand::class ) )->newInstanceWithoutConstructor();
		$property = static function ( string $name, $value ) use ( $command ): void {
			$reflection = new \ReflectionProperty( TestModeCommand::class, $name );
			$reflection->setAccessible( true );
			$reflection->setValue( $command, $value );
		};
		$property( 'recipe', $recipe );
		$property( 'environment', $environment );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Not in test mode: stripe-for-woocommerce.' );

		$command->run();
	}
}
