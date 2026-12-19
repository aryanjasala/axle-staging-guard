<?php
/**
 * Tests for test-mode values a copy wrote that reached the live site, for example when staging was pushed to live.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Recipe;
use AryanX\Axle\StagingGuard\Tests\Unit\Fixtures\PayPalPayments;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class LiveValuesTest extends TestCase {

	private const STRIPE = 'woocommerce_stripe_settings';

	private const LIVE = 'live.example.test';

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	/**
	 * A recipe for the site at an address. The production lock is on live.example.test.
	 *
	 * @param string $host This copy's address.
	 * @return Recipe
	 */
	private function site( string $host ): Recipe {
		Functions\when( 'home_url' )->justReturn( 'https://' . $host );
		$settings = new Settings();

		return new Recipe( $settings, new Environment( $settings ) );
	}

	/**
	 * Live ticks Stripe and WP Mail SMTP, a copy switches both, and the copy's database is pushed back to live.
	 */
	private function push_a_switched_copy_to_live(): void {
		$this->options[ Settings::OPTION ] = array( 'production_hash' => Environment::hash( self::LIVE ) );
		$this->options[ self::STRIPE ]     = array(
			'enabled'    => 'yes',
			'testmode'   => 'no',
			'secret_key' => 'sk_live_keep_me',
		);
		$this->options['wp_mail_smtp']     = array( 'mail' => array( 'mailer' => 'smtp' ) );

		$this->site( self::LIVE )->save( array( 'stripe-for-woocommerce', 'wp-mail-smtp' ) );
		$this->site( 'staging.example.test' )->apply_pending();

		$this->assertSame( 'yes', $this->options[ self::STRIPE ]['testmode'] );
		$this->assertTrue( $this->options['wp_mail_smtp']['general']['do_not_send'] );
	}

	public function test_test_mode_values_from_a_copy_are_found_on_the_live_site(): void {
		$this->push_a_switched_copy_to_live();
		$live = $this->site( self::LIVE );

		$this->assertSame( array( 'stripe-for-woocommerce', 'wp-mail-smtp' ), array_keys( $live->leftovers() ) );
		$this->assertSame( 'Stripe for WooCommerce', $live->leftovers()['stripe-for-woocommerce']['label'] );

		$modes = array_column( $live->items(), 'mode', 'id' );
		$this->assertSame( 'test', $modes['stripe-for-woocommerce'], 'The item list tells the truth; the screen colours it as a warning on live.' );
	}

	public function test_one_click_puts_the_live_values_back_and_keeps_every_other_setting(): void {
		$this->push_a_switched_copy_to_live();
		$live = $this->site( self::LIVE );

		Actions\expectDone( 'axle_staging_guard_live_values_restored' )->once();
		$result = $live->restore_live();

		$this->assertSame( array( 'stripe-for-woocommerce', 'wp-mail-smtp' ), $result['restored'] );
		$this->assertSame( array(), $result['failed'] );
		$this->assertSame( 'no', $this->options[ self::STRIPE ]['testmode'] );
		$this->assertSame( 'sk_live_keep_me', $this->options[ self::STRIPE ]['secret_key'] );
		$this->assertArrayNotHasKey( 'do_not_send', $this->options['wp_mail_smtp']['general'], 'A value that did not exist before the copy is removed again.' );
		$this->assertSame( 'smtp', $this->options['wp_mail_smtp']['mail']['mailer'] );
		$this->assertSame( array(), $live->leftovers() );
	}

	public function test_undo_puts_the_test_values_back_for_ten_minutes(): void {
		$this->push_a_switched_copy_to_live();
		$live = $this->site( self::LIVE );
		$live->restore_live();

		$this->assertTrue( $live->undo_restore() );
		$this->assertSame( 'yes', $this->options[ self::STRIPE ]['testmode'] );
		$this->assertTrue( $this->options['wp_mail_smtp']['general']['do_not_send'] );
		$this->assertSame( array( 'stripe-for-woocommerce', 'wp-mail-smtp' ), array_keys( $live->leftovers() ), 'Flagged again.' );
		$this->assertSame( 'axle_staging_guard_test_mode_nothing_to_undo', $live->undo_restore()->get_error_code() );

		$live->restore_live();
		$state                                          = $this->options[ Settings::OPTION ]['test_mode'];
		$state['restored']['at']                        = time() - 11 * MINUTE_IN_SECONDS;
		$this->options[ Settings::OPTION ]['test_mode'] = $state;
		$this->assertSame( 'axle_staging_guard_test_mode_nothing_to_undo', $live->undo_restore()->get_error_code(), 'An old Undo link cannot put test mode back on live.' );
		$this->assertSame( 'no', $this->options[ self::STRIPE ]['testmode'] );
	}

	public function test_the_undo_window_has_a_filter(): void {
		$this->push_a_switched_copy_to_live();
		$live = $this->site( self::LIVE );
		$live->restore_live();

		$state                                          = $this->options[ Settings::OPTION ]['test_mode'];
		$state['restored']['at']                        = time() - 2 * MINUTE_IN_SECONDS;
		$this->options[ Settings::OPTION ]['test_mode'] = $state;
		Filters\expectApplied( 'axle_staging_guard_live_values_undo_seconds' )->andReturn( MINUTE_IN_SECONDS );

		$this->assertSame( 'axle_staging_guard_test_mode_nothing_to_undo', $live->undo_restore()->get_error_code() );
	}

	public function test_a_value_changed_by_hand_since_is_not_flagged_or_touched(): void {
		$this->push_a_switched_copy_to_live();
		$this->options[ self::STRIPE ]['testmode'] = 'no';

		$live = $this->site( self::LIVE );
		$this->assertSame( array( 'wp-mail-smtp' ), array_keys( $live->leftovers() ) );
		$live->restore_live();
		$this->assertSame( 'no', $this->options[ self::STRIPE ]['testmode'] );
	}

	public function test_the_next_copy_switches_again_after_live_was_put_back(): void {
		$this->push_a_switched_copy_to_live();
		$this->site( self::LIVE )->restore_live();

		// Live is pulled to the same staging address again.
		$this->assertSame( array( 'stripe-for-woocommerce', 'wp-mail-smtp' ), $this->site( 'staging.example.test' )->apply_pending() );
		$this->assertSame( 'yes', $this->options[ self::STRIPE ]['testmode'] );
	}

	public function test_a_person_who_does_not_manage_the_gateway_neither_sees_nor_restores_it(): void {
		$this->push_a_switched_copy_to_live();
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'manage_woocommerce' !== $cap );
		$live = $this->site( self::LIVE );

		$this->assertSame( array( 'wp-mail-smtp' ), array_keys( $live->leftovers() ) );
		$this->assertSame( array( 'stripe-for-woocommerce', 'wp-mail-smtp' ), array_keys( $live->leftovers( false ) ), 'Site Health still counts it.' );
		$live->restore_live();
		$this->assertSame( 'yes', $this->options[ self::STRIPE ]['testmode'], 'Left for someone who manages WooCommerce.' );
	}

	public function test_nothing_is_flagged_or_put_back_on_a_copy(): void {
		$this->push_a_switched_copy_to_live();
		$copy = $this->site( 'staging.example.test' );

		$this->assertSame( array(), $copy->leftovers() );
		$this->assertSame(
			array(
				'restored' => array(),
				'failed'   => array(),
			),
			$copy->restore_live()
		);
		$this->assertSame( 'yes', $this->options[ self::STRIPE ]['testmode'] );
	}

	public function test_a_paypal_value_that_4x_does_not_read_is_not_flagged(): void {
		// 2.2.0 on a copy wrote sandbox_on into the option 4.x only migrates; the copy was then pushed to live.
		$this->options                     = PayPalPayments::upgraded_site();
		$this->options[ Settings::OPTION ] = array(
			'production_hash' => Environment::hash( self::LIVE ),
			'test_mode'       => array(
				'items'   => array( 'paypal-payments' ),
				'applied' => array(
					'copy'  => 'abc',
					'at'    => time(),
					'seen'  => true,
					'items' => array(
						'paypal-payments' => array(
							'state'   => 'applied',
							'changes' => array(
								array(
									'option' => PayPalPayments::LEGACY,
									'path'   => array( 'sandbox_on' ),
									'had'    => true,
									'old'    => false,
									'new'    => true,
								),
							),
						),
					),
				),
			),
		);
		$this->options[ PayPalPayments::LEGACY ]['sandbox_on'] = true;

		$this->assertSame( array(), $this->site( self::LIVE )->leftovers(), 'PayPal still takes live payments, so there is nothing to warn about.' );
	}
}
