const { test, expect, wp, wpEval } = require( './utils' );
require( './profile-off' );

const PAGE = '/wp-admin/tools.php?page=axle-staging-guard';
const OPTION = 'axle_staging_guard_settings';

// The lab has no WP_ENVIRONMENT_TYPE, so a lock on another address makes it a copy.
const fromLive = () =>
	wpEval( `update_option( '${ OPTION }', array( 'production_hash' => AryanX\\Axle\\StagingGuard\\Environment::hash( 'live.example.com' ) ), true );` );
const settings = () => JSON.parse( wpEval( `echo wp_json_encode( get_option( '${ OPTION }' ) );` ) );
const folder = () => wpEval( "$u = wp_upload_dir( null, false ); echo $u['basedir'] . '/axle-staging-guard';" );
const status = () => JSON.parse( wp( 'axle-staging-guard', 'profile', 'status', '--format=json' ) );

test.describe( 'A copy keeps its own settings across a refresh from live', () => {
	// The other specs run with profiles off. This one turns them on.
	test.beforeAll( () => {
		wp( 'option', 'update', 'axle_e2e_profile', '1' );
	} );

	test.beforeEach( () => {
		wp( 'option', 'delete', OPTION );
		wpEval( `$d = wp_upload_dir( null, false )['basedir'] . '/axle-staging-guard'; foreach ( glob( $d . '/profile-*.php' ) ?: array() as $f ) { unlink( $f ); }` );
	} );

	test.afterAll( () => {
		wp( 'option', 'delete', 'axle_e2e_profile' );
		wp( 'option', 'delete', OPTION );
		wpEval( `$d = wp_upload_dir( null, false )['basedir'] . '/axle-staging-guard'; foreach ( glob( $d . '/profile-*.php' ) ?: array() as $f ) { unlink( $f ); }` );
	} );

	test( 'the gate, a share link and an allowed host come back, and Undo takes them away', async ( { page } ) => {
		fromLive();
		wp( 'axle-staging-guard', 'gate', 'on', '--password=open sesame 2026' );
		wp( 'axle-staging-guard', 'gate', 'link', 'create', 'For Priya', '--days=7' );
		wpEval( `$s = new AryanX\\Axle\\StagingGuard\\Settings(); $s->update( array( 'http_allowlist' => array( 'api.example.org' ) ) );` );
		expect( status().file ).toBe( 'yes' );

		// The profile is a closed file next to rules that keep it from the web.
		expect( wpEval( `echo file_exists( '${ folder() }/.htaccess' ) && file_exists( '${ folder() }/index.php' ) ? 'closed' : 'open';` ) ).toBe( 'closed' );
		const file = wpEval( `echo file_get_contents( glob( '${ folder() }/profile-*.php' )[0] );` );
		expect( file.startsWith( '<?php exit;' ) ).toBe( true );
		expect( file ).not.toContain( 'open sesame' );

		// Monday: the database is replaced with live's, which has no gate and no links.
		fromLive();

		// The next request restores them.
		expect( JSON.parse( wp( 'axle-staging-guard', 'gate', 'status', '--format=json' ) ).switched_on ).toBe( 'yes' );
		expect( JSON.parse( wp( 'axle-staging-guard', 'gate', 'status', '--format=json' ) ).active_links ).toBe( '1' );
		expect( settings().http_allowlist ).toEqual( [ 'api.example.org' ] );
		expect( settings().production_hash ).toBeTruthy();
		expect( status().undo ).toBe( 'yes' );

		await page.goto( PAGE );
		await expect( page.locator( '.axle-sg-profile-notice' ) ).toContainText( 'Restored' );
		await page.locator( '.axle-sg-profile-notice' ).getByRole( 'link', { name: 'Undo' } ).click();
		await expect( page.locator( '.axle-sg-profile-notice' ) ).toHaveCount( 0 );
		expect( JSON.parse( wp( 'axle-staging-guard', 'gate', 'status', '--format=json' ) ).switched_on ).toBe( 'no' );
	} );

	test( 'a refresh that took the uploads folder too is said on the screen', async ( { page } ) => {
		fromLive();
		wp( 'axle-staging-guard', 'gate', 'on', '--password=open sesame 2026' );

		// The database and the uploads folder both come from live.
		wpEval( `foreach ( glob( '${ folder() }/profile-*.php' ) ?: array() as $f ) { unlink( $f ); }` );
		fromLive();

		await page.goto( PAGE );
		const notice = page.locator( '.axle-sg-profile-missing' );
		await expect( notice ).toContainText( 'Nothing to restore.' );
		expect( status().missing ).toBe( 'none' );

		await notice.getByRole( 'link', { name: 'Hide this' } ).click();
		await expect( page.locator( '.axle-sg-profile-missing' ) ).toHaveCount( 0 );
	} );

	test( 'the live site keeps no profile', () => {
		wpEval( `update_option( '${ OPTION }', array(), true );` );
		wp( 'axle-staging-guard', 'gate', 'status' );
		expect( wpEval( `echo count( glob( '${ folder() }/profile-*.php' ) ?: array() );` ) ).toBe( '0' );
	} );
} );
