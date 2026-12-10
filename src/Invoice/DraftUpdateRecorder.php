<?php
/**
 * Records the outcome of a draft update.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

use LTTech\EinvoiceMatbao\Matbao\MatbaoError;
use LTTech\EinvoiceMatbao\Monitoring\CaughtFailure;
use WC_Order;

/**
 * Writes what one draft update did: the attempt in the history, the warning or cleared error on
 * the row (status stays `draft_created`), the remembered order state, the order note and the hooks.
 * Listeners and notes run after the row is written; their failures are reported, never rethrown.
 */
final class DraftUpdateRecorder {

	/** Fired once with the InvoiceRecord read back after each accepted overwrite. */
	public const DRAFT_UPDATED_HOOK = 'einvoice_matbao_draft_updated';

	/** Attempt outcome of an accepted overwrite. */
	public const OUTCOME_UPDATED = 'updated';

	/** Attempt outcome of an update that did not overwrite the draft. */
	public const OUTCOME_UPDATE_FAILED = 'update_failed';

	/** `component` tag of the issues this recorder reports. */
	private const MONITORING_COMPONENT = 'draft_updater';

	/**
	 * Creates the recorder.
	 *
	 * @param InvoiceRepository $repository Invoice storage.
	 */
	public function __construct( private readonly InvoiceRepository $repository = new InvoiceRepository() ) {
	}

	/**
	 * Opens the attempt of an update about to call Mat Bao.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 * @return int Attempt ID.
	 */
	public function start( InvoiceRecord $invoice ): int {
		return $this->repository->start_attempt( $invoice->id );
	}

	/**
	 * Records an accepted overwrite: clears the old error (or stores the tax warning of the new
	 * payload), remembers the order state the payload was built from, adds the order note and
	 * fires DRAFT_UPDATED_HOOK once.
	 *
	 * @param InvoiceRecord         $invoice      Invoice as read under the update lock.
	 * @param int                   $attempt      Attempt ID.
	 * @param array<string, mixed>  $fields       Columns to store with the status, e.g. a new `matbao_invoice_id`.
	 * @param string                $state        OrderState::encode() taken before the payload was built.
	 * @param TaxTotalMismatch|null $tax_mismatch Tax difference of the payload sent, if any.
	 */
	public function success( InvoiceRecord $invoice, int $attempt, array $fields, string $state, ?TaxTotalMismatch $tax_mismatch ): void {
		$this->repository->finish_attempt( $attempt, self::OUTCOME_UPDATED, null, null, null, __( 'Đã cập nhật đè hóa đơn nháp bằng thông tin hiện tại của đơn hàng.', 'einvoice-matbao' ) );

		$warning = null === $tax_mismatch ? array() : array(
			'error_code' => InvoiceErrorCode::TAX_TOTAL_MISMATCH->value,
			'error_kind' => InvoiceErrorCode::TAX_TOTAL_MISMATCH->kind()->value,
		);
		$this->repository->update_status(
			$invoice->id,
			InvoiceStatus::DRAFT_CREATED,
			null === $tax_mismatch ? '' : $tax_mismatch->reason(),
			array_merge( $warning, $fields ),
			InvoiceStatus::DRAFT_CREATED
		);
		$this->remember_state( $invoice, $state );

		$this->add_note( $invoice, __( 'Hóa đơn nháp trên Mắt Bão đã được cập nhật đè bằng thông tin hiện tại của đơn hàng (dòng hàng, số tiền, người mua). Mọi chỉnh sửa tay trước đó trên nháp đã bị thay thế.', 'einvoice-matbao' ) );
		$this->announce( $invoice, self::DRAFT_UPDATED_HOOK, null );
		if ( null !== $tax_mismatch ) {
			$this->announce( $invoice, DraftInvoiceWorkflow::NEEDS_ATTENTION_ACTION, InvoiceErrorCode::TAX_TOTAL_MISMATCH );
		}
	}

