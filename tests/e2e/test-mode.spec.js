const { test, expect, wp, wpEval } = require( './utils' );
require( './profile-off' );

const PAGE = '/wp-admin/tools.php?page=axle-staging-guard';
const OPTION = 'axle_staging_guard_settings';
const STRIPE = 'woocommerce_stripe_settings';

const PAYPAL = 'woocommerce-ppcp-data-common';
const PAYPAL_LEGACY = 'woocommerce-ppcp-settings';

const reset = () => {
	wpEval( `delete_option( '${ OPTION }' ); delete_option( 'woocommerce_woocommerce_payments_settings' ); delete_option( 'wp_mail_smtp' ); delete_option( '${ PAYPAL }' ); delete_option( '${ PAYPAL_LEGACY }' ); update_option( '${ STRIPE }', array( 'enabled' => 'yes', 'testmode' => 'no', 'secret_key' => 'sk_live_keep_me', 'test_secret_key' => 'sk_test_x' ), false );` );
	// Administrators have no WooCommerce capability on a site without WooCommerce.
	wpEval( `get_role( 'administrator' )->add_cap( 'manage_woocommerce' );` );
};
// The live database copied to another domain, keeping the saved tick list.
const copy = () => wpEval( `$s = (array) get_option( '${ OPTION }', array() ); $s['production_hash'] = AryanX\\Axle\\StagingGuard\\Environment::hash( 'live.example.com' ); update_option( '${ OPTION }', $s, false );` );
const live = () => wpEval( `$s = (array) get_option( '${ OPTION }', array() ); $s['production_hash'] = AryanX\\Axle\\StagingGuard\\Environment::hash( wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . wp_parse_url( home_url(), PHP_URL_PORT ) ); update_option( '${ OPTION }', $s, false );` );
const mode = () => wpEval( `echo get_option( '${ STRIPE }' )['testmode'];` );
// PayPal Payments 4.x upgraded from 3.x: the live account in its connection, and the 3.x settings it only migrates.
const paypal4 = () =>
	wpEval(
		`update_option( '${ PAYPAL }', array( 'use_sandbox' => false, 'use_manual_connection' => false, 'is_send_only_country' => false, 'merchant_connected' => true, 'sandbox_merchant' => false, 'merchant_id' => 'LIVEMERCHANT123', 'merchant_email' => 'shop@example.com', 'merchant_country' => 'US', 'client_id' => 'live-client-id', 'client_secret' => 'live-secret', 'seller_type' => 'business', 'wc_installation_path' => 'direct' ) ); update_option( '${ PAYPAL_LEGACY }', array( 'sandbox_on' => false, 'client_id' => 'live-client-id', 'merchant_id' => 'LIVEMERCHANT123' ) );`
	);

