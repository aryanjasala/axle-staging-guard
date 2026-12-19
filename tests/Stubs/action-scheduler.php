<?php
/**
 * The parts of Action Scheduler the plugin calls, for PHPStan only. Action Scheduler ships with WooCommerce and many plugins.
 *
 * @package AryanX\Axle\StagingGuard
 */

// phpcs:ignoreFile

/**
 * Finds scheduled actions.
 *
 * @param array  $args          Query arguments.
 * @param string $return_format OBJECT, ARRAY_A or ids.
 * @return array
 */
function as_get_scheduled_actions( $args = array(), $return_format = OBJECT ) {
	return array();
}

/**
 * Runs actions.
 */
abstract class ActionScheduler_Abstract_QueueRunner {
	/**
	 * Runs one action.
	 *
	 * @param int    $action_id Action ID.
	 * @param string $context   Who ran it.
	 * @return void
	 */
	public function process_action( $action_id, $context = '' ) {}
}

/**
 * The main class.
 */
abstract class ActionScheduler {
	/**
	 * The queue runner.
	 *
	 * @return ActionScheduler_Abstract_QueueRunner
	 */
	public static function runner() {}
}
