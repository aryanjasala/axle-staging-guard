<?php
/**
 * Tests for dropping a copy's record on the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Changes\Baseline;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Functions;

final class BaselineDropTest extends TestCase {

	private function baseline( string $host ): Baseline {
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'home_url' )->justReturn( 'https://' . $host );
		$this->options[ Settings::OPTION ] = array( 'production_hash' => Environment::hash( 'live.example.test' ) );

		return new Baseline( new Environment( new Settings() ) );
	}

	public function test_the_live_site_drops_a_record_that_came_with_a_pushed_database(): void {
		$this->options[ Baseline::OPTION ] = array( 'at' => 1 );
		$this->options[ Baseline::MARKER ] = array( 'domain' => 'x' );

		$this->baseline( 'live.example.test' )->maybe_drop();

		$this->assertArrayNotHasKey( Baseline::OPTION, $this->options );
		$this->assertArrayNotHasKey( Baseline::MARKER, $this->options );
	}

	public function test_a_copy_keeps_its_record(): void {
		$this->options[ Baseline::OPTION ] = array( 'at' => 1 );
		$this->options[ Baseline::MARKER ] = array( 'domain' => 'x' );

		$this->baseline( 'staging.example.test' )->maybe_drop();

		$this->assertArrayHasKey( Baseline::OPTION, $this->options );
		$this->assertArrayHasKey( Baseline::MARKER, $this->options );
	}
}
