<?php
/**
 * Tests for when an address turns the guards on.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Admin\AddressCard;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Plugin;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class AddressGuardTest extends TestCase {

	/**
	 * The site address.
	 *
	 * @var string
	 */
	private string $home = 'https://shop.kinsta.cloud';

	/**
	 * Whether the clean-up task of an earlier install is scheduled.
	 *
	 * @var bool
	 */
	private bool $scheduled = false;

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'home_url' )->alias( fn() => $this->home );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_installing' )->justReturn( false );
		Functions\when( 'wp_next_scheduled' )->alias( fn() => $this->scheduled );
	}

	private function environment(): Environment {
		return new Environment( new Settings() );
	}

	private function updated(): Environment {
		$environment = $this->environment();
		$environment->decide_address_rules();

		return $environment;
	}

	public function test_an_update_on_a_sure_address_asks_and_guards_nothing(): void {
		$environment = $this->updated();

		$this->assertSame( 'ask', $this->options[ Environment::ADDRESS_OPTION ] );
		$this->assertSame( 'default', $environment->source() );
		$this->assertFalse( $environment->is_guarded() );
		$this->assertSame( 'production', $environment->publish_type( 'production' ) );
	}

	public function test_an_update_on_a_live_address_changes_nothing_and_covers_later_copies(): void {
		$this->home = 'https://shop.com';
		$live       = $this->updated();

		$this->assertSame( 'on', $this->options[ Environment::ADDRESS_OPTION ] );
		$this->assertFalse( $live->is_guarded() );

		$this->home = 'https://shop.kinsta.cloud';
		$copy       = $this->updated();

		$this->assertSame( 'staging', $copy->type() );
		$this->assertSame( 'address', $copy->source() );
		$this->assertTrue( $copy->is_guarded() );
		$this->assertSame( 'staging', $copy->publish_type( 'production' ), 'The other Axle plugins are told.' );
		$this->assertSame( 'Staging, from the address', $copy->found_label() );
	}

	public function test_an_update_on_a_word_in_the_address_stays_unguarded(): void {
		$this->home  = 'https://staging.shop.com';
		$environment = $this->updated();

		$this->assertSame( 'on', $this->options[ Environment::ADDRESS_OPTION ] );
		$this->assertFalse( $environment->is_guarded(), 'A word only ever asks.' );
	}

	public function test_a_fresh_install_guards_a_sure_address(): void {
		Plugin::activate();

		$this->assertSame( 'on', $this->options[ Environment::ADDRESS_OPTION ] );
		$this->assertTrue( $this->environment()->is_guarded() );
	}

	public function test_reactivating_an_install_with_settings_decides_nothing(): void {
		$this->options[ Settings::OPTION ] = array( 'mail_mode' => 'block' );

		Plugin::activate();

		$this->assertArrayNotHasKey( Environment::ADDRESS_OPTION, $this->options );
	}

	public function test_reactivating_an_old_install_that_saved_nothing_still_asks(): void {
		$this->scheduled = true;

		Plugin::activate();
		$this->assertArrayNotHasKey( Environment::ADDRESS_OPTION, $this->options );
		$this->assertSame( 'ask', $this->updated() ? $this->options[ Environment::ADDRESS_OPTION ] : '' );
	}

	public function test_nothing_is_decided_without_a_host(): void {
		$this->home = 'http://';

		$this->updated();

		$this->assertArrayNotHasKey( Environment::ADDRESS_OPTION, $this->options );
	}

	public function test_the_decision_is_made_once(): void {
		$this->options[ Environment::ADDRESS_OPTION ] = 'ask';
		$this->home                                   = 'https://shop.com';

		$this->updated();

		$this->assertSame( 'ask', $this->options[ Environment::ADDRESS_OPTION ] );
	}

	public function test_constant_hosts_and_lock_come_first(): void {
		$this->options[ Environment::ADDRESS_OPTION ] = 'on';
		$this->options[ Settings::OPTION ]            = array( 'production_hash' => Environment::hash( 'shop.kinsta.cloud' ) );
		$this->assertSame( 'lock', $this->environment()->source() );
		$this->assertFalse( $this->environment()->is_guarded() );

		$this->options[ Settings::OPTION ] = array();
		Filters\expectApplied( 'axle_staging_guard_production_hosts' )->andReturn( array( 'shop.kinsta.cloud' ) );
		$this->assertSame( 'hosts', $this->environment()->source() );
		$this->assertFalse( $this->environment()->is_guarded() );
	}

	public function test_the_constant_comes_first(): void {
		$this->options[ Environment::ADDRESS_OPTION ] = 'on';
		putenv( 'WP_ENVIRONMENT_TYPE=production' );

		try {
			$this->assertSame( 'constant', $this->environment()->source() );
			$this->assertFalse( $this->environment()->is_guarded() );
		} finally {
			putenv( 'WP_ENVIRONMENT_TYPE' );
		}
	}

	public function test_a_confirmed_copy_is_guarded_and_a_push_to_live_is_not(): void {
		$this->home                                   = 'https://shop.com/staging';
		$this->options[ Environment::ADDRESS_OPTION ] = 'on';
		Actions\expectDone( 'axle_staging_guard_address_confirmed' )->once()->with( 'copy', 'shop.com' );

		$environment = $this->environment();
		$environment->confirm_copy();

		$this->assertSame( 'address', $environment->source() );
		$this->assertSame( 'staging', $environment->type() );
		$this->assertStringNotContainsString( 'shop', $this->options[ Environment::COPY_OPTION ], 'Only a hash, so a search-replace cannot rewrite it.' );

		// The copy's database is pushed to the live site, on the same domain without the folder.
		$this->home = 'https://shop.com';
		$live       = $this->environment();

		$this->assertSame( 'default', $live->source() );
		$this->assertFalse( $live->is_guarded() );
	}

	public function test_forgetting_a_confirmed_copy_turns_the_guards_off(): void {
		$this->home = 'https://staging.shop.com';
		$copy       = $this->environment();
		$copy->confirm_copy();
		$copy->forget_copy();

		$this->assertFalse( $copy->is_guarded() );
	}

	public function test_locking_replaces_the_answer_that_it_is_a_copy(): void {
		$environment = $this->environment();
		$environment->confirm_copy();
		$environment->lock();

		$this->assertArrayNotHasKey( Environment::COPY_OPTION, $this->options );
		$this->assertSame( 'lock', $environment->source() );
		$this->assertFalse( $environment->is_guarded() );
	}

	public function test_the_guards_by_address_are_announced_once_for_each_address(): void {
		$this->options[ Environment::ADDRESS_OPTION ] = 'on';
		Actions\expectDone( 'axle_staging_guard_guarded_by_address' )->twice();

		$this->environment()->announce_address_guard();
		$this->environment()->announce_address_guard();
		$this->home = 'https://other.kinsta.cloud';
		$this->environment()->announce_address_guard();
	}

	public function test_the_card_asks_explains_and_stays_dismissed_until_the_address_changes(): void {
		$meta = array();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->alias(
			function ( $user, $key ) use ( &$meta ) {
				return $meta[ $key ] ?? '';
			}
		);
		Functions\when( 'update_user_meta' )->alias(
			function ( $user, $key, $value ) use ( &$meta ) {
				$meta[ $key ] = $value;
				return true;
			}
		);

		$this->options[ Environment::ADDRESS_OPTION ] = 'ask';
		$card = new AddressCard( $this->environment() );
		$this->assertSame( 'ask', $card->kind() );

		$card->dismiss();
		$this->assertFalse( $card->is_shown() );
		$this->home = 'https://new.kinsta.cloud';
		$this->assertTrue( ( new AddressCard( $this->environment() ) )->is_shown() );

		$this->options[ Environment::ADDRESS_OPTION ] = 'on';
		$this->assertSame( 'guarded', ( new AddressCard( $this->environment() ) )->kind() );

		$this->home = 'https://shop.com';
		$this->assertSame( '', ( new AddressCard( $this->environment() ) )->kind() );
	}
}
