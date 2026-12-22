const { test, expect, wp, wpEval } = require( './utils' );

const OPTION = 'axle_staging_guard_settings';

test.describe( 'changes list from WP-CLI', () => {
	test.afterAll( () => {
		wp( 'option', 'delete', OPTION );
	} );

	test( 'lists edited content without --user', () => {
		wpEval( `update_option( '${ OPTION }', array( 'production_hash' => AryanX\\Axle\\StagingGuard\\Environment::hash( 'live.example.com' ) ), false );` );
		wp( 'axle-staging-guard', 'changes', 'start-over', '--yes' );
		wpEval( 'sleep( 2 );' ); // The list counts posts edited after the starting point, by the second.
		const id = wp( 'post', 'create', '--post_title=Round seven probe', '--post_status=publish', '--porcelain' ).trim();

		const listed = wp( 'axle-staging-guard', 'changes', 'list', '--type=content', '--format=json' );
		expect( listed ).toContain( 'Round seven probe' );

		wp( 'post', 'delete', id, '--force' );
	} );
} );
