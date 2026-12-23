<?php
/**
 * Catches a staging database that was pushed to the live site.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Live;

use AryanX\Axle\StagingGuard\Admin\SettingsPage;
use AryanX\Axle\StagingGuard\Cron\Tasks;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Service;
use AryanX\Axle\StagingGuard\Settings;
use AryanX\Axle\StagingGuard\TestMode\Adapters;
use AryanX\Axle\StagingGuard\TestMode\Recipe;

defined( 'ABSPATH' ) || exit;

/**
 * A guarded copy stamps its database on its first request. The live site
 * keeps a note of its own values for the switches a copy tends to change:
 * the test-mode switches of the supported plugins, "Discourage search
 * engines", the password gate and the held tasks. Both travel in the
 * plugin's settings option, so both come along with every copy of the
 * database, in either direction.
 *
 * When the live site sees a copy's stamp, the database it runs on was last
 * running on a copy: staging was pushed to live. The first request after
 * the push compares the values with the note live kept before the copy was
 * made, names what came from the copy, and fires an action. Tools > Staging
 * Guard and Site Health show it, and one click puts the live values back,
 * with Undo. Test-mode values the copy's recipe wrote are found from its own
 * record, with or without a stamp (see Recipe::leftovers()).
 *
 * Nothing is changed on the live site until a person asks. A value someone
 * changed since the push is left alone, and a switch live had on already is
 * not named.
 */
final class PushCheck implements Service {

	/**
	 * Keys of the findings that are not plugins' test-mode switches.
	 */
	public const SEARCH = 'search-engines';
	public const GATE   = 'password-gate';
	public const HELD   = 'held-tasks';

	private const NOTED = 'axle_sg_live_values_noted';

	/**
	 * Options whose change means the live values are noted again: blog_public and the supported plugins' options.
	 *
	 * @var array<string, true>|null
	 */
	private ?array $watched = null;

	/**
	 * Whether this class is writing values itself, so the writes are not noted as the live site's own.
	 *
	 * @var bool
	 */
	private bool $writing = false;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Environment detection.
	 *
	 * @var Environment
	 */
	private Environment $environment;

	/**
	 * The test-mode recipe.
	 *
	 * @var Recipe
	 */
	private Recipe $recipe;

	/**
	 * The scheduled tasks.
	 *
	 * @var Tasks
	 */
	private Tasks $tasks;

	/**
	 * Sets up the check.
	 *
	 * @param Settings    $settings    Saved settings.
	 * @param Environment $environment Environment detection.
	 * @param Recipe      $recipe      The test-mode recipe.
	 * @param Tasks       $tasks       The scheduled tasks.
	 */
	public function __construct( Settings $settings, Environment $environment, Recipe $recipe, Tasks $tasks ) {
		$this->settings    = $settings;
		$this->environment = $environment;
		$this->recipe      = $recipe;
		$this->tasks       = $tasks;
	}

	/**
	 * Hooks the stamp, the check and the note of live values.
	 */
	public function register(): void {
		// After the recipe switches a copy on init 1, so the copy's stamp comes after its switches.
		add_action( 'init', array( $this, 'check' ), 3 );
		add_action( 'admin_init', array( $this, 'recheck' ) );
		// A lock set on this domain means this database is the live site's own from now on.
		add_action( 'axle_staging_guard_production_locked', array( $this, 'keep' ) );
		add_action( 'axle_staging_guard_settings_saved', array( $this, 'note_live_values' ) );
		add_action( 'updated_option', array( $this, 'option_changed' ) );
		add_action( 'added_option', array( $this, 'option_changed' ) );
	}

