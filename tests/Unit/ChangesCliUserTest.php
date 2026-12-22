<?php
/**
 * Tests for the user the changes commands run as.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Cli\ChangesCommand;
use Brain\Monkey\Functions;

final class ChangesCliUserTest extends TestCase {

	/**
	 * Users set as current, in order.
	 *
	 * @var int[]
	 */
	private array $set = array();

	protected function setUp(): void {
		parent::setUp();

		$this->set = array();
		Functions\when( 'wp_set_current_user' )->alias(
			function ( $id ) {
				$this->set[] = $id;
			}
		);

		if ( ! class_exists( '\WP_CLI', false ) ) {
			// phpcs:ignore Generic.Files.OneObjectStructurePerFile
			eval( 'class WP_CLI { public static array $warnings = array(); public static function warning( $message ) { self::$warnings[] = $message; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		}
		\WP_CLI::$warnings = array();
	}

	private function run_it(): void {
		$command = ( new \ReflectionClass( ChangesCommand::class ) )->newInstanceWithoutConstructor();
		$method  = new \ReflectionMethod( $command, 'use_an_administrator' );
		$method->setAccessible( true );
		$method->invoke( $command );
	}

	public function test_a_command_with_no_user_runs_as_the_first_administrator_and_says_so(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_users' )->justReturn( array( '7' ) );

		$this->run_it();

		$this->assertSame( array( 7 ), $this->set );
		$this->assertCount( 1, \WP_CLI::$warnings );
		$this->assertStringContainsString( '#7', \WP_CLI::$warnings[0] );
	}

	public function test_a_user_passed_with_the_user_flag_is_kept(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 3 );

		$this->run_it();

		$this->assertSame( array(), $this->set );
		$this->assertSame( array(), \WP_CLI::$warnings );
	}

	public function test_a_site_with_no_administrator_warns_that_content_is_skipped(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_users' )->justReturn( array() );

		$this->run_it();

		$this->assertSame( array(), $this->set );
		$this->assertStringContainsString( '--user', \WP_CLI::$warnings[0] );
	}
}
