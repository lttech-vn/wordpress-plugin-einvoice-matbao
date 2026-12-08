<?php
/**
 * Request path tracing: sampled hooks become transactions sent after the response.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use ArrayObject;
use LTTech\EinvoiceMatbao\Admin\OrderListInvoiceFilter;
use LTTech\EinvoiceMatbao\Admin\SettingsController;
use LTTech\EinvoiceMatbao\Checkout\BlocksCheckout;
use LTTech\EinvoiceMatbao\Checkout\ClassicCheckout;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\OrderChangeWatcher;
use LTTech\EinvoiceMatbao\Monitoring\HookGuard;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\RequestTracing;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use WC_Order;
use WP_REST_Request;

/**
 * Real hooks with the Sentry endpoint faked at the HTTP boundary.
 */
final class RequestTracingTest extends InvoiceWorkflowTestCase {

	use MonitoringFixture;

	private const CHECKOUT_HOOK = 'woocommerce_checkout_create_order';

	private const UPDATE_HOOK = 'woocommerce_update_order';

	/**
	 * Fake Sentry endpoint.
	 *
	 * @var SentrySink
	 */
	private SentrySink $sink;

	/**
	 * The error_log destination before the test.
	 *
	 * @var string
	 */
	private string $previous_error_log = '';

	public function set_up(): void {
		parent::set_up();
		$this->sink               = SentrySink::install( $this->http );
		$this->previous_error_log = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keeps expected failure lines out of the test output.
		OrderChangeWatcher::reset();
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restoring.
		RequestTracing::set_random_for_tests( null );
		OrderChangeWatcher::reset();
		unset( $_GET[ OrderListInvoiceFilter::PARAM ] );
		$this->reset_monitoring();
		parent::tear_down();
	}

	public function test_classic_checkout_sampled(): void {
		$this->enable_request_tracing( 1.0 );
		$this->finish_seam();

		ClassicCheckout::save_to_order( $this->new_order(), array() );
		Monitor::flush_at_shutdown();

		$transactions = $this->sink->transactions();
		$this->assertCount( 1, $transactions );
		$this->assertSame( self::CHECKOUT_HOOK, $transactions[0]['transaction'] );
		$this->assertSame( 'function.wp_hook', $transactions[0]['contexts']['trace']['op'] );
	}

	public function test_blocks_checkout_sampled(): void {
		$this->enable_request_tracing( 1.0 );
		$this->finish_seam();

		BlocksCheckout::save_to_order( $this->new_order(), new WP_REST_Request( 'POST', '/wc/store/v1/checkout' ) );
		Monitor::flush_at_shutdown();

		$transactions = $this->sink->transactions();
		$this->assertCount( 1, $transactions );
		$this->assertSame( 'woocommerce_store_api_checkout_update_order_from_request', $transactions[0]['transaction'] );
	}

