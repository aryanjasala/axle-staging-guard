const { request: playwrightRequest } = require( '@playwright/test' );
const { test, expect, wp, wpEval } = require( './utils' );
const { BASE_URL } = require( './utils/config' );

const OPTION = 'axle_staging_guard_settings';

const gated = ( extra = '' ) =>
	wpEval( `update_option( '${ OPTION }', array( 'production_hash' => AryanX\\Axle\\StagingGuard\\Environment::hash( 'live.example.com' ), 'gate_enabled' => true, 'gate_secret' => 'e2e-secret-value-for-the-gate', 'gate_hash' => wp_hash_password( 'open sesame 2026' )${ extra } ), false );` );

test.describe( 'Gate on admin-post.php', () => {
	test.afterAll( () => {
		wp( 'option', 'delete', OPTION );
	} );

	test( 'stops a visitor, and an open path lets the request through', async () => {
		gated();
		const visitor = await playwrightRequest.newContext( { baseURL: BASE_URL, storageState: { cookies: [], origins: [] }, maxRedirects: 0 } );

		const stopped = await visitor.post( '/wp-admin/admin-post.php', { form: { action: 'axle_round7_probe' } } );
		expect( stopped.status() ).toBe( 401 );

		gated( ", 'gate_paths' => array( '/wp-admin/admin-post.php' )" );
		const open = await visitor.post( '/wp-admin/admin-post.php', { form: { action: 'axle_round7_probe' } } );
		expect( open.status() ).not.toBe( 401 );

		await visitor.dispose();
	} );
} );
