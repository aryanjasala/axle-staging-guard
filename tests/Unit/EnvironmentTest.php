<?php
/**
 * Tests for environment detection and the production lock.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class EnvironmentTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'home_url' )->justReturn( 'https://www.example.com' );
		Functions\when( 'sanitize_hex_color' )->alias(
			static function ( $colour ) {
				return preg_match( '/^#[0-9a-f]{6}$/i', (string) $colour ) ? $colour : null;
			}
		);
	}

	private function environment( string $production_hash = '' ): Environment {
		$this->options[ Settings::OPTION ] = array( 'production_hash' => $production_hash );

		return new Environment( new Settings() );
	}

	public function test_an_unmarked_site_is_production_and_unguarded(): void {
		$environment = $this->environment();

		$this->assertSame( 'production', $environment->type() );
		$this->assertSame( 'default', $environment->source() );
		$this->assertFalse( $environment->is_guarded() );
	}

	public function test_the_locked_domain_is_production(): void {
		$environment = $this->environment( Environment::hash( 'www.example.com' ) );

		$this->assertSame( 'production', $environment->type() );
		$this->assertSame( 'lock', $environment->source() );
	}

	public function test_a_copy_on_another_domain_is_staging(): void {
		$environment = $this->environment( Environment::hash( 'live.example.com' ) );

		$this->assertSame( 'staging', $environment->type() );
		$this->assertTrue( $environment->is_guarded() );
		$this->assertSame( '#b34700', $environment->colour() );
		$this->assertTrue( $environment->is_staging_by_lock() );
	}

	public function test_colours_and_labels_can_be_filtered_but_stay_valid(): void {
		$environment = $this->environment( Environment::hash( 'live.example.com' ) );

		Filters\expectApplied( 'axle_staging_guard_colours' )->once()->andReturn( array( 'staging' => '#6b21a8' ) );
		$this->assertSame( '#6b21a8', $environment->colour() );

		Filters\expectApplied( 'axle_staging_guard_colours' )->once()->andReturn( array( 'staging' => 'red; background: url(x)' ) );
		$this->assertSame( '#b34700', $environment->colour(), 'Anything but a hex colour falls back.' );

		Filters\expectApplied( 'axle_staging_guard_environment_label' )->andReturn( 'UAT' );
		$this->assertSame( 'UAT', $environment->label() );
	}

	public function test_a_lock_set_with_or_without_www_still_matches(): void {
		// The site runs on www.example.com. A lock set on the bare domain still counts.
		$this->assertSame( 'production', $this->environment( Environment::hash( 'example.com' ) )->type() );

		Functions\when( 'home_url' )->justReturn( 'https://example.com' );
		$this->assertSame( 'production', $this->environment( Environment::hash( 'www.example.com' ) )->type() );
		$this->assertFalse( $this->environment( Environment::hash( 'www.example.com' ) )->is_staging_by_lock() );
	}

	public function test_production_hosts_decide_before_the_lock(): void {
		Filters\expectApplied( 'axle_staging_guard_production_hosts' )->andReturn( array( ' Shop.Example.com ', 'example.com' ) );

		// The lock points elsewhere, but www.example.com matches example.com in the hosts list.
		$environment = $this->environment( Environment::hash( 'live.example.org' ) );
		$this->assertSame( 'production', $environment->type() );
		$this->assertSame( 'hosts', $environment->source() );
		$this->assertSame( array( 'shop.example.com', 'example.com' ), $environment->production_hosts() );
		$this->assertFalse( $environment->is_staging_by_lock() );
	}

	public function test_a_domain_outside_the_production_hosts_is_staging(): void {
		Filters\expectApplied( 'axle_staging_guard_production_hosts' )->andReturn( array( 'shop.example.com' ) );

		$environment = $this->environment();
		$this->assertSame( 'staging', $environment->type() );
		$this->assertSame( 'hosts', $environment->source() );
	}

	public function test_the_hash_survives_search_replace_and_ignores_case(): void {
		$hash = Environment::hash( 'WWW.Example.com' );

		$this->assertSame( Environment::hash( 'www.example.com' ), $hash );
		$this->assertStringNotContainsString( 'example', $hash, 'The domain itself must not appear, or search-replace would rewrite it.' );
	}

	public function test_the_port_is_part_of_the_domain(): void {
		Functions\when( 'home_url' )->justReturn( 'http://localhost:8895' );

		$this->assertSame( 'localhost:8895', $this->environment()->domain() );
	}

	public function test_locking_stores_the_hash_of_the_current_domain(): void {
		$environment = $this->environment();
		$environment->lock();

		$this->assertSame( Environment::hash( 'www.example.com' ), $this->options[ Settings::OPTION ]['production_hash'] );
		$this->assertTrue( $environment->is_production_domain() );
	}

	public function test_allowlist_parsing_keeps_valid_addresses_and_domains_once(): void {
		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
			}
		);

		$this->assertSame(
			array( '@agency.test', 'qa@client.test' ),
			Settings::parse_allowlist( "@Agency.test\nqa@client.test, not-an-email @nodot\n@agency.test" )
		);
	}

	public function test_the_family_answer_says_staging_for_a_copy_core_calls_production(): void {
		$this->assertSame( 'staging', $this->environment( Environment::hash( 'live.example.com' ) )->publish_type( 'production' ) );
	}

	public function test_the_family_answer_stays_production_on_the_live_site_and_when_nothing_is_set(): void {
		$this->assertSame( 'production', $this->environment( Environment::hash( 'www.example.com' ) )->publish_type( 'production' ) );
		$this->assertSame( 'production', $this->environment()->publish_type( 'production' ) );
	}

	public function test_the_family_answer_never_changes_another_answer(): void {
		$this->assertSame( 'development', $this->environment( Environment::hash( 'live.example.com' ) )->publish_type( 'development' ) );
		$this->assertSame( 'staging', $this->environment( Environment::hash( 'www.example.com' ) )->publish_type( 'staging' ) );
	}
	public function test_a_copied_production_constant_does_not_beat_the_lock(): void {
		// wp-config.php from the live site, copied with it: WP_ENVIRONMENT_TYPE says production.
		putenv( 'WP_ENVIRONMENT_TYPE=production' );

		try {
			$environment = $this->environment( Environment::hash( 'live.example.com' ) );

			$this->assertSame( 'staging', $environment->type(), 'The lock knows the live domain, and this is not it.' );
			$this->assertSame( 'lock', $environment->source() );
			$this->assertTrue( $environment->is_guarded() );
			$this->assertTrue( $environment->production_constant() );
			$this->assertStringContainsString( 'WP_ENVIRONMENT_TYPE', $environment->explain() );

			$this->assertSame( 'production', $this->environment( Environment::hash( 'www.example.com' ) )->type(), 'On the live domain the constant and the lock agree.' );
			$this->assertSame( 'constant', $this->environment( Environment::hash( 'www.example.com' ) )->source() );
			$this->assertSame( 'constant', $this->environment()->source(), 'With no lock, the constant decides.' );
		} finally {
			putenv( 'WP_ENVIRONMENT_TYPE' );
		}
	}

	public function test_a_copied_production_constant_does_not_beat_the_production_hosts(): void {
		putenv( 'WP_ENVIRONMENT_TYPE=production' );
		Filters\expectApplied( 'axle_staging_guard_production_hosts' )->andReturn( array( 'shop.example.com' ) );

		try {
			$environment = $this->environment();

			$this->assertSame( 'staging', $environment->type() );
			$this->assertSame( 'hosts', $environment->source() );
		} finally {
			putenv( 'WP_ENVIRONMENT_TYPE' );
		}
	}

	public function test_a_constant_that_names_a_copy_still_wins(): void {
		putenv( 'WP_ENVIRONMENT_TYPE=development' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'development' );

		try {
			$environment = $this->environment( Environment::hash( 'www.example.com' ) );

			$this->assertSame( 'development', $environment->type() );
			$this->assertSame( 'constant', $environment->source() );
		} finally {
			putenv( 'WP_ENVIRONMENT_TYPE' );
		}
	}

	public function test_a_filter_can_let_the_production_constant_win(): void {
		putenv( 'WP_ENVIRONMENT_TYPE=production' );
		Filters\expectApplied( 'axle_staging_guard_production_constant_wins' )->andReturn( true );

		try {
			$environment = $this->environment( Environment::hash( 'live.example.com' ) );

			$this->assertSame( 'production', $environment->type() );
			$this->assertSame( 'constant', $environment->source() );
		} finally {
			putenv( 'WP_ENVIRONMENT_TYPE' );
		}
	}
}
