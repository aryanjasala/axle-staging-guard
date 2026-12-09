const { test, expect, wp, wpEval } = require( './utils' );

const PAGE = '/wp-admin/tools.php?page=axle-staging-guard';
const OPTION = 'axle_staging_guard_settings';
const STRIPE = 'woocommerce_stripe_settings';

const reset = () => {
	wpEval( `delete_option( '${ OPTION }' ); delete_option( 'woocommerce_woocommerce_payments_settings' ); delete_option( 'wp_mail_smtp' ); update_option( '${ STRIPE }', array( 'enabled' => 'yes', 'testmode' => 'no', 'secret_key' => 'sk_live_keep_me', 'test_secret_key' => 'sk_test_x' ), false );` );
	// Administrators have no WooCommerce capability on a site without WooCommerce.
	wpEval( `get_role( 'administrator' )->add_cap( 'manage_woocommerce' );` );
};
// The live database copied to another domain, keeping the saved tick list.
const copy = () => wpEval( `$s = (array) get_option( '${ OPTION }', array() ); $s['production_hash'] = AryanX\\Axle\\StagingGuard\\Environment::hash( 'live.example.com' ); update_option( '${ OPTION }', $s, false );` );
const live = () => wpEval( `$s = (array) get_option( '${ OPTION }', array() ); $s['production_hash'] = AryanX\\Axle\\StagingGuard\\Environment::hash( wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . wp_parse_url( home_url(), PHP_URL_PORT ) ); update_option( '${ OPTION }', $s, false );` );
const mode = () => wpEval( `echo get_option( '${ STRIPE }' )['testmode'];` );

test.describe( 'Test mode on every copy', () => {
	test.beforeEach( reset );
	test.afterAll( () => {
		wpEval( `delete_option( '${ OPTION }' ); delete_option( '${ STRIPE }' ); delete_option( 'wp_mail_smtp' ); get_role( 'administrator' )->remove_cap( 'manage_woocommerce' );` );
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
