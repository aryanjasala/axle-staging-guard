const { test, expect, wp, wpEval } = require( './utils' );

const OPTION = 'axle_staging_guard_settings';

// A copy of the live database on another domain, whose lock points at the live address.
const staging = ( mode ) =>
	wpEval(
		`update_option( '${ OPTION }', array( 'http_mode' => '${ mode }', 'production_hash' => AryanX\\Axle\\StagingGuard\\Environment::hash( 'live.example.com' ) ), false );`
	);
const request = ( url, method ) =>
	JSON.parse(
		wpEval( `
			$r = wp_remote_request( '${ url }', array( 'method' => '${ method }', 'timeout' => 3 ) );
			echo wp_json_encode( is_wp_error( $r ) ? array( 'error' => $r->get_error_code(), 'message' => $r->get_error_message() ) : array( 'code' => wp_remote_retrieve_response_code( $r ) ) );
		` )
	);

test.describe( 'A copy never writes to the live site', () => {
	test.afterAll( () => {
		wp( 'option', 'delete', OPTION );
	} );

	test( 'a write to the live address is stopped even when all calls are allowed', () => {
		staging( 'allow' );

		const result = request( 'http://live.example.com/wp-json/wc/v3/orders', 'POST' );
		expect( result.error ).toBe( 'axle_staging_guard_http_blocked' );
		expect( result.message ).toContain( 'live site' );
	} );

	test( 'the test-url command explains it, and a read is not stopped by it', () => {
		staging( 'allow' );

		expect( JSON.parse( wp( 'axle-staging-guard', 'test-url', 'http://live.example.com/hook', '--method=POST', '--format=json' ) ) ).toMatchObject( { result: 'blocked', reason: 'live_site' } );
		expect( JSON.parse( wp( 'axle-staging-guard', 'test-url', 'http://live.example.com/feed', '--format=json' ) ) ).toMatchObject( { result: 'allowed' } );
	} );
} );