	/**
	 * Records an update that did not overwrite the draft. The row keeps `draft_created` and its
	 * `maSoHDon`; the warning starts a new alert cycle, so every failed update alerts once.
	 *
	 * @param InvoiceRecord    $invoice Invoice as read.
	 * @param int|null         $attempt Attempt ID, or null when Mat Bao was not called.
	 * @param InvoiceErrorCode $code    Warning to store.
	 * @param string           $reason  Vietnamese reason, without secrets or personal data.
	 * @param string|null      $state   OrderState::encode() to remember, or null to leave the stored state.
	 * @param MatbaoError|null $error   Failed Mat Bao call, if any; its kind and codes go to the attempt.
	 */
	public function failure( InvoiceRecord $invoice, ?int $attempt, InvoiceErrorCode $code, string $reason, ?string $state, ?MatbaoError $error = null ): void {
		if ( null !== $attempt ) {
			$this->repository->finish_attempt( $attempt, self::OUTCOME_UPDATE_FAILED, $error?->kind, $error?->http_status, $error?->api_code, $reason );
		}
		$this->repository->record_warning( $invoice->id, $code, $reason );
		if ( null !== $state ) {
			$this->remember_state( $invoice, $state );
		}
		$this->announce( $invoice, DraftInvoiceWorkflow::NEEDS_ATTENTION_ACTION, $code );
	}

	/**
	 * Records an update refused because Mat Bao no longer holds a single draft under the reference.
	 *
	 * @param InvoiceRecord $invoice Invoice as read.
	 * @param int           $attempt Attempt ID.
	 * @param string        $state   OrderState::encode() to remember.
	 */
	public function issued( InvoiceRecord $invoice, int $attempt, string $state ): void {
		$this->failure(
			$invoice,
			$attempt,
			InvoiceErrorCode::ORDER_CHANGED_AFTER_ISSUE,
			/* translators: %s: reference (MTChieu). */
			sprintf( __( 'Đơn hàng đã đổi nhưng hóa đơn mã tham chiếu %s trên Mắt Bão không còn là một nháp duy nhất (đã phát hành hoặc có nhiều hóa đơn); hệ thống không ghi đè.', 'einvoice-matbao' ), $invoice->reference ),
			$state
		);
	}

	/**
	 * Replaces the stored order state when it differs, only if it is still the one read, so a
	 * change saved meanwhile is not swallowed.
	 *
	 * @param InvoiceRecord $invoice Invoice as read.
	 * @param string        $state   New state.
	 */
	private function remember_state( InvoiceRecord $invoice, string $state ): void {
		if ( $state !== $invoice->order_state ) {
			$this->repository->replace_order_state( $invoice->id, $invoice->order_state, $state );
		}
	}

	/**
	 * Adds a note without personal data to the order.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 * @param string        $note    Note.
	 */
	private function add_note( InvoiceRecord $invoice, string $note ): void {
		try {
			$order = wc_get_order( $invoice->order_id );
			if ( $order instanceof WC_Order ) {
				$order->add_order_note( $note );
			}
		} catch ( \Throwable $failure ) {
			error_log( 'einvoice-matbao: draft update note failed (' . get_class( $failure ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			CaughtFailure::report( $failure, self::MONITORING_COMPONENT, 'draft update note failed', $invoice->order_id );
		}
	}

	/**
	 * Fires a hook with the row read back; a failing listener must not undo what was recorded.
	 *
	 * @param InvoiceRecord         $invoice Invoice.
	 * @param non-empty-string      $hook    Hook name.
	 * @param InvoiceErrorCode|null $code    Second argument of the needs-attention hook; null fires with the record only.
	 */
	private function announce( InvoiceRecord $invoice, string $hook, ?InvoiceErrorCode $code ): void {
		try {
			$stored = $this->repository->find( $invoice->id );
			if ( null === $stored ) {
				return;
			}
			if ( null === $code ) {
				do_action( $hook, $stored ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- constant with the plugin prefix.
			} else {
				do_action( $hook, $stored, $code ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- constant with the plugin prefix.
			}
		} catch ( \Throwable $failure ) {
			error_log( 'einvoice-matbao: ' . $hook . ' listener failed (' . get_class( $failure ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			CaughtFailure::report( $failure, self::MONITORING_COMPONENT, $hook . ' listener failed', $invoice->order_id );
		}
	}
}