	/**
	 * Rate 0 never creates the backend, so the SDK is never loaded.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_request_rate_zero_loads_no_sdk(): void {
		$this->enable_request_tracing( 0.0 );
		$this->finish_seam();

		BlocksCheckout::save_to_order( $this->new_order(), new WP_REST_Request( 'POST', '/wc/store/v1/checkout' ) );
		Monitor::flush_at_shutdown();

		$this->assertFalse( class_exists( 'Sentry\\ClientBuilder', false ) );
		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_independent_of_action_sample_rate(): void {
		$this->enable_request_tracing( 0.0, 1.0 );
		$this->finish_seam();

		OrderChangeWatcher::queue( $this->new_order()->get_id() );
		OrderChangeWatcher::flush();
		Monitor::flush_at_shutdown();

		$this->assertSame( array(), $this->sink->transactions() );
	}

	public function test_nested_in_rest_request_is_child_span(): void {
		$this->enable_request_tracing( 1.0 );
		$this->finish_seam();
		$this->register_route_flushing_order_watcher();

		$this->login_as( 'administrator' );
		$this->htmx( 'POST', '/flush-orders' );
		Monitor::flush_at_shutdown();

		$transactions = $this->sink->transactions();
		$this->assertCount( 1, $transactions );
		$this->assertSame( '/' . SettingsController::NAMESPACE . '/flush-orders', $transactions[0]['transaction'] );
		$this->assertContains( self::UPDATE_HOOK, array_column( $transactions[0]['spans'], 'description' ) );
	}

	public function test_nested_in_unsampled_rest_request_sends_nothing(): void {
		$this->enable_request_tracing( 1.0, 0.0 );
		$this->finish_seam();
		$this->register_route_flushing_order_watcher();

		$this->login_as( 'administrator' );
		$this->htmx( 'POST', '/flush-orders' );
		Monitor::flush_at_shutdown();

		$this->assertSame( array(), $this->sink->transactions() );
	}

	public function test_sent_after_response_on_fpm(): void {
		$this->enable_request_tracing( 1.0 );
		$seen = new ArrayObject();
		Monitor::reset_for_tests( null, fn() => $seen->append( $this->sink->request_count() ) );

		ClassicCheckout::save_to_order( $this->new_order(), array() );
		$this->assertSame( 0, $this->sink->request_count(), 'Nothing is sent while the request runs.' );
		Monitor::flush_at_shutdown();

		$this->assertSame( array( 0 ), $seen->getArrayCopy(), 'finish-request ran before the first request to the sink.' );
		$this->assertGreaterThan( 0, $this->sink->request_count() );
	}

	public function test_dropped_without_finish_request(): void {
		$this->enable_request_tracing( 1.0 );
		Monitor::reset_for_tests( null, false );

		ClassicCheckout::save_to_order( $this->new_order(), array() );
		Monitor::flush_at_shutdown();

		$this->assertSame( array(), $this->sink->transactions() );
	}

	public function test_error_still_reported_without_finish_request(): void {
		$this->enable_request_tracing( 1.0 );
		Monitor::reset_for_tests( null, false );

		try {
			HookGuard::run(
				self::CHECKOUT_HOOK,
				static fn() => RequestTracing::measure(
					self::CHECKOUT_HOOK,
					static function (): never {
						throw new \RuntimeException( 'boom' );
					}
				)
			);
			$this->fail( 'The exception must reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		Monitor::flush_at_shutdown();

		$this->assertNotEmpty( $this->sink->events() );
		$this->assertSame( array(), $this->sink->transactions() );
	}

	public function test_twelve_orders_send_ten_transactions(): void {
		$this->enable_request_tracing( 1.0 );
		$this->finish_seam();

		foreach ( range( 1, 12 ) as $order_id ) {
			OrderChangeWatcher::queue( 990000 + $order_id );
		}
		OrderChangeWatcher::flush();
		Monitor::flush_at_shutdown();

		$this->assertCount( 10, $this->sink->transactions() );
	}

	public function test_held_while_action_transaction_closes(): void {
		$this->configure_matbao();
		$this->enable_request_tracing( 1.0 );
		$this->finish_seam();
		$this->fake_create_invoice_ok();

		ClassicCheckout::save_to_order( $this->new_order(), array() );
		$this->complete_and_run( $this->new_order() );

		$names = array_column( $this->sink->transactions(), 'transaction' );
		$this->assertContains( DraftInvoiceWorkflow::ACTION, $names );
		$this->assertNotContains( self::CHECKOUT_HOOK, $names, 'The held transaction waits for the shutdown flush.' );

		Monitor::flush_at_shutdown();

		$this->assertContains( self::CHECKOUT_HOOK, array_column( $this->sink->transactions(), 'transaction' ) );
	}

	public function test_held_transaction_keeps_its_own_timing(): void {
		$this->enable_request_tracing( 1.0 );
		$this->finish_seam();

		RequestTracing::measure( self::CHECKOUT_HOOK, static fn() => usleep( 50_000 ) );
		sleep( 2 );
		Monitor::flush_at_shutdown();

		$transactions = $this->sink->transactions();
		$this->assertCount( 1, $transactions );
		$duration = $transactions[0]['timestamp'] - $transactions[0]['start_timestamp'];
		$this->assertLessThan( 1.0, $duration );
		$this->assertSame( $transactions[0]['contexts']['trace']['trace_id'], $this->sink->envelope_headers()[0]['trace']['trace_id'] ?? $this->sink->envelope_headers()[0]['trace_id'] ?? $transactions[0]['contexts']['trace']['trace_id'] );
	}

	public function test_depth_balanced_when_callback_throws(): void {
		$this->enable_request_tracing( 1.0 );

		try {
			RequestTracing::measure(
				self::CHECKOUT_HOOK,
				static function (): never {
					throw new \RuntimeException( 'boom' );
				}
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}

		$this->assertFalse( Monitor::has_open_transaction() );
	}

	public function test_order_list_filter_traced(): void {
		$this->enable_request_tracing( 1.0 );
		$this->finish_seam();
		$this->login_as( 'administrator' );
		$_GET[ OrderListInvoiceFilter::PARAM ] = 'failed';

		OrderListInvoiceFilter::filter_hpos_query_args( array( 'status' => 'all' ) );
		Monitor::flush_at_shutdown();

		$this->assertSame(
			array( 'woocommerce_order_list_table_prepare_items_query_args' ),
			array_column( $this->sink->transactions(), 'transaction' )
		);
	}

	public function test_unrelated_queries_open_no_transaction(): void {
		$this->enable_request_tracing( 1.0 );
		$this->finish_seam();
		$this->login_as( 'administrator' );

		// No invoice filter selected: the list query and an unrelated WP_Query pass through unmeasured.
		OrderListInvoiceFilter::filter_hpos_query_args( array( 'status' => 'all' ) );
		OrderListInvoiceFilter::filter_hpos_clauses( array( 'where' => '1=1' ), null, array() );
		$query = new \WP_Query( array( 'post_type' => 'post' ) );
		OrderListInvoiceFilter::filter_legacy_query( $query );
		OrderListInvoiceFilter::filter_legacy_where( '', $query );
		Monitor::flush_at_shutdown();

		$this->assertSame( array(), $this->sink->transactions() );
		$this->assertSame( 0, $this->sink->request_count() );
	}

	/**
	 * Enables monitoring with the given rates and a random source that always samples when the rate allows.
	 *
	 * @param float $request_rate Request path sample rate.
	 * @param float $traces_rate  Action and REST sample rate.
	 */
	private function enable_request_tracing( float $request_rate, float $traces_rate = 1.0 ): void {
		$this->enable_monitoring( $traces_rate );
		( new Settings() )->save_monitoring( true, $traces_rate, $request_rate );
		Monitor::reset_for_tests();
		RequestTracing::set_random_for_tests( static fn(): float => 0.0 );
	}

	/**
	 * Gives the Monitor a finish-request function that does nothing.
	 */
	private function finish_seam(): void {
		Monitor::reset_for_tests( null, static fn() => null );
	}

	/**
	 * A route that runs the order watcher inside the REST request.
	 */
	private function register_route_flushing_order_watcher(): void {
		register_rest_route(
			SettingsController::NAMESPACE,
			'/flush-orders',
			array(
				'methods'             => 'POST',
				'callback'            => static function (): array {
					OrderChangeWatcher::queue( 990001 );
					OrderChangeWatcher::flush();

					return array( 'ok' => true );
				},
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * A fresh order with one product.
	 */
	private function new_order(): WC_Order {
		return $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
	}
}
