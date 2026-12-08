<?php
/**
 * Monitoring output of the plugin's WordPress/WooCommerce hook callbacks.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Buyer\BuyerRequestStore;
use LTTech\EinvoiceMatbao\Buyer\BuyerRules;
use LTTech\EinvoiceMatbao\Checkout\BlocksCheckout;
use LTTech\EinvoiceMatbao\Checkout\ClassicCheckout;
use LTTech\EinvoiceMatbao\Monitoring\Backend;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Privacy\BuyerPersonalData;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use RuntimeException;
use WC_Order;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Callbacks are invoked directly with a failing order; the Sentry endpoint is faked at the HTTP boundary.
 * Failure messages carry the buyer's values (not matched by any pattern) so redaction really has to work.
 */
final class HookFailureEventTest extends WP_UnitTestCase {

	use MonitoringFixture;

	public const COMPANY   = 'Cong Ty Hoa Mai';
	private const LAST     = 'Tran Thi Lan';
	private const EMAIL    = 'lê@example.vn'; // The character before the @ keeps the e-mail pattern from matching.
	private const TAX_CODE = '0000000000-001';
	private const STORE    = 'woocommerce_store_api_checkout_update_order_from_request';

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

	public function set_up(): void {
		parent::set_up();
		$this->http = FakeHttp::install();
		$this->sink = SentrySink::install( $this->http );
	}

	public function tear_down(): void {
		$_POST = array();
		remove_all_filters( 'wc_order_statuses' );
		remove_all_filters( 'woocommerce_order_query' );
		$this->reset_monitoring();
		$this->http->uninstall();
		parent::tear_down();
	}

	/**
	 * Order whose only meta write throws an exception echoing the buyer.
	 *
	 * @param string $message Exception message.
	 */
	private static function failing_order( string $message ): WC_Order {
		$order          = new class() extends WC_Order {
			/**
			 * Message of the exception thrown on a meta write.
			 *
			 * @var string
			 */
			public string $failure = '';

			/**
			 * The exception thrown last.
			 *
			 * @var RuntimeException|null
			 */
			public ?RuntimeException $thrown = null;

			public function update_meta_data( $key, $value, $meta_id = 0 ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- override keeps the parent signature.
				$this->thrown = new RuntimeException( $this->failure );
				throw $this->thrown; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test exception, never rendered.
			}
		};
		$order->failure = $message;
		$order->set_billing_first_name( 'Lan' );
		$order->set_billing_last_name( self::LAST );
		$order->set_billing_phone( '0901234567' );
		$order->set_billing_email( 'lan@example.vn' );
		$order->set_billing_address_1( '12 Nguyen Trai' );
		$order->set_billing_city( 'Ha Noi' );

		return $order;
	}

	/**
	 * A valid business request of Blocks checkout.
	 *
	 * @param array<string, mixed> $override Fields to replace.
	 */
	private static function blocks_request( array $override = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_param(
			'extensions',
			array(
				BlocksCheckout::EXTENSION_NAMESPACE => $override + array(
					'request_invoice' => true,
					'buyer_type'      => 'business',
					'business_name'   => self::COMPANY,
					'tax_code'        => self::TAX_CODE,
				),
			)
		);

		return $request;
	}

	/**
	 * Posted data of a valid Classic business request.
	 *
	 * @param string $tax_code Tax code.
	 * @return array<string, string>
	 */
	private static function classic_post( string $tax_code = self::TAX_CODE ): array {
		$_POST = array(
			'einv_request_invoice' => '1',
			'einv_buyer_type'      => 'business',
			'einv_business_name'   => self::COMPANY,
			'einv_tax_code'        => $tax_code,
		);

		return array(
			'billing_first_name' => 'Lan',
			'billing_last_name'  => self::LAST,
			'billing_phone'      => '0901234567',
			'billing_email'      => 'lan@example.vn',
			'billing_address_1'  => '12 Nguyen Trai',
			'billing_city'       => 'Ha Noi',
		);
	}

	/**
	 * Events of the hook component.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function hook_events(): array {
		Monitor::flush();

		return array_values( array_filter( $this->sink->events(), static fn( array $e ): bool => 'hook' === ( $e['tags']['component'] ?? '' ) ) );
	}

	/**
	 * Runs $callback and returns the exception it throws.
	 *
	 * @param callable $callback Code under test.
	 */
	private static function thrown_by( callable $callback ): \Throwable {
		try {
			$callback();
		} catch ( \Throwable $e ) {
			return $e;
		}
		self::fail( 'Nothing was thrown.' );
	}