	/**
	 * Stamps a copy, or looks for a copy's stamp on the live site. Runs on every request.
	 */
	public function check(): void {
		if ( wp_installing() ) {
			return;
		}

		if ( $this->environment->is_guarded() ) {
			$this->stamp();
			return;
		}

		$stamp = $this->stamp_found();
		if ( ! $stamp ) {
			if ( ! $this->live_values() ) {
				$this->note_live_values();
			}
			return;
		}

		$record = (array) $this->settings->get( 'push' );
		if ( (int) ( $record['copy_at'] ?? -1 ) === (int) $stamp['at'] ) {
			return;
		}

		$found = $this->findings( false );
		if ( ! $found ) {
			// The copy changed nothing that matters here.
			$this->keep();
			return;
		}

		$this->settings->update(
			array(
				'push' => array(
					'at'      => time(),
					'copy_at' => (int) $stamp['at'],
					'items'   => array_keys( $found ),
				),
			),
			false
		);

		/**
		 * Fires on the first request on the live site after a staging database came back to it.
		 *
		 * @param array $found Finding id => label, kind, now, back, restorable and how. Ids are test-mode item ids, search-engines, password-gate or held-tasks.
		 */
		do_action( 'axle_staging_guard_staging_values_found', $found );
	}

	/**
	 * On the live site's admin requests: lets a push go once nothing from it is
	 * left, and notes the live values again once a day, for plugins set up since.
	 */
	public function recheck(): void {
		if ( $this->environment->is_guarded() ) {
			return;
		}

		if ( $this->stamp_found() ) {
			if ( ! $this->findings( false ) ) {
				$this->keep();
			}
			return;
		}

		if ( false === get_transient( self::NOTED ) ) {
			set_transient( self::NOTED, 1, DAY_IN_SECONDS );
			$this->note_live_values();
		}
	}

	/**
	 * Notes the live values again when one of them is saved. Hooked to `updated_option` and `added_option`.
	 *
	 * @param mixed $option Option name.
	 */
	public function option_changed( $option ): void {
		// The adapters have translated labels, which must not load before init. A copy never notes anything.
		if ( ! is_string( $option ) || ! did_action( 'init' ) || $this->environment->is_guarded() ) {
			return;
		}

		if ( null === $this->watched ) {
			$this->watched = array( 'blog_public' => true );
			foreach ( Adapters::all() as $adapter ) {
				foreach ( $adapter['changes'] as $change ) {
					$this->watched[ $change['option'] ] = true;
				}
			}
		}

		if ( isset( $this->watched[ $option ] ) ) {
			$this->note_live_values();
		}
	}

	/**
	 * Stamps this copy's database once, so the live site can tell when it comes back.
	 */
	private function stamp(): void {
		$domain = Environment::hash( $this->environment->domain() );
		$stamp  = (array) $this->settings->get( 'copy_stamp' );

		if ( ( $stamp['domain'] ?? '' ) === $domain ) {
			return;
		}

		// A hash, like the production lock, so a search-replace on the way back cannot rewrite it.
		$this->settings->update(
			array(
				'copy_stamp' => array(
					'at'     => time(),
					'domain' => $domain,
				),
			),
			false
		);
	}

	/**
	 * The stamp of the copy this database last ran on, on the live site.
	 *
	 * @return array{at: int, domain: string}|null
	 */
	public function stamp_found(): ?array {
		$stamp = (array) $this->settings->get( 'copy_stamp' );

		return isset( $stamp['at'], $stamp['domain'] ) ? array(
			'at'     => (int) $stamp['at'],
			'domain' => (string) $stamp['domain'],
		) : null;
	}

	/**
	 * The live site's own values, as noted before a copy was made.
	 *
	 * Read from the database, so every key may be missing: blog_public, gate_enabled, cron_held and
	 * adapters (item id => mode and changes, each change option, path, had and value).
	 *
	 * @return array
	 */
	public function live_values(): array {
		return (array) $this->settings->get( 'live_values' );
	}

	/**
	 * Notes the live site's values. Live only, and never while a copy's values are here.
	 */
	public function note_live_values(): void {
		if ( $this->writing || $this->environment->is_guarded() || $this->stamp_found() ) {
			return;
		}

		$values = $this->current_values();
		if ( $values !== $this->live_values() ) {
			$this->settings->update( array( 'live_values' => $values ), false );
		}
	}

