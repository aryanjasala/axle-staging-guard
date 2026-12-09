<?php
/**
 * Tests for catching a staging database that was pushed to the live site.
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
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

final class PushCheckTest extends TestCase {

	private const STRIPE = 'woocommerce_stripe_settings';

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

		$this->options[ Settings::OPTION ] = array( 'production_hash' => Environment::hash( self::LIVE ) );
		$this->options['blog_public']      = '1';
		$this->options[ self::STRIPE ]     = array(
			'enabled'    => 'yes',
			'testmode'   => 'no',
			'secret_key' => 'sk_live_keep_me',
		);
		$this->options['wp_mail_smtp']     = array( 'mail' => array( 'mailer' => 'smtp' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['axle_sg_cron'] );
		parent::tearDown();
	}

	/**
	 * The push check for the site at an address. The production lock is on live.example.test.
	 *
	 * @param string $host This site's address.
	 * @return PushCheck
	 */
	private function site( string $host ): PushCheck {
		Functions\when( 'home_url' )->justReturn( 'https://' . $host );
		$settings    = new Settings();
		$environment = new Environment( $settings );

		return new PushCheck( $settings, $environment, new Recipe( $settings, $environment ), new Tasks( $settings, new Queue() ) );
	}

	/**
	 * The recipe for the site at an address.
	 *
	 * @param string $host This site's address.
	 * @return Recipe
	 */
	private function recipe( string $host ): Recipe {
		Functions\when( 'home_url' )->justReturn( 'https://' . $host );
		$settings = new Settings();

		return new Recipe( $settings, new Environment( $settings ) );
	}

	/**
	 * Live ticks Stripe and notes its values. A copy is made, switches Stripe, and on the copy
	 * someone also discourages search engines, turns the gate on, holds a task and turns on
	 * WP Mail SMTP's "Do Not Send" by hand. Then the copy's database is pushed to live.
	 */
	private function push_a_busy_copy_to_live(): void {
		$this->recipe( self::LIVE )->save( array( 'stripe-for-woocommerce' ) );
		$this->site( self::LIVE )->check();

		$this->recipe( self::COPY )->apply_pending();
		$this->site( self::COPY )->check();
		$this->options['blog_public']                               = '0';
		$this->options[ Settings::OPTION ]['gate_enabled']          = true;
		$this->options[ Settings::OPTION ]['cron_held']             = array( 'weekly_newsletter_export' );
		$this->options['wp_mail_smtp']['general']['do_not_send']    = true;
	}

	public function test_a_copy_stamps_its_database_once_and_never_notes_live_values(): void {
		$this->site( self::COPY )->check();
		$stamp = $this->options[ Settings::OPTION ]['copy_stamp'];

		$this->assertSame( Environment::hash( self::COPY ), $stamp['domain'] );
		$this->assertStringNotContainsString( 'staging', (string) json_encode( $stamp ), 'A hash, so a search-replace on the way back cannot rewrite it.' );
		$this->assertSame( array(), $this->options[ Settings::OPTION ]['live_values'] ?? array() );

		$this->options[ Settings::OPTION ]['copy_stamp']['at'] = 5;
		$this->site( self::COPY )->check();
		$this->assertSame( 5, $this->options[ Settings::OPTION ]['copy_stamp']['at'], 'Stamped once per copy.' );
	}

	public function test_the_live_site_notes_its_own_values_and_stays_quiet(): void {
		Actions\expectDone( 'axle_staging_guard_staging_values_found' )->never();

		$live = $this->site( self::LIVE );
		$live->check();

		$noted = $live->live_values();
		$this->assertSame( '1', $noted['blog_public'] );
		$this->assertFalse( $noted['gate_enabled'] );
		$this->assertSame( 'live', $noted['adapters']['stripe-for-woocommerce']['mode'] );
		$this->assertSame( 'no', $noted['adapters']['stripe-for-woocommerce']['changes'][0]['value'] );
		$this->assertArrayNotHasKey( 'secret_key', $noted['adapters']['stripe-for-woocommerce']['changes'][0], 'Only the switch is noted, never a key.' );
		$this->assertSame( array(), $live->findings() );
	}

	public function test_the_first_request_after_a_push_names_everything_that_came_from_the_copy(): void {
		$this->push_a_busy_copy_to_live();

		Actions\expectDone( 'axle_staging_guard_staging_values_found' )->once()->with(
			\Mockery::on(
				static function ( $found ): bool {
					return array( 'stripe-for-woocommerce', 'wp-mail-smtp', PushCheck::SEARCH, PushCheck::GATE, PushCheck::HELD ) === array_keys( $found );
				}
			)
		);

		$live = $this->site( self::LIVE );
		$live->check();
		$live->check();

		$found = $live->findings();
		$this->assertSame( 'test', $found['stripe-for-woocommerce']['kind'] );
		$this->assertSame( 'mail', $found['wp-mail-smtp']['kind'], 'Turned on by hand on the copy, not by the recipe, and still caught.' );
		$this->assertTrue( $found['wp-mail-smtp']['restorable'] );
		$this->assertStringContainsString( 'weekly_newsletter_export', $found[ PushCheck::HELD ]['now'] );
		$this->assertGreaterThan( 0, $live->found_at() );
		$this->assertSame( '0', $this->options['blog_public'], 'Nothing changes until a person asks.' );
	}

	public function test_one_click_puts_every_live_value_back_and_undo_brings_the_copy_s_back(): void {
		$this->push_a_busy_copy_to_live();
		$live = $this->site( self::LIVE );
		$live->check();

		Actions\expectDone( 'axle_staging_guard_live_values_restored' )->once();
		$result = $live->restore();

		$this->assertEqualsCanonicalizing( array( 'stripe-for-woocommerce', 'wp-mail-smtp', PushCheck::SEARCH, PushCheck::GATE, PushCheck::HELD ), $result['restored'] );
		$this->assertSame( array(), $result['left'] );
		$this->assertSame( 'no', $this->options[ self::STRIPE ]['testmode'] );
		$this->assertSame( 'sk_live_keep_me', $this->options[ self::STRIPE ]['secret_key'] );
		$this->assertArrayNotHasKey( 'do_not_send', $this->options['wp_mail_smtp']['general'] );
		$this->assertSame( '1', $this->options['blog_public'] );
		$this->assertFalse( $this->options[ Settings::OPTION ]['gate_enabled'] );
		$this->assertSame( array(), $this->options[ Settings::OPTION ]['cron_held'] );
		$this->assertNull( $live->stamp_found(), 'Nothing is left, so the push is done.' );
		$this->assertSame( array(), $live->findings() );

		$this->assertTrue( $live->undo() );
		$this->assertSame( 'yes', $this->options[ self::STRIPE ]['testmode'] );
		$this->assertTrue( $this->options['wp_mail_smtp']['general']['do_not_send'] );
		$this->assertSame( '0', $this->options['blog_public'] );
		$this->assertTrue( $this->options[ Settings::OPTION ]['gate_enabled'] );
		$this->assertSame( array( 'weekly_newsletter_export' ), $this->options[ Settings::OPTION ]['cron_held'] );
		$this->assertCount( 5, $live->findings(), 'Named again.' );
	}

	public function test_writing_the_copy_s_values_back_never_becomes_live_s_note(): void {
		$this->push_a_busy_copy_to_live();
		$live = $this->site( self::LIVE );
		$live->check();
		$live->restore();

		// As in WordPress: every option write tells the live site to note its values again.
		Functions\when( 'did_action' )->justReturn( 1 );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( $live ) {
				$this->options[ $name ] = $value;
				$live->option_changed( $name );
				return true;
			}
		);

		$this->assertTrue( $live->undo() );
		$this->assertSame( '1', $live->live_values()['blog_public'], 'The note keeps the live site\'s own value.' );
		$this->assertCount( 5, $live->findings() );
	}

	public function test_undo_ends_after_its_window(): void {
		$this->push_a_busy_copy_to_live();
		$live = $this->site( self::LIVE );
		$live->restore();

		$this->options[ Settings::OPTION ]['push_undo']['at']            = time() - 11 * MINUTE_IN_SECONDS;
		$this->options[ Settings::OPTION ]['test_mode']['restored']['at'] = time() - 11 * MINUTE_IN_SECONDS;

		$this->assertInstanceOf( \WP_Error::class, $live->undo() );
		$this->assertSame( '1', $this->options['blog_public'] );
	}

	public function test_a_switch_live_had_on_itself_is_not_named(): void {
		// A shop still in test mode before launch: live was in test mode when the copy was made.
		$this->options[ self::STRIPE ]['testmode'] = 'yes';
		$this->options['blog_public']              = '0';
		$this->site( self::LIVE )->check();
		$this->site( self::COPY )->check();

		$this->assertSame( array(), $this->site( self::LIVE )->findings() );
	}

	public function test_without_a_note_from_live_a_switch_is_named_but_not_guessed(): void {
		// The copy ran before this version noted anything on live.
		$this->site( self::COPY )->check();
		$this->options['blog_public']              = '0';
		$this->options[ self::STRIPE ]['testmode'] = 'yes';

		$live  = $this->site( self::LIVE );
		$found = $live->findings();
		$this->assertFalse( $found[ PushCheck::SEARCH ]['restorable'] );
		$this->assertFalse( $found['stripe-for-woocommerce']['restorable'] );
		$this->assertArrayNotHasKey( PushCheck::GATE, $found, 'With nothing to compare to, the gate and held list are not named.' );

		$result = $live->restore();
		$this->assertEqualsCanonicalizing( array( 'stripe-for-woocommerce', PushCheck::SEARCH ), $result['left'] );
		$this->assertSame( '0', $this->options['blog_public'] );
		$this->assertNotNull( $live->stamp_found(), 'Still named until someone changes it.' );
	}

	public function test_keeping_the_values_ends_the_warning_and_notes_them_as_live_s_own(): void {
		$this->push_a_busy_copy_to_live();
		$live = $this->site( self::LIVE );

		$this->recipe( self::LIVE )->keep_leftovers();
		$live->keep();

		$this->assertSame( array(), $live->findings() );
		$this->assertSame( '0', $live->live_values()['blog_public'] );
		$this->assertSame( '0', $this->options['blog_public'], 'Kept as it is.' );
	}

	public function test_a_value_someone_fixed_by_hand_drops_off_and_the_push_ends_when_nothing_is_left(): void {
		$this->push_a_busy_copy_to_live();
		$live = $this->site( self::LIVE );
		$live->check();

		$this->options['blog_public'] = '1';
		$this->assertArrayNotHasKey( PushCheck::SEARCH, $live->findings() );

		$live->restore();
		$this->assertSame( '1', $this->options['blog_public'] );

		$this->push_a_busy_copy_to_live();
		$this->options['blog_public']                               = '1';
		$this->options[ self::STRIPE ]['testmode']                  = 'no';
		$this->options['wp_mail_smtp']                              = array( 'mail' => array( 'mailer' => 'smtp' ) );
		$this->options[ Settings::OPTION ]['gate_enabled']          = false;
		$this->options[ Settings::OPTION ]['cron_held']             = array();
		$this->site( self::LIVE )->recheck();
		$this->assertNull( $this->site( self::LIVE )->stamp_found() );
	}

	public function test_setting_the_lock_on_this_domain_drops_a_copy_s_stamp(): void {
		$this->site( self::COPY )->check();
		$live = $this->site( self::LIVE );
		$live->register();

		$this->assertSame( 10, has_action( 'axle_staging_guard_production_locked', array( $live, 'keep' ) ) );
		$live->keep();
		$this->assertNull( $live->stamp_found() );
	}

	public function test_nothing_is_named_or_put_back_on_a_copy(): void {
		$this->push_a_busy_copy_to_live();
		$copy = $this->site( self::COPY );

		$this->assertSame( array(), $copy->findings() );
		$this->assertSame( array(), $copy->restore()['restored'] );
		$this->assertSame( '0', $this->options['blog_public'] );
	}
}

