<?php
/**
 * Staff editing the invoice request in the billing column of the order screen.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use Automattic\WooCommerce\Utilities\OrderUtil;
use DOMDocument;
use DOMElement;
use DOMXPath;
use LTTech\EinvoiceMatbao\Admin\OrderBuyerRequestBox;
use LTTech\EinvoiceMatbao\Buyer\BuyerRequestStore;
use LTTech\EinvoiceMatbao\Buyer\BuyerRules;
use LTTech\EinvoiceMatbao\Encryption;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRecord;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Invoice\OrderChangeWatcher;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use WC_Order;

// phpcs:disable WordPress.Security.NonceVerification -- the tests build the request the handler verifies.

/**
 * Render, save through `woocommerce_process_shop_order_meta` and the after-save notice. Core's
 * own order save (priority 40) does not run here: tests save billing and status on the order
 * before firing the hook, as core would. All identity numbers are fake.
 */
final class OrderBuyerRequestBoxTest extends InvoiceWorkflowTestCase {

	private const ID_OLD = '001234561234';
	private const ID_NEW = '009999995678';

	/**
	 * Codes passed to the needs-attention hook.
	 *
	 * @var \stdClass
	 */
	private \stdClass $attention;

	public function set_up(): void {
		parent::set_up();
		OrderChangeWatcher::reset();
		OrderChangeWatcher::register();
		// The is_admin() branch of Plugin::register() does not run under PHPUnit.
		OrderBuyerRequestBox::register();
		$this->attention        = new \stdClass();
		$this->attention->codes = array();
		add_action(
			DraftInvoiceWorkflow::NEEDS_ATTENTION_ACTION,
			function ( InvoiceRecord $invoice, InvoiceErrorCode $code ): void {
				$this->attention->codes[] = $code->value;
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		OrderChangeWatcher::reset();
		$_POST = array();
		$_GET  = array();
		parent::tear_down();
	}

	/**
	 * A pending order with valid billing and, optionally, a stored request.
	 *
	 * @param array<string, string>|null $request Stored request.
	 */
	private function order_with( ?array $request ): WC_Order {
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->set_billing_address_1( 'Số 1 Đường Thử' );
		$order->set_billing_phone( '0901234567' );
		if ( null !== $request ) {
			( new BuyerRequestStore() )->save( $order, $request );
		}
		$order->save();

		return $order;
	}

	/**
	 * A stored business request.
	 *
	 * @return array<string, string>
	 */
	private function business(): array {
		return array(
			'type'          => 'business',
			'business_name' => 'Công ty ABC',
			'tax_code'      => '0312345678',
			'address'       => '',
			'id_encrypted'  => '',
			'id_mask'       => '',
		);
	}

	/**
	 * A stored individual request; encrypts with the test key.
	 *
	 * @return array<string, string>
	 */
	private function individual(): array {
		$this->with_encryption_key();

		return array(
			'type'          => 'individual',
			'business_name' => '',
			'tax_code'      => '',
			'address'       => '',
			'id_encrypted'  => ( new Encryption() )->encrypt( self::ID_OLD ),
			'id_mask'       => BuyerRules::mask_id_number( self::ID_OLD ),
		);
	}

	private function without_encryption_key(): void {
		remove_all_filters( 'einvoice_matbao_encryption_key' );
	}

	private function fresh( WC_Order $order ): WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( WC_Order::class, $fresh );

		return $fresh;
	}

	private function stored_meta( WC_Order $order ): string {
		return (string) $this->fresh( $order )->get_meta( BuyerRequestStore::META_KEY );
	}

	/**
	 * The stored request.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, string>|null
	 */
	private function stored( WC_Order $order ): ?array {
		return ( new BuyerRequestStore() )->load( $this->fresh( $order ) );
	}

	private function render( WC_Order $order ): string {
		ob_start();
		OrderBuyerRequestBox::render( $this->fresh( $order ) );

		return (string) ob_get_clean();
	}

	private function xpath( string $html ): DOMXPath {
		$document = new DOMDocument();
		libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>' );
		libxml_clear_errors();

		return new DOMXPath( $document );
	}

	private function input( string $html, string $name, ?string $value = null ): DOMElement {
		$query = '//input[@name="' . $name . '"' . ( null === $value ? '' : ' and @value="' . $value . '"' ) . ']';
		$node  = $this->xpath( $html )->query( $query )->item( 0 );
		$this->assertInstanceOf( DOMElement::class, $node, $query );

		return $node;
	}

	/**
	 * The `einv_*` fields a browser would post from the rendered block, with overrides (null removes).
	 *
	 * @param WC_Order                   $order     Order.
	 * @param array<string, string|null> $overrides Field overrides.
	 * @return array<string, string>
	 */
	private function post_from_render( WC_Order $order, array $overrides = array() ): array {
		$post = array();
		foreach ( $this->xpath( $this->render( $order ) )->query( '//input[starts-with(@name, "einv_")]' ) as $input ) {
			$this->assertInstanceOf( DOMElement::class, $input );
			$is_choice = in_array( $input->getAttribute( 'type' ), array( 'checkbox', 'radio' ), true );
			if ( $input->hasAttribute( 'disabled' ) || ( $is_choice && ! $input->hasAttribute( 'checked' ) ) ) {
				continue;
			}
			$post[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
		}
		foreach ( $overrides as $name => $value ) {
			if ( null === $value ) {
				unset( $post[ $name ] );
			} else {
				$post[ $name ] = $value;
			}
		}

		return $post;
	}

	/**
	 * Fires the order save hook with the given post, as core does after saving billing.
	 *
	 * @param WC_Order              $order Order.
	 * @param array<string, string> $post  Submitted fields.
	 */
	private function submit( WC_Order $order, array $post ): void {
		$_POST = $post;
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a WooCommerce hook.
		do_action( 'woocommerce_process_shop_order_meta', $order->get_id(), $this->fresh( $order ) );
		$_POST = array();
	}

	/**
	 * Submits the rendered block with overrides (marker and nonce come from the render).
	 *
	 * @param WC_Order                   $order     Order.
	 * @param array<string, string|null> $overrides Field overrides.
	 */
	private function submit_block( WC_Order $order, array $overrides = array() ): void {
		$this->submit( $order, $this->post_from_render( $order, $overrides ) );
	}

	/**
	 * Output of the notice hook on the order screen.
	 *
	 * @param WC_Order                   $order           Order.
	 * @param bool                       $on_order_screen Whether the current screen is the order edit screen.
	 * @param array<string, string>|null $query           Query string; defaults to the HPOS `id` of the order.
	 */
	private function notice( WC_Order $order, bool $on_order_screen = true, ?array $query = null ): string {
		set_current_screen( 'dashboard' ); // OrderUtil requires an admin request.
		if ( $on_order_screen ) {
			set_current_screen( OrderUtil::get_order_admin_screen() );
		}
		$_GET = $query ?? array( 'id' => (string) $order->get_id() );
		ob_start();
		OrderBuyerRequestBox::print_notice();

		return (string) ob_get_clean();
	}

	private function errors_transient( WC_Order $order ): mixed {
		return get_transient( sprintf( OrderBuyerRequestBox::ERRORS_TRANSIENT, get_current_user_id(), $order->get_id() ) );
	}

	private function notes_text( WC_Order $order ): string {
		return implode( ' ', array_map( static fn( $note ): string => $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
	}

	public function test_renders_business_summary_and_prefilled_form(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );

		$html = $this->render( $order );

		$this->assertStringContainsString( 'Doanh nghiệp', $html );
		$this->assertStringContainsString( 'Công ty ABC', $html );
		$this->assertStringContainsString( '0312345678', $html );
		$this->assertStringContainsString( 'value="0312345678"', $html );
		$this->assertSame( 'Công ty ABC', $this->input( $html, 'einv_business_name' )->getAttribute( 'value' ) );
		$this->assertTrue( $this->input( $html, 'einv_buyer_type', 'business' )->hasAttribute( 'checked' ) );
		$this->assertTrue( $this->input( $html, 'einv_request_invoice' )->hasAttribute( 'checked' ) );
		$this->assertSame( 1, $this->xpath( $html )->query( '//div[contains(@class, "address") and contains(@class, "einv-buyer-request-summary")]' )->length );
		$this->assertSame( 1, $this->xpath( $html )->query( '//div[contains(@class, "edit_address") and contains(@class, "einv-buyer-request-form")]' )->length );
		// A named group gives assistive tech (and e2e target keys) a label without the order number.
		$this->assertSame( 1, $this->xpath( $html )->query( '//div[contains(@class, "einv-buyer-request-form") and @role="group" and @aria-label="Thông tin xuất hóa đơn"]' )->length );
		// WooCommerce floats every field; a closing clear gives the group a box of its own.
		$this->assertSame( 1, $this->xpath( $html )->query( '//div[contains(@class, "einv-buyer-request-form")]/*[last()][self::div and @class="clear"]' )->length );
		// WooCommerce stretches every .form-field input to 100% unless it carries the checkbox class.
		foreach ( array( $this->input( $html, 'einv_request_invoice' ), $this->input( $html, 'einv_buyer_type', 'individual' ), $this->input( $html, 'einv_buyer_type', 'business' ) ) as $toggle ) {
			$this->assertContains( 'checkbox', explode( ' ', $toggle->getAttribute( 'class' ) ) );
		}
		$this->assertStringNotContainsString( ' required', $html );
		$this->assertStringNotContainsString( 'pattern=', $html );
		$this->assertStringNotContainsString( 'minlength', $html );
	}

	public function test_renders_walk_in(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( null );

		$html = $this->render( $order );

		$this->assertStringContainsString( 'Không yêu cầu xuất hóa đơn', $html );
		$this->assertFalse( $this->input( $html, 'einv_request_invoice' )->hasAttribute( 'checked' ) );
	}

	public function test_renders_for_new_order(): void {
		$this->login_as( 'shop_manager' );
		$order = wc_create_order();
		$this->assertInstanceOf( WC_Order::class, $order );

		$html = $this->render( $order );

		$this->assertSame( '1', $this->input( $html, OrderBuyerRequestBox::MARKER )->getAttribute( 'value' ) );
		$this->assertFalse( $this->input( $html, 'einv_request_invoice' )->hasAttribute( 'checked' ) );
		$this->assertStringNotContainsString( ' required', $html );
	}

	public function test_individual_id_is_only_masked(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->individual() );

		$html = $this->render( $order );

		$this->assertStringContainsString( '********1234', $html );
		$this->assertStringNotContainsString( self::ID_OLD, $html );
		$id = $this->input( $html, 'einv_id_number' );
		$this->assertSame( '', $id->getAttribute( 'value' ) );
		$this->assertSame( 'off', $id->getAttribute( 'autocomplete' ) );
		$this->assertTrue( $this->input( $html, 'einv_buyer_type', 'individual' )->hasAttribute( 'checked' ) );
		$this->assertStringNotContainsString( ' required', $html );
	}

	public function test_individual_disabled_without_key(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );

		$html = $this->render( $order );

		$this->assertTrue( $this->input( $html, 'einv_buyer_type', 'individual' )->hasAttribute( 'disabled' ) );
		$this->assertStringContainsString( 'Hiện cửa hàng chưa nhận được xuất hóa đơn cho cá nhân.', $html );
	}

	public function test_stored_individual_without_key_keeps_choice(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->individual() );
		$this->without_encryption_key();

		$html = $this->render( $order );

		$radio = $this->input( $html, 'einv_buyer_type', 'individual' );
		$this->assertTrue( $radio->hasAttribute( 'checked' ) );
		$this->assertFalse( $radio->hasAttribute( 'disabled' ) );
		$this->assertTrue( $this->input( $html, 'einv_id_number' )->hasAttribute( 'disabled' ) );
		$this->assertStringContainsString( '********1234', $html );
	}

