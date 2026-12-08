<?php
/**
 * Database spans of InvoiceRepository.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Invoice\InvoiceRepository;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Monitoring\Backend;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use RuntimeException;

/**
 * Spans come from real Action Scheduler runs against the fake Sentry endpoint.
 */
final class DatabaseSpanTest extends InvoiceWorkflowTestCase {

	use MonitoringFixture;

	/**
	 * Fake Sentry endpoint.
	 *
	 * @var SentrySink
	 */
	private SentrySink $sink;

	public function set_up(): void {
		parent::set_up();
		$this->sink = SentrySink::install( $this->http );
	}

	public function tear_down(): void {
		$this->reset_monitoring();
		parent::tear_down();
	}

	public function test_claim_traced_as_template(): void {
		$this->run_draft_action();

		$prefix = $GLOBALS['wpdb']->prefix;
		$claims = array_values(
			array_filter(
				$this->db_spans(),
				static fn( array $span ): bool => "UPDATE {$prefix}einvoice_matbao_invoice SET status = %s, updated_at = %s WHERE id = %d AND status = %s" === $span['description']
			)
		);

		$this->assertNotEmpty( $claims );
		$this->assertSame( 'mysql', $claims[0]['data']['db.system'] );
		$this->assertSame( 'UPDATE', $claims[0]['data']['db.operation'] );
	}

	public function test_no_db_span_contains_order_or_invoice_id(): void {
		$order = $this->run_draft_action();
		$this->assertNotNull( $this->invoice_of( $order ) );
		$invoice = $this->invoice_of( $order );

		$needles = array( (string) $order->get_id(), (string) $invoice?->reference, 'Nguyễn', 'buyer@example.invalid' );
		foreach ( $this->db_spans() as $span ) {
			$text = (string) wp_json_encode( array( $span['description'], $span['data'] ?? array() ) );
			foreach ( $needles as $needle ) {
				$this->assertStringNotContainsString( $needle, $text );
			}
			$this->assertDoesNotMatchRegularExpression( '/\bid = \d/', (string) $span['description'] );
		}
	}

	public function test_attempt_reads_share_one_description(): void {
		$this->enable_monitoring();
		Monitor::start_transaction( 'sweep', 'test' );
		$repository = new InvoiceRepository();
		foreach ( range( 1, 8 ) as $id ) {
			$repository->attempts( $id );
		}
		Monitor::finish_transaction();

		$prefix = $GLOBALS['wpdb']->prefix;
		$reads  = array_column( $this->db_spans(), 'description' );
		$this->assertCount( 8, $reads );
		$this->assertSame( array( "SELECT * FROM {$prefix}einvoice_matbao_attempt WHERE invoice_id = %d ORDER BY id" ), array_values( array_unique( $reads ) ) );
	}

