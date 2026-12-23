const { request: playwrightRequest } = require( '@playwright/test' );
const { test, expect, wp, wpEval } = require( './utils' );
require( './profile-off' );
const { BASE_URL } = require( './utils/config' );

const PAGE = '/wp-admin/tools.php?page=axle-staging-guard';
const TASKS = `${ PAGE }&tab=tasks`;
const GATE = `${ PAGE }&tab=gate`;
const OPTION = 'axle_staging_guard_settings';
const LOG = 'axle_sg_held';
const MU = 'asg-e2e-round4.php';

const live = () => wp( 'option', 'delete', OPTION );
const staging = ( php = '' ) =>
	wpEval( `update_option( '${ OPTION }', array( 'production_hash' => AryanX\\Axle\\StagingGuard\\Environment::hash( 'live.example.com' ) ${ php ? ', ' + php : '' } ), false );` );
const clearHeld = () =>
	wpEval( `foreach ( get_posts( array( 'post_type' => '${ LOG }', 'post_status' => 'any', 'numberposts' => 500, 'fields' => 'ids' ) ) as $id ) { wp_delete_post( $id, true ); } delete_transient( 'axle_sg_held_tick' ); delete_transient( 'axle_sg_held_queue_tick' );` );
const visitor = () => playwrightRequest.newContext( { baseURL: BASE_URL, storageState: { cookies: [], origins: [] }, maxRedirects: 0 } );
const gateNonce = ( html ) => html.match( /<input[^>]*name="axle_gate_nonce"[^>]*>/ )[ 0 ].match( /value="([^"]+)"/ )[ 1 ];
const counter = ( name ) => wpEval( `echo (int) get_option( '${ name }', 0 );` );

// Callbacks that count their runs, and an earlier answer to pre_get_ready_cron_jobs like the one Read-Only Mode gives during a freeze.
const FIXTURE = `<?php
foreach ( array( 'asg_e2e_subscription_payment', 'asg_e2e_plain_action', 'asg_e2e_send_campaign', 'asg_e2e_feed_export' ) as $asg_hook ) {
	add_action( $asg_hook, function () use ( $asg_hook ) { update_option( $asg_hook . '_ran', (int) get_option( $asg_hook . '_ran', 0 ) + 1, false ); }, 10, 9 );
}
if ( get_option( 'asg_e2e_answer_cron' ) ) {
	add_filter( 'pre_get_ready_cron_jobs', function () {
		$ready = array();
		foreach ( _get_cron_array() as $time => $hooks ) {
			if ( $time <= time() ) { $ready[ $time ] = $hooks; }
		}
		return $ready;
	} );
}
if ( get_option( 'asg_e2e_trust_proxy' ) ) {
	add_filter( 'axle_staging_guard_trusted_proxies', function () { return array( '0.0.0.0/0' ); } );
}
`;

