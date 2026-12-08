<?php
/**
 * Metric construction from plain values.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use InvalidArgumentException;
use LTTech\EinvoiceMatbao\Monitoring\MetricFactory;
use LTTech\EinvoiceMatbao\Monitoring\MonitoringConfig;
use LTTech\EinvoiceMatbao\Monitoring\Scrubber;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use Sentry\Metrics\Types\CounterMetric;
use Sentry\Metrics\Types\DistributionMetric;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\TraceId;
use WP_UnitTestCase;

final class MetricFactoryTest extends WP_UnitTestCase {

	use MonitoringFixture;

	public function tear_down(): void {
		$this->reset_monitoring();
		parent::tear_down();
	}

	/**
	 * Builds a metric with fixed trace identity.
	 *
	 * @param string               $type  Metric type.
	 * @param string               $unit  Unit name.
	 * @param array<string, mixed> $attrs Attributes.
	 */
	private function build( string $type, string $unit = '', array $attrs = array() ): \Sentry\Metrics\Types\Metric {
		$this->enable_monitoring();

		return MetricFactory::build(
			$type,
			'einvoice.test',
			2.5,
			$unit,
			$attrs,
			new Scrubber(),
			MonitoringConfig::current(),
			new TraceId( str_repeat( 'a', 32 ) ),
			new SpanId( str_repeat( 'b', 16 ) )
		);
	}

	public function test_counter_type_builds_counter(): void {
		$this->assertInstanceOf( CounterMetric::class, $this->build( 'counter' ) );
	}

	public function test_distribution_type_builds_distribution_with_unit(): void {
		$metric = $this->build( 'distribution', 'millisecond' );

		$this->assertInstanceOf( DistributionMetric::class, $metric );
		$this->assertSame( 'millisecond', (string) $metric->getUnit() );
		$this->assertSame( str_repeat( 'a', 32 ), (string) $metric->getTraceId() );
		$this->assertSame( str_repeat( 'b', 16 ), (string) $metric->getSpanId() );
	}

	public function test_empty_unit_means_none(): void {
		$this->assertNull( $this->build( 'counter' )->getUnit() );
	}

	public function test_unknown_type_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->build( 'gauge' );
	}

	public function test_unknown_unit_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		$this->build( 'counter', 'parsec' );
	}

	public function test_base_attributes_and_allowlisted_attrs(): void {
		$config     = MonitoringConfig::current();
		$attributes = $this->build(
			'counter',
			'',
			array(
				'status_class' => '2xx',
				'order_id'     => '7',
			)
		)->getAttributes()->all();

		$this->assertEqualsCanonicalizing( array( 'sentry.release', 'sentry.environment', 'site', 'status_class' ), array_keys( $attributes ) );
		$this->assertSame( $config->site, $attributes['site']->getValue() );
		$this->assertSame( '2xx', $attributes['status_class']->getValue() );
	}
}
