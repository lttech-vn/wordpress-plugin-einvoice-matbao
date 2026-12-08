<?php
/**
 * Cron monitor check-ins around the recovery sweep.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use ActionScheduler;
use ActionScheduler_Store;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\MatbaoStatusSync;
use LTTech\EinvoiceMatbao\Invoice\StatusSyncBackoff;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\MonitorSlug;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use RuntimeException;
use WP_UnitTestCase;

/**
 * The real recurring sweep action runs through the Action Scheduler runner with the tracing hooks
 * Plugin::boot() registered and the Sentry endpoint faked at the HTTP boundary.
 */
final class RecoveryMonitorTest extends WP_UnitTestCase {

	use MonitoringFixture;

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
		$this->previous_error_log = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keeps expected failure lines out of the test output.
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restoring.
		$this->reset_monitoring();
		$this->http->uninstall();
		parent::tear_down();
	}

	public function test_sweep_reports_in_progress_then_ok(): void {
		$this->enable_monitoring();
		$id = $this->sweep_action_id();

		ActionScheduler::runner()->process_action( $id, 'einv-test' );

		$check_ins = $this->sink->check_ins();
		$this->assertSame( array( 'in_progress', 'ok' ), array_column( $check_ins, 'status' ) );
		$this->assertSame( $check_ins[0]['check_in_id'], $check_ins[1]['check_in_id'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $check_ins[0]['check_in_id'] );
		$this->assertSame( MonitorSlug::for_host( 'example.org' ), $check_ins[0]['monitor_slug'] );
		$this->assertSame( MonitorSlug::for_host( 'example.org' ), $check_ins[1]['monitor_slug'] );
		$this->assertArrayHasKey( 'duration', $check_ins[1] );
		$this->assertGreaterThanOrEqual( 0.0, (float) $check_ins[1]['duration'] );
		$this->assertSame( 15, $check_ins[1]['monitor_config']['schedule']['value'] );
		$this->assertSame( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler::store()->get_status( (string) $id ) );
		$transactions = $this->sink->transactions();
		$this->assertCount( 1, $transactions );
		$this->assertSame( DraftInvoiceWorkflow::RECOVERY_ACTION, $transactions[0]['transaction'] );
		$this->assertSame( 'queue.task', $transactions[0]['contexts']['trace']['op'] );
	}

	public function test_failed_sweep_reports_error_and_rethrows(): void {
		Monitor::reset_for_tests();
		$disabled_status = $this->status_after_failing_sweep();
		$this->assertSame( 0, $this->sink->request_count() );

		$this->enable_monitoring();
		$enabled_status = $this->status_after_failing_sweep();

		$check_ins = $this->sink->check_ins();
		$this->assertSame( array( 'in_progress', 'error' ), array_column( $check_ins, 'status' ) );
		$this->assertSame( $check_ins[0]['check_in_id'], $check_ins[1]['check_in_id'] );
		$this->assertArrayHasKey( 'duration', $check_ins[1] );
		$this->assertSame( ActionScheduler_Store::STATUS_FAILED, $disabled_status );
		$this->assertSame( $disabled_status, $enabled_status, 'Action Scheduler records the failure as when monitoring is off.' );
		$this->assertSame( 'internal_error', $this->sink->transactions()[0]['contexts']['trace']['status'] );
	}

	public function test_disabled_sweep_sends_nothing(): void {
		Monitor::reset_for_tests();
		$id = $this->sweep_action_id();

		ActionScheduler::runner()->process_action( $id, 'einv-test' );
		Monitor::flush();

		$this->assertSame( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler::store()->get_status( (string) $id ) );
		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_status_sync_run_checks_in(): void {
		$this->enable_monitoring();
		$id = $this->hourly_action_id( MatbaoStatusSync::ACTION, true );

		ActionScheduler::runner()->process_action( $id, 'einv-test' );

		$check_ins = $this->sink->check_ins();
		$this->assertSame( array( 'in_progress', 'ok' ), array_column( $check_ins, 'status' ) );
		$this->assertSame( $check_ins[0]['check_in_id'], $check_ins[1]['check_in_id'] );
		$slug = MonitorSlug::for_host( 'example.org', MonitorSlug::STATUS_SYNC );
		$this->assertSame( $slug, $check_ins[0]['monitor_slug'] );
		$this->assertSame( $slug, $check_ins[1]['monitor_slug'] );
		$this->assertArrayHasKey( 'duration', $check_ins[1] );
		$schedule = $check_ins[0]['monitor_config']['schedule'];
		$this->assertSame( 1, $schedule['value'] );
		$this->assertSame( 'hour', $schedule['unit'] );
		$this->assertSame( 30, $check_ins[0]['monitor_config']['checkin_margin'] );
		$this->assertSame( 20, $check_ins[0]['monitor_config']['max_runtime'] );
	}

	public function test_status_sync_failure_checks_in_error(): void {
		$this->enable_monitoring();
		$throwing = static function (): never {
			throw new RuntimeException( 'x' );
		};
		add_action( MatbaoStatusSync::ACTION, $throwing, 5 );
		$id = $this->hourly_action_id( MatbaoStatusSync::ACTION, true );

		try {
			ActionScheduler::runner()->process_action( $id, 'einv-test' );
		} finally {
			remove_action( MatbaoStatusSync::ACTION, $throwing, 5 );
		}

		$this->assertSame( array( 'in_progress', 'error' ), array_column( $this->sink->check_ins(), 'status' ) );
	}

	public function test_status_sync_retry_action_has_no_check_in(): void {
		$this->enable_monitoring();
		$id = $this->hourly_action_id( StatusSyncBackoff::RETRY_ACTION, false );

		ActionScheduler::runner()->process_action( $id, 'einv-test' );
		Monitor::flush();

		$this->assertSame( array(), $this->sink->check_ins() );
		$this->assertCount( 1, $this->sink->transactions() );
	}

	/**
	 * A fresh pending action of the plugin group due now.
	 *
	 * @param string $hook      Action hook.
	 * @param bool   $recurring Whether to schedule it hourly rather than once.
	 */
	private function hourly_action_id( string $hook, bool $recurring ): int {
		as_unschedule_all_actions( $hook, array(), DraftInvoiceWorkflow::GROUP );

		return $recurring
			? as_schedule_recurring_action( time() - 1, HOUR_IN_SECONDS, $hook, array(), DraftInvoiceWorkflow::GROUP )
			: as_schedule_single_action( time() - 1, $hook, array(), DraftInvoiceWorkflow::GROUP );
	}

	/**
	 * Runs a sweep whose hook throws and returns the action status Action Scheduler stored.
	 */
	private function status_after_failing_sweep(): string {
		$throwing = static function (): never {
			throw new RuntimeException( 'x' );
		};
		add_action( DraftInvoiceWorkflow::RECOVERY_ACTION, $throwing, 5 );
		$id = $this->sweep_action_id();

		try {
			ActionScheduler::runner()->process_action( $id, 'einv-test' );
		} finally {
			remove_action( DraftInvoiceWorkflow::RECOVERY_ACTION, $throwing, 5 );
		}

		return ActionScheduler::store()->get_status( (string) $id );
	}

	/**
	 * A fresh pending sweep action in the plugin group, replacing any queued one.
	 */
	private function sweep_action_id(): int {
		as_unschedule_all_actions( DraftInvoiceWorkflow::RECOVERY_ACTION, array(), DraftInvoiceWorkflow::GROUP );

		return as_schedule_recurring_action( time() - 1, 15 * MINUTE_IN_SECONDS, DraftInvoiceWorkflow::RECOVERY_ACTION, array(), DraftInvoiceWorkflow::GROUP );
	}
}