	/**
	 * Monitoring on but no open transaction: the repository neither describes nor loads the SDK.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_read_without_open_transaction_loads_no_sdk(): void {
		$this->enable_monitoring( 1.0 );
		( new Settings() )->save_monitoring( true, 1.0, 0.0 );
		Monitor::reset_for_tests();
		$order_id   = 424242;
		$repository = new InvoiceRepository();
		$this->assertTrue( $repository->reserve( $order_id, 'WC' . $order_id, 'Nguyễn Văn A', InvoiceStatus::PENDING ) );

		$found = $repository->find_by_order( $order_id );

		$this->assertSame( $order_id, $found?->order_id );
		$this->assertFalse( class_exists( 'Sentry\\ClientBuilder', false ) );
	}

	public function test_woocommerce_queries_not_traced(): void {
		$this->run_draft_action();

		$spans = $this->db_spans();
		$this->assertNotEmpty( $spans );
		foreach ( $spans as $span ) {
			$this->assertStringContainsString( 'einvoice_matbao_', (string) $span['description'] );
		}
	}

	public function test_search_in_list_has_stable_shape(): void {
		$this->enable_monitoring();
		Monitor::start_transaction( 'search', 'test' );
		$repository = new InvoiceRepository();
		$repository->search( array( InvoiceStatus::PENDING ), '', 10, 0 );
		$repository->search( array( InvoiceStatus::PENDING, InvoiceStatus::SENDING, InvoiceStatus::FAILED ), '', 10, 0 );
		Monitor::finish_transaction();

		$descriptions = array_column( $this->db_spans(), 'description' );
		$this->assertCount( 4, $descriptions );
		$this->assertCount( 2, array_unique( $descriptions ), 'COUNT and page statements, one shape each.' );
		foreach ( $descriptions as $description ) {
			$this->assertStringContainsString( 'IN (%s)', $description );
		}
	}

	public function test_prepared_sql_span_filtered(): void {
		$this->enable_monitoring();
		Monitor::start_transaction( 'prepared', 'test' );
		Monitor::span( 'db.sql.query', "SELECT * FROM wp_x WHERE email = 'a@b.vn'", static fn(): int => 1 );
		Monitor::finish_transaction();

		$this->assertSame( array( '[filtered]' ), array_column( $this->db_spans(), 'description' ) );
	}

	public function test_span_failure_runs_claim_once(): void {
		$this->enable_monitoring();
		$order      = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$repository = new InvoiceRepository();
		$this->assertTrue( $repository->reserve( $order->get_id(), 'REF-1', 'Buyer', InvoiceStatus::PENDING ) );
		$invoice = $this->invoice_of( $order );
		$this->assertNotNull( $invoice );
		Monitor::reset_for_tests( self::span_throwing_backend() );
		$previous = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keeps the expected failure line out of the test output.

		try {
			$claimed = $repository->claim( $invoice->id, InvoiceStatus::PENDING, InvoiceStatus::SENDING );
			$again   = $repository->claim( $invoice->id, InvoiceStatus::PENDING, InvoiceStatus::SENDING );
		} finally {
			ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restoring.
		}

		$this->assertTrue( $claimed );
		$this->assertFalse( $again, 'The row changed state exactly once.' );
		$this->assertSame( InvoiceStatus::SENDING, $this->invoice_of( $order )?->status );
	}

	/**
	 * Creates a draft through the real queue with monitoring on.
	 */
	private function run_draft_action(): \WC_Order {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$this->complete_and_run( $order );

		return $order;
	}

	/**
	 * Every `db*` span sent, with its description and data.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function db_spans(): array {
		$spans = array();
		foreach ( $this->sink->transactions() as $transaction ) {
			foreach ( $transaction['spans'] as $span ) {
				if ( str_starts_with( (string) ( $span['op'] ?? '' ), 'db' ) ) {
					$spans[] = $span;
				}
			}
		}

		return $spans;
	}

	/**
	 * Backend whose span() fails before it runs the callback.
	 */
	private static function span_throwing_backend(): Backend {
		return new class() implements Backend {
			public function capture_exception( \Throwable $e, array $tags, array $known, array $contexts, string $level, array $fingerprint ): ?string {
				return null;
			}

			public function capture_message( string $msg, string $level, array $tags, array $fingerprint, array $known, array $contexts ): ?string {
				return null;
			}

			public function start_transaction( string $name, string $op, array $known, bool $deferred = false ): void {
			}

			public function finish_transaction( string $status ): void {
			}

			public function finish_transaction_for_http_status( int $code ): void {
			}

			public function span( string $op, string $description, callable $callback, callable $data_of_result, array $known ): mixed {
				throw new RuntimeException( 'span failed before the callback' );
			}

			public function log( string $level, string $msg, array $attrs, array $known ): void {
			}

			public function check_in( string $slug, string $status, ?string $id, ?float $duration, array $schedule ): ?string {
				return null;
			}

			public function add_breadcrumb( string $category, string $message, array $data, string $level, array $known ): void {
			}

			public function clear_breadcrumbs(): void {
			}

			public function metric( string $type, string $name, float $value, string $unit, array $attrs, array $known ): void {
			}

			public function set_transaction_data( array $data ): void {
			}

			public function discard_deferred(): void {
			}

			public function send_deferred(): void {
			}

			public function begin_send_budget( float $seconds ): void {
			}

			public function has_pending(): bool {
				return false;
			}

			public function flush(): void {
			}
		};
	}
}
