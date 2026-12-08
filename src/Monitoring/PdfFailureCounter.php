<?php
/**
 * Counts repeated customer PDF download failures.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

/**
 * One failed download is noise; the same failure for the same order again and again is a problem.
 * Counts per order and reason in a transient and sends a single warning when the count reaches
 * THRESHOLD inside WINDOW. Stores only the count and the first-failure time. The transient
 * read-modify-write is not atomic: concurrent downloads may send the warning twice or skip it.
 */
final class PdfFailureCounter {

	public const THRESHOLD = 3;
	public const WINDOW    = DAY_IN_SECONDS;

	private const KEY_PREFIX = 'einvoice_matbao_pdf_fail_';

	/**
	 * Clock override for tests.
	 *
	 * @var callable|null
	 */
	private $now;

	/**
	 * Creates the counter.
	 *
	 * @param callable|null $now `callable(): int` Unix time; defaults to time().
	 */
	public function __construct( ?callable $now = null ) {
		$this->now = $now;
	}

	/**
	 * Counts one failure; sends the warning on the THRESHOLD-th one in the window. Does nothing
	 * and stores nothing while monitoring is off.
	 *
	 * @param int    $order_id Order of the invoice.
	 * @param string $reason   `recheck_<outcome>`, `download_<kind>` or `no_client`.
	 */
	public function record( int $order_id, string $reason ): void {
		if ( ! Monitor::is_active() ) {
			return;
		}

		$now   = null === $this->now ? time() : (int) ( $this->now )();
		$key   = self::KEY_PREFIX . md5( $order_id . '|' . $reason );
		$state = $this->read( $key, $now );
		++$state['count'];
		set_transient( $key, $state, max( 1, $state['first'] + self::WINDOW - $now ) );

		if ( self::THRESHOLD !== $state['count'] ) {
			return;
		}
		Monitor::capture_message(
			'Customer invoice download keeps failing',
			'warning',
			array(
				'component'  => 'customer_pdf',
				'order_id'   => $order_id,
				'error_kind' => $reason,
			),
			array( 'pdf-download', $reason )
		);
	}

	/**
	 * The stored state, or a fresh one when missing, malformed or older than the window.
	 *
	 * @param string $key Transient key.
	 * @param int    $now Current time.
	 * @return array{count: int, first: int}
	 */
	private function read( string $key, int $now ): array {
		$stored = get_transient( $key );
		if (
			is_array( $stored )
			&& isset( $stored['count'], $stored['first'] )
			&& is_int( $stored['count'] ) && is_int( $stored['first'] )
			&& $stored['count'] >= 0 && $stored['first'] <= $now
			&& $now - $stored['first'] <= self::WINDOW
		) {
			return array(
				'count' => $stored['count'],
				'first' => $stored['first'],
			);
		}

		return array(
			'count' => 0,
			'first' => $now,
		);
	}
}
