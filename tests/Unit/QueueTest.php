<?php
/**
 * Tests for holding Action Scheduler actions.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Tests\Unit;

use AryanX\Axle\StagingGuard\Cron\Hold;
use AryanX\Axle\StagingGuard\Cron\Log;
use AryanX\Axle\StagingGuard\Cron\Queue;
use AryanX\Axle\StagingGuard\Cron\Tasks;
use AryanX\Axle\StagingGuard\Mail\Log as MailLog;
use AryanX\Axle\StagingGuard\Settings;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * One pending action, shaped like ActionScheduler_Action.
 */
final class FakeAction {

	/** @var string */
	private $hook;

	/** @var array */
	private $args;

	/** @var int */
	private $time;

	public function __construct( string $hook, array $args, int $time ) {
		$this->hook = $hook;
		$this->args = $args;
		$this->time = $time;
	}

	public function get_hook() {
		return $this->hook;
	}

	public function get_args() {
		return $this->args;
	}

	public function get_schedule() {
		$time = $this->time;

		return new class( $time ) {
			/** @var int */
			private $time;

			public function __construct( int $time ) {
				$this->time = $time;
			}

			public function get_date() {
				return new \DateTime( '@' . $this->time );
			}
		};
	}
}

final class QueueTest extends TestCase {

	/**
	 * Held-list entries written through wp_insert_post().
	 *
	 * @var array[]
	 */
	private array $listed = array();

	/**
	 * Pending actions by ID.
	 *
	 * @var FakeAction[]
	 */
	private array $pending = array();

