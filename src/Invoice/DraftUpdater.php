<?php
/**
 * Overwrites a Mat Bao draft with the current order.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

use LTTech\EinvoiceMatbao\Buyer\BuyerSnapshot;
use LTTech\EinvoiceMatbao\Buyer\BuyerSnapshotter;
use LTTech\EinvoiceMatbao\CredentialStore;
use LTTech\EinvoiceMatbao\Matbao\MatbaoClient;
use LTTech\EinvoiceMatbao\Matbao\MatbaoError;
use LTTech\EinvoiceMatbao\Monitoring\CaughtFailure;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Settings;
use WC_Order;

/**
 * Sends the current order again under the same `MTChieu` with `KTraMTChieuTrung=2`, which makes
 * Mat Bao replace the existing draft in place (same `maSoHDon`). Shared by the admin button and
 * the queued action; only orchestrates: DraftUpdateLookup proves the draft is still a single
 * draft, DraftUpdateRecorder writes the outcome.
 *
 * The row never leaves `draft_created`. Only one update of an invoice runs at a time (repository
 * update lock); failures are recorded as warnings and never retried automatically.
 */
final class DraftUpdater {

	/** Action Scheduler hook of the queued update, args `array( int $order_id )`. */
	public const ACTION = 'einvoice_matbao_update_draft';

	/** `component` tag of the issues this service reports. */
	private const MONITORING_COMPONENT = 'draft_updater';

	/**
	 * Creates the service.
	 *
	 * @param InvoiceRepository   $repository  Invoice storage.
	 * @param CredentialStore     $store       Mat Bao credentials.
	 * @param DraftPayloadBuilder $builder     Payload builder.
	 * @param BuyerSnapshotter    $snapshotter Buyer snapshot reader and writer.
	 * @param Settings            $settings    Invoicing settings.
	 * @param DraftUpdateLookup   $lookup      Single-draft check.
	 * @param DraftUpdateRecorder $recorder    Outcome writer.
	 */
	public function __construct(
		private readonly InvoiceRepository $repository = new InvoiceRepository(),
		private readonly CredentialStore $store = new CredentialStore(),
		private readonly DraftPayloadBuilder $builder = new DraftPayloadBuilder(),
		private readonly BuyerSnapshotter $snapshotter = new BuyerSnapshotter(),
		private readonly Settings $settings = new Settings(),
		private readonly DraftUpdateLookup $lookup = new DraftUpdateLookup(),
		private readonly DraftUpdateRecorder $recorder = new DraftUpdateRecorder(),
	) {
	}

	/**
	 * Updates the draft of one order. Hooked to the queued action.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function run( int $order_id ): void {
		// An action queued while the switch was on must not overwrite a draft after it was turned off.
		if ( ! ( new Settings() )->auto_update_draft() ) {
			return;
		}
		$invoice = ( new InvoiceRepository() )->find_by_order( $order_id );
		if ( null !== $invoice ) {
			( new self() )->update( $invoice );
		}
	}

	/**
	 * Overwrites the draft of an invoice with its order as it is now.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 */
	public function update( InvoiceRecord $invoice ): DraftUpdateResult {
		// Buyer values of the order are masked in everything monitoring captures meanwhile.
		return Monitor::with_order_context( $invoice->order_id, fn(): DraftUpdateResult => $this->update_in_context( $invoice ) );
	}

	/**
	 * Body of update(), inside the order's monitoring context.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 */
	private function update_in_context( InvoiceRecord $invoice ): DraftUpdateResult {
		if ( InvoiceStatus::DRAFT_CREATED !== $invoice->status ) {
			return DraftUpdateResult::WRONG_STATUS;
		}
		$order = wc_get_order( $invoice->order_id );
		if ( ! $order instanceof WC_Order || (float) $order->get_total_refunded() > 0 ) {
			return DraftUpdateResult::REFUNDED;
		}
		if ( ! $this->repository->claim_update( $invoice->id ) ) {
			return DraftUpdateResult::BUSY;
		}

		try {
			// Read again under the lock: another update may have finished between the caller's read and the claim.
			$current = $this->repository->find( $invoice->id );
			if ( null === $current || InvoiceStatus::DRAFT_CREATED !== $current->status ) {
				return DraftUpdateResult::WRONG_STATUS;
			}

			return $this->update_claimed( $current, $order );
		} catch ( \Throwable $failure ) {
			// Details may carry URLs or tokens, so the stored reason stays generic; monitoring gets them masked.
			CaughtFailure::report( $failure, self::MONITORING_COMPONENT, 'draft update failed unexpectedly', $invoice->order_id );
			$this->recorder->failure( $invoice, $this->open_attempt( $invoice ), InvoiceErrorCode::DRAFT_UPDATE_FAILED, __( 'Lỗi không xác định khi cập nhật hóa đơn nháp; nháp trên Mắt Bão có thể chưa đổi.', 'einvoice-matbao' ), null );

			return DraftUpdateResult::FAILED;
		} finally {
			$this->repository->release_update( $invoice->id );
		}
	}

