const { test, expect, wp, wpEval } = require( './utils' );
require( './profile-off' );

const PAGE = '/wp-admin/tools.php?page=axle-staging-guard';
const RULES = 'axle_staging_guard_address_rules';

// The test site runs on localhost, an address that only a copy or a development site has.
const reset = () => {
	wpEval(
		`delete_option( 'axle_staging_guard_settings' ); delete_option( 'axle_staging_guard_copy_hash' ); delete_option( 'axle_staging_guard_address_seen' ); update_option( '${ RULES }', 'ask' ); delete_user_meta( 1, 'axle_staging_guard_address_dismissed' ); foreach ( get_posts( array( 'post_type' => 'axle_sg_mail', 'post_status' => 'any', 'numberposts' => 100, 'fields' => 'ids' ) ) as $id ) { wp_delete_post( $id, true ); }`
	);
};
const rules = () => wp( 'option', 'get', RULES );
const source = () => JSON.parse( wp( 'axle-staging-guard', 'status', '--format=json' ) ).source;

test.describe( 'A copy known by its address', () => {
	test.beforeEach( reset );
	test.afterAll( reset );

	test( 'a new install on a local address is guarded from the first page', async ( { page, request } ) => {
		wp( 'plugin', 'deactivate', 'axle-staging-guard' );
		wpEval( `delete_option( '${ RULES }' ); delete_option( 'axle_staging_guard_settings' ); wp_clear_scheduled_hook( 'axle_staging_guard_purge_log' );` );
		wp( 'plugin', 'activate', 'axle-staging-guard' );
		expect( rules() ).toBe( 'on' );

		expect( ( await request.get( '/' ) ).headers()[ 'x-robots-tag' ] ).toBe( 'noindex, nofollow' );

		await page.goto( PAGE );
		await expect( page.locator( '.axle-status .axle-badge' ) ).toHaveText( 'Local, from the address' );
		await expect( page.locator( '#wp-admin-bar-axle-staging-guard' ) ).toHaveText( 'Local, from the address' );
		await expect( page.locator( '.axle-sg-address' ) ).toContainText( 'only works on a computer or a private network' );
	} );

	test( 'an update on a local address turns nothing on and asks', async ( { page, request } ) => {
		// What a site updated from an earlier version has: settings, and no answer about addresses.
		wpEval( `update_option( 'axle_staging_guard_settings', array( 'mail_mode' => 'block', 'http_mode' => 'log' ) ); delete_option( '${ RULES }' );` );

		await page.goto( PAGE );
		expect( rules() ).toBe( 'ask' );
		expect( source() ).toBe( 'default' );
		await expect( page.locator( '.axle-sg-state' ).first() ).toContainText( 'Guards off' );
		await expect( page.locator( '#wp-admin-bar-axle-staging-guard' ) ).toHaveCount( 0 );
		expect( ( await request.get( '/' ) ).headers()[ 'x-robots-tag' ] ).toBeUndefined();
		await expect( page.locator( '.axle-sg-address' ) ).toContainText( 'This address looks like a copy' );

		// The question stays on this screen only.
		await page.goto( '/wp-admin/edit.php' );
		await expect( page.locator( '.axle-sg-address' ) ).toHaveCount( 0 );
	} );

	test( 'answering that it is a copy stops its email, and can be undone', async ( { page } ) => {
		await page.goto( PAGE );
		await page.getByRole( 'button', { name: 'It is a copy, guard it' } ).click();

		await expect( page.locator( '.notice-success' ) ).toContainText( 'This address counts as a copy now' );
		await expect( page.locator( '.axle-sg-address' ) ).toContainText( 'confirmed as a copy' );
		expect( source() ).toBe( 'address' );
		wpEval( `wp_mail( 'customer@example.com', 'Renewal', 'Text' );` );
		expect( wp( 'axle-staging-guard', 'log', '--format=count' ) ).toBe( '1' );

		await page.locator( '.notice-success' ).getByRole( 'link', { name: 'Undo' } ).click();
		expect( source() ).toBe( 'default' );
	} );

	test( 'answering that it is the live site locks it', async ( { page } ) => {
		wp( 'option', 'update', RULES, 'on' );
		await page.goto( PAGE );
		await page.getByRole( 'button', { name: 'It is the live site' } ).click();

		await expect( page.locator( '.notice-success' ) ).toContainText( 'Production is locked to this domain' );
		await expect( page.locator( '.axle-sg-address' ) ).toHaveCount( 0 );
		expect( source() ).toBe( 'lock' );
	} );

	test( 'a dismissed question stays away', async ( { page } ) => {
		await page.goto( PAGE );
		await page.locator( '.axle-sg-address .notice-dismiss' ).click();
		await expect( page.locator( '.axle-sg-address' ) ).toHaveCount( 0 );
		await page.goto( PAGE );
		await expect( page.locator( '.axle-sg-address' ) ).toHaveCount( 0 );
	} );

	test( 'WP-CLI confirms a copy', () => {
		expect( wp( 'axle-staging-guard', 'confirm-copy' ) ).toContain( 'counts as a copy' );
		expect( JSON.parse( wp( 'axle-staging-guard', 'status', '--format=json' ) ) ).toMatchObject( { source: 'address', guards: 'on', address_rule: 'localhost (sure)' } );
	} );
} );
