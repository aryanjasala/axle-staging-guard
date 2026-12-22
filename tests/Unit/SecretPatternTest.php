<?php
/**
 * Tests for the filtered secret pattern.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Changes\Report;
use Brain\Monkey\Filters;

final class SecretPatternTest extends TestCase {

	public function test_a_bad_pattern_hides_the_value_without_a_warning(): void {
		Filters\expectApplied( 'axle_staging_guard_changes_secret_pattern' )->andReturn( '/(unclosed' );

		$warnings = 0;
		set_error_handler(
			static function () use ( &$warnings ): bool {
				++$warnings;
				return true;
			}
		);
		$hidden = Report::looks_secret( 'blogname' );
		restore_error_handler();

		$this->assertTrue( $hidden );
		$this->assertSame( 0, $warnings );
	}

	public function test_a_good_filtered_pattern_decides(): void {
		Filters\expectApplied( 'axle_staging_guard_changes_secret_pattern' )->andReturn( '/^only_this$/' );

		$this->assertTrue( Report::looks_secret( 'only_this' ) );
		$this->assertFalse( Report::looks_secret( 'my_password' ) );
	}
}