	/**
	 * Runs an update this call holds the lock of.
	 *
	 * @param InvoiceRecord $invoice `draft_created` invoice read under the lock.
	 * @param WC_Order      $order   Order.
	 */
	private function update_claimed( InvoiceRecord $invoice, WC_Order $order ): DraftUpdateResult {
		// Taken before anything is built from the order: a change saved meanwhile stays a change.
		$state = OrderState::encode( $order );

		$credentials = $this->store->matbao();
		if ( null === $credentials ) {
			return $this->fail( $invoice, null, __( 'Không cập nhật được hóa đơn nháp: chưa cấu hình kết nối Mắt Bão.', 'einvoice-matbao' ), $state );
		}

		$client  = new MatbaoClient( $credentials );
		$attempt = $this->recorder->start( $invoice );
		try {
			$found = $this->lookup->find_single_draft( $client, $invoice );
		} catch ( MatbaoError $error ) {
			/* translators: %s: Mat Bao code or HTTP status. */
			return $this->fail( $invoice, $attempt, sprintf( __( 'Không cập nhật được hóa đơn nháp: không tra cứu được hóa đơn trên Mắt Bão (%s).', 'einvoice-matbao' ), self::error_code_label( $error ) ), $state, $error );
		}
		if ( DraftLookupResult::MISSING === $found ) {
			return $this->fail( $invoice, $attempt, __( 'Không cập nhật được hóa đơn nháp: Mắt Bão không tìm thấy nháp theo mã tham chiếu. Bấm "Kiểm tra trạng thái" để xem nháp còn trên Mắt Bão không.', 'einvoice-matbao' ), $state );
		}
		if ( DraftLookupResult::FOUND !== $found ) {
			$this->recorder->issued( $invoice, $attempt, $state );
			return DraftUpdateResult::ISSUED;
		}

		$buyer_errors = $this->snapshotter->validate( $order );
		if ( array() !== $buyer_errors ) {
			return $this->fail( $invoice, $attempt, self::invalid_buyer_reason( array_keys( $buyer_errors ) ), $state );
		}
		$snapshot = $this->snapshotter->build( $order, $this->settings->walk_in_buyer_name() );

		try {
			$payload = $this->builder->build( $order, $invoice->reference, $snapshot->payload_fields(), self::stored_template( $invoice ), self::issued_on( $invoice ), DraftPayloadBuilder::DUPLICATE_OVERWRITE );
		} catch ( InvoiceDataError $error ) {
			$this->recorder->failure( $invoice, $attempt, $error->error_code, $error->getMessage(), $state );
			return DraftUpdateResult::FAILED;
		}

		return $this->send( $client, $invoice, $order, $attempt, $payload, $snapshot, $state );
	}

	/**
	 * Stores the new buyer snapshot and sends the overwrite.
	 *
	 * @param MatbaoClient  $client   Client.
	 * @param InvoiceRecord $invoice  Invoice read under the lock.
	 * @param WC_Order      $order    Order.
	 * @param int           $attempt  Attempt ID.
	 * @param DraftPayload  $payload  Overwrite payload.
	 * @param BuyerSnapshot $snapshot Buyer the payload carries.
	 * @param string        $state    Order state the payload was built from.
	 */
	private function send( MatbaoClient $client, InvoiceRecord $invoice, WC_Order $order, int $attempt, DraftPayload $payload, BuyerSnapshot $snapshot, string $state ): DraftUpdateResult {
		// Stored before the call on purpose: once the request is sent the draft on Mat Bao may carry
		// this buyer (a timeout cannot tell), and the next update recaptures it anyway. After a definite
		// rejection the snapshot is ahead of the unchanged draft; that is accepted because the failure
		// records the order state and stays visible as `draft_update_failed` until an update succeeds.
		$this->snapshotter->store( $order, $snapshot );

		try {
			$invoice_id = $client->create_invoice( $payload->fields );
		} catch ( MatbaoError $error ) {
			/* translators: %s: Mat Bao code or HTTP status. */
			return $this->fail( $invoice, $attempt, sprintf( __( 'Mắt Bão từ chối bản cập nhật hóa đơn nháp (%s); nháp cũ được giữ nguyên.', 'einvoice-matbao' ), self::error_code_label( $error ) ), $state, $error );
		}

		$fields = array( 'buyer_name' => mb_substr( $snapshot->buyer_name, 0, Settings::MAX_BUYER_NAME_LENGTH ) );
		// A new `matbao_invoice_id` resets the Mat Bao status columns, so it is only passed when it changed.
		if ( $invoice_id !== $invoice->matbao_invoice_id ) {
			$fields['matbao_invoice_id'] = $invoice_id;
		}
		if ( self::issued_on( $invoice )->format( 'Y-m-d' ) !== $invoice->issued_on ) {
			$fields['issued_on'] = self::issued_on( $invoice )->format( 'Y-m-d' );
		}
		$this->recorder->success( $invoice, $attempt, $fields, $state, $payload->tax_mismatch );

		return DraftUpdateResult::UPDATED;
	}

