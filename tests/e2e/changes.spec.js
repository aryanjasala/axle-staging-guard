const { test, expect, wp, wpEval } = require( './utils' );
require( './profile-off' );

const PAGE = '/wp-admin/tools.php?page=axle-staging-guard&tab=changes';
const OPTION = 'axle_staging_guard_settings';
const BASELINE = 'axle_staging_guard_baseline';
const MARKER = 'axle_staging_guard_baseline_marker';

const lockTo = ( host ) => wpEval( `$s = (array) get_option( '${ OPTION }', array() ); $s['production_hash'] = AryanX\\Axle\\StagingGuard\\Environment::hash( ${ host } ); update_option( '${ OPTION }', $s, false );` );
const copy = () => lockTo( `'live.example.com'` );
const live = () => lockTo( `wp_parse_url( home_url(), PHP_URL_HOST ) . ':' . wp_parse_url( home_url(), PHP_URL_PORT )` );

const cleanup = () => {
	wpEval( `delete_option( '${ OPTION }' ); delete_option( '${ BASELINE }' ); delete_option( '${ MARKER }' ); delete_option( 'axle_e2e_changed_setting' ); delete_option( 'axle_e2e_api_key' ); foreach ( get_posts( array( 'post_type' => 'page', 'title' => 'Changes e2e page', 'post_status' => 'any', 'numberposts' => 20, 'fields' => 'ids' ) ) as $id ) { wp_delete_post( $id, true ); }` );
};

test.describe( 'What changed on this copy', () => {
	test.beforeEach( cleanup );
	test.afterAll( cleanup );

	test( 'lists settings, secrets by name only and edited pages, and hands them off as a script', async ( { page } ) => {
		copy();
		// The first request on a copy takes the starting point.
		wp( 'option', 'get', 'blogname' );
		expect( wpEval( `echo get_option( '${ BASELINE }' ) ? 'yes' : 'no';` ) ).toBe( 'yes' );

		wpEval( `update_option( 'axle_e2e_changed_setting', 'new value', false ); update_option( 'axle_e2e_api_key', 'sk_live_must_not_show', false ); $id = wp_insert_post( array( 'post_type' => 'page', 'post_title' => 'Changes e2e page', 'post_status' => 'publish' ) ); global $wpdb; $wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() + 120 ) ), array( 'ID' => $id ) );` );

		await page.goto( PAGE );
		await expect( page.locator( '#axle-sg-changes-options' ) ).toContainText( 'axle_e2e_changed_setting' );
		await expect( page.locator( '#axle-sg-changes-options' ) ).toContainText( 'new value' );
		await expect( page.locator( '#axle-sg-changes-options' ) ).toContainText( 'axle_e2e_api_key' );
		await expect( page.locator( '#axle-sg-changes-options' ) ).toContainText( 'Hidden, looks like a secret' );
		await expect( page.locator( 'body' ) ).not.toContainText( 'sk_live_must_not_show' );
		await expect( page.locator( '#axle-sg-changes-content' ) ).toContainText( 'Changes e2e page' );

		const script = await page.locator( '#axle-sg-changes-text' ).inputValue();
		expect( script ).toContain( "wp option update 'axle_e2e_changed_setting' 'new value'" );
		expect( script ).toContain( '# Skipped, the name looks like a secret: axle_e2e_api_key' );
		expect( script ).not.toContain( 'sk_live_must_not_show' );

		// WP-CLI and the hook-friendly JSON agree with the screen.
		const rows = JSON.parse( wp( 'axle-staging-guard', 'changes', 'list', '--format=json' ) );
		expect( rows.some( ( r ) => r.kind === 'option' && r.name === 'axle_e2e_changed_setting' && r.change === 'added' ) ).toBe( true );
		expect( wp( 'axle-staging-guard', 'changes', 'script' ) ).not.toContain( 'sk_live_must_not_show' );
	} );

	test( 'starts over after a confirm step, and does nothing on the live site', async ( { page } ) => {
		copy();
		wp( 'option', 'get', 'blogname' );
		wpEval( `update_option( 'axle_e2e_changed_setting', 'x', false );` );

		await page.goto( PAGE );
		await expect( page.locator( '#axle-sg-changes-options' ) ).toContainText( 'axle_e2e_changed_setting' );

		await page.getByRole( 'button', { name: 'Start over from now' } ).click();
		await page.getByRole( 'button', { name: 'Start over', exact: true } ).click();
		await expect( page.getByText( 'Started over. Changes are counted from now.' ) ).toBeVisible();
		await expect( page.locator( '#axle-sg-changes-options' ) ).not.toContainText( 'axle_e2e_changed_setting' );

		live();
		await page.goto( PAGE );
		await expect( page.getByText( 'This is the live site, so there is nothing to compare.' ) ).toBeVisible();
	} );
} );
