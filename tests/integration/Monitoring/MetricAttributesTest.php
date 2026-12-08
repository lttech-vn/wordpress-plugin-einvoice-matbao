<?php
/**
 * Closed allowlist of metric attributes.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Monitoring\MetricAttributes;
use LTTech\EinvoiceMatbao\Monitoring\Scrubber;
use WP_UnitTestCase;

final class MetricAttributesTest extends WP_UnitTestCase {

	public function test_unknown_key_dropped(): void {
		$this->assertSame( array(), MetricAttributes::normalize( array( 'order_id' => '42' ), new Scrubber() ) );
	}

	public function test_unknown_error_code_becomes_other(): void {
		$this->assertSame( array( 'error_code' => 'other' ), MetricAttributes::normalize( array( 'error_code' => 'buyer@example.com' ), new Scrubber() ) );
	}

	public function test_known_error_code_kept(): void {
		$this->assertSame( array( 'error_code' => 'matbao_http' ), MetricAttributes::normalize( array( 'error_code' => 'matbao_http' ), new Scrubber() ) );
	}

	public function test_unknown_endpoint_becomes_other(): void {
		$this->assertSame( array( 'endpoint' => 'other' ), MetricAttributes::normalize( array( 'endpoint' => '/api/invoice/0312345678-001' ), new Scrubber() ) );
	}

	public function test_hook_outside_plugin_becomes_other(): void {
		$attrs = MetricAttributes::normalize( array( 'hook' => 'woocommerce_order_status_completed' ), new Scrubber() );
		$this->assertSame( array( 'hook' => 'other' ), $attrs );
		$this->assertSame( array( 'hook' => DraftInvoiceWorkflow::ACTION ), MetricAttributes::normalize( array( 'hook' => DraftInvoiceWorkflow::ACTION ), new Scrubber() ) );
	}

	public function test_status_class(): void {
		$this->assertSame( '2xx', MetricAttributes::status_class( 200 ) );
		$this->assertSame( '5xx', MetricAttributes::status_class( 503 ) );
		$this->assertSame( 'transport', MetricAttributes::status_class( null ) );
	}
}
