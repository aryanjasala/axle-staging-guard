<?php
/**
 * Action Scheduler, the task queue WooCommerce and many plugins use next to WP-Cron.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Cron;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Action Scheduler's pending actions and keeps held hooks out of its queue runners.
 *
 * Subscription renewals, WooCommerce webhook deliveries, AutomateWoo
 * workflows and many mailers are Action Scheduler actions, not WP-Cron
 * events. A runner claims a batch of due actions with one query, then runs
 * them. Held hooks are left out of that query (the
 * `action_scheduler_claim_actions_order_by` filter, Action Scheduler 3.4 and
 * later), so their actions are never claimed: they stay pending, are never
 * started, never reschedule themselves and never fail. Skipping them after
 * the claim would not do: the runner would claim the same actions again and
 * again and starve the rest of the queue.
 *
 * Nothing here writes to Action Scheduler's tables. Running one action by
 * hand goes through Action Scheduler's own runner.
 */
final class Queue {

	/**
	 * The context Action Scheduler logs for an action run by hand from this plugin.
	 */
	public const CONTEXT = 'Axle Staging Guard';

	/**
	 * Cache group for the grouped pending list.
	 */
	private const CACHE_GROUP = 'axle_staging_guard';

	/**
	 * Whether Action Scheduler is loaded.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return function_exists( 'as_get_scheduled_actions' );
	}

	/**
	 * Pending actions grouped by hook, soonest first.
	 *
	 * @param int $limit Most hooks to return.
	 * @return array<string, array{hook: string, next: int, count: int}>
	 */
	public function pending( int $limit = 500 ): array {
		if ( ! $this->is_available() ) {
			return array();
		}

		global $wpdb;
		$table = is_object( $wpdb ) && isset( $wpdb->actionscheduler_actions ) ? (string) $wpdb->actionscheduler_actions : '';

		if ( '' === $table ) {
			return $this->pending_from_api( $limit );
		}

		$key  = 'queue_pending_' . $limit;
		$rows = wp_cache_get( $key, self::CACHE_GROUP );
		if ( ! is_array( $rows ) ) {
			// Action Scheduler has no API that groups pending actions by hook, and a store can hold one pending renewal per subscription.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Read only, cached below, and only on the Scheduled tasks screen and in WP-CLI.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT hook, COUNT(*) AS runs, MIN(scheduled_date_gmt) AS next_gmt FROM %i WHERE status = %s GROUP BY hook ORDER BY next_gmt ASC LIMIT %d', $table, 'pending', $limit ), ARRAY_A );
			wp_cache_set( $key, $rows, self::CACHE_GROUP, MINUTE_IN_SECONDS );
		}

		$pending = array();
		foreach ( $rows as $row ) {
			$hook = (string) ( $row['hook'] ?? '' );
			if ( '' === $hook ) {
				continue;
			}
			$pending[ $hook ] = array(
				'hook'  => $hook,
				'next'  => (int) strtotime( (string) ( $row['next_gmt'] ?? '' ) . ' UTC' ),
				'count' => (int) ( $row['runs'] ?? 0 ),
			);
		}

		return $pending;
	}

	/**
	 * Pending actions grouped by hook, read through the API, for a store without its own tables.
	 *
	 * @param int $limit Most hooks to return.
	 * @return array<string, array{hook: string, next: int, count: int}>
	 */
	private function pending_from_api( int $limit ): array {
		$pending = array();

		foreach ( $this->actions( array( 'per_page' => $limit * 10 ) ) as $action ) {
			$hook = $action['hook'];
			if ( ! isset( $pending[ $hook ] ) ) {
				if ( count( $pending ) >= $limit ) {
					continue;
				}
				$pending[ $hook ] = array(
					'hook'  => $hook,
					'next'  => $action['due'],
					'count' => 0,
				);
			}
			++$pending[ $hook ]['count'];
			$pending[ $hook ]['next'] = min( $pending[ $hook ]['next'], $action['due'] );
		}

		return $pending;
	}

	/**
	 * Pending actions of one hook that are due now, soonest first.
	 *
	 * @param string $hook  Hook name.
	 * @param int    $limit How many at most.
	 * @return array<int, array{id: int, hook: string, due: int, args: array}>
	 */
	public function due( string $hook, int $limit ): array {
		return $this->actions(
			array(
				'hook'         => $hook,
				'date'         => gmdate( 'Y-m-d H:i:s' ),
				'date_compare' => '<=',
				'per_page'     => $limit,
			)
		);
	}

	/**
	 * Pending actions, soonest first.
	 *
	 * @param array $query Extra arguments for as_get_scheduled_actions().
	 * @return array<int, array{id: int, hook: string, due: int, args: array}>
	 */
	private function actions( array $query ): array {
		if ( ! $this->is_available() ) {
			return array();
		}

		$found = as_get_scheduled_actions(
			array_merge(
				array(
					'status'   => 'pending',
					'orderby'  => 'date',
					'order'    => 'ASC',
					'per_page' => 1,
				),
				$query
			)
		);

		$actions = array();
		foreach ( (array) $found as $id => $action ) {
			if ( ! is_object( $action ) || ! method_exists( $action, 'get_hook' ) ) {
				continue;
			}

			$schedule = method_exists( $action, 'get_schedule' ) ? $action->get_schedule() : null;
			$date     = is_object( $schedule ) && method_exists( $schedule, 'get_date' ) ? $schedule->get_date() : null;

			$actions[] = array(
				'id'   => (int) $id,
				'hook' => (string) $action->get_hook(),
				'due'  => $date instanceof \DateTimeInterface ? $date->getTimestamp() : time(),
				'args' => method_exists( $action, 'get_args' ) ? (array) $action->get_args() : array(),
			);
		}

		return $actions;
	}

	/**
	 * Leaves held hooks out of a queue runner's claim. Hooked to `action_scheduler_claim_actions_order_by`.
	 *
	 * Action Scheduler puts this clause right after the claim query's WHERE
	 * conditions, so one more condition goes in front of the ordering. Each
	 * name is escaped for SQL.
	 *
	 * @param mixed    $order The ORDER BY clause so far.
	 * @param string[] $held  Held hooks.
	 * @return mixed
	 */
	public static function claim_clause( $order, array $held ) {
		if ( ! $held || ! is_string( $order ) ) {
			return $order;
		}

		$names = array();
		foreach ( $held as $hook ) {
			$names[] = "'" . esc_sql( (string) $hook ) . "'";
		}

		return 'AND hook NOT IN (' . implode( ', ', $names ) . ') ' . $order;
	}

	/**
	 * The soonest pending action of a hook.
	 *
	 * @param string $hook Hook name.
	 * @return array{id: int, hook: string, due: int, args: array}|null Null when none is pending.
	 */
	public function first( string $hook ): ?array {
		$first = $this->actions( array( 'hook' => $hook ) );

		return $first && class_exists( '\ActionScheduler' ) ? $first[0] : null;
	}

	/**
	 * Runs one action now, through Action Scheduler's own runner.
	 *
	 * It is marked complete, and a repeating one is scheduled again, as Action Scheduler does.
	 *
	 * @param int $id Action ID.
	 */
	public function run( int $id ): void {
		\ActionScheduler::runner()->process_action( $id, self::CONTEXT );
	}
}
