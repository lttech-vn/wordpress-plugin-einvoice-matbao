<?php
/**
 * Order edits and refunds after the draft exists (alert only), and buyer edits before it exists
 * (snapshot captured again), at the workflow seam.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Buyer\BuyerSnapshotter;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRecord;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Invoice\OrderChangeWatcher;
use LTTech\EinvoiceMatbao\Invoice\OrderState;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use WC_Order;

/**
 * Real orders with Mat Bao faked at the HTTP boundary. Watching is deferred to the end of the
 * request, so tests call OrderChangeWatcher::flush() where PHP would reach `shutdown`.
 */
final class PostDraftOrderChangeTest extends InvoiceWorkflowTestCase {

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
		parent::tear_down();
	}

	private function drafted_order(): WC_Order {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$this->complete_and_run( $order );
		OrderChangeWatcher::flush();
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->attention->codes = array();

		return $order;
	}

	/**
	 * An order whose checkout stored an invoice request (individual unless $post says otherwise), so the snapshot has a phone.
	 *
	 * @param array<string, string>|null $post Submitted `einv_*` fields.
	 */
	private function individual_order( ?array $post = null ): WC_Order {
		$_POST = $post ?? array(
			'einv_request_invoice' => '1',
			'einv_buyer_type'      => 'individual',
			'einv_id_number'       => '000000001234',
		);
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->set_billing_phone( '0900000001' );
		$order->set_billing_address_1( 'business' === ( $post['einv_buyer_type'] ?? '' ) ? 'Số 2 Đường Thử, Quận Thử' : 'Số 1 Đường Thử, Quận Thử' );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a WooCommerce hook.
		do_action(
			'woocommerce_checkout_create_order',
			$order,
			array(
				'billing_first_name' => $order->get_billing_first_name(),
				'billing_last_name'  => $order->get_billing_last_name(),
				'billing_phone'      => '0900000001',
				'billing_email'      => $order->get_billing_email(),
				'billing_address_1'  => $order->get_billing_address_1(),
			)
		);
		// phpcs:enable
		$_POST = array();
		$order->save();

		return $order;
	}

	private function fresh( WC_Order $order ): WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( WC_Order::class, $fresh );

		return $fresh;
	}

	public function test_editing_amounts_after_the_draft_alerts_once_and_changes_nothing(): void {
		$order    = $this->drafted_order();
		$before   = $this->invoice_of( $order );
		$requests = count( $this->http->requests );

		$order = $this->fresh( $order );
		$order->add_product( $this->create_product( 'B', '50000' ), 1 );
		$order->calculate_totals();
		$order->save();
		$order->save();
		OrderChangeWatcher::flush();
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_amounts_changed' ), $this->attention->codes );
		$after = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $after?->status );
		$this->assertSame( $before?->matbao_invoice_id, $after->matbao_invoice_id );
		$this->assertSame( 'order_amounts_changed', $after->error_code );
		$this->assertSame( 'order', $after->error_kind );
		$this->assertCount( $requests, $this->http->requests, 'No update, cancel or create call.' );
		$notes = implode( ' ', array_map( static fn( $note ): string => $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
		$this->assertStringContainsString( 'không tự cập nhật', $notes );
		$this->assertStringNotContainsString( 'buyer@example.invalid', $notes );
	}

	private function switch_auto_update_on(): void {
		( new Settings() )->save_auto_update_draft( true );
	}

	private function change_phone( WC_Order $order, string $phone ): WC_Order {
		$order = $this->fresh( $order );
		$order->set_billing_phone( $phone );
		$order->save();

		return $order;
	}

	private function order_notes_text( WC_Order $order ): string {
		return implode( ' ', array_map( static fn( $note ): string => $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
	}

	public function test_switch_off_note_says_no_auto_update(): void {
		$order = $this->drafted_order();

		$this->change_phone( $order, '0900000002' );
		OrderChangeWatcher::flush();

		$this->assertSame( array(), $this->queued_update_action_ids() );
		$this->assertStringContainsString( 'không tự cập nhật', $this->order_notes_text( $order ) );
	}

	public function test_switch_on_queues_update_instead_of_warning(): void {
		$this->switch_auto_update_on();
		$order = $this->drafted_order();

		$this->change_phone( $order, '0900000002' );
		OrderChangeWatcher::flush();

		$this->assertCount( 1, $this->queued_update_action_ids() );
		$this->assertSame( array(), $this->attention->codes );
		$this->assertSame( '', $this->invoice_of( $order )?->error_code );
		$this->assertStringNotContainsString( 'không tự cập nhật', $this->order_notes_text( $order ) );
	}

	public function test_switch_on_amounts_change_queues_update_instead_of_warning(): void {
		$this->switch_auto_update_on();
		$order  = $this->fresh( $this->drafted_order() );
		$before = $this->invoice_of( $order )?->order_state;

		$order->add_product( $this->create_product( 'B', '50000' ), 1 );
		$order->calculate_totals();
		$order->save();
		OrderChangeWatcher::flush();

		$this->assertCount( 1, $this->queued_update_action_ids() );
		$this->assertSame( array(), $this->attention->codes );
		$this->assertSame( '', $this->invoice_of( $order )?->error_code );
		$this->assertSame( $before, $this->invoice_of( $order )?->order_state, 'The updater remembers the state after it ran.' );
	}

	public function test_switch_on_several_saves_queue_one_action(): void {
		$this->switch_auto_update_on();
		$order = $this->drafted_order();

		$order = $this->change_phone( $order, '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();
		$order->set_billing_phone( '0900000003' );
		$order->save();
		OrderChangeWatcher::flush();

		$this->assertCount( 1, $this->queued_update_action_ids() );
		$this->assertSame( array(), $this->attention->codes );
	}

	public function test_switch_on_refund_still_warns(): void {
		$this->switch_auto_update_on();
		$order = $this->drafted_order();

		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10000',
			)
		);
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_refunded_after_draft' ), $this->attention->codes );
		$this->assertSame( array(), $this->queued_update_action_ids() );
		$this->assertStringContainsString( 'không tự cập nhật', $this->order_notes_text( $order ) );
	}

	public function test_switch_on_insignificant_save_queues_nothing(): void {
		$this->switch_auto_update_on();
		$order = $this->fresh( $this->drafted_order() );

		$order->set_customer_note( 'Giao giờ hành chính' );
		$order->save();
		OrderChangeWatcher::flush();

		$this->assertSame( array(), $this->queued_update_action_ids() );
		$this->assertSame( array(), $this->attention->codes );
	}

	public function test_switch_on_queue_failure_falls_back_to_warning(): void {
		$this->switch_auto_update_on();
		$order = $this->drafted_order();
		add_filter( 'pre_as_enqueue_async_action', static fn(): int => 0 );

		$this->change_phone( $order, '0900000002' );
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_buyer_changed' ), $this->attention->codes );
		$this->assertSame( array(), $this->queued_update_action_ids() );
		$this->assertSame( 'order_buyer_changed', $this->invoice_of( $order )?->error_code );
	}

	public function test_switch_on_failed_update_is_not_requeued_without_new_change(): void {
		$this->switch_auto_update_on();
		$order = $this->drafted_order();
		$order = $this->change_phone( $order, '0900000002' );
		OrderChangeWatcher::flush();
		$this->fake_lookup_found();
		$this->fake_create_invoice_timeout();
		$this->assertSame( 1, $this->run_queued_update_actions() );
		$this->assertSame( 'draft_update_failed', $this->invoice_of( $order )?->error_code );
		$this->attention->codes = array();

		$order->save();
		OrderChangeWatcher::flush();

		$this->assertSame( array(), $this->queued_update_action_ids(), 'Saving again without a change does not retry.' );
		$this->assertSame( array(), $this->attention->codes );

		$this->change_phone( $order, '0900000003' );
		OrderChangeWatcher::flush();

		$this->assertCount( 1, $this->queued_update_action_ids(), 'A new change queues again.' );
	}

	public function test_switch_on_buyer_edit_during_create_queues_update(): void {
		$this->switch_auto_update_on();
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$order->update_status( 'completed' );

		$this->login_as( 'customer' );
		$this->change_phone( $order, '0900000002' );
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();
		OrderChangeWatcher::flush();
		OrderChangeWatcher::flush();

		$this->assertSame( '0900000001', $this->sent_invoices()[0]['NMua_SDThoai'], 'Created with the old buyer.' );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertCount( 1, $this->queued_update_action_ids() );
		$this->assertSame( array(), $this->attention->codes );
	}

	public function test_switch_on_earlier_attempt_queues_update(): void {
		$this->switch_auto_update_on();
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();

		$this->change_phone( $order, '0900000002' );
		OrderChangeWatcher::flush();
		$this->assertSame( '0900000001', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );

		$this->fake_lookup_found();
		$this->run_queued_draft_actions();
		OrderChangeWatcher::flush();

		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertCount( 1, $this->queued_update_action_ids() );
		$this->assertSame( array(), $this->attention->codes );
		$this->assertSame( '0900000001', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );
	}

	public function test_switch_on_change_is_sent_by_the_queued_update(): void {
		$this->switch_auto_update_on();
		$order = $this->drafted_order();

		$this->change_phone( $order, '0900000002' );
		OrderChangeWatcher::flush();
		$this->fake_lookup_found( 'ZmFrZS1pbnZvaWNlLWlk' );
		$this->fake_create_invoice_ok();
		$this->assertSame( 1, $this->run_queued_update_actions() );

		$sent = $this->sent_invoices();
		$this->assertCount( 2, $sent, 'Create, then one overwrite.' );
		$this->assertSame( 2, $sent[1]['KTraMTChieuTrung'] );
		$this->assertSame( '0900000002', $sent[1]['NMua_SDThoai'] );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertSame( array(), $this->attention->codes );
		$this->assertStringContainsString( 'cập nhật đè', $this->order_notes_text( $order ) );
		OrderChangeWatcher::flush();
		$this->assertSame( array(), $this->queued_update_action_ids(), 'The update remembered the new state.' );
	}

	public function test_saving_without_a_significant_change_does_not_alert(): void {
		$order = $this->drafted_order();

		$order = $this->fresh( $order );
		$order->set_customer_note( 'Giao giờ hành chính' );
		$order->save();
		$order->save();
		OrderChangeWatcher::flush();

		$this->assertSame( array(), $this->attention->codes );
		$this->assertSame( '', $this->invoice_of( $order )?->error_code );
	}

	public function test_a_second_change_alerts_again_and_the_same_change_does_not(): void {
		$order = $this->drafted_order();

		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();
		$order->save();
		OrderChangeWatcher::flush();
		$order->set_billing_phone( '0900000003' );
		$order->save();
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_buyer_changed', 'order_buyer_changed' ), $this->attention->codes );
	}

	public function test_editing_the_buyer_after_the_draft_alerts_and_keeps_the_snapshot(): void {
		$order = $this->drafted_order();

		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_buyer_changed' ), $this->attention->codes );
		$this->assertSame( '0900000001', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );
		$this->assertCount( 1, $this->http->requests_to( self::CREATE_ROUTE ) );
	}

	public function test_a_partial_refund_after_the_draft_alerts_once(): void {
		$order    = $this->drafted_order();
		$requests = count( $this->http->requests );

		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10000',
			)
		);
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_refunded_after_draft' ), $this->attention->codes );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertCount( $requests, $this->http->requests );
	}

	public function test_a_full_refund_after_the_draft_alerts_once(): void {
		$order = $this->drafted_order();

		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => (string) $this->fresh( $order )->get_total(),
			)
		);
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_refunded_after_draft' ), $this->attention->codes );
	}

	public function test_a_refund_before_the_draft_exists_only_stops_the_send(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->update_status( 'completed' );

		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10000',
			)
		);
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();

		$this->assertSame( array( 'order_refunded' ), $this->attention->codes );
		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
	}

	public function test_a_refund_while_the_draft_is_being_created_alerts_after_it_exists(): void {
		$this->configure_matbao();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$this->http->respond_with(
			self::CREATE_ROUTE,
			function ( array $args ) use ( $order ): array {
				wc_create_refund(
					array(
						'order_id' => $order->get_id(),
						'amount'   => '10000',
					)
				);
				$sent = json_decode( (string) $args['body'], true );

				return \LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp::json_response(
					200,
					array(
						'errorCode' => 200,
						'success'   => true,
						'data'      => array(
							array(
								'errorCode' => 200,
								'success'   => true,
								'data'      => array(
									'mtChieu'  => $sent[0]['MTChieu'],
									'maSoHDon' => 'aWQ=',
									'nLap'     => $sent[0]['NLap'],
								),
							),
						),
					)
				);
			}
		);

		$this->complete_and_run( $order );
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_refunded_after_draft' ), $this->attention->codes );
	}

	public function test_admin_editing_the_buyer_before_the_draft_succeeds_makes_the_next_attempt_use_it(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$order->update_status( 'completed' );

		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->set_billing_first_name( 'Trần' );
		$order->save();
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();
		OrderChangeWatcher::flush();

		$sent = $this->sent_invoices();
		$this->assertCount( 1, $sent );
		$this->assertSame( '0900000002', $sent[0]['NMua_SDThoai'] );
		$this->assertSame( 'Trần Văn A', $sent[0]['NMua_Ten'] );
		$this->assertSame( array(), $this->attention->codes, 'The draft carries the new buyer, so there is nothing to warn about.' );
	}

	public function test_admin_editing_only_the_billing_address_before_the_draft_makes_the_next_attempt_use_it(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$order->update_status( 'completed' );

		$order = $this->fresh( $order );
		$order->set_billing_address_1( 'Số 99 Đường Mới, Quận Mới' );
		$order->save();
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();
		OrderChangeWatcher::flush();

		$sent = $this->sent_invoices();
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'Số 99 Đường Mới', $sent[0]['NMua_DChi'] );
		$this->assertSame( array(), $this->attention->codes );
	}

	public function test_editing_the_billing_address_after_the_draft_alerts_once(): void {
		$order = $this->drafted_order();

		$order = $this->fresh( $order );
		$order->set_billing_address_1( 'Số 99 Đường Mới, Quận Mới' );
		$order->save();
		OrderChangeWatcher::flush();
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_buyer_changed' ), $this->attention->codes );
	}

	public function test_admin_filling_a_missing_billing_address_recaptures_a_buyer_invalid_order(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$order = $this->fresh( $order );
		$order->set_billing_address_1( '' );
		$order->save();
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();
		$this->assertSame( array( 'buyer_invalid' ), $this->attention->codes );
		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );

		$order = $this->fresh( $order );
		$order->set_billing_address_1( 'Số 7 Đường Bổ Sung, Quận Thử' );
		$order->save();
		OrderChangeWatcher::flush();

		$snapshot = ( new BuyerSnapshotter() )->load( $this->fresh( $order ) );
		$this->assertStringContainsString( 'Số 7 Đường Bổ Sung', (string) $snapshot?->fields['NMua_DChi'] );
	}

	public function test_a_buyer_edit_that_no_longer_validates_blocks_the_send_and_alerts_once(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$order = $this->fresh( $order );
		$order->set_billing_phone( '12345' );
		$order->save();
		OrderChangeWatcher::flush();
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();

		$this->assertSame( array( 'buyer_invalid' ), $this->attention->codes );
		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( '0900000001', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );
	}

	public function test_buyer_edit_after_a_create_that_may_have_reached_mat_bao_keeps_the_snapshot_then_warns_on_adopt(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();
		$this->assertSame( InvoiceStatus::PENDING, $this->invoice_of( $order )?->status );

		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();
		$this->assertSame( '0900000001', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );

		$this->fake_lookup_found();
		$this->http->respond_json( self::CREATE_ROUTE, 500, array() );
		$this->run_queued_draft_actions();
		OrderChangeWatcher::flush();

		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertCount( 1, $this->http->requests_to( self::CREATE_ROUTE ), 'Adopted, not created again.' );
		$this->assertSame( array( 'order_buyer_changed' ), $this->attention->codes );
		$this->assertSame( '0900000001', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );
	}

	public function test_a_shop_manager_edit_captures_the_snapshot_again(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$order->update_status( 'completed' );

		$this->login_as( 'shop_manager' );
		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();

		$this->assertSame( '0900000002', $this->sent_invoices()[0]['NMua_SDThoai'] );
		$this->assertSame( array(), $this->attention->codes );
	}

	public function test_an_edit_without_order_permission_keeps_the_snapshot(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$order->update_status( 'completed' );

		$this->login_as( 'customer' );
		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();

		$this->assertSame( '0900000001', $this->sent_invoices()[0]['NMua_SDThoai'] );
	}

	/**
	 * Lookup rows whose buyer differs from the snapshot, with the field names Mat Bao may use.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function buyer_mismatches(): array {
		return array(
			'another buyer name' => array( array( 'nMua_Ten' => 'Người Khác' ) ),
		);
	}

	/**
	 * A found draft that names another buyer is not adopted.
	 *
	 * @dataProvider buyer_mismatches
	 *
	 * @param array<string, mixed> $row Lookup row override.
	 */
	public function test_adopt_refuses_a_draft_with_another_buyer( array $row ): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();

		$this->fake_lookup_rows( array( $row + array( 'nMua_Ten' => 'Nguyễn Văn A' ) ) );
		$this->run_queued_draft_actions();

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::NEEDS_ATTENTION, $record?->status );
		$this->assertSame( 'matbao_lookup_mismatch', $record->error_code );
		$this->assertNull( $record->matbao_invoice_id );
		$this->assertStringNotContainsString( 'Người Khác', $record->status_reason );
	}

	public function test_adopt_accepts_a_draft_with_the_same_buyer_or_no_buyer_fields(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();

		$this->fake_lookup_rows( array( array( 'nMua_Ten' => 'nguyễn văn a' ) ) );
		$this->run_queued_draft_actions();

		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_a_customer_buyer_edit_before_the_draft_warns_once_the_draft_with_the_old_buyer_exists(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->individual_order();
		$order->update_status( 'completed' );

		$this->login_as( 'customer' );
		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();
		$this->run_queued_draft_actions();
		OrderChangeWatcher::flush();
		OrderChangeWatcher::flush();

		$this->assertSame( '0900000001', $this->sent_invoices()[0]['NMua_SDThoai'] );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertSame( array( 'order_buyer_changed' ), $this->attention->codes );
	}

	public function test_a_customer_buyer_edit_after_a_create_that_may_have_reached_mat_bao_warns_once_on_adopt(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();

		$this->login_as( 'customer' );
		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();

		$this->fake_lookup_found();
		$this->run_queued_draft_actions();
		OrderChangeWatcher::flush();
		OrderChangeWatcher::flush();

		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertSame( array( 'order_buyer_changed' ), $this->attention->codes );
	}

	public function test_reordering_lines_and_respacing_names_is_not_a_change(): void {
		$first  = $this->order_with_items( array( 'Máy tính', 'Chuột' ) );
		$second = $this->order_with_items( array( '  Chuột ', 'Máy   tính' ) );

		$this->assertSame( OrderState::encode( $first ), OrderState::encode( $second ) );
	}

	public function test_a_real_line_name_change_is_a_change(): void {
		$first  = $this->order_with_items( array( 'Máy tính', 'Chuột' ) );
		$second = $this->order_with_items( array( 'Máy tính', 'Bàn phím' ) );

		$this->assertTrue( OrderState::differences( OrderState::encode( $first ), OrderState::encode( $second ) )['amounts'] );
	}

	/**
	 * An order with one line per name, each 100000 x 1.
	 *
	 * @param string[] $names Line names, in line order.
	 */
	private function order_with_items( array $names ): WC_Order {
		$lines = array();
		foreach ( $names as $name ) {
			$lines[] = array( $this->create_product( 'P', '100000' ), 1 );
		}
		$order = $this->create_order( $lines );
		$items = array_values( $order->get_items() );
		foreach ( $names as $index => $name ) {
			$items[ $index ]->set_name( $name );
			$items[ $index ]->save();
		}
		$order->set_billing_phone( '0900000001' );
		$order->set_billing_email( 'same@example.invalid' );
		$order->set_billing_first_name( 'Same' );
		$order->set_billing_last_name( 'Buyer' );
		$order->save();

		return $this->fresh( $order );
	}

	public function test_adopt_ignores_case_and_whitespace_differences_in_the_buyer_name(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();

		$this->fake_lookup_rows( array( array( 'nMua_Ten' => "  NGUYỄN \t VĂN   A " ) ) );
		$this->run_queued_draft_actions();

		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_adopt_accepts_a_tax_code_in_the_response_when_the_snapshot_has_none(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();

		$this->fake_lookup_rows(
			array(
				array(
					'nMua_Ten' => 'Nguyễn Văn A',
					'nMua_MST' => '0123456789',
				),
			)
		);
		$this->run_queued_draft_actions();

		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_adopt_refuses_another_tax_code_than_the_snapshot_has(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order(
			array(
				'einv_request_invoice' => '1',
				'einv_buyer_type'      => 'business',
				'einv_business_name'   => 'Doanh nghiệp Thử',
				'einv_tax_code'        => '0000000000-001',
			)
		);
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();

		$this->fake_lookup_rows(
			array(
				array(
					'nMua_Ten' => 'Doanh nghiệp Thử',
					'nMua_MST' => '0999999999',
				),
			)
		);
		$this->run_queued_draft_actions();

		$this->assertSame( InvoiceStatus::NEEDS_ATTENTION, $this->invoice_of( $order )?->status );
		$this->assertSame( 'matbao_lookup_mismatch', $this->invoice_of( $order )?->error_code );
	}
}
