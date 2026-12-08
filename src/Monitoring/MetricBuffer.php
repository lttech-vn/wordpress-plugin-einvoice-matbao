<?php
/**
 * Buffer of metrics waiting to be sent.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use Sentry\Metrics\Types\Metric;

/**
 * Keeps the newest MAX metrics. A `deferred` metric was recorded inside a deferred transaction
 * (see DeferredTransactions) and shares its fate: it is only sent with it, or dropped with it.
 */
final class MetricBuffer {

	/**
	 * Metrics kept between sends; older ones are dropped first.
	 */
	public const MAX = 100;

	/**
	 * Buffered entries, oldest first.
	 *
	 * @var list<array{metric: Metric, deferred: bool}>
	 */
	private array $entries = array();

	/**
	 * Buffers a metric.
	 *
	 * @param Metric $metric   Metric.
	 * @param bool   $deferred Whether it belongs to a deferred transaction.
	 */
	public function add( Metric $metric, bool $deferred ): void {
		$this->entries[] = array(
			'metric'   => $metric,
			'deferred' => $deferred,
		);
		if ( count( $this->entries ) > self::MAX ) {
			array_shift( $this->entries );
		}
	}

	/**
	 * Removes and returns the metrics of one kind.
	 *
	 * @param bool $deferred Whether to take the deferred metrics.
	 * @return list<Metric>
	 */
	public function take( bool $deferred ): array {
		$taken = array();
		$kept  = array();
		foreach ( $this->entries as $entry ) {
			if ( $entry['deferred'] === $deferred ) {
				$taken[] = $entry['metric'];
			} else {
				$kept[] = $entry;
			}
		}
		$this->entries = $kept;

		return $taken;
	}

	/**
	 * Drops the deferred metrics.
	 */
	public function drop_deferred(): void {
		$this->take( true );
	}

	/**
	 * Whether nothing is buffered.
	 */
	public function is_empty(): bool {
		return array() === $this->entries;
	}
}