test.describe( 'Round 4 fixes', () => {
	test.beforeAll( () => {
		wpEval( `wp_mkdir_p( WPMU_PLUGIN_DIR ); file_put_contents( WPMU_PLUGIN_DIR . '/${ MU }', ${ JSON.stringify( FIXTURE ).replace( /\$/g, '\\$' ) } );` );
	} );

	test.beforeEach( () => {
		live();
		clearHeld();
		wpEval(
			`foreach ( array( 'asg_e2e_subscription_payment', 'asg_e2e_plain_action', 'asg_e2e_send_campaign', 'asg_e2e_feed_export' ) as $h ) { delete_option( $h . '_ran' ); wp_clear_scheduled_hook( $h ); } delete_option( 'asg_e2e_answer_cron' ); delete_option( 'asg_e2e_trust_proxy' ); global $wpdb; $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient%axle_sg_gate_fail_%'" );`
		);
	} );

	test.afterAll( () => {
		live();
		clearHeld();
		wpEval( `@unlink( WPMU_PLUGIN_DIR . '/${ MU }' ); foreach ( array( 'asg_e2e_send_campaign', 'asg_e2e_feed_export' ) as $h ) { wp_clear_scheduled_hook( $h ); }` );
		try {
			wp( 'plugin', 'deactivate', 'action-scheduler' );
			wp( 'plugin', 'delete', 'action-scheduler' );
		} catch ( error ) {
			// Not installed.
		}
	} );

	test( 'Action Scheduler: a held hook stays pending through every runner, is listed, and runs once by hand', async ( { page } ) => {
		// Action Scheduler 4 needs WordPress 6.9. The oldest leg gets 3.9.3, the last release for WordPress 6.5 and later.
		const older = 'yes' === wpEval( `echo version_compare( get_bloginfo( 'version' ), '6.9', '<' ) ? 'yes' : 'no';` );
		wp( 'plugin', 'install', 'action-scheduler', '--activate', ...( older ? [ '--version=3.9.3' ] : [] ) );
		const schedule = () =>
			wpEval(
				`as_unschedule_all_actions( 'asg_e2e_subscription_payment' ); as_unschedule_all_actions( 'asg_e2e_plain_action' ); as_schedule_single_action( time() - 120, 'asg_e2e_subscription_payment', array( 'subscription_id' => 51 ) ); as_schedule_single_action( time() - 60, 'asg_e2e_plain_action', array( 7 ) );`
			);
		const pending = ( hook ) => wpEval( `echo count( as_get_scheduled_actions( array( 'hook' => '${ hook }', 'status' => 'pending' ), 'ids' ) );` );
		schedule();

		// The live site holds nothing, but the choice travels with the database.
		staging( `'cron_held' => array( 'asg_e2e_subscription_payment' ), 'cron_decided' => array( 'asg_e2e_subscription_payment' )` );
		await page.goto( TASKS );
		const row = page.locator( '.axle-sg-task-row[data-hook="asg_e2e_subscription_payment"]' );
		await expect( row ).toContainText( '1 pending in Action Scheduler' );
		await expect( row ).toContainText( 'Held' );
		await expect( row.getByRole( 'checkbox' ) ).toBeChecked();

		// WP-CLI's runner, the async runner and WP-Cron's runner all claim with the same query.
		wp( 'action-scheduler', 'run' );
		wpEval( `ActionScheduler_QueueRunner::instance()->run( 'WP Cron' );` );
		expect( counter( 'asg_e2e_subscription_payment_ran' ) ).toBe( '0' );
		expect( pending( 'asg_e2e_subscription_payment' ) ).toBe( '1' );
		expect( counter( 'asg_e2e_plain_action_ran' ) ).toBe( '1' );
		// Even named on the command line, a held hook is not claimed.
		wp( 'action-scheduler', 'run', '--hooks=asg_e2e_subscription_payment' );
		expect( pending( 'asg_e2e_subscription_payment' ) ).toBe( '1' );

		// Listed as held, with its due time and a summary of its arguments.
		await page.goto( TASKS );
		const held = page.locator( '.axle-sg-held-row', { hasText: 'asg_e2e_subscription_payment' } );
		await expect( held ).toHaveCount( 1 );
		await expect( held ).toContainText( '51' );

		// Run once runs the action through Action Scheduler and completes it.
		await row.locator( '.axle-sg-confirm-open' ).click();
		await row.getByRole( 'button', { name: 'Run once', exact: true } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The task ran once' );
		expect( counter( 'asg_e2e_subscription_payment_ran' ) ).toBe( '1' );
		expect( pending( 'asg_e2e_subscription_payment' ) ).toBe( '0' );

		// On the live site nothing is held.
		schedule();
		live();
		wp( 'action-scheduler', 'run' );
		expect( counter( 'asg_e2e_subscription_payment_ran' ) ).toBe( '2' );
	} );

	test( 'a held task stays out of the due list when another plugin answered it first', () => {
		wpEval( `update_option( 'asg_e2e_answer_cron', 1 ); wp_schedule_event( time() - 300, 'daily', 'asg_e2e_feed_export' );` );
		staging( `'cron_held' => array( 'asg_e2e_feed_export' )` );

		const due = JSON.parse( wpEval( `$hooks = array(); foreach ( wp_get_ready_cron_jobs() as $jobs ) { $hooks = array_merge( $hooks, array_keys( $jobs ) ); } echo wp_json_encode( $hooks );` ) );
		expect( due ).not.toContain( 'asg_e2e_feed_export' );
	} );

	test( '`wp cron event run --due-now` leaves a held one-off event on the schedule', async ( { page } ) => {
		const at = Math.floor( Date.now() / 1000 ) - 600;
		wpEval( `wp_schedule_single_event( ${ at }, 'asg_e2e_send_campaign', array( 9 ) );` );
		staging( `'cron_held' => array( 'asg_e2e_send_campaign' )` );

		wp( 'cron', 'event', 'run', '--due-now' );

		expect( counter( 'asg_e2e_send_campaign_ran' ) ).toBe( '0' );
		expect( wpEval( `echo (int) wp_next_scheduled( 'asg_e2e_send_campaign', array( 9 ) );` ) ).toBe( String( at ) );
		await page.goto( TASKS );
		await expect( page.locator( '.axle-sg-held-row', { hasText: 'asg_e2e_send_campaign' } ) ).toHaveCount( 1 );
	} );

	test( 'an open path never opens a post, a search or a feed through its query string, and /* is refused', async ( { page } ) => {
		const post = wpEval( `echo wp_insert_post( array( 'post_title' => 'Unreleased pricing', 'post_status' => 'publish', 'post_content' => 'secret-launch-copy' ) );` );
		staging( `'gate_enabled' => true, 'gate_secret' => 'e2e-secret', 'gate_hash' => wp_hash_password( 'open sesame 2026' ), 'gate_paths' => array( '/' )` );

		const anyone = await visitor();
		expect( ( await anyone.get( '/' ) ).status() ).toBe( 200 );
		expect( ( await anyone.get( '/?utm_source=newsletter' ) ).status() ).toBe( 200 );
		for ( const query of [ `?p=${ post }`, `?page_id=${ post }`, '?s=secret', '?feed=rss2' ] ) {
			const response = await anyone.get( `/${ query }` );
			expect( response.status(), query ).toBe( 401 );
			expect( await response.text() ).not.toContain( 'secret-launch-copy' );
		}
		await anyone.dispose();

		await page.goto( GATE );
		await page.locator( '#axle-sg-gate-paths' ).fill( '/health\n/*' );
		await page.getByRole( 'button', { name: 'Save gate settings' } ).click();
		await expect( page.locator( '.notice-error' ) ).toContainText( 'opens every page' );
		await expect( page.locator( '#axle-sg-gate-paths' ) ).toHaveValue( '/health' );
		wpEval( `wp_delete_post( ${ post }, true );` );
	} );

	test( 'the gate password is kept as typed', async ( { page } ) => {
		staging();
		await page.goto( GATE );
		// Twelve characters. Sanitized like a text field, the tag would go and it would be refused as too short.
		await page.locator( '#axle-sg-gate-password' ).fill( 'pass<word>12' );
		await page.getByLabel( 'Ask for a password before showing this copy' ).check();
		await page.getByRole( 'button', { name: 'Save gate settings' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'The gate is on' );

		const anyone = await visitor();
		const nonce = gateNonce( await ( await anyone.get( '/' ) ).text() );
		expect( ( await anyone.post( '/', { form: { axle_gate_password: 'pass12', axle_gate_nonce: nonce } } ) ).status() ).toBe( 401 );
		expect( ( await anyone.post( '/', { form: { axle_gate_password: 'pass<word>12', axle_gate_nonce: nonce } } ) ).status() ).toBe( 303 );
		await anyone.dispose();
	} );

	test( 'behind a trusted proxy one visitor\'s wrong passwords lock out only that visitor', async () => {
		wpEval( `update_option( 'asg_e2e_trust_proxy', 1 );` );
		staging( `'gate_enabled' => true, 'gate_secret' => 'e2e-secret', 'gate_hash' => wp_hash_password( 'open sesame 2026' )` );

		const guesser = await playwrightRequest.newContext( { baseURL: BASE_URL, storageState: { cookies: [], origins: [] }, maxRedirects: 0, extraHTTPHeaders: { 'X-Forwarded-For': '203.0.113.9' } } );
		const nonce = gateNonce( await ( await guesser.get( '/' ) ).text() );
		for ( let i = 0; i < 5; i++ ) {
			await guesser.post( '/', { form: { axle_gate_password: 'wrong ' + i, axle_gate_nonce: nonce } } );
		}
		expect( ( await guesser.get( '/' ) ).status() ).toBe( 429 );
		await guesser.dispose();

		const colleague = await playwrightRequest.newContext( { baseURL: BASE_URL, storageState: { cookies: [], origins: [] }, maxRedirects: 0, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.20' } } );
		expect( ( await colleague.get( '/' ) ).status() ).toBe( 401 );
		await colleague.dispose();
	} );

	test( 'WP_ENVIRONMENT_TYPE=production copied with wp-config.php does not beat the lock', async ( { page } ) => {
		wp( 'config', 'set', 'WP_ENVIRONMENT_TYPE', 'production', '--type=constant' );
		try {
			// The live site: the constant alone would let a copy made with wp-config.php count as live.
			live();
			// The web server's OPcache may serve the old wp-config.php for a moment.
			await expect( async () => {
				await page.goto( PAGE );
				await expect( page.locator( '.axle-sg-lock' ) ).toContainText( 'WP_ENVIRONMENT_TYPE says production here', { timeout: 1000 } );
			} ).toPass( { timeout: 15000 } );
			await page.goto( '/wp-admin/site-health.php' );
			await expect( page.getByRole( 'button', { name: /A copy made with wp-config.php would count as the live site/ } ) ).toBeVisible();

			// A copy: the lock names another domain, so the guards are on.
			staging();
			await page.goto( PAGE );
			await expect( page.locator( '.axle-status .axle-badge' ) ).toHaveText( 'Staging' );
			await expect( page.locator( '.axle-sg-state' ).first() ).toContainText( 'WP_ENVIRONMENT_TYPE says production' );
			await expect( page.locator( '.axle-sg-lock' ) ).toContainText( 'this copy counts as staging' );
		} finally {
			wp( 'config', 'delete', 'WP_ENVIRONMENT_TYPE', '--type=constant' );
			// Let OPcache pick up the file without the constant before the next test.
			await page.waitForTimeout( 3000 );
		}
	} );
} );
