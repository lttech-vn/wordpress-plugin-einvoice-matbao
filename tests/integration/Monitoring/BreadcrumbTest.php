<?php
/**
 * Breadcrumbs, capture level and known-values scope of the Monitor facade.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use ActionScheduler;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Monitoring\CaughtFailure;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\MonitoringConfig;
use LTTech\EinvoiceMatbao\Monitoring\Redactor;
use LTTech\EinvoiceMatbao\Monitoring\SentryBackend;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use RuntimeException;
use WC_Order;
use WP_UnitTestCase;

/**
 * Breadcrumbs reach the event filtered and scoped to their order; capture_* accept level and fingerprint.
 */
final class BreadcrumbTest extends WP_UnitTestCase {

	use MonitoringFixture;

	private const EMAIL   = 'buyer.secret@example.vn';
	private const ADDRESS = '12 Nguyen Trai Street';

	/**
	 * HTTP fake.
	 *
	 * @var FakeHttp
	 */
	private FakeHttp $http;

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
		$this->http               = FakeHttp::install();
		$this->sink               = SentrySink::install( $this->http );
		$this->previous_error_log = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keeps expected internal-failure lines out of the test output.
		$this->enable_monitoring( 1.0 );
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restoring.
		remove_all_actions( DraftInvoiceWorkflow::ACTION );
		$this->reset_monitoring();
		$this->http->uninstall();
		parent::tear_down();
	}

	/**
	 * Order with the buyer constants as billing data.
	 */
	private static function order(): WC_Order {
		$order = wc_create_order();
		$order->set_billing_email( self::EMAIL );
		$order->set_billing_address_1( self::ADDRESS );
		$order->save();

		return $order;
	}

	/**
	 * Breadcrumbs of the only captured event.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function sent_breadcrumbs(): array {
		$events = $this->sink->events();
		$this->assertCount( 1, $events );

		return array_values( (array) ( $events[0]['breadcrumbs']['values'] ?? array() ) );
	}

	/**
	 * Breadcrumb messages of the only captured event.
	 *
	 * @return list<string>
	 */
	private function sent_messages(): array {
		return array_map( static fn( array $b ): string => (string) ( $b['message'] ?? '' ), $this->sent_breadcrumbs() );
	}

	public function test_hook_and_route_tags_kept(): void {
		Monitor::capture_exception(
			new RuntimeException( 'x' ),
			array(
				'hook'  => 'woocommerce_checkout_create_order',
				'route' => 'invoices.check_status',
				'foo'   => 'x',
			)
		);

		$tags = $this->sink->events()[0]['tags'];
		$this->assertSame( 'woocommerce_checkout_create_order', $tags['hook'] );
		$this->assertSame( 'invoices.check_status', $tags['route'] );
		$this->assertArrayNotHasKey( 'foo', $tags );
		$this->assertArrayHasKey( 'site', $tags );
	}

	public function test_log_becomes_breadcrumb(): void {
		Monitor::log( 'warn', 'm', array( 'a' => 1 ) );
		Monitor::capture_exception( new RuntimeException( 'x' ) );

		$crumb = $this->sent_breadcrumbs()[0];
		$this->assertSame( 'log', $crumb['category'] );
		$this->assertSame( 'warning', $crumb['level'] );
		$this->assertSame( 'm', $crumb['message'] );
		$this->assertSame( 1, $crumb['data']['a'] );
	}

	public function test_buyer_value_masked_in_breadcrumb(): void {
		$order = self::order();

		Monitor::with_order_context(
			$order->get_id(),
			static function (): void {
				Monitor::breadcrumb( 'test', 'at ' . self::ADDRESS, array( 'who' => self::EMAIL ) );
			}
		);
		Monitor::capture_exception( new RuntimeException( 'x' ) );

		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsString( self::ADDRESS, $body );
			$this->assertStringNotContainsString( self::EMAIL, $body );
		}
		$this->assertSame( 'at [filtered]', $this->sent_breadcrumbs()[0]['message'] );
	}

	public function test_patterns_masked_in_breadcrumb(): void {
		Monitor::breadcrumb( 'test', 'x a@b.vn Bearer abc.def' );
		Monitor::capture_exception( new RuntimeException( 'x' ) );

		$this->assertSame( array( 'x [filtered] [filtered]' ), $this->sent_messages() );
	}

	public function test_breadcrumb_rescrubbed_with_event_known_values(): void {
		$order = self::order();
		Monitor::breadcrumb( 'test', 'mail ' . self::ADDRESS );

		Monitor::with_order_context(
			$order->get_id(),
			static fn() => Monitor::capture_exception( new RuntimeException( 'x' ) )
		);

		$this->assertSame( array( 'mail [filtered]' ), $this->sent_messages() );
	}

	public function test_breadcrumb_limit_50(): void {
		for ( $i = 1; $i <= 60; $i++ ) {
			Monitor::breadcrumb( 'test', "crumb $i" );
		}
		Monitor::capture_exception( new RuntimeException( 'x' ) );

		$messages = $this->sent_messages();
		$this->assertCount( 50, $messages );
		$this->assertSame( 'crumb 60', end( $messages ) );
	}

	public function test_other_order_breadcrumbs_cleared(): void {
		$a = self::order();
		$b = self::order();
		Monitor::with_order_context( $a->get_id(), static fn() => Monitor::breadcrumb( 'test', 'a' ) );

		Monitor::with_order_context( $b->get_id(), static fn() => Monitor::capture_exception( new RuntimeException( 'x' ) ) );

		$this->assertNotContains( 'a', $this->sent_messages() );
	}

	public function test_same_order_context_reentry_keeps_breadcrumbs(): void {
		$a = self::order();
		Monitor::with_order_context( $a->get_id(), static fn() => Monitor::breadcrumb( 'test', 'a' ) );

		CaughtFailure::report( new RuntimeException( 'x' ), 'c', 'w', $a->get_id() );

		$this->assertContains( 'a', $this->sent_messages() );
	}

	public function test_begin_unit_clears(): void {
		Monitor::breadcrumb( 'test', 'a' );
		Monitor::begin_unit();
		Monitor::capture_exception( new RuntimeException( 'x' ) );

		$this->assertSame( array(), $this->sent_breadcrumbs() );
	}

	public function test_capture_exception_level_and_fingerprint(): void {
		Monitor::capture_exception( new RuntimeException( 'x' ), array(), null, 'warning', array( 'x', 'y' ) );

		$event = $this->sink->events()[0];
		$this->assertSame( 'warning', $event['level'] );
		$this->assertSame( array( 'x', 'y' ), $event['fingerprint'] );
	}

	public function test_capture_message_tags_fingerprint_contexts(): void {
		Monitor::capture_message(
			'm',
			'error',
			array( 'component' => 'lifecycle' ),
			array( 'a' ),
			static fn(): array => array( 'schema' => array( 'missing' => array( 't' ) ) )
		);

		$event = $this->sink->events()[0];
		$this->assertSame( 'error', $event['level'] );
		$this->assertSame( 'lifecycle', $event['tags']['component'] );
		$this->assertSame( array( 'a' ), $event['fingerprint'] );
		$this->assertSame( array( 't' ), $event['contexts']['schema']['missing'] );
	}

	public function test_admin_breadcrumb_before_order_context_kept(): void {
		$a = self::order();
		Monitor::breadcrumb( 'matbao', 'POST /x' );

		Monitor::with_order_context( $a->get_id(), static fn() => Monitor::capture_exception( new RuntimeException( 'x' ) ) );

		$this->assertContains( 'POST /x', $this->sent_messages() );
	}

	public function test_action_failure_keeps_own_breadcrumbs_and_next_action_starts_clean(): void {
		$a = self::order();
		$b = self::order();
		add_action(
			DraftInvoiceWorkflow::ACTION,
			static function ( int $order_id ) use ( $a ): never {
				if ( $order_id === $a->get_id() ) {
					Monitor::with_order_context( $order_id, static fn() => Monitor::breadcrumb( 'test', 'a-crumb' ) );
				}
				throw new RuntimeException( 'action broke' );
			},
			5
		);
		$id_a = as_enqueue_async_action( DraftInvoiceWorkflow::ACTION, array( $a->get_id() ), DraftInvoiceWorkflow::GROUP );
		$id_b = as_enqueue_async_action( DraftInvoiceWorkflow::ACTION, array( $b->get_id() ), DraftInvoiceWorkflow::GROUP );

		ActionScheduler::runner()->process_action( $id_a, 'einv-test' );
		ActionScheduler::runner()->process_action( $id_b, 'einv-test' );

		$events = $this->sink->events();
		$this->assertCount( 2, $events );
		$messages = static fn( array $e ): array => array_column( (array) ( $e['breadcrumbs']['values'] ?? array() ), 'message' );
		$this->assertContains( 'a-crumb', $messages( $events[0] ) );
		$this->assertNotContains( 'a-crumb', $messages( $events[1] ) );
	}

	public function test_known_values_failure_drops_capture_and_runs_callback(): void {
		$calls = 0;

		Monitor::with_known_values(
			static fn(): array => throw new RuntimeException( 'cannot read' ),
			static function () use ( &$calls ): void {
				++$calls;
				Monitor::capture_exception( new RuntimeException( 'x' ) );
			}
		);

		$this->assertSame( 1, $calls );
		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_breadcrumb_scrub_failure_is_reported_and_caller_unaffected(): void {
		$redactor = new class() implements Redactor {
			/**
			 * Number of with_known_values() calls; the second one is the before_breadcrumb pass.
			 *
			 * @var int
			 */
			private int $calls = 0;

			public function text( string $s ): string {
				if ( $this->calls >= 2 ) {
					throw new RuntimeException( 'redactor down' );
				}

				return $s;
			}

			public function value( mixed $v ): mixed {
				return $v;
			}

			public function tags( array $tags ): array {
				return $tags;
			}

			public function with_known_values( array $values ): static { // phpcs:ignore Universal.CodeAnalysis.StaticInFinalClass.ReturnType -- Redactor declares `static`.
				++$this->calls;

				return $this;
			}
		};
		Monitor::reset_for_tests( new SentryBackend( MonitoringConfig::current(), $redactor ) );

		$written = self::error_log_of(
			static function (): void {
				Monitor::breadcrumb( 'test', 'm' );
			}
		);

		$this->assertStringContainsString( 'RuntimeException', $written );
		$this->assertSame( 7, Monitor::with_known_values( static fn(): array => array(), static fn(): int => 7 ) );
	}
}