	/**
	 * The values a copy tends to change, as they are now.
	 *
	 * Only the one switch of each plugin is read, never its keys.
	 *
	 * @return array{blog_public: string, gate_enabled: bool, cron_held: string[], adapters: array<string, array{mode: string, changes: array}>}
	 */
	private function current_values(): array {
		$values = array(
			'blog_public'  => (string) get_option( 'blog_public', '1' ),
			'gate_enabled' => (bool) $this->settings->get( 'gate_enabled' ),
			'cron_held'    => self::sorted( (array) $this->settings->get( 'cron_held' ) ),
			'adapters'     => array(),
		);

		foreach ( Adapters::all() as $id => $adapter ) {
			$mode = Adapters::mode( $adapter );
			if ( 'missing' === $mode ) {
				continue;
			}

			$changes = array();
			foreach ( $adapter['changes'] as $change ) {
				$had       = false;
				$value     = Adapters::read( get_option( $change['option'] ), $change['path'], $had );
				$changes[] = array(
					'option' => $change['option'],
					'path'   => $change['path'],
					'had'    => $had,
					'value'  => $had ? $value : null,
				);
			}

			$values['adapters'][ $id ] = array(
				'mode'    => $mode,
				'changes' => $changes,
			);
		}

		return $values;
	}

	/**
	 * What came to the live site from a copy, and what one click can put back.
	 *
	 * Test-mode values the copy's recipe wrote are always found. The other
	 * switches only while a copy's stamp is here, and only when the live
	 * site's note says it had them off.
	 *
	 * @param bool $check_user Whether to leave out what the current user does not manage.
	 * @return array<string, array{label: string, kind: string, now: string, back: string, restorable: bool, how: string}>
	 */
	public function findings( bool $check_user = true ): array {
		$found = array();

		if ( $this->environment->is_guarded() ) {
			return $found;
		}

		foreach ( $this->recipe->leftovers( $check_user ) as $id => $left ) {
			$found[ $id ] = $this->adapter_finding( (string) $id, true );
		}

		if ( ! $this->stamp_found() ) {
			return $found;
		}

		$before = $this->live_values();

		foreach ( Adapters::all() as $id => $adapter ) {
			if ( isset( $found[ $id ] ) || ( $check_user && ! Adapters::user_can( $id, $adapter ) ) || ! Adapters::is_test( $adapter ) ) {
				continue;
			}

			$was = $before['adapters'][ $id ] ?? null;
			// Live was in test mode before the copy too, or the note is from before the plugin was set up: nothing to say.
			if ( $before && ( ! is_array( $was ) || 'live' !== ( $was['mode'] ?? '' ) ) ) {
				continue;
			}

			$found[ $id ] = $this->adapter_finding( $id, is_array( $was ) && ! empty( $was['changes'] ) );
		}

		$may = ! $check_user || current_user_can( SettingsPage::capability() );

		if ( $may && '0' === (string) get_option( 'blog_public', '1' ) && '0' !== ( $before['blog_public'] ?? '1' ) ) {
			$found[ self::SEARCH ] = array(
				'label'      => __( 'Search engines', 'axle-staging-guard' ),
				'kind'       => 'search',
				'now'        => __( '"Discourage search engines" is on, so the live site drops out of search results.', 'axle-staging-guard' ),
				'back'       => __( 'Search engines are welcome again.', 'axle-staging-guard' ),
				'restorable' => isset( $before['blog_public'] ),
				'how'        => __( 'Turn it off under Settings > Reading.', 'axle-staging-guard' ),
			);
		}

		if ( $may && isset( $before['gate_enabled'] ) && (bool) $this->settings->get( 'gate_enabled' ) && ! $before['gate_enabled'] ) {
			$found[ self::GATE ] = array(
				'label'      => __( 'Password gate', 'axle-staging-guard' ),
				'kind'       => 'gate',
				'now'        => __( 'Turned on, on the copy. It never runs on the live site, but every new copy would start with the copy\'s gate.', 'axle-staging-guard' ),
				'back'       => __( 'Off, as the live site had it.', 'axle-staging-guard' ),
				'restorable' => true,
				'how'        => '',
			);
		}

		$held    = self::sorted( (array) $this->settings->get( 'cron_held' ) );
		$changed = isset( $before['cron_held'] ) && self::sorted( (array) $before['cron_held'] ) !== $held;
		if ( $may && $changed ) {
			$found[ self::HELD ] = array(
				'label'      => __( 'Held tasks', 'axle-staging-guard' ),
				'kind'       => 'held',
				'now'        => $held
					? sprintf(
						/* translators: %s: names of scheduled tasks, separated by commas. */
						__( 'The copy changed which tasks every copy holds. Now: %s. The live site still runs them all.', 'axle-staging-guard' ),
						self::names( $held )
					)
					: __( 'The copy stopped holding the tasks the live site chose, so every new copy would run them.', 'axle-staging-guard' ),
				'back'       => (array) $before['cron_held']
					? sprintf(
						/* translators: %s: names of scheduled tasks, separated by commas. */
						__( 'The live site\'s list: %s.', 'axle-staging-guard' ),
						self::names( (array) $before['cron_held'] )
					)
					: __( 'None held, as the live site had it.', 'axle-staging-guard' ),
				'restorable' => true,
				'how'        => '',
			);
		}

		return $found;
	}