	/**
	 * Records a DRAFT_UPDATE_FAILED and returns FAILED.
	 *
	 * @param InvoiceRecord    $invoice Invoice.
	 * @param int|null         $attempt Attempt ID, or null when Mat Bao was not called.
	 * @param string           $reason  Vietnamese reason, without personal data.
	 * @param string           $state   Order state to remember.
	 * @param MatbaoError|null $error   Failed Mat Bao call, if any.
	 */
	private function fail( InvoiceRecord $invoice, ?int $attempt, string $reason, string $state, ?MatbaoError $error = null ): DraftUpdateResult {
		$this->recorder->failure( $invoice, $attempt, InvoiceErrorCode::DRAFT_UPDATE_FAILED, $reason, $state, $error );

		return DraftUpdateResult::FAILED;
	}

	/**
	 * Fixed-vocabulary label of a Mat Bao failure. The free text of Mat Bao may echo buyer values, so it is never stored.
	 *
	 * @param MatbaoError $error Failed call.
	 */
	private static function error_code_label( MatbaoError $error ): string {
		if ( null !== $error->api_code ) {
			/* translators: %d: Mat Bao error code. */
			return sprintf( __( 'mã %d', 'einvoice-matbao' ), $error->api_code );
		}
		if ( null !== $error->http_status ) {
			/* translators: %d: HTTP status. */
			return sprintf( __( 'HTTP %d', 'einvoice-matbao' ), $error->http_status );
		}

		return __( 'lỗi kết nối', 'einvoice-matbao' );
	}

	/**
	 * The attempt an interrupted update left open, if any, so it is closed with the failure.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 */
	private function open_attempt( InvoiceRecord $invoice ): ?int {
		foreach ( array_reverse( $this->repository->attempts( $invoice->id ) ) as $attempt ) {
			if ( null === $attempt['outcome'] ) {
				return (int) $attempt['id'];
			}
		}

		return null;
	}

	/**
	 * Reason for a buyer that no longer passes BuyerRules, naming the fields but never their values.
	 *
	 * @param array<int, string> $fields BuyerRules error keys.
	 */
	private static function invalid_buyer_reason( array $fields ): string {
		/* translators: %s: reason naming the invalid buyer fields. */
		return sprintf( __( 'Không cập nhật được hóa đơn nháp, nháp cũ được giữ nguyên. %s', 'einvoice-matbao' ), DraftInvoiceWorkflow::invalid_buyer_reason( $fields ) );
	}

	/**
	 * The template the draft was created with; never the current default.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 * @return array{form: string, series: string}
	 */
	private static function stored_template( InvoiceRecord $invoice ): array {
		return array(
			'form'   => $invoice->template_form,
			'series' => $invoice->template_series,
		);
	}

	/**
	 * `NLap` of the draft: the stored date, or today (Vietnam time) when none is stored or it is unreadable.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 */
	private static function issued_on( InvoiceRecord $invoice ): \DateTimeImmutable {
		$zone = new \DateTimeZone( 'Asia/Ho_Chi_Minh' );
		if ( null !== $invoice->issued_on ) {
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $invoice->issued_on, $zone );
			if ( false !== $date && $date->format( 'Y-m-d' ) === $invoice->issued_on ) {
				return $date;
			}
		}

		return new \DateTimeImmutable( 'now', $zone );
	}
}
