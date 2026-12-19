<?php
/**
 * Tests for PayPal Payments on a copy: 4.x keeps one PayPal connection, 3.x under its old screen had a sandbox switch.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Adapters;
use AryanX\Axle\StagingGuard\TestMode\Recipe;
use AryanX\Axle\StagingGuard\Tests\Unit\Fixtures\PayPalPayments;
use Brain\Monkey\Functions;

final class PayPalTestModeTest extends TestCase {

	private const ID = 'paypal-payments';

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'home_url' )->justReturn( 'https://staging.example.test' );
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ) );
		Functions\when( 'current_user_can' )->justReturn( true );
	}

	/**
	 * A recipe on a copy: the lock was set on live.example.test, this is staging.example.test.
	 *
	 * @param array<string, mixed> $options PayPal Payments options on this site.
	 * @return Recipe
	 */
	private function copy_with( array $options ): Recipe {
		$this->options                     = $options;
		$this->options[ Settings::OPTION ] = array( 'production_hash' => Environment::hash( 'live.example.test' ) );
		$settings                          = new Settings();
		$recipe                            = new Recipe( $settings, new Environment( $settings ) );
		$recipe->save( array( self::ID ) );

		return $recipe;
	}

	private function item( Recipe $recipe ): array {
		foreach ( $recipe->items() as $item ) {
			if ( self::ID === $item['id'] ) {
				return $item;
			}
		}

		$this->fail( 'PayPal Payments is not listed.' );
	}

	public function test_on_4x_with_the_live_account_a_copy_never_reports_test_mode(): void {
		$recipe = $this->copy_with( PayPalPayments::upgraded_site() );

		$this->assertSame( array( self::ID ), $recipe->ticked(), 'A 4.x site upgraded from 3.x can tick PayPal Payments.' );
		$this->assertSame( array(), $recipe->apply_pending(), 'Nothing was switched to test mode.' );

		$item = $this->item( $recipe );
		$this->assertSame( 'held', $item['state'], 'The copy says PayPal is held off, not "Switched to test mode".' );
		$this->assertSame( 'off', $item['mode'], 'Never "In test mode": the live account is still the connected one.' );
		$this->assertFalse( $this->options[ PayPalPayments::LEGACY ]['sandbox_on'], 'The 3.x option that 4.x only migrates is not touched.' );
		$this->assertSame( PayPalPayments::connection(), $this->options[ PayPalPayments::CONNECTION ], 'The connection and its keys are not touched.' );
		$this->assertSame( array(), $recipe->live_items(), 'Site Health does not ask to switch a plugin that is held off.' );
	}

	public function test_4x_set_up_fresh_can_be_ticked_and_is_held(): void {
		$recipe = $this->copy_with( array( PayPalPayments::CONNECTION => PayPalPayments::connection() ) );

		$this->assertSame( array( self::ID ), $recipe->ticked(), 'A site that started on 4.x is not "Not set up here".' );
		$recipe->apply_pending();
		$this->assertSame( 'held', $recipe->applied()[ self::ID ]['state'] );
		$this->assertArrayNotHasKey( PayPalPayments::LEGACY, $this->options, 'No 3.x option is created.' );
	}

	public function test_a_held_paypal_is_off_the_checkout_and_cannot_reach_the_live_api(): void {
		$recipe = $this->copy_with( PayPalPayments::upgraded_site() );
		$recipe->apply_pending();
		$recipe->start_holds();

		$gateways = $recipe->hold_gateways(
			array(
				'ppcp-gateway'             => 'PayPal',
				'ppcp-credit-card-gateway' => 'Cards',
				'ppcp-googlepay'           => 'Google Pay',
				'stripe'                   => 'Stripe',
			)
		);
		$this->assertSame( array( 'stripe' ), array_keys( $gateways ), 'Every PayPal Payments gateway leaves the checkout, others stay.' );

		$allow = array(
			'action' => 'allow',
			'reason' => 'mode_allow',
		);
		$live  = $recipe->hold_request( $allow + array( 'host' => 'api-m.paypal.com' ), 'https://api-m.paypal.com/v2/checkout/orders' );
		$this->assertSame( 'block', $live['action'], 'Renewals and refunds from the copy cannot reach the live account.' );
		$this->assertSame( 'test_mode_hold', $live['reason'] );
		$this->assertSame( 'block', $recipe->hold_request( $allow + array( 'host' => 'api.paypal.com' ), 'https://api.paypal.com/v1/oauth2/token' )['action'] );

		$sandbox = $recipe->hold_request( $allow + array( 'host' => 'api-m.sandbox.paypal.com' ), 'https://api-m.sandbox.paypal.com/v1/oauth2/token' );
		$this->assertSame( 'allow', $sandbox['action'], 'The sandbox stays reachable, so a sandbox account can be connected on the copy.' );
	}

	public function test_connecting_a_sandbox_account_on_the_copy_ends_the_hold(): void {
		$recipe = $this->copy_with( PayPalPayments::upgraded_site() );
		$recipe->apply_pending();
		$this->assertArrayHasKey( self::ID, $recipe->held() );

		// PayPal Payments' own onboarding saves the sandbox account it connected.
		$this->options[ PayPalPayments::CONNECTION ] = PayPalPayments::connection( true );

		$this->assertSame( array(), $recipe->held() );
		$this->assertSame( 'test', $this->item( $recipe )['mode'] );
	}

	public function test_a_sandbox_account_counts_as_test_mode_and_nothing_is_held(): void {
		$recipe = $this->copy_with( PayPalPayments::upgraded_site( true ) );
		$recipe->apply_pending();

		$this->assertSame( 'skipped', $recipe->applied()[ self::ID ]['state'], 'Was already in test mode.' );
		$this->assertSame( 'test', $this->item( $recipe )['mode'] );
		$this->assertSame( array(), $recipe->held() );
	}

	public function test_undo_puts_paypal_back_on_the_copy(): void {
		$recipe = $this->copy_with( PayPalPayments::upgraded_site() );
		$recipe->apply_pending();

		$this->assertTrue( $recipe->undo( self::ID ) );
		$this->assertSame( array(), $recipe->held(), 'The person chose to have PayPal on this copy.' );
		$this->assertSame( 'undone', $recipe->applied()[ self::ID ]['state'] );
		$this->assertSame( 'live', $this->item( $recipe )['mode'] );
	}

	public function test_3x_on_its_old_settings_screen_switches_sandbox_on_and_reads_it_back(): void {
		$recipe = $this->copy_with( array( PayPalPayments::LEGACY => PayPalPayments::legacy() ) );

		$this->assertSame( array( self::ID ), $recipe->apply_pending() );
		$this->assertTrue( $this->options[ PayPalPayments::LEGACY ]['sandbox_on'] );
		$this->assertSame( 'live-client-id-keep-me', $this->options[ PayPalPayments::LEGACY ]['client_id'], 'Keys are never touched.' );
		$this->assertSame( 'applied', $recipe->applied()[ self::ID ]['state'] );
		$this->assertSame( 'test', $this->item( $recipe )['mode'] );
		$this->assertSame( array(), $recipe->held() );
	}

	public function test_installed_but_never_connected_is_not_set_up(): void {
		$this->options[ PayPalPayments::CONNECTION ] = PayPalPayments::not_connected();

		$adapter = Adapters::get( self::ID );
		$this->assertNotNull( $adapter );
		$this->assertSame( 'missing', Adapters::mode( $adapter ), 'No account is connected, so PayPal cannot take a payment here.' );
	}

	public function test_the_note_says_what_happens_on_4x(): void {
		$this->options[ PayPalPayments::CONNECTION ] = PayPalPayments::connection();
		$this->assertStringContainsString( 'sandbox account', Adapters::get( self::ID )['note'] );

		$this->options = array( PayPalPayments::LEGACY => PayPalPayments::legacy() );
		$this->assertSame( 'Turns on sandbox mode.', Adapters::get( self::ID )['note'] );
	}
}