	/**
	 * A finding for a plugin's test-mode switch.
	 *
	 * @param string $id         Item id.
	 * @param bool   $restorable Whether its live value is known.
	 * @return array{label: string, kind: string, now: string, back: string, restorable: bool, how: string}
	 */
	private function adapter_finding( string $id, bool $restorable ): array {
		$adapter = (array) Adapters::get( $id );
		$mail    = 'mail' === ( $adapter['kind'] ?? '' );

		return array(
			'label'      => (string) ( $adapter['label'] ?? $id ),
			'kind'       => $mail ? 'mail' : 'test',
			'now'        => $mail ? __( 'Sends no email: the live site\'s order emails and password resets do not go out.', 'axle-staging-guard' ) : __( 'In test mode: real payments through it fail.', 'axle-staging-guard' ),
			'back'       => $mail ? __( 'Sends email again.', 'axle-staging-guard' ) : __( 'Live mode, as before the copy.', 'axle-staging-guard' ),
			'restorable' => $restorable,
			'how'        => __( 'Switch it back in the plugin\'s own settings.', 'axle-staging-guard' ),
		);
	}

	/**
	 * Held tasks that came from the copy and are overdue here, so they run on the next cron run.
	 *
	 * @return string[]
	 */
	public function overdue_held(): array {
		$held = (array) $this->settings->get( 'cron_held' );
		if ( ! $held ) {
			return array();
		}

		$overdue = array();
		foreach ( $this->tasks->hooks() as $hook => $row ) {
			if ( in_array( $hook, $held, true ) && $row['next'] <= time() ) {
				$overdue[] = (string) $hook;
			}
		}

		return $overdue;
	}