	protected function setUp(): void {
		parent::setUp();

		$this->listed            = array();
		$this->pending           = array();
		$GLOBALS['axle_sg_cron'] = array();
		Functions\when( 'esc_sql' )->alias( 'addslashes' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_slash' )->returnArg();
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $post ) {
				$this->listed[ count( $this->listed ) + 1 ] = $post;
				return count( $this->listed );
			}
		);
		// Action Scheduler's query API over the pending actions above: hook, due date and how many.
		Functions\when( 'as_get_scheduled_actions' )->alias(
			function ( array $args = array() ) {
				$found = array();
				foreach ( $this->pending as $id => $action ) {
					if ( isset( $args['hook'] ) && $args['hook'] !== $action->get_hook() ) {
						continue;
					}
					if ( isset( $args['date'] ) && $action->get_schedule()->get_date()->getTimestamp() > strtotime( $args['date'] . ' UTC' ) ) {
						continue;
					}
					$found[ $id ] = $action;
				}
				return array_slice( $found, 0, (int) ( $args['per_page'] ?? 5 ), true );
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['axle_sg_cron'], $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function hold( array $saved = array() ): Hold {
		$this->options[ Settings::OPTION ] = $saved;
		$settings                          = new Settings();

		return new Hold( $settings, new Tasks( $settings, new Queue() ), new Log( new MailLog( $settings ) ) );
	}

	public function test_a_queue_runner_never_claims_a_held_action(): void {
		$hold = $this->hold( array( 'cron_held' => array( 'woocommerce_scheduled_subscription_payment', "it's_held" ) ) );
		$hold->register();

		$this->assertSame( PHP_INT_MAX, has_filter( 'action_scheduler_claim_actions_order_by', array( $hold, 'claim_order' ) ) );

		$order = 'ORDER BY priority ASC, attempts ASC, scheduled_date_gmt ASC, action_id ASC';
		$this->assertSame(
			"AND hook NOT IN ('woocommerce_scheduled_subscription_payment', 'it\\'s_held') " . $order,
			$hold->claim_order( $order ),
			'One more condition after the WHERE, each name escaped, then the ordering as it was.'
		);
	}

	public function test_the_claim_is_left_alone_when_nothing_is_held(): void {
		$order = 'ORDER BY priority ASC';

		$this->assertSame( $order, $this->hold()->claim_order( $order ) );
		$this->assertSame( array( 'odd' ), $this->hold( array( 'cron_held' => array( 'x_job' ) ) )->claim_order( array( 'odd' ) ) );
	}

	public function test_due_held_actions_are_listed_once_a_minute_with_their_due_time(): void {
		$this->pending = array(
			11 => new FakeAction( 'woocommerce_scheduled_subscription_payment', array( 'subscription_id' => 51 ), 1700000000 ),
			12 => new FakeAction( 'woocommerce_scheduled_subscription_payment', array( 'subscription_id' => 52 ), time() + 3600 ),
			13 => new FakeAction( 'woocommerce_deliver_webhook_async', array( 'webhook_id' => 3 ), 1700000100 ),
		);
		Actions\expectDone( 'axle_staging_guard_cron_held' )->once();

		$this->hold( array( 'cron_held' => array( 'woocommerce_scheduled_subscription_payment' ) ) )->list_held_actions();

		$this->assertCount( 1, $this->listed, 'Only the held hook, and only what is due.' );
		$this->assertSame( 'woocommerce_scheduled_subscription_payment', $this->listed[1]['post_title'] );
		$this->assertSame( 1700000000, $this->listed[1]['meta_input']['_axle_staging_guard_due'] );
		$this->assertSame( '51', $this->listed[1]['meta_input']['_axle_staging_guard_args'], 'Numbers are shown, as for WP-Cron tasks.' );
	}

	public function test_pending_actions_are_listed_with_the_cron_tasks(): void {
		$GLOBALS['axle_sg_cron'] = array(
			1700000500 => array( 'wp_version_check' => array( 'k' => array( 'schedule' => 'twicedaily', 'args' => array() ) ) ),
		);
		$GLOBALS['wpdb']         = new class() {
			/** @var string */
			public $actionscheduler_actions = 'wp_actionscheduler_actions';

			/** @var string */
			public $last = '';

			public function prepare( $query, ...$args ) {
				return vsprintf( str_replace( array( '%i', '%s', '%d' ), array( '`%s`', "'%s'", '%d' ), $query ), $args );
			}

			public function get_results( $query ) {
				$this->last = $query;

				return array(
					array(
						'hook'     => 'woocommerce_scheduled_subscription_payment',
						'runs'     => '1204',
						'next_gmt' => '2023-11-14 22:13:20',
					),
					array(
						'hook'     => 'woocommerce_deliver_webhook_async',
						'runs'     => '3',
						'next_gmt' => '2023-11-14 22:14:00',
					),
				);
			}
		};
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );

		$list = $this->hold()->tasks()->hooks();

		$this->assertSame( array( 'woocommerce_scheduled_subscription_payment', 'woocommerce_deliver_webhook_async', 'wp_version_check' ), array_keys( $list ), 'Soonest first, from both.' );
		$this->assertSame( 1204, $list['woocommerce_scheduled_subscription_payment']['queue'] );
		$this->assertSame( 1700000000, $list['woocommerce_scheduled_subscription_payment']['next'] );
		$this->assertSame( 0, $list['wp_version_check']['queue'] );
		$this->assertStringContainsString( "WHERE status = 'pending' GROUP BY hook", $GLOBALS['wpdb']->last );
		$this->assertTrue( $this->hold()->tasks()->is_suggested( 'woocommerce_deliver_webhook_async' ), 'Webhook deliveries are suggested.' );
	}

	public function test_action_scheduler_s_own_hooks_are_never_held(): void {
		$tasks = $this->hold( array( 'cron_held' => array( 'action_scheduler_run_queue' ) ) )->tasks();

		$this->assertTrue( $tasks->is_protected( 'action_scheduler_run_queue' ), 'Holding the runner would hold every action, not only the chosen ones.' );
		$this->assertSame( array(), $tasks->held() );
	}

	public function test_running_once_runs_the_soonest_pending_action_through_action_scheduler(): void {
		$this->pending = array(
			21 => new FakeAction( 'woocommerce_deliver_webhook_async', array( 'webhook_id' => 3 ), 1700000100 ),
			22 => new FakeAction( 'woocommerce_deliver_webhook_async', array( 'webhook_id' => 4 ), 1700000200 ),
		);
		$runner = new class() {
			/** @var array */
			public $ran = array();

			public function process_action( $id, $context ) {
				$this->ran[] = array( $id, $context );
			}
		};
		\ActionScheduler::$runner = $runner;
		Actions\expectDone( 'axle_staging_guard_cron_run_once' )->once()->with( 'woocommerce_deliver_webhook_async', array( 'webhook_id' => 3 ) );

		$this->assertTrue( $this->hold()->run_once( 'woocommerce_deliver_webhook_async' ) );
		$this->assertSame( array( array( 21, 'Axle Staging Guard' ) ), $runner->ran );
	}
}