	/**
	 * Asserts no payload sent to the sink contains $value.
	 *
	 * @param string $value Value that must not leave the site.
	 */
	private function assert_not_sent( string $value ): void {
		Monitor::flush();
		$this->assertGreaterThan( 0, $this->sink->request_count() );
		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsString( $value, $body );
		}
	}

	public function test_blocks_save_unexpected_exception_reported_and_rethrown(): void {
		$this->enable_monitoring();
		$order = self::failing_order( 'meta write failed' );

		$thrown = self::thrown_by( static fn() => BlocksCheckout::save_to_order( $order, self::blocks_request() ) );

		$this->assertNotNull( $order->thrown );
		$this->assertSame( $order->thrown, $thrown );
		$events = $this->hook_events();
		$this->assertCount( 1, $events );
		$this->assertSame( self::STORE, $events[0]['tags']['hook'] );
		$this->assertSame( 'error', $events[0]['level'] );
		$this->assertNotEmpty( $events[0]['exception']['values'][0]['stacktrace']['frames'] );
	}

	public function test_classic_save_unexpected_exception_reported(): void {
		$this->enable_monitoring();
		$data  = self::classic_post();
		$order = self::failing_order( 'meta write failed' );

		$thrown = self::thrown_by( static fn() => ClassicCheckout::save_to_order( $order, $data ) );

		$this->assertSame( 'meta write failed', $thrown->getMessage() );
		$events = $this->hook_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'woocommerce_checkout_create_order', $events[0]['tags']['hook'] );
	}

	public function test_classic_invalid_tax_code_not_reported(): void {
		$this->enable_monitoring();
		$data  = self::classic_post( '12' );
		$order = self::failing_order( 'must not be reached' );

		$thrown = self::thrown_by( static fn() => ClassicCheckout::save_to_order( $order, $data ) );

		$this->assertSame( \Exception::class, $thrown::class );
		$this->assertSame( esc_html( BuyerRules::messages()['tax_code'] ), $thrown->getMessage() );
		Monitor::flush();
		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_blocks_invalid_business_name_not_reported(): void {
		$this->enable_monitoring();
		$order = self::failing_order( 'must not be reached' );

		$thrown = self::thrown_by( static fn() => BlocksCheckout::save_to_order( $order, self::blocks_request( array( 'business_name' => '' ) ) ) );

		$this->assertInstanceOf( \Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class, $thrown );
		$this->assertSame( 400, $thrown->getCode() );
		Monitor::flush();
		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_checkout_exception_echoing_buyer_masked(): void {
		$this->enable_monitoring();
		$message = 'Cannot save ' . self::COMPANY . ' / ' . self::LAST . ' / ' . self::TAX_CODE . ' / 12 Nguyen Trai / 0901234567 / lan@example.vn';
		$order   = self::failing_order( $message );

		self::thrown_by( static fn() => BlocksCheckout::save_to_order( $order, self::blocks_request() ) );
		$data = self::classic_post();
		self::thrown_by( static fn() => ClassicCheckout::save_to_order( $order, $data ) );

		$this->assertCount( 2, $this->hook_events() );
		// The e-mail is also caught by the pattern layer; the other values only by the known-values layer.
		foreach ( array( self::COMPANY, self::LAST, self::TAX_CODE, '12 Nguyen Trai', '0901234567', 'lan@example.vn' ) as $value ) {
			$this->assert_not_sent( $value );
		}
	}

	public function test_classic_validate_failure_masks_posted_billing(): void {
		$this->enable_monitoring();
		$data = self::classic_post();
		// BuyerRules::validate() fails on an unreadable hook object: a failing WP_Error stands in for it.
		$errors                 = new class() extends \WP_Error {
			public function add( $code, $message, $data = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- override keeps the parent signature.
				throw new RuntimeException( 'Rejected 12 Nguyen Trai Tran Thi Lan ' . HookFailureEventTest::COMPANY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test exception.
			}
		};
		$_POST['einv_tax_code'] = '12';

		$thrown = self::thrown_by( static fn() => ClassicCheckout::validate( $data, $errors ) );

		$this->assertStringContainsString( '12 Nguyen Trai', $thrown->getMessage() );
		$events = $this->hook_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'woocommerce_after_checkout_validation', $events[0]['tags']['hook'] );
		foreach ( array( '12 Nguyen Trai', self::LAST, self::COMPANY ) as $value ) {
			$this->assert_not_sent( $value );
		}
	}

	public function test_eraser_failure_mid_order_masks_order_values(): void {
		$this->enable_monitoring();
		$order_id = wc_create_order()->get_id();
		$failing  = new class( $order_id ) extends WC_Order {
			public function save_meta_data(): void {
				throw new RuntimeException( 'Cannot erase ' . HookFailureEventTest::COMPANY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test exception.
			}
		};
		$failing->update_meta_data(
			BuyerRequestStore::META_KEY,
			(string) wp_json_encode(
				array(
					'type'          => 'business',
					'business_name' => self::COMPANY,
					'tax_code'      => self::TAX_CODE,
				)
			)
		);
		add_filter( 'woocommerce_order_query', static fn() => array( $failing ) );

		$thrown = self::thrown_by( static fn() => BuyerPersonalData::erase( 'someone@example.vn', 1 ) );

		$this->assertStringContainsString( self::COMPANY, $thrown->getMessage() );
		$events = $this->hook_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'wp_privacy_personal_data_erasers', $events[0]['tags']['hook'] );
		$this->assert_not_sent( self::COMPANY );
	}

	public function test_eraser_failure_masks_email(): void {
		$this->enable_monitoring();
		add_filter(
			'wc_order_statuses',
			static function (): array {
				throw new RuntimeException( 'Erase failed for ' . self::EMAIL ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test exception.
			}
		);

		$thrown = self::thrown_by( static fn() => BuyerPersonalData::erase( self::EMAIL, 1 ) );

		$this->assertStringContainsString( self::EMAIL, $thrown->getMessage() );
		$events = $this->hook_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'wp_privacy_personal_data_erasers', $events[0]['tags']['hook'] );
		$this->assert_not_sent( self::EMAIL );
	}

	public function test_exporter_failure_tagged(): void {
		$this->enable_monitoring();
		add_filter(
			'wc_order_statuses',
			static function (): array {
				throw new RuntimeException( 'Export failed' );
			}
		);

		self::thrown_by( static fn() => BuyerPersonalData::export( self::EMAIL, 1 ) );

		$events = $this->hook_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'wp_privacy_personal_data_exporters', $events[0]['tags']['hook'] );
	}

	public function test_order_anonymized_failure_reported(): void {
		$this->enable_monitoring();
		$order = new class() extends WC_Order {
			public function save_meta_data(): void {
				throw new RuntimeException( 'Cannot erase ' . HookFailureEventTest::COMPANY ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test exception.
			}
		};
		$order->update_meta_data(
			BuyerRequestStore::META_KEY,
			(string) wp_json_encode(
				array(
					'type'          => 'business',
					'business_name' => self::COMPANY,
					'tax_code'      => self::TAX_CODE,
				)
			)
		);

		$thrown = self::thrown_by( static fn() => BuyerPersonalData::on_woocommerce_order_anonymized( $order ) );

		$this->assertStringContainsString( self::COMPANY, $thrown->getMessage() );
		$events = $this->hook_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'woocommerce_privacy_remove_order_personal_data', $events[0]['tags']['hook'] );
		$this->assert_not_sent( self::COMPANY );
	}

	public function test_success_sends_nothing(): void {
		$this->enable_monitoring();
		$order = new WC_Order();
		$order->set_billing_first_name( 'Lan' );
		$order->set_billing_last_name( self::LAST );
		$order->set_billing_phone( '0901234567' );
		$order->set_billing_email( 'lan@example.vn' );
		$order->set_billing_address_1( '12 Nguyen Trai' );
		$order->set_billing_city( 'Ha Noi' );

		BlocksCheckout::save_to_order( $order, self::blocks_request() );
		$data = self::classic_post();
		ClassicCheckout::save_to_order( $order, $data );
		BuyerPersonalData::erase( 'nobody@example.vn', 1 );

		Monitor::flush();
		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_reporting_failure_rethrows_original(): void {
		$this->enable_monitoring();
		Monitor::reset_for_tests( self::throwing_backend() );
		$previous = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- expected internal-failure line.
		$order    = self::failing_order( 'meta write failed' );

		try {
			$thrown = self::thrown_by( static fn() => BlocksCheckout::save_to_order( $order, self::blocks_request() ) );
		} finally {
			ini_set( 'error_log', $previous ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restoring.
		}

		$this->assertInstanceOf( RuntimeException::class, $thrown );
		$this->assertSame( 'meta write failed', $thrown->getMessage() );
	}

	/**
	 * Monitoring off: a failing callback loads no SDK and sends nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_off_loads_no_sdk(): void {
		Monitor::reset_for_tests();
		$order = self::failing_order( 'meta write failed' );

		$thrown = self::thrown_by( static fn() => BlocksCheckout::save_to_order( $order, self::blocks_request() ) );

		$this->assertSame( 'meta write failed', $thrown->getMessage() );
		$this->assertSame( array(), $this->http->raw_requests() );
		$this->assertFalse( class_exists( 'Sentry\\ClientBuilder', false ) );
		$this->assertFalse( class_exists( 'Sentry\\State\\Hub', false ) );
	}

	/**
	 * Backend whose every capture fails.
	 */
	private static function throwing_backend(): Backend {
		return new class() implements Backend {
			public function capture_exception( \Throwable $e, array $tags, array $known, array $contexts, string $level, array $fingerprint ): ?string {
				throw new RuntimeException( 'backend down' );
			}

			public function capture_message( string $msg, string $level, array $tags, array $fingerprint, array $known, array $contexts ): ?string {
				throw new RuntimeException( 'backend down' );
			}

			public function start_transaction( string $name, string $op, array $known, bool $deferred = false ): void {
			}

			public function finish_transaction( string $status ): void {
			}

			public function finish_transaction_for_http_status( int $code ): void {
			}

			public function span( string $op, string $description, callable $callback, callable $data_of_result, array $known ): mixed {
				return $callback();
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