	public function test_renders_nothing_for_customer(): void {
		$this->login_as( 'customer' );
		$order = $this->order_with( $this->business() );

		$this->assertSame( '', $this->render( $order ) );
	}

	public function test_staff_creates_business_request(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( null );

		$this->submit_block(
			$order,
			array(
				'einv_request_invoice' => '1',
				'einv_buyer_type'      => 'business',
				'einv_business_name'   => 'Công ty ABC',
				'einv_tax_code'        => '0312345678',
			)
		);

		$stored = $this->stored( $order );
		$this->assertSame( 'business', $stored['type'] ?? null );
		$this->assertSame( '0312345678', $stored['tax_code'] ?? null );
		$this->assertSame( '', $stored['address'] ?? null );
	}

	public function test_switch_to_individual_stores_masked_id(): void {
		$this->with_encryption_key();
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );

		$this->submit_block(
			$order,
			array(
				'einv_buyer_type' => 'individual',
				'einv_id_number'  => self::ID_OLD,
			)
		);

		$stored = $this->stored( $order );
		$this->assertSame( 'individual', $stored['type'] ?? null );
		$this->assertSame( '********1234', $stored['id_mask'] ?? null );
		$this->assertNotSame( self::ID_OLD, $stored['id_encrypted'] ?? null );
		$this->assertSame( self::ID_OLD, ( new Encryption() )->decrypt( $stored['id_encrypted'] ?? '' ) );
		$this->assertSame( '', $stored['business_name'] ?? null );
		$this->assertSame( '', $stored['tax_code'] ?? null );
		$this->assertStringNotContainsString( self::ID_OLD, $this->notes_text( $order ) );
	}

	public function test_replacing_the_id_notes_only_its_mask(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->individual() );

		$this->submit_block( $order, array( 'einv_id_number' => self::ID_NEW ) );

		$this->assertSame( '********5678', $this->stored( $order )['id_mask'] ?? null );
		$notes = $this->notes_text( $order );
		$this->assertStringContainsString( '********5678', $notes );
		$this->assertStringNotContainsString( self::ID_NEW, $notes );
	}

	public function test_unchanged_individual_without_key_resubmits_cleanly(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->individual() );
		$meta  = $this->stored_meta( $order );
		$this->without_encryption_key();

		$this->submit_block( $order );

		$this->assertFalse( $this->errors_transient( $order ) );
		$this->assertSame( $meta, $this->stored_meta( $order ) );
	}

	public function test_no_key_notice_names_the_encryption_message(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );

		$this->submit(
			$order,
			$this->post_from_render(
				$order,
				array(
					'einv_buyer_type' => 'individual',
					'einv_id_number'  => self::ID_OLD,
				)
			)
		);

		$this->assertSame( 'business', $this->stored( $order )['type'] ?? null );
		$this->assertStringContainsString( BuyerRules::messages()['id_encryption'], $this->notice( $order ) );
	}

	public function test_business_without_key_is_saved(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( null );

		$this->submit_block(
			$order,
			array(
				'einv_request_invoice' => '1',
				'einv_buyer_type'      => 'business',
				'einv_business_name'   => 'Công ty ABC',
				'einv_tax_code'        => '0312345678',
			)
		);

		$this->assertSame( 'business', $this->stored( $order )['type'] ?? null );
	}

	public function test_ticked_without_type_shows_type_notice(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( null );

		$this->submit_block( $order, array( 'einv_request_invoice' => '1' ) );

		$this->assertNull( $this->stored( $order ) );
		$this->assertStringContainsString( 'Vui lòng chọn xuất hóa đơn cho cá nhân hoặc doanh nghiệp.', $this->notice( $order ) );
	}

	public function test_business_without_billing_email_shows_email_notice(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( null );
		$order->set_billing_email( '' );
		$order->save();

		$this->submit_block(
			$order,
			array(
				'einv_request_invoice' => '1',
				'einv_buyer_type'      => 'business',
				'einv_business_name'   => 'Công ty ABC',
				'einv_tax_code'        => '0312345678',
			)
		);

		$this->assertNull( $this->stored( $order ) );
		$this->assertStringContainsString( BuyerRules::messages()['email'], $this->notice( $order ) );
	}

	public function test_broken_billing_with_unchanged_request_shows_no_notice(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );
		$meta  = $this->stored_meta( $order );
		$order->set_billing_email( '' );
		$order->save();

		$this->submit_block( $order );

		$this->assertSame( '', $this->fresh( $order )->get_billing_email() );
		$this->assertSame( $meta, $this->stored_meta( $order ) );
		$this->assertFalse( $this->errors_transient( $order ) );
		$this->assertSame( '', $this->notice( $order ) );
	}

	public function test_save_without_marker_keeps_request(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );
		$meta  = $this->stored_meta( $order );

		$this->submit(
			$order,
			$this->post_from_render(
				$order,
				array(
					OrderBuyerRequestBox::MARKER => null,
					'einv_request_invoice'       => null,
				)
			)
		);
		$this->submit( $order, array() );

		$this->assertSame( $meta, $this->stored_meta( $order ) );
	}

	public function test_wrong_nonce_keeps_request(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );
		$meta  = $this->stored_meta( $order );

		$this->submit_block(
			$order,
			array(
				OrderBuyerRequestBox::NONCE_FIELD => 'bad-nonce',
				'einv_request_invoice'            => null,
			)
		);

		$this->assertSame( $meta, $this->stored_meta( $order ) );
	}

	public function test_user_without_order_permission_cannot_save(): void {
		$this->login_as( 'customer' );
		$order = $this->order_with( $this->business() );
		$meta  = $this->stored_meta( $order );

		$this->submit(
			$order,
			array(
				OrderBuyerRequestBox::MARKER      => '1',
				OrderBuyerRequestBox::NONCE_FIELD => wp_create_nonce( OrderBuyerRequestBox::NONCE_ACTION ),
			)
		);

		$this->assertSame( $meta, $this->stored_meta( $order ) );
	}

	public function test_walk_in_save_without_tick_writes_nothing(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( null );

		$this->submit_block( $order );

		$this->assertSame( '', $this->stored_meta( $order ) );
		$this->assertStringNotContainsString( 'xuất hóa đơn', $this->notes_text( $order ) );
	}

	public function test_invalid_tax_code_keeps_request_and_shows_notice_once(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );
		$order->set_billing_phone( '0907777777' );
		$order->save();

		$this->submit_block( $order, array( 'einv_tax_code' => '12' ) );

		$this->assertSame( '0312345678', $this->stored( $order )['tax_code'] ?? null );
		$this->assertSame( '0907777777', $this->fresh( $order )->get_billing_phone() );
		$this->assertStringNotContainsString( '12', (string) wp_json_encode( $this->errors_transient( $order ) ) );
		$this->assertSame( '', $this->notice( $order, false ), 'Not shown on other screens.' );
		$notice = $this->notice( $order );
		$this->assertStringContainsString( 'Chưa lưu thông tin xuất hóa đơn:', $notice );
		$this->assertStringContainsString( esc_html( BuyerRules::messages()['tax_code'] ), $notice );
		$items = $this->xpath( $notice )->query( '//li' );
		$this->assertGreaterThan( 0, $items->length );
		foreach ( $items as $item ) {
			$this->assertStringNotContainsString( '12', $item->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		}
		$this->assertSame( '', $this->notice( $order ) );
	}

	/**
	 * Query strings of the legacy (posts) order screen.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public static function legacy_queries(): array {
		return array(
			'post only'       => array( false ),
			'id zero, post X' => array( true ),
		);
	}

	/**
	 * The legacy screen names the order in `post`.
	 *
	 * @dataProvider legacy_queries
	 *
	 * @param bool $with_zero_id Whether `id=0` is also present.
	 */
	public function test_notice_on_legacy_screen_reads_the_post_id( bool $with_zero_id ): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( null );
		$this->submit_block( $order, array( 'einv_request_invoice' => '1' ) );
		$query = array( 'post' => (string) $order->get_id() ) + ( $with_zero_id ? array( 'id' => '0' ) : array() );

		$notice = $this->notice( $order, true, $query );

		$this->assertStringContainsString( BuyerRules::messages()['type'], $notice );
		$this->assertFalse( $this->errors_transient( $order ) );
	}

	public function test_notice_for_another_order_is_not_shown(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( null );
		$this->submit_block( $order, array( 'einv_request_invoice' => '1' ) );

		$this->assertSame( '', $this->notice( $order, true, array( 'post' => (string) ( $order->get_id() + 1000 ) ) ) );
		$this->assertNotFalse( $this->errors_transient( $order ) );
	}

	public function test_invalid_id_number_is_not_echoed(): void {
		$this->with_encryption_key();
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );

		$this->submit_block(
			$order,
			array(
				'einv_buyer_type' => 'individual',
				'einv_id_number'  => ' 123 ',
			)
		);

		$this->assertSame( 'business', $this->stored( $order )['type'] ?? null );
		$this->assertStringNotContainsString( '123', (string) wp_json_encode( $this->errors_transient( $order ) ) );
		$notice = $this->notice( $order );
		$this->assertStringContainsString( BuyerRules::messages()['id_number'], $notice );
		$this->assertStringNotContainsString( '123', $notice );
		$html = $this->render( $order );
		$this->assertSame( '', $this->input( $html, 'einv_id_number' )->getAttribute( 'value' ) );
	}

	public function test_unticking_removes_request_and_notes(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );

		$this->submit_block( $order, array( 'einv_request_invoice' => null ) );

		$this->assertSame( '', $this->stored_meta( $order ) );
		$this->assertStringContainsString( 'Đã bỏ yêu cầu xuất hóa đơn.', $this->notes_text( $order ) );
	}

	public function test_tax_code_change_adds_private_note_without_values(): void {
		$this->login_as( 'shop_manager' );
		$order = $this->order_with( $this->business() );

		$this->submit_block( $order, array( 'einv_tax_code' => '0319999999' ) );

		$this->assertSame( '0319999999', $this->stored( $order )['tax_code'] ?? null );
		$notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'type'     => 'internal',
			)
		);
		$this->assertCount( 1, $notes, 'One note per change.' );
		$this->assertSame( wp_get_current_user()->display_name, $notes[0]->added_by, 'The note records the editor.' );
		$text = $notes[0]->content;
		$this->assertStringContainsString( 'Mã số thuế', $text );
		$this->assertStringNotContainsString( '0312345678', $text );
		$this->assertStringNotContainsString( '0319999999', $text );
		$customer_notes = wc_get_order_notes(
			array(
				'order_id' => $order->get_id(),
				'type'     => 'customer',
			)
		);
		$this->assertSame( array(), $customer_notes );
	}

	public function test_before_draft_shop_manager_edit_is_sent(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->order_with( $this->business() );
		$order->update_status( 'completed' );
		OrderChangeWatcher::flush();

		$this->login_as( 'shop_manager' );
		$this->submit_block( $order, array( 'einv_tax_code' => '0319999999' ) );
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();

		$this->assertSame( '0319999999', $this->sent_invoices()[0]['NMua_MST'] ?? null );
	}

	public function test_completing_and_editing_in_one_save_sends_new_buyer(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->order_with( null );

		$this->login_as( 'shop_manager' );
		$post  = $this->post_from_render(
			$order,
			array(
				'einv_request_invoice' => '1',
				'einv_buyer_type'      => 'business',
				'einv_business_name'   => 'Công ty ABC',
				'einv_tax_code'        => '0312345678',
			)
		);
		$order = $this->fresh( $order );
		$order->set_status( 'completed' );
		$order->save();
		$this->submit( $order, $post );
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();

		$this->assertSame( '0312345678', $this->sent_invoices()[0]['NMua_MST'] ?? null );
	}

	private function drafted_business_order(): WC_Order {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->order_with( $this->business() );
		$this->complete_and_run( $order );
		OrderChangeWatcher::flush();
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->attention->codes = array();
		$this->login_as( 'shop_manager' );

		return $order;
	}

	public function test_after_draft_with_auto_update_on_queues_one_update(): void {
		$order = $this->drafted_business_order();
		( new Settings() )->save_auto_update_draft( true );

		$this->submit_block( $order, array( 'einv_tax_code' => '0319999999' ) );
		OrderChangeWatcher::flush();

		$this->assertCount( 1, $this->queued_update_action_ids() );
		$this->assertSame( array(), $this->attention->codes );
	}

	public function test_after_draft_with_auto_update_off_warns(): void {
		$order    = $this->drafted_business_order();
		$requests = count( $this->http->requests );

		$this->submit_block( $order, array( 'einv_tax_code' => '0319999999' ) );
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_buyer_changed' ), $this->attention->codes );
		$this->assertCount( $requests, $this->http->requests, 'No Mat Bao request during the save.' );
	}

	public function test_saving_without_changes_after_draft_raises_no_warning(): void {
		$order = $this->drafted_business_order();
		$meta  = $this->stored_meta( $order );
		$order = $this->fresh( $order );
		$order->set_customer_note( 'Giao giờ hành chính' );
		$order->save();

		$this->submit_block( $order );
		OrderChangeWatcher::flush();

		$this->assertSame( $meta, $this->stored_meta( $order ) );
		$this->assertSame( array(), $this->attention->codes );
		$this->assertStringNotContainsString( 'thông tin xuất hóa đơn', $this->notes_text( $order ) );
	}

	public function test_script_enqueued_only_on_order_screen(): void {
		set_current_screen( 'dashboard' ); // OrderUtil requires an admin request.
		do_action( 'admin_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertFalse( wp_script_is( 'einvoice-matbao-admin-order', 'enqueued' ) );

		set_current_screen( OrderUtil::get_order_admin_screen() );
		do_action( 'admin_enqueue_scripts' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertTrue( wp_script_is( 'einvoice-matbao-admin-order', 'enqueued' ) );
	}

	public function test_toggled_parts_are_not_hidden_by_the_server(): void {
		$this->login_as( 'shop_manager' );
		$html = $this->render( $this->order_with( $this->business() ) );

		$this->assertSame( 0, $this->xpath( $html )->query( '//*[@hidden]' )->length );
		$this->assertSame( 1, $this->xpath( $html )->query( '//*[@data-einv-fields]' )->length );
	}
}
