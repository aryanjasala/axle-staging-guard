const { request: playwrightRequest } = require( '@playwright/test' );
const { test, expect, wp, wpEval } = require( './utils' );
require( './profile-off' );
const { BASE_URL } = require( './utils/config' );

const PAGE = '/wp-admin/tools.php?page=axle-staging-guard';
const OPTION = 'axle_staging_guard_settings';
const STRIPE = 'woocommerce_stripe_settings';

const reset = () => {
	wpEval( `delete_option( '${ OPTION }' ); update_option( 'blog_public', '1' ); update_option( '${ STRIPE }', array( 'enabled' => 'yes', 'testmode' => 'no', 'secret_key' => 'sk_live_keep_me' ), false ); update_option( 'wp_mail_smtp', array( 'mail' => array( 'mailer' => 'smtp' ) ), false );` );
	wpEval( `get_role( 'administrator' )->add_cap( 'manage_woocommerce' );` );
};
const lockTo = ( host ) => wpEval( `$s = (array) get_option( '${ OPTION }', array() ); $s['production_hash'] = AryanX\\Axle\\StagingGuard\\Environment::hash( ${ host } ); update_option( '${ OPTION }', $s, false );` );
// The live database copied to another domain, then the same database back on the live domain.
const copy = () => lockTo( `'live.example.com'` );
const live = () => lockTo( `wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . wp_parse_url( home_url(), PHP_URL_PORT )` );
const value = ( php ) => wpEval( `echo wp_json_encode( ${ php } );` );

