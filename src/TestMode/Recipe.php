<?php
/**
 * The test-mode recipe: what a fresh copy of the live site switches to test mode.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\TestMode;

use AryanX\Axle\StagingGuard\Admin\Html;
use AryanX\Axle\StagingGuard\Admin\SettingsPage;
use AryanX\Axle\StagingGuard\Environment;
use AryanX\Axle\StagingGuard\Http\Rules;
use AryanX\Axle\StagingGuard\Service;
use AryanX\Axle\StagingGuard\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A person ticks items on the live site. The tick list lives in the database,
 * does nothing on live and travels with every copy of the database. On the
 * first request on a copy each ticked item is switched to test mode once, the
 * old value is kept so it can be undone, and a notice on Tools > Staging Guard
 * says what changed.
 *
 * Only one saved setting of each ticked plugin changes. No plugin is ever
 * activated, deactivated, installed or removed, and an option that does not
 * exist is never created. After a switch the mode is read back the way the
 * plugin reads it: a switch the plugin does not use is a failure, never
 * "test mode". A plugin that cannot be switched with one value (PayPal
 * Payments 4 with the live account connected) is held off the copy instead,
 * at runtime, with nothing written.
 *
 * Nothing here switches anything on the live site: apply() refuses unless the
 * guards are on. On the live site it only looks for test-mode values a copy
 * wrote that came back with its database, and puts the live values back when
 * a person asks.
 */
final class Recipe implements Service {

	public const DISMISS_ACTION = 'axle_staging_guard_test_mode_dismiss';

	private const LOCK = 'axle_staging_guard_test_mode_lock';

	/**
	 * How long "Undo" can put test values back on the live site after they were cleared.
	 */
	private const RESTORE_UNDO_SECONDS = 10 * MINUTE_IN_SECONDS;

	/**
	 * Items held off this copy, worked out once per request on init.
	 *
	 * @var array<string, array{gateways: string[], hosts: string[], note: string}>
	 */
	private array $holds = array();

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
	 * Sets up the recipe.
	 *
	 * @param Settings    $settings    Saved settings.
	 * @param Environment $environment Environment detection.
	 */
	public function __construct( Settings $settings, Environment $environment ) {
		$this->settings    = $settings;
		$this->environment = $environment;
	}