	/**
	 * Puts back every live value one click can: the recipe's values, the plugins' switches, search engines, the gate and the held list.
	 *
	 * Live only. Undo can bring the copy's values back for ten minutes (filterable).
	 *
	 * @param bool $only_allowed Whether to touch only what the current user manages. False for WP-CLI.
	 * @return array{restored: string[], failed: string[], left: string[]} Put back, put back but the plugin still reads test mode, and named but not put back.
	 */
	public function restore( bool $only_allowed = true ): array {
		$result = array(
			'restored' => array(),
			'failed'   => array(),
			'left'     => array(),
		);
		$found  = $this->findings( $only_allowed );

		if ( ! $found || $this->environment->is_guarded() ) {
			return $result;
		}

		$this->writing = true;
		$from_recipe   = $this->recipe->restore_live( $only_allowed, false );
		$result        = array_merge( $result, $from_recipe );
		$before        = $this->live_values();
		$undo          = array();

		foreach ( $found as $id => $finding ) {
			if ( in_array( $id, $from_recipe['restored'], true ) || in_array( $id, $from_recipe['failed'], true ) ) {
				continue;
			}

			if ( ! $finding['restorable'] ) {
				$result['left'][] = $id;
				continue;
			}

			if ( self::SEARCH === $id ) {
				$undo['blog_public'] = (string) get_option( 'blog_public' );
				update_option( 'blog_public', (string) $before['blog_public'] );
			} elseif ( self::GATE === $id ) {
				$undo['gate_enabled'] = (bool) $this->settings->get( 'gate_enabled' );
				$this->settings->update( array( 'gate_enabled' => (bool) $before['gate_enabled'] ), false );
			} elseif ( self::HELD === $id ) {
				$undo['cron_held'] = array_values( (array) $this->settings->get( 'cron_held' ) );
				$this->settings->update( array( 'cron_held' => array_values( (array) $before['cron_held'] ) ), false );
			} else {
				$undo['adapters'][ $id ] = $this->put_adapter_back( (array) $before['adapters'][ $id ]['changes'], $id );
				$adapter                 = Adapters::get( $id );
				if ( null !== $adapter && Adapters::is_test( $adapter ) ) {
					$result['failed'][] = $id;
					continue;
				}
			}

			$result['restored'][] = $id;
		}

		$this->settings->update(
			array(
				'push_undo' => array(
					'at'     => time(),
					'values' => $undo,
					'stamp'  => $this->settings->get( 'copy_stamp' ),
					'push'   => $this->settings->get( 'push' ),
				),
			),
			false
		);

		$this->writing = false;

		if ( ! $result['left'] ) {
			$this->forget();
		}

		/**
		 * Fires after a person puts back the live values of settings a copy left on the live site.
		 *
		 * @param string[] $items Ids put back: test-mode item ids, search-engines, password-gate or held-tasks.
		 * @param string[] $still Test-mode item ids the plugin still reads as test mode.
		 */
		do_action( 'axle_staging_guard_live_values_restored', $result['restored'], $result['failed'] );

		return $result;
	}

	/**
	 * Writes the live site's noted values of one plugin back.
	 *
	 * A value someone changed since the push is left alone: only the ones that still read test mode are written.
	 *
	 * @param array  $changes    Noted changes: option, path, had and value.
	 * @param string $only_where Id of an adapter: write a change only while its value still reads the adapter's test value. Empty writes every change.
	 * @return array The same changes with the values that were there before, for Undo.
	 */
	private function put_adapter_back( array $changes, string $only_where = '' ): array {
		$undo = array();

		foreach ( $changes as $change ) {
			$option  = get_option( (string) $change['option'] );
			$path    = (array) $change['path'];
			$present = false;
			$now     = Adapters::read( $option, $path, $present );

			if ( '' !== $only_where && ! $this->still_reads_test( $only_where, (string) $change['option'], $path, $present, $now ) ) {
				continue;
			}

			$undo[] = array(
				'option' => (string) $change['option'],
				'path'   => $path,
				'had'    => $present,
				'value'  => $present ? $now : null,
			);

			update_option( (string) $change['option'], ! empty( $change['had'] ) ? Adapters::write( $option, $path, $change['value'] ) : Adapters::remove( $option, $path ) );
		}

		return $undo;
	}

	/**
	 * Whether one value of an adapter still holds the test value the copy wrote.
	 *
	 * @param string $id      Adapter id.
	 * @param string $option  Option name.
	 * @param array  $path    Path inside the option.
	 * @param bool   $present Whether the value exists.
	 * @param mixed  $now     The value now.
	 * @return bool
	 */
	private function still_reads_test( string $id, string $option, array $path, bool $present, $now ): bool {
		$adapter = Adapters::get( $id );

		foreach ( null === $adapter ? array() : $adapter['changes'] as $change ) {
			if ( $change['option'] === $option && $change['path'] === $path ) {
				return $present && Adapters::same( $now, $change['test'] );
			}
		}

		// A change the adapter no longer lists is not ours to judge: write it as noted.
		return true;
	}