test.describe( 'A staging database pushed to the live site', () => {
	test.beforeEach( reset );
	test.afterAll( () => {
		wpEval( `delete_option( '${ OPTION }' ); update_option( 'blog_public', '1' ); delete_option( '${ STRIPE }' ); delete_option( 'wp_mail_smtp' ); get_role( 'administrator' )->remove_cap( 'manage_woocommerce' );` );
	} );

	test( 'is named on the first request, on the screen and in Site Health, and one click puts live back, with Undo', async ( { page } ) => {
		live();
		wp( 'axle-staging-guard', 'test-mode', 'tick', 'stripe-for-woocommerce' );
		// The live site notes its own values on its own requests.
		expect( JSON.parse( value( `get_option( '${ OPTION }' )['live_values']['blog_public']` ) ) ).toBe( '1' );

		// A copy: its first request stamps the database and switches Stripe. Then someone works on it.
		copy();
		wpEval( `update_option( 'blog_public', '0' ); $s = get_option( '${ OPTION }' ); $s['gate_enabled'] = true; $s['cron_held'] = array( 'asg_e2e_newsletter_export' ); update_option( '${ OPTION }', $s, false ); $m = get_option( 'wp_mail_smtp' ); $m['general']['do_not_send'] = true; update_option( 'wp_mail_smtp', $m, false );` );
		expect( JSON.parse( value( `get_option( '${ STRIPE }' )['testmode']` ) ) ).toBe( 'yes' );

		// Staging is pushed to live. The first request, a visitor's, names what came with it.
		live();
		const anyone = await playwrightRequest.newContext( { baseURL: BASE_URL, storageState: { cookies: [], origins: [] } } );
		expect( ( await anyone.get( '/' ) ).status() ).toBe( 200 );
		await anyone.dispose();
		expect( JSON.parse( value( `get_option( '${ OPTION }' )['push']['items']` ) ) ).toEqual( [ 'stripe-for-woocommerce', 'wp-mail-smtp', 'search-engines', 'password-gate', 'held-tasks' ] );

		// Never across wp-admin: only on the plugin's own screen and in Site Health.
		await page.goto( '/wp-admin/index.php' );
		await expect( page.getByText( 'Settings from a staging copy are on the live site' ) ).toHaveCount( 0 );

		await page.goto( PAGE );
		const card = page.locator( '.axle-sg-live-values' );
		await expect( card ).toContainText( 'This database last ran on a staging copy' );
		await expect( card.locator( '[data-finding="stripe-for-woocommerce"]' ) ).toContainText( 'In test mode' );
		await expect( card.locator( '[data-finding="wp-mail-smtp"]' ) ).toContainText( 'Sends no email' );
		await expect( card.locator( '[data-finding="search-engines"]' ) ).toContainText( 'Discourage search engines' );
		await expect( card.locator( '[data-finding="password-gate"]' ) ).toContainText( 'Turned on, on the copy' );
		await expect( card.locator( '[data-finding="held-tasks"]' ) ).toContainText( 'asg_e2e_newsletter_export' );

		await page.goto( '/wp-admin/site-health.php' );
		await expect( page.getByRole( 'button', { name: /Settings from a staging copy are on the live site/ } ) ).toBeVisible();

		await page.goto( PAGE );
		await card.getByRole( 'button', { name: 'Put the live values back' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The live values are back' );
		expect( JSON.parse( value( `array( get_option( '${ STRIPE }' )['testmode'], get_option( '${ STRIPE }' )['secret_key'], get_option( 'blog_public' ), isset( get_option( 'wp_mail_smtp' )['general']['do_not_send'] ), get_option( '${ OPTION }' )['gate_enabled'], get_option( '${ OPTION }' )['cron_held'] )` ) ) ).toEqual( [ 'no', 'sk_live_keep_me', '1', false, false, [] ] );
		await expect( page.locator( '.axle-sg-live-values' ) ).toHaveCount( 0 );

		await page.locator( '.notice-success' ).getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Undone' );
		expect( JSON.parse( value( `array( get_option( '${ STRIPE }' )['testmode'], get_option( 'blog_public' ) )` ) ) ).toEqual( [ 'yes', '0' ] );
		await expect( page.locator( '.axle-sg-live-values [data-finding]' ) ).toHaveCount( 5 );

		// Hosts that push from the command line can do the same.
		expect( wp( 'axle-staging-guard', 'test-mode', 'restore-live' ) ).toContain( 'search-engines' );
		expect( JSON.parse( value( `get_option( 'blog_public' )` ) ) ).toBe( '1' );
		await page.goto( '/wp-admin/site-health.php' );
		await expect( page.getByText( 'No settings from a staging copy on the live site' ) ).toHaveCount( 1 );
	} );

	test( 'values that are meant to stay can be kept, and a switch live had on itself is never named', async ( { page } ) => {
		live();
		// Before launch: search engines are kept out on the live site too, and live notes that.
		wpEval( `update_option( 'blog_public', '0' );` );
		copy();
		wpEval( `$s = get_option( '${ OPTION }' ); $s['gate_enabled'] = true; update_option( '${ OPTION }', $s, false );` );
		live();

		await page.goto( PAGE );
		const card = page.locator( '.axle-sg-live-values' );
		await expect( card.locator( '[data-finding]' ) ).toHaveCount( 1 );
		await expect( card.locator( '[data-finding="password-gate"]' ) ).toBeVisible();

		await card.getByRole( 'button', { name: 'Keep these values' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Kept' );
		await expect( page.locator( '.axle-sg-live-values' ) ).toHaveCount( 0 );
		expect( JSON.parse( value( `get_option( '${ OPTION }' )['gate_enabled']` ) ) ).toBe( true );
	} );

	test( 'setting the lock on the live domain takes the database as the live site\'s own', async ( { page } ) => {
		wpEval( `update_option( '${ OPTION }', array( 'production_hash' => AryanX\\Axle\\StagingGuard\\Environment::hash( 'old-live.example.com' ) ), false );` );
		// The live site's address changed, so it counted as a copy and stamped itself.
		wpEval( `update_option( 'blog_public', '1' );` );
		expect( JSON.parse( value( `isset( get_option( '${ OPTION }' )['copy_stamp']['at'] )` ) ) ).toBe( true );

		wp( 'axle-staging-guard', 'lock-production' );
		expect( JSON.parse( value( `get_option( '${ OPTION }' )['copy_stamp']` ) ) ).toEqual( [] );
		await page.goto( PAGE );
		await expect( page.locator( '.axle-sg-live-values' ) ).toHaveCount( 0 );
	} );
} );
