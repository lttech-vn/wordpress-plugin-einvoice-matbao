<?php
/**
 * Counting of repeated customer PDF download failures.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\PdfFailureCounter;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use WP_UnitTestCase;

/**
 * The Sentry endpoint is faked at the HTTP boundary; the clock is injected.
 */
final class PdfFailureCounterTest extends WP_UnitTestCase {

	use MonitoringFixture;

	private const ORDER_ID = 901399;
	private const HOUR     = 3600;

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
	 * Current fake time.
	 *
	 * @var int
	 */
	private int $now = 1_800_000_000;

	public function set_up(): void {
		parent::set_up();
		$this->http = FakeHttp::install();
		$this->sink = SentrySink::install( $this->http );
		$this->clear_counters();
	}

	public function tear_down(): void {
		$this->clear_counters();
		$this->reset_monitoring();
		$this->http->uninstall();
		parent::tear_down();
	}

	private function counter(): PdfFailureCounter {
		return new PdfFailureCounter( fn(): int => $this->now );
	}

	/**
	 * Records failures `$hours` apart.
	 *
	 * @param string $reason Failure reason.
	 * @param int    $times  Number of failures.
	 * @param int    $hours  Hours between failures.
	 */
	private function failures( string $reason, int $times, int $hours = 0 ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			$this->counter()->record( self::ORDER_ID, $reason );
			$this->now += $hours * self::HOUR;
		}
	}

	/**
	 * Events sent so far.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function events(): array {
		Monitor::flush();

		return $this->sink->events();
	}

	/**
	 * Stored counter transients.
	 *
	 * @return list<string>
	 */
	private function counter_options(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- checking raw storage on purpose.
		return array_map( 'strval', $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_einvoice\_matbao\_pdf\_fail\_%'" ) );
	}

	private function clear_counters(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test cleanup.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%einvoice\_matbao\_pdf\_fail\_%'" );
		wp_cache_flush();
	}

	public function test_third_failure_sends_one_warning(): void {
		$this->enable_monitoring();

		$this->failures( 'download_http', 3, 1 );

		$events = $this->events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'warning', $events[0]['level'] );
		$this->assertSame( 'customer_pdf', $events[0]['tags']['component'] );
		$this->assertSame( (string) self::ORDER_ID, (string) $events[0]['tags']['order_id'] );
		$this->assertSame( 'download_http', $events[0]['tags']['error_kind'] );
		$this->assertSame( array( 'pdf-download', 'download_http' ), $events[0]['fingerprint'] );
	}

	public function test_fourth_failure_sends_nothing_more(): void {
		$this->enable_monitoring();

		$this->failures( 'download_http', 4, 1 );

		$this->assertCount( 1, $this->events() );
	}

	public function test_reasons_counted_apart(): void {
		$this->enable_monitoring();

		$this->failures( 'download_http', 2 );
		$this->failures( 'recheck_failed', 1 );

		$this->assertSame( array(), $this->events() );
	}

	public function test_window_expiry_restarts(): void {
		$this->enable_monitoring();

		$this->failures( 'download_http', 2 );
		$this->now += 25 * self::HOUR;
		$this->failures( 'download_http', 1 );

		$this->assertSame( array(), $this->events() );
		$stored = get_transient( 'einvoice_matbao_pdf_fail_' . md5( self::ORDER_ID . '|download_http' ) );
		$this->assertIsArray( $stored );
		$this->assertSame( 1, $stored['count'] );
	}

	public function test_corrupt_counter_restarts(): void {
		$this->enable_monitoring();
		set_transient( 'einvoice_matbao_pdf_fail_' . md5( self::ORDER_ID . '|download_http' ), 'garbage', HOUR_IN_SECONDS );

		$this->failures( 'download_http', 1 );

		$stored = get_transient( 'einvoice_matbao_pdf_fail_' . md5( self::ORDER_ID . '|download_http' ) );
		$this->assertIsArray( $stored );
		$this->assertSame( 1, $stored['count'] );
		$this->assertSame( array(), $this->events() );
	}

	public function test_off_stores_nothing(): void {
		Monitor::reset_for_tests();

		$this->failures( 'download_http', 3 );

		$this->assertSame( array(), $this->counter_options() );
		$this->assertSame( 0, $this->sink->request_count() );
	}
}
