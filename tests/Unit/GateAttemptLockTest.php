<?php
/**
 * Tests that password tries from one visitor go through one at a time.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Gate\Gate;
use AryanX\Axle\StagingGuard\Gate\Links;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Functions;

final class GateAttemptLockTest extends TestCase {

	/**
	 * Lock rows the fake database holds: name => time.
	 *
	 * @var array<string, int>
	 */
	public array $locks = array();

	/**
	 * Transients, keyed by name.
	 *
	 * @var array
	 */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();

		$this->locks      = array();
		$this->transients = array();
		$_POST            = array(
			Gate::NONCE_FIELD => 'nonce',
			Gate::FIELD       => 'wrong',
		);

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'home_url' )->justReturn( 'https://staging.example.test' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'wp_check_password' )->alias( static fn( $password, $hash ) => 'hash:' . $password === $hash );
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);

		$GLOBALS['wpdb'] = new class( $this ) {
			/** @var string */
			public $options = 'wp_options';

			/** @var GateAttemptLockTest */
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function prepare( $query, ...$args ) {
				return array( $query, $args );
			}

			public function query( $prepared ) {
				$name = $prepared[1][0];
				if ( isset( $this->test->locks[ $name ] ) ) {
					return 0;
				}
				$this->test->locks[ $name ] = (int) $prepared[1][1];
				return 1;
			}

			public function get_var( $prepared ) {
				return $this->test->locks[ $prepared[1][0] ] ?? null;
			}

			public function delete( $table, $where ) {
				unset( $this->test->locks[ $where['option_name'] ] );
				return 1;
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$_POST = array();
		parent::tearDown();
	}

	private function gate(): Gate {
		$this->options[ Settings::OPTION ] = array(
			'production_hash' => Environment::hash( 'live.example.test' ),
			'gate_enabled'    => true,
			'gate_hash'       => 'hash:open sesame',
			'gate_secret'     => 'a-long-random-secret',
		);
		$settings                          = new Settings();

		return new Gate( $settings, new Environment( $settings ), new Links( $settings ) );
	}

	private function attempt( Gate $gate ): string {
		$method = new \ReflectionMethod( $gate, 'attempt' );
		$method->setAccessible( true );

		return (string) $method->invoke( $gate, '203.0.113.9' );
	}

	public function test_a_wrong_password_is_counted_and_the_lock_is_let_go(): void {
		$gate = $this->gate();

		$this->assertSame( 'password', $this->attempt( $gate ) );
		$this->assertSame( 'password', $this->attempt( $gate ) );
		$this->assertSame( array(), $this->locks, 'No lock is left behind.' );
		$this->assertSame( 2, array_values( $this->transients )[0]['count'] );
	}

	public function test_a_try_that_cannot_get_the_lock_counts_as_locked_and_is_not_checked(): void {
		$gate = $this->gate();
		$this->attempt( $gate );
		$name                 = 'axle_sg_gate_lock_' . substr( array_key_first( $this->transients ), strlen( 'axle_sg_gate_fail_' ) );
		$this->locks[ $name ] = time();
		$before               = $this->transients;

		$this->assertSame( 'locked', $this->attempt( $gate ) );
		$this->assertSame( $before, $this->transients, 'The password was not even tried.' );
		$this->assertArrayHasKey( $name, $this->locks, 'The other request keeps its lock.' );
	}

	public function test_a_lock_left_by_a_dead_request_is_taken_over(): void {
		$gate = $this->gate();
		$this->attempt( $gate );
		$name                 = 'axle_sg_gate_lock_' . substr( array_key_first( $this->transients ), strlen( 'axle_sg_gate_fail_' ) );
		$this->locks[ $name ] = time() - 60;

		$this->assertSame( 'password', $this->attempt( $gate ) );
		$this->assertSame( array(), $this->locks );
	}
}
