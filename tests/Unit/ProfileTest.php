<?php
/**
 * Tests for keeping a copy's own settings across a refresh from the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Profile\Profile;
use AryanX\Axle\StagingGuard\Profile\Store;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * A profile file held in memory.
 */
final class MemoryStore extends Store {

	/** @var array<string, array> */
	public array $files = array();

	/** @var int */
	public int $writes = 0;

	public function read( string $domain_hash ): ?array {
		return $this->files[ $domain_hash ] ?? null;
	}

	public function write( string $domain_hash, array $data ): bool {
		$this->files[ $domain_hash ] = json_decode( (string) json_encode( $data ), true );
		++$this->writes;

		return true;
	}

	public function delete( string $domain_hash ): void {
		unset( $this->files[ $domain_hash ] );
	}

	public function exists( string $domain_hash ): bool {
		return isset( $this->files[ $domain_hash ] );
	}

	public function has_files(): bool {
		return (bool) $this->files;
	}
}

final class ProfileTest extends TestCase {

	private const LIVE = 'live.example.test';

	private const COPY = 'staging.example.test';

	private MemoryStore $store;

	protected function setUp(): void {
		parent::setUp();

		$this->store = new MemoryStore();

		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_installing' )->justReturn( false );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_salt' )->justReturn( 'salt-one' );
	}

	/**
	 * A profile for the site at an address, with the production lock on the live address.
	 *
	 * @param string $host This site's address.
	 * @return array{0: Profile, 1: Settings}
	 */
	private function site( string $host ): array {
		Functions\when( 'home_url' )->justReturn( 'https://' . $host );
		$settings = new Settings();

		return array( new Profile( $settings, new Environment( $settings ), $this->store ), $settings );
	}

	/**
	 * The database as a refresh from live leaves it: live's lock and live's values.
	 */
	private function database_from_live(): void {
		$this->options[ Settings::OPTION ] = array( 'production_hash' => Environment::hash( self::LIVE ) );
	}

	/**
	 * Gives the copy its own gate and hosts and takes the profile.
	 */
	private function configure_the_copy(): void {
		$this->database_from_live();
		list( $profile, $settings ) = $this->site( self::COPY );
		$profile->restore_if_needed();
		$settings->update(
			array(
				'gate_enabled'   => true,
				'gate_hash'      => 'hash:open sesame',
				'gate_secret'    => 'a-long-random-secret',
				'gate_links'     => array(
					array(
						'id'        => 'abc',
						'name'      => 'For Priya',
						'expires'   => 4102444800,
						'last_used' => 0,
						'uses'      => 0,
						'by'        => 7,
					),
				),
				'http_allowlist' => array( 'api.example.org' ),
				'cron_held'      => array( 'weekly_export' ),
			)
		);
		$profile->on_saved();
	}

	public function test_a_new_copy_starts_its_profile_from_what_is_there_and_restores_nothing(): void {
		Actions\expectDone( 'axle_staging_guard_profile_restored' )->never();
		$this->database_from_live();

		list( $profile, $settings ) = $this->site( self::COPY );

		$this->assertFalse( $profile->restore_if_needed() );
		$this->assertTrue( $this->store->exists( Environment::hash( self::COPY ) ) );
		$this->assertSame( Environment::hash( self::COPY ), $settings->get( 'copy_profile' )['domain'] );
	}

	public function test_a_refresh_from_live_gets_the_copys_own_settings_back_but_not_the_lock(): void {
		$this->configure_the_copy();
		Actions\expectDone( 'axle_staging_guard_profile_restored' )->once()->with(
			\Mockery::on( static fn( $keys ): bool => in_array( 'gate_links', $keys, true ) && ! in_array( 'production_hash', $keys, true ) )
		);

		// Monday: the database is replaced by live's, and the files stay.
		$this->database_from_live();
		list( $profile, $settings ) = $this->site( self::COPY );

		$this->assertFalse( (bool) $settings->get( 'gate_enabled' ) );
		$this->assertTrue( $profile->restore_if_needed() );

		$this->assertTrue( $settings->get( 'gate_enabled' ) );
		$this->assertSame( 'hash:open sesame', $settings->get( 'gate_hash' ) );
		$this->assertSame( 'a-long-random-secret', $settings->get( 'gate_secret' ) );
		$this->assertSame( 'For Priya', $settings->get( 'gate_links' )[0]['name'] );
		$this->assertSame( array( 'api.example.org' ), $settings->get( 'http_allowlist' ) );
		$this->assertSame( array( 'weekly_export' ), $settings->get( 'cron_held' ) );
		$this->assertSame( Environment::hash( self::LIVE ), $settings->get( 'production_hash' ), 'The live lock stays.' );
		$this->assertTrue( $profile->status()['undo'] );

		$this->assertFalse( $profile->restore_if_needed(), 'Once.' );
	}

	public function test_undo_puts_back_what_the_restore_replaced(): void {
		$this->configure_the_copy();
		$this->database_from_live();
		list( $profile, $settings ) = $this->site( self::COPY );
		$profile->restore_if_needed();

		Actions\expectDone( 'axle_staging_guard_profile_undone' )->once();
		$this->assertTrue( $profile->undo() );

		$this->assertFalse( (bool) $settings->get( 'gate_enabled' ) );
		$this->assertSame( array(), $settings->get( 'gate_links' ) );
		$this->assertFalse( $profile->status()['undo'] );
		$this->assertFalse( $profile->undo(), 'Nothing left to undo.' );
	}

	public function test_keep_hides_the_undo(): void {
		$this->configure_the_copy();
		$this->database_from_live();
		list( $profile ) = $this->site( self::COPY );
		$profile->restore_if_needed();

		$profile->keep();

		$this->assertFalse( $profile->status()['undo'] );
		$this->assertFalse( $profile->undo() );
	}

	public function test_the_password_hash_and_signing_key_are_sealed_in_the_file(): void {
		$this->configure_the_copy();
		$file = (string) json_encode( $this->store->files[ Environment::hash( self::COPY ) ] );

		$this->assertStringNotContainsString( 'hash:open sesame', $file );
		$this->assertStringNotContainsString( 'a-long-random-secret', $file );
		$this->assertStringContainsString( 'For Priya', $file );
	}

	public function test_a_file_made_under_other_salts_gives_back_everything_but_the_sealed_values(): void {
		$this->configure_the_copy();
		Functions\when( 'wp_salt' )->justReturn( 'salt-two' );

		$this->database_from_live();
		list( $profile, $settings ) = $this->site( self::COPY );
		$profile->restore_if_needed();

		$this->assertSame( array( 'api.example.org' ), $settings->get( 'http_allowlist' ) );
		$this->assertSame( '', $settings->get( 'gate_hash' ), 'A password that cannot be opened is not guessed.' );
		$this->assertSame( '', $settings->get( 'gate_secret' ) );
	}

	public function test_a_save_updates_the_file_and_a_link_visit_does_not(): void {
		$this->configure_the_copy();
		list( $profile, $settings ) = $this->site( self::COPY );
		$writes                     = $this->store->writes;

		$links                          = (array) $settings->get( 'gate_links' );
		$links[0]['last_used']          = 1700000000;
		$links[0]['uses']               = 3;
		$settings->update( array( 'gate_links' => $links ), false );
		$profile->on_saved();
		$this->assertSame( $writes, $this->store->writes, 'Only the use counters changed.' );

		$settings->update( array( 'http_allowlist' => array( 'api.example.org', 'hooks.example.org' ) ) );
		$profile->on_saved();
		$this->assertSame( $writes + 1, $this->store->writes );
	}

	public function test_the_live_site_keeps_no_profile_and_restores_nothing(): void {
		$this->options[ Settings::OPTION ] = array( 'production_hash' => Environment::hash( self::LIVE ) );
		$this->store->files['x']           = array( 'settings' => array( 'gate_enabled' => true ) );

		list( $profile, $settings ) = $this->site( self::LIVE );

		$this->assertFalse( $profile->is_on() );
		$this->assertFalse( $profile->restore_if_needed() );
		$this->assertFalse( $profile->save() );
		$this->assertSame( array(), $settings->get( 'copy_profile' ) );
		$this->assertSame( 0, $this->store->writes );
	}

	public function test_a_filter_can_turn_it_off(): void {
		Filters\expectApplied( 'axle_staging_guard_profile_enabled' )->andReturn( false );
		$this->database_from_live();
		list( $profile ) = $this->site( self::COPY );

		$this->assertFalse( $profile->restore_if_needed() );
		$this->assertSame( 0, $this->store->writes );
	}

	public function test_a_filter_cannot_add_live_only_settings_to_the_profile(): void {
		Filters\expectApplied( 'axle_staging_guard_profile_keys' )->andReturn( array( 'gate_ips', 'production_hash', 'copy_stamp', 'nope' ) );
		$this->database_from_live();
		list( $profile ) = $this->site( self::COPY );

		$this->assertSame( array( 'gate_ips' ), $profile->keys() );
	}

	public function test_forget_deletes_the_file_and_the_marker(): void {
		$this->configure_the_copy();
		list( $profile, $settings ) = $this->site( self::COPY );

		$profile->forget();

		$this->assertFalse( $this->store->exists( Environment::hash( self::COPY ) ) );
		$this->assertSame( array( 'forgotten' => true ), $settings->get( 'copy_profile' ) );
	}

	public function test_a_copy_moved_to_another_address_starts_its_own_profile(): void {
		$this->configure_the_copy();
		list( $profile ) = $this->site( 'staging2.example.test' );

		$this->assertFalse( $profile->restore_if_needed() );
		$this->assertTrue( $this->store->exists( Environment::hash( 'staging2.example.test' ) ) );
		$this->assertCount( 2, $this->store->files );
	}

	public function test_a_refresh_that_took_the_uploads_folder_too_is_said_until_hidden(): void {
		$this->configure_the_copy();
		$this->store->files = array();
		$this->database_from_live();
		list( $profile ) = $this->site( self::COPY );

		$this->assertFalse( $profile->restore_if_needed() );
		$this->assertSame( 'none', $profile->status()['missing'] );
		$this->assertFalse( $profile->restore_if_needed() );
		$this->assertSame( 'none', $profile->status()['missing'] );

		$profile->dismiss_missing();
		$this->assertSame( '', $profile->status()['missing'] );
	}

	public function test_a_file_this_site_cannot_find_is_said_apart_from_no_file(): void {
		$this->configure_the_copy();
		$this->database_from_live();
		list( $profile ) = $this->site( 'renamed.example.test' );

		$profile->restore_if_needed();

		$this->assertSame( 'other', $profile->status()['missing'] );
	}

	public function test_nothing_is_said_after_a_restore_or_after_forgetting_the_profile(): void {
		$this->configure_the_copy();
		$this->database_from_live();
		list( $profile ) = $this->site( self::COPY );

		$profile->restore_if_needed();
		$this->assertSame( '', $profile->status()['missing'] );

		$profile->forget();
		$profile->restore_if_needed();
		$this->assertSame( '', $profile->status()['missing'] );
	}

	public function test_a_plugin_first_set_up_on_the_copy_has_nothing_to_miss(): void {
		$this->database_from_live();
		list( $profile, $settings ) = $this->site( self::COPY );
		$settings->update( array( 'copy_profile' => array( 'fresh' => Environment::hash( self::COPY ) ) ) );

		$profile->restore_if_needed();

		$this->assertSame( '', $profile->status()['missing'] );
	}

	public function test_a_mark_set_on_the_live_site_does_not_silence_its_copy(): void {
		$this->database_from_live();
		list( $profile, $settings ) = $this->site( self::COPY );
		$settings->update( array( 'copy_profile' => array( 'fresh' => Environment::hash( 'example.test' ) ) ) );

		$profile->restore_if_needed();

		$this->assertSame( 'none', $profile->status()['missing'] );
	}
}
