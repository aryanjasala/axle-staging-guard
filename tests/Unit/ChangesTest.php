<?php
/**
 * Tests for what changed on a copy since it came from the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Changes\Baseline;
use AryanX\Axle\StagingGuard\Changes\Handoff;
use AryanX\Axle\StagingGuard\Changes\Report;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Recipe;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class ChangesTest extends TestCase {

	private const LIVE = 'live.example.test';

	private const COPY = 'staging.example.test';

	/**
	 * Option rows the fake database holds: name => value.
	 *
	 * @var array<string, mixed>
	 */
	private array $rows = array();

	/**
	 * Plugins on disk: file => version.
	 *
	 * @var array<string, string>
	 */
	private array $plugins = array();

	/**
	 * Role capabilities: role => caps.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private array $roles = array();

	/**
	 * Posts the date query finds.
	 *
	 * @var \WP_Post[]
	 */
	private array $posts = array();

	/**
	 * Post ids the current user may edit.
	 *
	 * @var int[]
	 */
	private array $editable = array();

	protected function setUp(): void {
		parent::setUp();

		$this->rows    = array(
			'blogname'                        => 'Shop',
			'woocommerce_stripe_settings'     => array( 'testmode' => 'no' ),
			'_transient_feed_abc'             => 'noise',
			'cron'                            => array( 1 ),
			'axle_staging_guard_settings'     => array( 'x' ),
			'active_plugins'                  => array( 'a/a.php' ),
		);
		$this->plugins = array(
			'a/a.php' => '1.0',
			'b/b.php' => '2.0',
		);
		$this->roles   = array( 'editor' => array( 'edit_posts' => true ) );
		$this->posts   = array();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_installing' )->justReturn( false );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'get_plugins' )->alias( fn() => array_map( fn( $v ) => array( 'Version' => $v ), $this->plugins ) );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_roles' )->alias(
			fn() => (object) array(
				'roles' => array_map( fn( $caps ) => array( 'capabilities' => $caps ), $this->roles ),
			)
		);
		Functions\when( 'get_post_types' )->justReturn( array( 'post' => 'post', 'page' => 'page' ) );
		Functions\when( 'get_posts' )->alias( fn() => $this->posts );
		Functions\when( 'current_user_can' )->alias( fn( $cap, $id = 0 ) => in_array( $id, $this->editable, true ) );
		Functions\when( 'get_edit_post_link' )->alias( fn( $id ) => 'https://example.test/wp-admin/post.php?post=' . $id );

		$this->options['stylesheet'] = 'twentytwentyfour';
		$this->sync_options();

		$GLOBALS['wpdb'] = new class( $this ) {
			/** @var string */
			public $options = 'wp_options';

			/** @var ChangesTest */
			private $test;

			public function __construct( $test ) {
				$this->test = $test;
			}

			public function prepare( $query, ...$args ) {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$i = 0;

				return preg_replace_callback(
					'/%[sdi]/',
					static function ( $m ) use ( &$i, $args ) {
						return (string) $args[ $i++ ];
					},
					$query
				);
			}

			public function esc_like( $text ) {
				return addcslashes( $text, '_%\\\\' );
			}

			public function get_results( $query ) {
				$limit = preg_match( '/LIMIT (\\d+)/', $query, $m ) ? (int) $m[1] : PHP_INT_MAX;
				$out   = array();
				foreach ( $this->test->rows() as $name => $value ) {
					$out[] = array(
						'option_name' => $name,
						'hash'        => md5( serialize( $value ) ),
					);
				}
				return array_slice( $out, 0, $limit );
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * The fake database rows, for the fake wpdb.
	 *
	 * @return array<string, mixed>
	 */
	public function rows(): array {
		return $this->rows;
	}

	/**
	 * Mirrors the rows into get_option(), the way a database does.
	 */
	private function sync_options(): void {
		foreach ( $this->rows as $name => $value ) {
			$this->options[ $name ] = $value;
		}
	}

	private function environment( string $host, bool $locked = true ): Environment {
		Functions\when( 'home_url' )->justReturn( 'https://' . $host );
		$this->options[ Settings::OPTION ] = $locked ? array( 'production_hash' => Environment::hash( self::LIVE ) ) : array();

		return new Environment( new Settings() );
	}

	private function report( Environment $environment ): Report {
		return new Report( new Baseline( $environment ), new Recipe( new Settings(), $environment ) );
	}

	public function test_the_record_is_taken_on_a_copy_once_and_never_on_the_live_site(): void {
		Actions\expectDone( 'axle_staging_guard_baseline_taken' )->once();

		$live = new Baseline( $this->environment( self::LIVE ) );
		$live->maybe_take();
		$this->assertArrayNotHasKey( Baseline::OPTION, $this->options, 'The live site keeps no record.' );

		$copy = new Baseline( $this->environment( self::COPY ) );
		$copy->maybe_take();
		$taken = $this->options[ Baseline::OPTION ];
		$copy->maybe_take();

		$this->assertSame( $taken, $this->options[ Baseline::OPTION ], 'A second request keeps the first record.' );
		$this->assertTrue( $copy->exists() );
	}

	public function test_the_request_check_reads_the_small_marker_and_never_the_record(): void {
		$copy = new Baseline( $this->environment( self::COPY ) );
		$copy->maybe_take();

		$this->assertSame( Environment::hash( self::COPY ), $this->options[ Baseline::MARKER ]['domain'] );
		$this->assertArrayNotHasKey( 'options', $this->options[ Baseline::MARKER ], 'The marker holds no hashes.' );

		unset( $this->options[ Baseline::OPTION ] );
		$this->assertTrue( $copy->exists(), 'The check does not read the record.' );
		$this->assertSame( array(), $this->report( $this->environment( self::COPY ) )->compute(), 'A record deleted by hand gives an empty report.' );
	}

	public function test_a_record_from_before_the_marker_gets_one(): void {
		( new Baseline( $this->environment( self::COPY ) ) )->take();
		unset( $this->options[ Baseline::MARKER ] );

		$this->assertTrue( ( new Baseline( $this->environment( self::COPY ) ) )->exists() );
		$this->assertSame( Environment::hash( self::COPY ), $this->options[ Baseline::MARKER ]['domain'] );
	}

	public function test_a_refresh_from_live_that_drops_the_marker_takes_a_new_record(): void {
		( new Baseline( $this->environment( self::COPY ) ) )->take();
		unset( $this->options[ Baseline::MARKER ], $this->options[ Baseline::OPTION ] );
		$copy = new Baseline( $this->environment( self::COPY ) );

		$this->assertFalse( $copy->exists() );
		$copy->maybe_take();
		$this->assertTrue( $copy->exists() );
	}

	public function test_the_record_holds_hashes_only_and_leaves_noise_out(): void {
		( new Baseline( $this->environment( self::COPY ) ) )->maybe_take();
		$record = $this->options[ Baseline::OPTION ];

		$this->assertSame( array( 'blogname', 'woocommerce_stripe_settings' ), array_keys( $record['options'] ), 'Transients, cron, active plugins and the plugin\'s own settings are left out.' );
		$this->assertStringNotContainsString( 'testmode', serialize( $record ), 'No option value is stored.' );
		$this->assertSame( array( 'a/a.php' => '1.0', 'b/b.php' => '2.0' ), $record['plugins'] );
		$this->assertSame( 'twentytwentyfour', $record['theme'] );
		$this->assertArrayHasKey( 'editor', $record['roles'] );
	}

	public function test_a_record_from_another_address_is_replaced(): void {
		( new Baseline( $this->environment( 'other.example.test' ) ) )->maybe_take();
		$old = $this->options[ Baseline::OPTION ]['domain'];

		( new Baseline( $this->environment( self::COPY ) ) )->maybe_take();

		$this->assertNotSame( $old, $this->options[ Baseline::OPTION ]['domain'] );
	}

	public function test_there_is_no_report_before_a_record_exists(): void {
		$this->assertSame( array(), $this->report( $this->environment( self::COPY ) )->compute() );
	}

	public function test_a_report_names_added_changed_and_removed_options_and_hides_secrets(): void {
		$environment = $this->environment( self::COPY );
		( new Baseline( $environment ) )->take();

		$this->rows['blogname']                    = 'Shop (new look)';
		$this->rows['axle_new_setting']            = 'on';
		$this->rows['payment_api_key']             = 'sk_live_123';
		$this->rows['big']                         = array( 1, 2, 3 );
		unset( $this->rows['woocommerce_stripe_settings'] );
		$this->sync_options();
		$this->options['payment_api_key'] = 'sk_live_123';

		$report = $this->report( $environment )->compute();
		$rows   = array_column( $report['options'], null, 'name' );

		$this->assertSame( 'changed', $rows['blogname']['change'] );
		$this->assertSame( 'Shop (new look)', $rows['blogname']['value'] );
		$this->assertSame( 'added', $rows['axle_new_setting']['change'] );
		$this->assertSame( 'removed', $rows['woocommerce_stripe_settings']['change'] );
		$this->assertTrue( $rows['payment_api_key']['secret'] );
		$this->assertNull( $rows['payment_api_key']['value'], 'A secret value is never read into the report.' );
		$this->assertSame( 'array, 3 items', $rows['big']['value'] );
	}

	public function test_the_ignore_list_is_applied_in_the_query_so_transients_cannot_fill_the_limit(): void {
		$likes = Baseline::sql_likes( array( '_transient_*', 'cron', 'widget_*_cache', 'a?b', 'x[y]', '' ) );

		$this->assertSame( array( '\\_transient\\_%', 'cron', 'widget\\_%\\_cache' ), $likes );
	}

	public function test_a_scan_that_hits_the_row_limit_says_so_and_never_calls_missing_rows_removed(): void {
		Filters\expectApplied( 'axle_staging_guard_changes_option_limit' )->andReturn( 100 );

		$environment = $this->environment( self::COPY );
		( new Baseline( $environment ) )->take();

		$this->assertFalse( $this->report( $environment )->compute()['cut'] );

		for ( $i = 0; $i < 120; $i++ ) {
			$this->rows[ sprintf( 'zz_extra_%03d', $i ) ] = 'x';
		}
		$this->sync_options();

		$report = $this->report( $environment )->compute();

		$this->assertTrue( $report['cut'] );
		$this->assertSame( array(), array_filter( $report['options'], fn( $row ) => 'removed' === $row['change'] ) );
	}

	public function test_noise_options_never_show_up(): void {
		$environment = $this->environment( self::COPY );
		( new Baseline( $environment ) )->take();

		$this->rows['_transient_feed_abc'] = 'new noise';
		$this->rows['cron']                = array( 2 );

		$this->assertSame( array(), $this->report( $environment )->compute()['options'] );
	}

	public function test_a_filter_can_ignore_more_options(): void {
		$environment = $this->environment( self::COPY );
		( new Baseline( $environment ) )->take();
		$this->rows['blogname'] = 'Changed';

		Filters\expectApplied( 'axle_staging_guard_changes_ignored_options' )->andReturnUsing(
			static function ( array $patterns ): array {
				$patterns[] = 'blog*';
				return $patterns;
			}
		);

		$this->assertSame( array(), $this->report( $environment )->compute()['options'] );
	}

	public function test_plugins_theme_and_roles(): void {
		$environment = $this->environment( self::COPY );
		$this->options['active_plugins'] = array( 'a/a.php' );
		( new Baseline( $environment ) )->take();

		$this->plugins['a/a.php'] = '1.1';
		$this->plugins['c/c.php'] = '3.0';
		unset( $this->plugins['b/b.php'] );
		$this->options['active_plugins'] = array( 'c/c.php' );
		$this->options['stylesheet']     = 'astra';
		$this->roles['shop_manager']     = array( 'manage_options' => true );
		$this->roles['editor']['publish_pages'] = true;

		$report = $this->report( $environment )->compute();
		$plugins = array();
		foreach ( $report['plugins'] as $row ) {
			$plugins[ $row['slug'] . ':' . $row['change'] ] = $row;
		}

		$this->assertSame( '1.0', $plugins['a:updated']['from'] );
		$this->assertSame( '1.1', $plugins['a:updated']['to'] );
		$this->assertArrayHasKey( 'a:deactivated', $plugins );
		$this->assertArrayHasKey( 'c:added', $plugins );
		$this->assertArrayHasKey( 'c:activated', $plugins );
		$this->assertArrayHasKey( 'b:removed', $plugins );
		$this->assertSame( array( 'from' => 'twentytwentyfour', 'to' => 'astra' ), $report['theme'] );
		$this->assertSame(
			array(
				array( 'role' => 'editor', 'change' => 'changed' ),
				array( 'role' => 'shop_manager', 'change' => 'added' ),
			),
			$report['roles']
		);
	}

	public function test_content_lists_only_posts_the_user_may_edit_and_marks_the_site_editor(): void {
		$environment = $this->environment( self::COPY );
		( new Baseline( $environment ) )->take();

		$this->posts    = array(
			new \WP_Post( array( 'ID' => 5, 'post_title' => 'About', 'post_type' => 'page', 'post_status' => 'publish', 'post_modified_gmt' => '2026-12-18 10:00:00' ) ),
			new \WP_Post( array( 'ID' => 6, 'post_title' => 'Private memo', 'post_type' => 'post', 'post_status' => 'private', 'post_modified_gmt' => '2026-12-18 10:00:00' ) ),
			new \WP_Post( array( 'ID' => 7, 'post_title' => 'Header', 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_modified_gmt' => '2026-12-18 10:00:00' ) ),
		);
		$this->editable = array( 5, 7 );

		$content = $this->report( $environment )->compute()['content'];

		$this->assertSame( array( 5, 7 ), array_column( $content, 'id' ), 'A title the user cannot open is not listed.' );
		$this->assertFalse( $content[0]['site_editor'] );
		$this->assertTrue( $content[1]['site_editor'] );
	}

	public function test_a_bad_secret_pattern_hides_the_value(): void {
		Filters\expectApplied( 'axle_staging_guard_changes_secret_pattern' )->andReturn( '/(unclosed' );

		$this->assertTrue( Report::looks_secret( 'blogname' ) );
	}

	public function test_secret_names(): void {
		foreach ( array( 'stripe_secret_key', 'mailer_password', 'x_api_key', 'site_license', 'auth_token' ) as $name ) {
			$this->assertTrue( Report::looks_secret( $name ), $name );
		}
		foreach ( array( 'blogname', 'permalink_structure', 'show_on_front' ) as $name ) {
			$this->assertFalse( Report::looks_secret( $name ), $name );
		}
	}

	public function test_the_script_leaves_test_mode_switches_and_the_copy_address_as_comments(): void {
		$this->options['woocommerce_stripe_settings'] = array( 'testmode' => 'yes' );
		$this->options['siteurl']                     = 'https://staging.example.test';
		$this->options['home']                        = 'https://staging.example.test';
		$this->options['blogname']                    = 'Shop';

		$script = Handoff::script(
			array(
				'options' => array(
					array( 'name' => 'woocommerce_stripe_settings', 'change' => 'changed', 'secret' => false, 'guard' => true ),
					array( 'name' => 'siteurl', 'change' => 'changed', 'secret' => false, 'guard' => false ),
					array( 'name' => 'home', 'change' => 'changed', 'secret' => false ),
					array( 'name' => 'blogname', 'change' => 'changed', 'secret' => false, 'guard' => false ),
				),
			)
		);

		$this->assertStringContainsString( '# Skipped, switched by test mode on this copy: woocommerce_stripe_settings', $script );
		$this->assertStringContainsString( '# Skipped, this is the address of the copy: siteurl', $script );
		$this->assertStringContainsString( '# Skipped, this is the address of the copy: home', $script );
		$this->assertStringNotContainsString( 'wp option update \'siteurl\'', $script );
		$this->assertStringNotContainsString( 'testmode', $script );
		$this->assertStringContainsString( "wp option update 'blogname' 'Shop'", $script );
	}

	public function test_the_script_skip_list_has_a_filter(): void {
		Filters\expectApplied( 'axle_staging_guard_changes_script_skip' )->andReturn( array( 'blogname' ) );
		$this->options['blogname'] = 'Shop';

		$script = Handoff::script( array( 'options' => array( array( 'name' => 'blogname', 'change' => 'changed', 'secret' => false ) ) ) );

		$this->assertStringContainsString( '# Skipped, this is the address of the copy: blogname', $script );
	}

	public function test_secret_keys_inside_an_array_option_are_found(): void {
		$this->assertTrue( Report::has_secret_key( array( 'testmode' => 'yes', 'test_secret_key' => 'sk_test_1' ) ) );
		$this->assertTrue( Report::has_secret_key( array( 'gateway' => array( 'webhook_secret' => 'x' ) ) ) );
		$this->assertTrue( Report::has_secret_key( (object) array( 'password' => 'x' ) ) );
		$this->assertFalse( Report::has_secret_key( array( 'testmode' => 'yes', 'title' => 'Card' ) ) );
		$this->assertFalse( Report::has_secret_key( 'plain' ) );
	}

	public function test_an_array_option_with_a_secret_key_is_hidden_in_the_report_and_the_script(): void {
		$environment = $this->environment( self::COPY );
		( new Baseline( $environment ) )->take();

		$this->rows['gateway_settings'] = array( 'title' => 'Card', 'test_secret_key' => 'sk_test_123' );
		$this->sync_options();

		$report = $this->report( $environment )->compute();
		$rows   = array_column( $report['options'], null, 'name' );

		$this->assertTrue( $rows['gateway_settings']['secret'] );
		$this->assertNull( $rows['gateway_settings']['value'] );

		$script = Handoff::script(
			array( 'options' => array( array( 'name' => 'gateway_settings', 'change' => 'added', 'secret' => false ) ) )
		);

		$this->assertStringNotContainsString( 'sk_test_123', $script );
		$this->assertStringContainsString( '# Skipped, a key inside looks like a secret: gateway_settings', $script );
	}

	public function test_the_script_carries_settings_and_leaves_secrets_and_content_as_comments(): void {
		$this->options['blogname']  = "O'Brien's shop";
		$this->options['big']       = array( 'a' => 1 );
		$this->options['mail_pass'] = 'hunter2';

		$script = Handoff::script(
			array(
				'options' => array(
					array( 'name' => 'blogname', 'change' => 'changed', 'secret' => false ),
					array( 'name' => 'big', 'change' => 'added', 'secret' => false ),
					array( 'name' => 'mail_pass', 'change' => 'changed', 'secret' => true ),
					array( 'name' => 'old_setting', 'change' => 'removed', 'secret' => false ),
				),
				'plugins' => array(
					array( 'slug' => 'a', 'change' => 'activated', 'from' => '1', 'to' => '1' ),
					array( 'slug' => 'b', 'change' => 'updated', 'from' => '1', 'to' => '2' ),
				),
				'theme'   => array( 'from' => 'x', 'to' => 'astra' ),
				'roles'   => array( array( 'role' => 'editor', 'change' => 'changed' ) ),
				'content' => array(
					array( 'id' => 9, 'title' => "Line one\nrm -rf /", 'type' => 'page', 'site_editor' => false ),
					array( 'id' => 10, 'title' => 'Header', 'type' => 'wp_template_part', 'site_editor' => true ),
				),
			)
		);

		$this->assertStringContainsString( "wp option update 'blogname' 'O'\\''Brien'\\''s shop'", $script );
		$this->assertStringContainsString( "wp option update 'big' '{\"a\":1}' --format=json", $script );
		$this->assertStringContainsString( "wp option delete 'old_setting'", $script );
		$this->assertStringContainsString( '# Skipped, the name looks like a secret: mail_pass', $script );
		$this->assertStringNotContainsString( 'hunter2', $script );
		$this->assertStringContainsString( "wp plugin activate 'a'", $script );
		$this->assertStringContainsString( '# Plugin b went from 1 to 2.', $script );
		$this->assertStringContainsString( "wp theme activate 'astra'", $script );
		$this->assertStringContainsString( '# Role editor was changed.', $script );
		$this->assertStringContainsString( '# page #9 "Line one rm -rf /" was edited.', $script );
		$this->assertStringContainsString( '(export it from the Site Editor)', $script );
		$this->assertDoesNotMatchRegularExpression( '/^rm -rf/m', $script, 'A title can never start a command.' );
	}

	public function test_the_count_adds_every_kind(): void {
		$this->assertSame( 5, Report::count( array( 'options' => array( 1, 2 ), 'plugins' => array( 1 ), 'theme' => array( 'from' => 'a', 'to' => 'b' ), 'roles' => array(), 'content' => array( 1 ) ) ) );
	}
}