	/**
	 * Registered on copies only: the first-request switch, the holds and the notice.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handle_dismiss' ) );

		// On init, not earlier: the item names are translated, and a translation before init loads the text domain too soon.
		add_action( 'init', array( $this, 'apply_on_first_request' ), 1 );
		add_action( 'init', array( $this, 'start_holds' ), 2 );
	}

	/**
	 * Keeps held plugins off this copy: their gateways leave the checkout and their live API is blocked.
	 *
	 * Nothing is written, so nothing can travel back to the live site.
	 */
	public function start_holds(): void {
		$this->holds = $this->held();

		if ( ! $this->holds ) {
			return;
		}

		// Last, so a gateway another filter adds back still leaves.
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'hold_gateways' ), PHP_INT_MAX );
		add_filter( 'axle_staging_guard_http_decision', array( $this, 'hold_request' ), 10, 2 );
	}

	/**
	 * Ticked items on this copy that cannot be in test mode and are kept off it, with how.
	 *
	 * A held item is one the plugin itself still runs on its live account (for
	 * PayPal Payments 4, the live account is the connected one). Undo on the
	 * copy releases it.
	 *
	 * @return array<string, array{gateways: string[], hosts: string[], note: string}> Item id => hold.
	 */
	public function held(): array {
		// Runs on every request on a copy: nothing ticked means nothing more to read.
		if ( ! $this->state()['items'] || ! $this->environment->is_guarded() || ! $this->is_enabled() ) {
			return array();
		}

		$held = array();
		$done = $this->applied();

		foreach ( $this->ticked() as $id ) {
			$adapter = Adapters::get( $id );
			if ( null === $adapter || empty( $adapter['hold'] ) || 'undone' === ( $done[ $id ]['state'] ?? '' ) ) {
				continue;
			}
			if ( 'live' === Adapters::mode( $adapter ) ) {
				$held[ $id ] = $adapter['hold'];
			}
		}

		return $held;
	}

	/**
	 * Takes held plugins' gateways off the checkout.
	 *
	 * @param mixed $gateways Gateway id => gateway.
	 * @return mixed
	 */
	public function hold_gateways( $gateways ) {
		if ( ! is_array( $gateways ) ) {
			return $gateways;
		}

		foreach ( $this->holds as $hold ) {
			foreach ( array_keys( $gateways ) as $gateway ) {
				foreach ( $hold['gateways'] as $prefix ) {
					if ( 0 === strpos( (string) $gateway, $prefix ) ) {
						unset( $gateways[ $gateway ] );
					}
				}
			}
		}

		return $gateways;
	}

	/**
	 * Blocks requests to a held plugin's live API, in every request mode.
	 *
	 * Renewals, refunds and captures run without a checkout, so taking the
	 * gateway off the checkout alone would not keep the copy off the live account.
	 *
	 * @param array $decision What the request guard decided.
	 * @param mixed $url      The request URL.
	 * @return array
	 */
	public function hold_request( $decision, $url ): array {
		$decision = (array) $decision;
		$host     = (string) ( $decision['host'] ?? Rules::host( (string) $url ) );

		if ( 'block' === ( $decision['action'] ?? '' ) || '' === $host ) {
			return $decision;
		}

		foreach ( $this->holds as $hold ) {
			if ( Rules::matches_any( $host, $hold['hosts'] ) ) {
				$decision['action'] = 'block';
				$decision['reason'] = 'test_mode_hold';
			}
		}

		return $decision;
	}

	/**
	 * Switches the pending items on the first request on a copy.
	 */
	public function apply_on_first_request(): void {
		if ( ! wp_installing() ) {
			$this->apply_pending();
		}
	}

	/**
	 * Whether the feature is on at all.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		/**
		 * Filters whether copies switch ticked items to test mode by themselves.
		 *
		 * It cannot make anything run on the live site.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'axle_staging_guard_test_mode_enabled', true );
	}

	/**
	 * The saved recipe state.
	 *
	 * @return array{items: string[], applied: array, restored: array}
	 */
	private function state(): array {
		$state = (array) $this->settings->get( 'test_mode' );

		return array(
			'items'    => array_values( array_filter( array_map( 'strval', (array) ( $state['items'] ?? array() ) ) ) ),
			'applied'  => (array) ( $state['applied'] ?? array() ),
			'restored' => (array) ( $state['restored'] ?? array() ),
		);
	}

	/**
	 * Saves the state without a "settings saved" action.
	 *
	 * @param array $state Recipe state.
	 */
	private function save_state( array $state ): void {
		$this->settings->update( array( 'test_mode' => $state ), false );
	}

	/**
	 * Identifies this copy. The recipe applies once for each.
	 *
	 * @return string
	 */
	public function copy_id(): string {
		return substr( hash( 'sha256', 'axle-staging-guard-copy|' . $this->environment->domain() ), 0, 16 );
	}

	/**
	 * The ticked items that still exist as adapters.
	 *
	 * @return string[]
	 */
	public function ticked(): array {
		$adapters = Adapters::all();

		return array_values( array_filter( $this->state()['items'], static fn( string $id ): bool => isset( $adapters[ $id ] ) ) );
	}

	/**
	 * Changes the ticked items.
	 *
	 * The person may only add or remove the items they manage. Items they
	 * cannot manage stay as they were, so saving never changes them silently.
	 *
	 * @param string[] $ids         Item ids that should be ticked.
	 * @param bool     $only_allowed Whether to limit changes to items the current user manages. False for WP-CLI.
	 * @return string[] The ticked items now.
	 */
	public function save( array $ids, bool $only_allowed = true ): array {
		$state    = $this->state();
		$old      = $state['items'];
		$adapters = Adapters::all();
		$ids      = array_values( array_unique( array_map( 'sanitize_key', array_map( 'strval', $ids ) ) ) );
		$new      = array();

		foreach ( $adapters as $id => $adapter ) {
			$allowed = ! $only_allowed || Adapters::user_can( $id, $adapter );
			$was     = in_array( $id, $old, true );
			$want    = in_array( $id, $ids, true );

			if ( ! $allowed ) {
				$want = $was;
			} elseif ( $want && ! $was && ! Adapters::is_present( $adapter ) ) {
				// Nothing to switch: the plugin has no saved settings here.
				$want = false;
			}

			if ( $want ) {
				$new[] = $id;
			}

			// Ticking an item again after an Undo lets it switch on the next request.
			if ( $want && ! $was && isset( $state['applied']['items'][ $id ] ) && 'applied' !== ( $state['applied']['items'][ $id ]['state'] ?? '' ) ) {
				unset( $state['applied']['items'][ $id ] );
			}
		}

		// Keep ticked ids whose adapter was removed by a filter, so a filter change loses nothing.
		foreach ( $old as $id ) {
			if ( ! isset( $adapters[ $id ] ) ) {
				$new[] = $id;
			}
		}

		$state['items'] = array_values( array_unique( $new ) );
		$this->save_state( $state );

		if ( $state['items'] !== $old ) {
			/**
			 * Fires after the test-mode recipe changes.
			 *
			 * @param string[] $items The ticked items now.
			 * @param string[] $old   The ticked items before.
			 */
			do_action( 'axle_staging_guard_test_mode_recipe_saved', $state['items'], $old );
		}

		return $state['items'];
	}

	/**
	 * What was done on this copy, by item.
	 *
	 * @return array<string, array>
	 */
	public function applied(): array {
		$applied = $this->state()['applied'];

		if ( ( $applied['copy'] ?? '' ) !== $this->copy_id() ) {
			return array();
		}

		return (array) ( $applied['items'] ?? array() );
	}

	/**
	 * Ticked items that have not been switched on this copy yet.
	 *
	 * @return string[]
	 */
	public function pending(): array {
		$done = $this->applied();

		return array_values( array_filter( $this->ticked(), static fn( string $id ): bool => ! isset( $done[ $id ] ) ) );
	}

	/**
	 * Switches every pending item to test mode. Runs on the first request on a copy.
	 *
	 * @param bool $only_allowed Whether to switch only the items the current user manages. True when a person asks for it on the screen.
	 * @return string[] The items switched.
	 */
	public function apply_pending( bool $only_allowed = false ): array {
		// One saved list is read on every request on a copy. Nothing ticked means nothing more to do.
		if ( ! $this->state()['items'] || ! $this->environment->is_guarded() || ! $this->is_enabled() || ! $this->pending() ) {
			return array();
		}

		// Two first requests at once must not both record "old" values: the second would record the test value.
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			if ( time() - (int) get_option( self::LOCK ) < MINUTE_IN_SECONDS ) {
				return array();
			}
			update_option( self::LOCK, time(), false );
		}

		$done = array();
		foreach ( $this->pending() as $id ) {
			$adapter = Adapters::get( $id );
			if ( $only_allowed && ( null === $adapter || ! Adapters::user_can( $id, $adapter ) ) ) {
				continue;
			}

			$result = $this->apply( $id );
			if ( is_array( $result ) && 'applied' === $result['state'] ) {
				$done[] = $id;
			}
		}

		delete_option( self::LOCK );

		if ( $done ) {
			/**
			 * Fires after a copy switched its ticked items to test mode.
			 *
			 * @param string[] $items The items switched, by id.
			 */
			do_action( 'axle_staging_guard_test_mode_finished', $done );
		}

		return $done;
	}

	/**
	 * Switches one item to test mode and keeps the old value.
	 *
	 * @param string $id Item id.
	 * @return array{state: string, changes: array}|\WP_Error
	 */
	public function apply( string $id ) {
		$adapter = Adapters::get( $id );

		if ( null === $adapter ) {
			return new \WP_Error( 'axle_staging_guard_test_mode_unknown', __( 'That is not a known item.', 'axle-staging-guard' ), array( 'status' => 404 ) );
		}

		if ( ! $this->environment->is_guarded() ) {
			return new \WP_Error( 'axle_staging_guard_test_mode_live', __( 'This is the live site, so nothing is switched to test mode here.', 'axle-staging-guard' ), array( 'status' => 409 ) );
		}

		$changes = array();

		foreach ( $adapter['changes'] as $change ) {
			if ( false === get_option( $change['option'] ) ) {
				continue;
			}

			$option = get_option( $change['option'] );
			$found  = false;
			$old    = Adapters::read( $option, $change['path'], $found );

			if ( $found && Adapters::same( $old, $change['test'] ) ) {
				continue;
			}

			update_option( $change['option'], Adapters::write( $option, $change['path'], $change['test'] ) );

			$changes[] = array(
				'option' => $change['option'],
				'path'   => $change['path'],
				'had'    => $found,
				'old'    => $old,
				'new'    => $change['test'],
			);
		}

		$result = array(
			'state'   => $this->verify( $adapter, (bool) $changes ),
			'changes' => $changes,
		);

		$state = $this->state();
		if ( ( $state['applied']['copy'] ?? '' ) !== $this->copy_id() ) {
			$state['applied'] = array(
				'copy'  => $this->copy_id(),
				'at'    => time(),
				'seen'  => false,
				'items' => array(),
			);
		}
		$state['applied']['items'][ $id ] = $result;
		// Anything a person should know about brings the notice back.
		$state['applied']['seen'] = ! in_array( $result['state'], array( 'applied', 'held', 'failed' ), true ) && ! empty( $state['applied']['seen'] );
		$this->save_state( $state );

		if ( 'applied' === $result['state'] ) {
			/**
			 * Fires after one item is switched to test mode on a copy, and the plugin reads test mode back.
			 *
			 * @param string $id      Item id.
			 * @param array  $changes Each change: option, path, had, old and new.
			 */
			do_action( 'axle_staging_guard_test_mode_applied', $id, $changes );
		} elseif ( 'failed' === $result['state'] ) {
			/**
			 * Fires when a copy could not put a ticked item in test mode: the plugin itself still reads live.
			 *
			 * @param string $id      Item id.
			 * @param array  $changes What was written anyway: option, path, had, old and new. Undo puts it back.
			 */
			do_action( 'axle_staging_guard_test_mode_failed', $id, $changes );
		}

		return $result;
	}

	/**
	 * Reads back what the plugin itself uses after a switch, and names the outcome.
	 *
	 * @param array $adapter Adapter definition.
	 * @param bool  $changed Whether anything was written.
	 * @return string applied, skipped (already in test mode), missing (not set up here), held (kept off this copy) or failed.
	 */
	private function verify( array $adapter, bool $changed ): string {
		$mode = Adapters::mode( $adapter );

		if ( 'test' === $mode ) {
			return $changed ? 'applied' : 'skipped';
		}

		if ( 'missing' === $mode && ! $changed ) {
			return 'missing';
		}

		return 'live' === $mode && ! empty( $adapter['hold'] ) ? 'held' : 'failed';
	}

	/**
	 * Puts one item back the way it was before it was switched.
	 *
	 * @param string $id Item id.
	 * @return true|\WP_Error
	 */
	public function undo( string $id ) {
		$state = $this->state();
		$item  = $this->applied()[ $id ] ?? null;

		if ( ! is_array( $item ) || ! self::can_undo( (string) ( $item['state'] ?? '' ) ) ) {
			return new \WP_Error( 'axle_staging_guard_test_mode_nothing_to_undo', __( 'Nothing was switched for that item on this copy, so there is nothing to undo.', 'axle-staging-guard' ), array( 'status' => 409 ) );
		}

		// A held item has no changes: undoing it lets the plugin back on this copy.
		foreach ( array_reverse( (array) ( $item['changes'] ?? array() ) ) as $change ) {
			$option = get_option( $change['option'] );
			update_option(
				$change['option'],
				! empty( $change['had'] ) ? Adapters::write( $option, (array) $change['path'], $change['old'] ) : Adapters::remove( $option, (array) $change['path'] )
			);
		}

		$state['applied']['items'][ $id ]['state'] = 'undone';
		$this->save_state( $state );

		/**
		 * Fires after a person puts an item back to what it was before the switch.
		 *
		 * @param string $id Item id.
		 */
		do_action( 'axle_staging_guard_test_mode_undone', $id );

		return true;
	}

	/**
	 * Whether an item in this state has something to undo on this copy.
	 *
	 * @param string $state Item state.
	 * @return bool
	 */
	private static function can_undo( string $state ): bool {
		return in_array( $state, array( 'applied', 'failed', 'held' ), true );
	}

	/**
	 * The adapters that are set up here and still in live mode, on a copy.
	 *
	 * @return array<string, string> Item id => label.
	 */
	public function live_items(): array {
		$live = array();

		if ( ! $this->environment->is_guarded() ) {
			return $live;
		}

		$held = $this->held();
		foreach ( Adapters::all() as $id => $adapter ) {
			if ( ! isset( $held[ $id ] ) && 'live' === Adapters::mode( $adapter ) ) {
				$live[ $id ] = $adapter['label'];
			}
		}

		return $live;
	}

	/**
	 * Items this copy tried to switch that the plugin still reads as live, on a copy.
	 *
	 * @return array<string, string> Item id => label.
	 */
	public function failed(): array {
		$failed = array();

		if ( ! $this->environment->is_guarded() ) {
			return $failed;
		}

		foreach ( $this->applied() as $id => $item ) {
			$adapter = Adapters::get( (string) $id );
			if ( null !== $adapter && 'failed' === ( $item['state'] ?? '' ) && ! Adapters::is_test( $adapter ) ) {
				$failed[ (string) $id ] = $adapter['label'];
			}
		}

		return $failed;
	}

	/**
	 * Test-mode values a copy wrote that are on the live site now.
	 *
	 * A copy's database pushed back to live (a host's "push to live", WP Staging
	 * Pro, WP Migrate) brings the values the copy switched. Each one this copy
	 * recorded is checked: it counts when the option still holds the test value
	 * and the plugin itself reads test mode. A value someone changed since is left alone.
	 *
	 * @param bool $check_user Whether to leave out items the current user does not manage.
	 * @return array<string, array{label: string, changes: array}> Item id => label and the changes still in place.
	 */
	public function leftovers( bool $check_user = true ): array {
		$found = array();

		if ( $this->environment->is_guarded() ) {
			return $found;
		}

		foreach ( (array) ( $this->state()['applied']['items'] ?? array() ) as $id => $item ) {
			$id      = (string) $id;
			$adapter = Adapters::get( $id );

			if ( null === $adapter || ! is_array( $item ) || ! in_array( $item['state'] ?? '', array( 'applied', 'failed' ), true ) ) {
				continue;
			}
			if ( $check_user && ! Adapters::user_can( $id, $adapter ) ) {
				continue;
			}

			$stuck = array();
			foreach ( (array) ( $item['changes'] ?? array() ) as $change ) {
				if ( ! is_array( $change ) || empty( $change['option'] ) ) {
					continue;
				}
				$present = false;
				$value   = Adapters::read( get_option( (string) $change['option'] ), (array) ( $change['path'] ?? array() ), $present );
				if ( $present && Adapters::same( $value, $change['new'] ?? null ) ) {
					$stuck[] = $change;
				}
			}

			if ( $stuck && Adapters::is_test( $adapter ) ) {
				$found[ $id ] = array(
					'label'   => $adapter['label'],
					'changes' => $stuck,
				);
			}
		}

		return $found;
	}

	/**
	 * Puts the live values back for every test-mode value a copy left on the live site.
	 *
	 * Live only. Each value goes back to what the copy recorded before its switch
	 * (or is removed when it did not exist). The copy's record of the item is
	 * set aside, so the next copy switches it again, and Undo can bring it back
	 * for ten minutes (filterable).
	 *
	 * @param bool $only_allowed Whether to touch only the items the current user manages. False for WP-CLI.
	 * @param bool $notify       Whether to fire the restored action. Live\PushCheck fires one for everything it put back.
	 * @return array{restored: string[], failed: string[]} Items put back, and items the plugin still reads as test mode.
	 */
	public function restore_live( bool $only_allowed = true, bool $notify = true ): array {
		$result = array(
			'restored' => array(),
			'failed'   => array(),
		);
		$found  = $this->leftovers( $only_allowed );

		if ( ! $found ) {
			return $result;
		}

		$state = $this->state();
		$undo  = array();

		foreach ( $found as $id => $left ) {
			foreach ( array_reverse( $left['changes'] ) as $change ) {
				$option = get_option( (string) $change['option'] );
				$path   = (array) $change['path'];
				update_option( (string) $change['option'], ! empty( $change['had'] ) ? Adapters::write( $option, $path, $change['old'] ) : Adapters::remove( $option, $path ) );
			}

			$undo[ $id ] = array(
				'record'  => $state['applied']['items'][ $id ],
				'changes' => $left['changes'],
			);
			unset( $state['applied']['items'][ $id ] );

			$adapter = Adapters::get( $id );
			if ( null !== $adapter && Adapters::is_test( $adapter ) ) {
				$result['failed'][] = $id;
			} else {
				$result['restored'][] = $id;
			}
		}

		$state['restored'] = array(
			'at'    => time(),
			'items' => $undo,
		);
		$this->save_state( $state );

		if ( $notify ) {
			/** This action is documented in src/Live/PushCheck.php */
			do_action( 'axle_staging_guard_live_values_restored', $result['restored'], $result['failed'] );
		}

		return $result;
	}

	/**
	 * Keeps the test-mode values a copy left on the live site, on purpose.
	 *
	 * Live only. Nothing is written to the plugins: the copy's record of each
	 * item is set aside, so the item is no longer named, and the next copy
	 * switches it again.
	 *
	 * @param bool $only_allowed Whether to touch only the items the current user manages.
	 * @return string[] The items kept.
	 */
	public function keep_leftovers( bool $only_allowed = true ): array {
		$found = $this->leftovers( $only_allowed );
		if ( ! $found ) {
			return array();
		}

		$state = $this->state();
		foreach ( array_keys( $found ) as $id ) {
			unset( $state['applied']['items'][ $id ] );
		}
		$this->save_state( $state );

		return array_keys( $found );
	}

	/**
	 * How long Undo can put test values back on the live site after "Put the live values back".
	 *
	 * @return int Seconds.
	 */
	public function restore_undo_seconds(): int {
		/**
		 * Filters how long Undo can put test values back on the live site after "Put the live values back".
		 *
		 * @param int $seconds Default 600, ten minutes.
		 */
		return max( 0, (int) apply_filters( 'axle_staging_guard_live_values_undo_seconds', self::RESTORE_UNDO_SECONDS ) );
	}

	/**
	 * Puts back the test values that the last restore_live() cleared, within the Undo window.
	 *
	 * @param bool $only_allowed Whether the current user must manage every item. False for WP-CLI.
	 * @return true|\WP_Error
	 */
	public function undo_restore( bool $only_allowed = true ) {
		$state    = $this->state();
		$restored = $state['restored'];

		if ( $this->environment->is_guarded() || empty( $restored['items'] ) || time() - (int) ( $restored['at'] ?? 0 ) > $this->restore_undo_seconds() ) {
			return new \WP_Error( 'axle_staging_guard_test_mode_nothing_to_undo', __( 'There is nothing to undo any more.', 'axle-staging-guard' ), array( 'status' => 409 ) );
		}

		foreach ( array_keys( (array) $restored['items'] ) as $id ) {
			$adapter = Adapters::get( (string) $id );
			if ( $only_allowed && ( null === $adapter || ! Adapters::user_can( (string) $id, $adapter ) ) ) {
				return new \WP_Error( 'axle_staging_guard_test_mode_not_allowed', __( 'Sorry, you are not allowed to change this item.', 'axle-staging-guard' ), array( 'status' => 403 ) );
			}
		}

		foreach ( (array) $restored['items'] as $id => $item ) {
			foreach ( (array) ( $item['changes'] ?? array() ) as $change ) {
				$option = get_option( (string) $change['option'] );
				update_option( (string) $change['option'], Adapters::write( $option, (array) $change['path'], $change['new'] ) );
			}
			$state['applied']['items'][ (string) $id ] = $item['record'];
		}

		$state['restored'] = array();
		$this->save_state( $state );

		return true;
	}

	/**
	 * Every item with its state, for the screen, WP-CLI and abilities.
	 *
	 * Items the current user cannot manage are left out when $check_user is true, so a label never reaches someone who may not see it.
	 *
	 * @param bool $check_user Whether to hide items the current user does not manage.
	 * @return array<int, array{id: string, label: string, note: string, ticked: bool, mode: string, state: string}>
	 */
	public function items( bool $check_user = true ): array {
		$rows   = array();
		$ticked = $this->ticked();
		$done   = $this->applied();
		$held   = $this->held();

		foreach ( Adapters::all() as $id => $adapter ) {
			if ( $check_user && ! Adapters::user_can( $id, $adapter ) ) {
				continue;
			}

			$mode    = Adapters::mode( $adapter );
			$ticked_ = in_array( $id, $ticked, true );
			if ( 'missing' === $mode && ! $ticked_ ) {
				continue;
			}

			$rows[] = array(
				'id'     => $id,
				'label'  => $adapter['label'],
				'note'   => $adapter['note'],
				'ticked' => $ticked_,
				// "off": still on its live account, and kept off this copy.
				'mode'   => isset( $held[ $id ] ) ? 'off' : $mode,
				'state'  => $done[ $id ]['state'] ?? ( $ticked_ && $this->environment->is_guarded() ? 'pending' : 'none' ),
			);
		}

		return $rows;
	}

	/**
	 * Marks the "what changed" notice as seen.
	 */
	public function dismiss(): void {
		$state = $this->state();
		if ( isset( $state['applied']['items'] ) ) {
			$state['applied']['seen'] = true;
			$this->save_state( $state );
		}
	}

	/**
	 * A link that undoes one item. Escaped HTML, or an empty string when the person may not.
	 *
	 * @param string $id Item id.
	 * @return string
	 */
	public function undo_link( string $id ): string {
		$adapter = Adapters::get( $id );
		if ( null === $adapter || ! Adapters::user_can( $id, $adapter ) || ! self::can_undo( (string) ( $this->applied()[ $id ]['state'] ?? '' ) ) ) {
			return '';
		}

		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action' => SettingsPage::UNDO_ACTION,
							'what'   => 'test_mode',
							'item'   => $id,
							'tab'    => 'settings',
						),
						admin_url( 'admin-post.php' )
					),
					SettingsPage::UNDO_ACTION
				)
			),
			esc_html__( 'Undo', 'axle-staging-guard' )
		);
	}

	/**
	 * Tells the people who manage Staging Guard what the first request on this copy changed.
	 *
	 * Only on Tools > Staging Guard, never across wp-admin, and dismissible.
	 */
	public function render_notice(): void {
		$state = $this->state();

		if ( ! current_user_can( SettingsPage::capability() ) || ! $this->environment->is_guarded() || ! empty( $state['applied']['seen'] ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'tools_page_' . SettingsPage::SLUG !== $screen->id ) {
			return;
		}

		$lines  = array();
		$failed = false;
		$words  = array(
			'applied' => '',
			'held'    => __( 'off on this copy, because its live account is connected', 'axle-staging-guard' ),
			'failed'  => __( 'not in test mode: the plugin still reads live settings', 'axle-staging-guard' ),
		);
		foreach ( $this->applied() as $id => $item ) {
			$adapter = Adapters::get( (string) $id );
			$status  = (string) ( $item['state'] ?? '' );
			if ( null === $adapter || ! isset( $words[ $status ] ) || ! Adapters::user_can( (string) $id, $adapter ) ) {
				continue;
			}
			$failed  = $failed || 'failed' === $status;
			$undo    = $this->undo_link( (string) $id );
			$lines[] = '<li>' . esc_html( '' === $words[ $status ] ? $adapter['label'] : $adapter['label'] . ': ' . $words[ $status ] ) . ( '' !== $undo ? ' &middot; ' . $undo : '' ) . '</li>';
		}

		if ( ! $lines ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible axle-sg-notice axle-sg-test-mode-notice" role="status"><p><strong>%2$s</strong> %3$s</p><ul class="ul-disc">%4$s</ul><p><a href="%5$s" class="button">%6$s</a></p></div>',
			esc_attr( $failed ? 'error' : 'warning' ),
			esc_html( $failed ? __( 'Test mode could not be confirmed on this copy.', 'axle-staging-guard' ) : __( 'This copy was switched to test mode.', 'axle-staging-guard' ) ),
			esc_html__( 'The first request on this copy changed these settings, as ticked on the live site:', 'axle-staging-guard' ),
			wp_kses( implode( '', $lines ), Html::allowed() ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION ) ),
			esc_html__( 'Got it', 'axle-staging-guard' )
		);
	}

	/**
	 * Handles the "Got it" button.
	 */
	public function handle_dismiss(): void {
		check_admin_referer( self::DISMISS_ACTION );

		if ( ! current_user_can( SettingsPage::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'axle-staging-guard' ), 403 );
		}

		$this->dismiss();

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