test.describe( 'Test mode on every copy', () => {
	test.beforeEach( reset );
	test.afterAll( () => {
		wpEval( `delete_option( '${ OPTION }' ); delete_option( '${ STRIPE }' ); delete_option( 'wp_mail_smtp' ); delete_option( '${ PAYPAL }' ); delete_option( '${ PAYPAL_LEGACY }' ); get_role( 'administrator' )->remove_cap( 'manage_woocommerce' );` );
	} );

	test( 'PayPal Payments 4 with the live account: a copy holds PayPal off and never shows test mode', async ( { page } ) => {
		paypal4();
		live();
		await page.goto( PAGE );
		const card = page.locator( '#axle-sg-test-mode' );
		await expect( card ).toContainText( 'sandbox account' );
		await card.getByLabel( 'PayPal Payments' ).check();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved' );

		copy();
		await page.goto( PAGE );
		const results = page.locator( '.axle-sg-test-results' );
		await expect( results ).toContainText( 'Off on this copy' );
		await expect( results ).toContainText( 'connect a sandbox account' );
		await expect( results ).not.toContainText( 'Switched to test mode' );
		const badge = card.locator( 'li', { hasText: 'PayPal Payments' } ).locator( '.axle-badge' );
		await expect( badge ).toHaveText( 'Off on this copy' );
		await expect( page.locator( '.axle-sg-test-mode-notice' ) ).toContainText( 'off on this copy' );

		// Nothing is written: not the connection, not the 3.x option 4.x only migrates.
		expect( wpEval( `echo wp_json_encode( array( get_option( '${ PAYPAL }' )['sandbox_merchant'], get_option( '${ PAYPAL_LEGACY }' )['sandbox_on'] ) );` ) ).toBe( '[false,false]' );
		// PayPal's gateways leave the checkout, and its live API cannot be reached, so renewals and refunds stay off the live account.
		expect( wpEval( `echo implode( ',', array_keys( apply_filters( 'woocommerce_available_payment_gateways', array( 'ppcp-gateway' => 1, 'ppcp-credit-card-gateway' => 1, 'cod' => 1 ) ) ) );` ) ).toBe( 'cod' );
		expect( wpEval( `$r = wp_remote_get( 'https://api-m.paypal.com/v1/oauth2/token' ); echo is_wp_error( $r ) ? $r->get_error_code() : 'sent';` ) ).toBe( 'axle_staging_guard_http_blocked' );

		// Site Health does not ask to switch PayPal: it is kept off this copy. Stripe, live and not ticked, is still listed.
		await page.goto( '/wp-admin/site-health.php' );
		await page.getByRole( 'button', { name: /Live payment or mail settings are still on this copy/ } ).click();
		await expect( page.getByText( 'These plugins are not in test mode on this copy: Stripe for WooCommerce.' ) ).toBeVisible();

		// Undo lets PayPal back on this copy.
		await page.goto( PAGE );
		await results.getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Undone' );
		expect( wpEval( `echo implode( ',', array_keys( apply_filters( 'woocommerce_available_payment_gateways', array( 'ppcp-gateway' => 1, 'cod' => 1 ) ) ) );` ) ).toBe( 'ppcp-gateway,cod' );
	} );

	test( 'test values a copy pushed back to live are flagged on the screen and in Site Health, and one click puts live back, with Undo', async ( { page } ) => {
		live();
		wpEval( `update_option( 'wp_mail_smtp', array( 'mail' => array( 'mailer' => 'smtp' ) ), false );` );
		wp( 'axle-staging-guard', 'test-mode', 'tick', 'stripe-for-woocommerce', 'wp-mail-smtp' );
		// The copy's first request switches both; then its database is pushed to live.
		copy();
		expect( mode() ).toBe( 'yes' );
		live();

		// Never across wp-admin: only on the plugin's own screen and in Site Health.
		await page.goto( '/wp-admin/index.php' );
		await expect( page.getByText( 'Settings from a staging copy are on the live site' ) ).toHaveCount( 0 );

		await page.goto( PAGE );
		const warning = page.locator( '.axle-sg-live-values' );
		await expect( warning ).toContainText( 'Stripe for WooCommerce' );
		await expect( warning ).toContainText( 'WP Mail SMTP' );
		// The Guards tab never shows test mode in green on the live site.
		const badge = page.locator( '#axle-sg-test-mode li', { hasText: 'Stripe for WooCommerce' } ).locator( '.axle-badge' );
		await expect( badge ).toHaveText( 'Test mode on the live site' );
		await expect( badge ).toHaveClass( /axle-badge--warning/ );

		await page.goto( '/wp-admin/site-health.php' );
		await expect( page.getByRole( 'button', { name: /Settings from a staging copy are on the live site/ } ) ).toBeVisible();

		await page.goto( PAGE );
		await warning.getByRole( 'button', { name: 'Put the live values back' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The live values are back' );
		expect( mode() ).toBe( 'no' );
		expect( wpEval( `$o = get_option( 'wp_mail_smtp' ); echo isset( $o['general']['do_not_send'] ) ? 'set' : $o['mail']['mailer'];` ) ).toBe( 'smtp' );
		await expect( page.locator( '.axle-sg-live-values' ) ).toHaveCount( 0 );

		await page.locator( '.notice-success' ).getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Undone' );
		expect( mode() ).toBe( 'yes' );
		await expect( page.locator( '.axle-sg-live-values' ) ).toContainText( 'Stripe for WooCommerce' );

		// Hosts that push from the command line can do the same.
		expect( wp( 'axle-staging-guard', 'test-mode', 'restore-live' ) ).toContain( 'Live values are back: stripe-for-woocommerce, wp-mail-smtp' );
		expect( mode() ).toBe( 'no' );
		await page.goto( '/wp-admin/site-health.php' );
		await expect( page.getByText( 'No settings from a staging copy on the live site' ) ).toHaveCount( 1 );

		copy();
		expect( () => wp( 'axle-staging-guard', 'test-mode', 'restore-live' ) ).toThrow( /not the live site/ );
	} );

	test( 'ticked on live does nothing there, then a copy switches once, keeps the keys, and each item can be undone', async ( { page } ) => {
		live();
		await page.goto( PAGE );
		const card = page.locator( '#axle-sg-test-mode' );
		await expect( card ).toContainText( 'Stripe for WooCommerce' );
		await expect( card.locator( '.axle-badge' ).first() ).toHaveText( 'Live' );
		await card.getByLabel( 'Stripe for WooCommerce' ).check();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved' );
		await expect( card.getByLabel( 'Stripe for WooCommerce' ) ).toBeChecked();

		// On the live site nothing changes, however many requests come.
		await page.goto( '/wp-admin/' );
		expect( mode() ).toBe( 'no' );
		await expect( page.locator( '.axle-sg-test-results' ) ).toHaveCount( 0 );

		// The database lands on a copy: the first request switches it.
		copy();
		await page.goto( '/wp-admin/index.php' );
		expect( mode() ).toBe( 'yes' );
		expect( wpEval( `echo get_option( '${ STRIPE }' )['secret_key'];` ) ).toBe( 'sk_live_keep_me' );
		// The notice is on the plugin's own screen only, never across wp-admin.
		await expect( page.locator( '.axle-sg-notice' ).filter( { hasText: 'switched to test mode' } ) ).toHaveCount( 0 );
		await page.goto( PAGE );
		const notice = page.locator( '.axle-sg-notice' ).filter( { hasText: 'switched to test mode' } );
		await expect( notice ).toContainText( 'Stripe for WooCommerce' );
		await expect( notice ).toHaveClass( /is-dismissible/ );

		// Switched once: a person who sets it live again on this copy is not overruled by the next request.
		wpEval( `$o = get_option( '${ STRIPE }' ); $o['testmode'] = 'no'; update_option( '${ STRIPE }', $o );` );
		await page.goto( '/wp-admin/index.php' );
		expect( mode() ).toBe( 'no' );
		wpEval( `$o = get_option( '${ STRIPE }' ); $o['testmode'] = 'yes'; update_option( '${ STRIPE }', $o );` );

		// The Guards tab keeps the table, and Undo is a row action that restores the old value.
		await page.goto( PAGE );
		const results = page.locator( '.axle-sg-test-results' );
		await expect( results ).toContainText( 'Switched to test mode' );
		await results.getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Undone' );
		expect( mode() ).toBe( 'no' );
		await page.goto( '/wp-admin/index.php' );
		expect( mode() ).toBe( 'no' );
		await page.goto( PAGE );
		await expect( page.locator( '.axle-sg-test-results' ) ).toContainText( 'Undone: back to what it was' );
	} );

	test( '"Got it" hides the notice for good', async ( { page } ) => {
		live();
		wpEval( `$s = (array) get_option( '${ OPTION }', array() ); $s['test_mode'] = array( 'items' => array( 'stripe-for-woocommerce' ) ); update_option( '${ OPTION }', $s, false );` );
		copy();
		await page.goto( PAGE );
		const notice = page.locator( '.axle-sg-notice' ).filter( { hasText: 'switched to test mode' } );
		await expect( notice ).toBeVisible();
		await notice.getByRole( 'link', { name: 'Got it' } ).click();
		await page.goto( PAGE );
		await expect( page.locator( '.axle-sg-notice' ).filter( { hasText: 'switched to test mode' } ) ).toHaveCount( 0 );
		expect( mode() ).toBe( 'yes' );
	} );

	test( 'a person without the plugin\'s own capability does not see the item', async ( { page } ) => {
		live();
		wpEval( `get_role( 'administrator' )->remove_cap( 'manage_woocommerce' );` );
		await page.goto( PAGE );
		await expect( page.locator( '#axle-sg-test-mode' ).getByLabel( 'Stripe for WooCommerce' ) ).toHaveCount( 0 );
		await expect( page.locator( '#axle-sg-test-mode' ) ).toContainText( 'No supported plugin is set up' );
	} );

	test( 'Site Health lists live settings that remain on a copy', async ( { page } ) => {
		copy();
		await page.goto( '/wp-admin/site-health.php' );
		await page.getByRole( 'button', { name: /Live payment or mail settings are still on this copy/ } ).click();
		await expect( page.getByText( 'These plugins are not in test mode on this copy: Stripe for WooCommerce' ) ).toBeVisible();
	} );

	test( 'WP-CLI ticks on live, refuses to run there, and switches and undoes on a copy', () => {
		live();
		expect( wp( 'axle-staging-guard', 'test-mode', 'tick', 'stripe-for-woocommerce' ) ).toContain( 'Ticked: stripe-for-woocommerce' );
		expect( () => wp( 'axle-staging-guard', 'test-mode', 'run' ) ).toThrow( /live site/ );
		expect( mode() ).toBe( 'no' );
		expect( wp( 'axle-staging-guard', 'test-mode', 'list', '--format=json' ) ).toContain( '"ticked":"yes"' );

		copy();
		// The first request on the copy already switched it, so run has nothing left to do.
		expect( wp( 'axle-staging-guard', 'test-mode', 'run' ) ).toContain( 'Nothing to switch' );
		expect( mode() ).toBe( 'yes' );
		expect( wp( 'axle-staging-guard', 'test-mode', 'undo', 'stripe-for-woocommerce' ) ).toContain( 'back to what it was' );
		expect( mode() ).toBe( 'no' );
		expect( () => wp( 'axle-staging-guard', 'test-mode', 'tick', 'nonsense' ) ).toThrow( /Unknown item/ );
	} );

	test( 'abilities list the items, and cannot tick, switch or undo them', async ( { rest } ) => {
		test.skip( 'yes' !== wpEval( "echo function_exists( 'wp_register_ability' ) ? 'yes' : 'no';" ), 'The Abilities API needs WordPress 6.9.' );
		live();
		const run = ( name, method, input ) => rest( method, `/wp-abilities/v1/abilities/axle-staging-guard/${ name }/run`, input ? { input } : undefined );

		expect( ( await run( 'set-test-mode-recipe', 'POST', { items: [ 'stripe-for-woocommerce' ] } ) ).status ).toBeGreaterThanOrEqual( 400 );
		wp( 'axle-staging-guard', 'test-mode', 'tick', 'stripe-for-woocommerce' );

		const listed = await run( 'list-test-mode', 'GET' );
		expect( listed.status ).toBe( 200 );
		expect( listed.body.items.find( ( item ) => item.id === 'stripe-for-woocommerce' ) ).toMatchObject( { ticked: true, mode: 'live' } );
		expect( JSON.stringify( listed.body ) ).not.toContain( 'sk_live' );

		copy();
		expect( ( await run( 'apply-test-mode', 'POST' ) ).status ).toBeGreaterThanOrEqual( 400 );
		expect( ( await rest( 'DELETE', '/wp-abilities/v1/abilities/axle-staging-guard/undo-test-mode/run?input[id]=stripe-for-woocommerce' ) ).status ).toBeGreaterThanOrEqual( 400 );
		// The first request on the copy switched it, as ticked on the live site; nothing an agent did.
		expect( mode() ).toBe( 'yes' );
		const annotations = JSON.parse( wpEval( `echo wp_json_encode( wp_get_ability( 'axle-staging-guard/list-test-mode' )->get_meta()['annotations'] );` ) );
		expect( annotations.readonly ).toBe( true );
	} );
} );