	/**
	 * Brings back what the last restore() changed, within the Undo window.
	 *
	 * @param bool $only_allowed Whether the current user must manage every item. False for WP-CLI.
	 * @return true|\WP_Error
	 */
	public function undo( bool $only_allowed = true ) {
		$undo   = (array) $this->settings->get( 'push_undo' );
		$recent = isset( $undo['at'] ) && time() - (int) $undo['at'] <= $this->recipe->restore_undo_seconds();

		if ( ! $recent ) {
			return $this->recipe->undo_restore( $only_allowed );
		}

		// The stamp goes back first: the copy's values are about to be written, and they must not become the live site's note.
		$this->settings->update(
			array(
				'copy_stamp' => (array) ( $undo['stamp'] ?? array() ),
				'push'       => (array) ( $undo['push'] ?? array() ),
				'push_undo'  => array(),
			),
			false
		);

		$this->writing = true;
		$this->recipe->undo_restore( $only_allowed );

		$values = (array) ( $undo['values'] ?? array() );
		if ( isset( $values['blog_public'] ) ) {
			update_option( 'blog_public', (string) $values['blog_public'] );
		}

		foreach ( (array) ( $values['adapters'] ?? array() ) as $id => $restore ) {
			$adapter = Adapters::get( (string) $id );
			if ( $only_allowed && ( null === $adapter || ! Adapters::user_can( (string) $id, $adapter ) ) ) {
				continue;
			}
			$this->put_adapter_back( (array) $restore );
		}

		$changes = array();
		foreach ( array( 'gate_enabled', 'cron_held' ) as $key ) {
			if ( array_key_exists( $key, $values ) ) {
				$changes[ $key ] = $values[ $key ];
			}
		}
		if ( $changes ) {
			$this->settings->update( $changes, false );
		}
		$this->writing = false;

		return true;
	}

	/**
	 * Keeps the values as they are: the copy's stamp goes, and the live site notes its values again.
	 *
	 * For a deliberate launch from staging, and after a person sorted things out by hand.
	 * Test-mode values the recipe wrote stay named until they are put back or changed.
	 */
	public function keep(): void {
		$this->forget();
		$this->note_live_values();
	}

	/**
	 * Drops the copy's stamp and the record of the push.
	 */
	private function forget(): void {
		if ( $this->stamp_found() || $this->settings->get( 'push' ) ) {
			$this->settings->update(
				array(
					'copy_stamp' => array(),
					'push'       => array(),
				),
				false
			);
		}
	}

	/**
	 * When the push was first seen on this site.
	 *
	 * @return int Unix time, or 0.
	 */
	public function found_at(): int {
		return (int) ( ( (array) $this->settings->get( 'push' ) )['at'] ?? 0 );
	}

	/**
	 * Hook names, sorted, for comparing lists.
	 *
	 * @param array $hooks Hook names.
	 * @return string[]
	 */
	private static function sorted( array $hooks ): array {
		$hooks = array_values( array_unique( array_map( 'strval', $hooks ) ) );
		sort( $hooks );

		return $hooks;
	}

	/**
	 * Up to five names and a count of the rest.
	 *
	 * @param array $names Names.
	 * @return string
	 */
	private static function names( array $names ): string {
		$names = array_values( array_map( 'strval', $names ) );
		$shown = implode( ', ', array_slice( $names, 0, 5 ) );

		return count( $names ) > 5
			/* translators: 1: names, separated by commas, 2: how many more. */
			? sprintf( __( '%1$s and %2$d more', 'axle-staging-guard' ), $shown, count( $names ) - 5 )
			: $shown;
	}
}
