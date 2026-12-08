<?php
/**
 * Builds SDK metrics from plain values.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use InvalidArgumentException;
use Sentry\Metrics\Types\CounterMetric;
use Sentry\Metrics\Types\DistributionMetric;
use Sentry\Metrics\Types\Metric;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\TraceId;
use Sentry\Unit;

/**
 * Validates type and unit, reduces attributes to the MetricAttributes allowlist and adds the
 * release, environment and site attributes. Trace identity is resolved by the caller.
 */
final class MetricFactory {

	/**
	 * Builds one metric.
	 *
	 * @param string               $type     `counter` or `distribution`.
	 * @param string               $name     Metric name.
	 * @param float                $value    Value.
	 * @param string               $unit     SDK unit name, for example `millisecond`; empty for none.
	 * @param array<string, mixed> $attrs    Raw attributes.
	 * @param Redactor             $redactor Redactor holding the known values of the call.
	 * @param MonitoringConfig     $config   Active configuration.
	 * @param TraceId              $trace_id Trace the metric belongs to.
	 * @param SpanId               $span_id  Span the metric belongs to.
	 * @throws InvalidArgumentException For an unknown type or unit.
	 */
	public static function build( string $type, string $name, float $value, string $unit, array $attrs, Redactor $redactor, MonitoringConfig $config, TraceId $trace_id, SpanId $span_id ): Metric {
		if ( '' !== $unit && ! method_exists( Unit::class, $unit ) ) {
			throw new InvalidArgumentException( 'Unknown metric unit.' );
		}

		$attributes = array(
			'sentry.release'     => $config->release,
			'sentry.environment' => $config->environment,
			'site'               => $config->site,
		) + MetricAttributes::normalize( $attrs, $redactor );
		$sdk_unit   = '' === $unit ? null : Unit::{$unit}();
		$now        = microtime( true );

		return match ( $type ) {
			'counter'      => new CounterMetric( $name, $value, $trace_id, $span_id, $attributes, $now, $sdk_unit ),
			'distribution' => new DistributionMetric( $name, $value, $trace_id, $span_id, $attributes, $now, $sdk_unit ),
			default        => throw new InvalidArgumentException( 'Unknown metric type.' ),
		};
	}
}
