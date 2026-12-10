<?php
/**
 * Completed order to Mat Bao draft invoice.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

use LTTech\EinvoiceMatbao\Buyer\BuyerSnapshot;
use LTTech\EinvoiceMatbao\Buyer\BuyerSnapshotter;
use LTTech\EinvoiceMatbao\CredentialStore;
use LTTech\EinvoiceMatbao\Matbao\MatbaoClient;
use LTTech\EinvoiceMatbao\Matbao\MatbaoCredentials;
use LTTech\EinvoiceMatbao\Matbao\MatbaoError;
use LTTech\EinvoiceMatbao\Matbao\MatbaoInvoice;
use LTTech\EinvoiceMatbao\Matbao\TemplateCache;
use LTTech\EinvoiceMatbao\Monitoring\CaughtFailure;
use LTTech\EinvoiceMatbao\Monitoring\FailureDetail;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\RequestTracing;
use LTTech\EinvoiceMatbao\Settings;
use WC_Order;

/**
 * When an order moves to `completed`, reserves its single invoice row (fixed `MTChieu`) and
 * queues one Action Scheduler action that sends the draft. The action claims the row
 * (`pending` → `sending`) before calling Mat Bao, so a duplicate run cannot send twice.
 *
 * Temporary failures (no response, 5xx/408/429, duplicate reference 305) put the row back to
 * `pending` and queue the same action again after 1 min, 5 min, 15 min, 1 h and 6 h; after the
 * fifth retry the row becomes `needs_attention` and the `einvoice_matbao_retries_exhausted` action
 * fires. Whenever an earlier create call may have reached Mat Bao, the next run first looks the
 * invoice up by `MTChieu` and adopts an existing draft instead of creating another (ADR 0001).
 * Rows stuck in `sending` (the runner died after the claim) or in `pending` without a queued
 * action are put through the same lookup by a recurring sweep.
 *
 * Only orders completing while the plugin is active are handled; older orders are never scanned.
 * Every reason a draft is not created is recorded as an InvoiceErrorCode (code, kind, status and
 * Vietnamese reason). NEEDS_ATTENTION_ACTION fires only when an admin has to act: an error that is
 * not retried, or the retries are used up (then EXHAUSTED_HOOK fires too). A temporary error
 * that will be retried keeps the row `pending` with its code and fires nothing.
 */
final class DraftInvoiceWorkflow {

	public const ACTION = 'einvoice_matbao_create_draft';
	public const GROUP  = 'einvoice-matbao';

	/** Recurring sweep that recovers stuck rows. */
	public const RECOVERY_ACTION = 'einvoice_matbao_recover_stuck_invoices';

	/** Fired once with `( int $order_id, string $reference )` when the retries are used up. */
	public const EXHAUSTED_HOOK = 'einvoice_matbao_retries_exhausted';

	/** Seconds to wait before retry 1..5. */
	public const BACKOFF_SECONDS = array( 60, 300, 900, 3600, 21600 );

	/** A claim or reservation older than this with no live action is considered stuck. */
	private const STUCK_AFTER_SECONDS = 15 * MINUTE_IN_SECONDS;

	private const SWEEP_INTERVAL_SECONDS = 15 * MINUTE_IN_SECONDS;

	/**
	 * Fired once each time an invoice records an error an admin has to act on
	 * (InvoiceErrorCode::needs_attention()), with the updated InvoiceRecord and the
	 * InvoiceErrorCode. Admin and Lark alerts (#7) hook here.
	 */
	public const NEEDS_ATTENTION_ACTION = 'einvoice_matbao_invoice_needs_attention';

	/**
	 * Fired once each time a draft is stored (created or adopted), with the InvoiceRecord read back
	 * in status `draft_created`. Progress notifications hook here.
	 */
	public const DRAFT_CREATED_HOOK = 'einvoice_matbao_draft_created';

	/** `component` tag of the issues this workflow reports. */
	private const MONITORING_COMPONENT = 'draft_workflow';

	/**
	 * Hooks the order status change and the queued action.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_status_completed', array( self::class, 'on_order_completed' ), 10, 2 );
		add_action( self::ACTION, array( self::class, 'run' ) );
		add_action( self::RECOVERY_ACTION, array( self::class, 'sweep' ) );
		add_action( DraftUpdater::ACTION, array( DraftUpdater::class, 'run' ) );
		add_action( 'action_scheduler_init', array( self::class, 'schedule_recovery' ) );
	}

	/**
	 * Queues the recurring recovery sweep unless it is already queued.
	 */
	public static function schedule_recovery(): void {
		if ( ! as_has_scheduled_action( self::RECOVERY_ACTION, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::SWEEP_INTERVAL_SECONDS, self::SWEEP_INTERVAL_SECONDS, self::RECOVERY_ACTION, array(), self::GROUP );
		}
	}

	/**
	 * Runs the recovery sweep. Hooked to the recurring action.
	 */
	public static function sweep(): void {
		( new self() )->recover_stuck();
	}

	/**
	 * Reserves the invoice of a newly completed order and queues the draft action.
	 * A second completion (or a concurrent hook) finds the row already reserved and does nothing.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order, when WooCommerce passes it.
	 */
	public static function on_order_completed( int $order_id, ?WC_Order $order = null ): void {
		RequestTracing::measure( 'woocommerce_order_status_completed', static fn() => self::reserve_completed_order( $order_id, $order ) );
	}

	/**
	 * Body of on_order_completed(), inside its request path measurement.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order, when WooCommerce passes it.
	 */
	private static function reserve_completed_order( int $order_id, ?WC_Order $order ): void {
		$order ??= wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$repository = new InvoiceRepository();
		$existing   = $repository->find_by_order( $order_id );
		if ( null !== $existing ) {
			// Cancelled and then completed again: send it again in a new retry cycle. An earlier
			// attempt may have reached Mat Bao, so the run looks the invoice up first when needed.
			if ( InvoiceStatus::STOPPED === $existing->status ) {
				self::restart( $order_id, InvoiceStatus::STOPPED );
			}
			return;
		}

		$settings    = new Settings();
		$reference   = $settings->reference_prefix() . Settings::REFERENCE_MARKER . $order_id;
		$snapshotter = new BuyerSnapshotter();
		$snapshot    = $snapshotter->build( $order, $settings->walk_in_buyer_name() );
		$buyer_name  = mb_substr( $snapshot->buyer_name, 0, Settings::MAX_BUYER_NAME_LENGTH );

		if ( strlen( $reference ) > Settings::MAX_REFERENCE_LENGTH ) {
			$code = InvoiceErrorCode::REFERENCE_TOO_LONG;
			if ( $repository->reserve( $order_id, substr( $reference, 0, Settings::MAX_REFERENCE_LENGTH ), $buyer_name, $code->kind()->status() ) ) {
				/* translators: %s: reference (MTChieu). */
				self::record_error( $repository, $order_id, $code, sprintf( __( 'Mã tham chiếu %s dài hơn 20 ký tự.', 'einvoice-matbao' ), $reference ), null, $code->kind()->status() );
			}
			return;
		}

		if ( (float) $order->get_total() <= 0 ) {
			$repository->reserve( $order_id, $reference, $buyer_name, InvoiceStatus::SKIPPED, __( 'Đơn hàng 0 đồng: không tạo hóa đơn nháp, cần admin kiểm tra.', 'einvoice-matbao' ) );
			return;
		}

		// A missing or changed encryption key is a configuration problem, not invalid buyer data, so
		// it is told apart before BuyerRules sees an unreadable citizen ID as an invalid one.
		try {
			$snapshot->payload_fields();
		} catch ( InvoiceDataError $error ) {
			if ( $repository->reserve( $order_id, $reference, $buyer_name, $error->error_code->kind()->status() ) ) {
				self::record_data_error( $repository, $order_id, $error, null, $error->error_code->kind()->status() );
			}
			return;
		}

		$buyer_errors = $snapshotter->validate( $order );
		if ( array() !== $buyer_errors ) {
			$code = InvoiceErrorCode::BUYER_INVALID;
			if ( $repository->reserve( $order_id, $reference, $buyer_name, $code->kind()->status() ) ) {
				self::record_error( $repository, $order_id, $code, self::invalid_buyer_reason( array_keys( $buyer_errors ) ), null, $code->kind()->status() );
			}
			return;
		}

		// Only the hook that reserves the row captures the snapshot, so a concurrent completion
		// neither overwrites it nor adds a second note.
		if ( ! $repository->reserve( $order_id, $reference, $buyer_name, InvoiceStatus::PENDING ) ) {
			return;
		}

		$snapshotter->store( $order, $snapshot );
		$reserved = $repository->find_by_order( $order_id );
		if ( null !== $reserved ) {
			$repository->remember_order_state( $reserved->id, OrderState::encode( $order ) );
		}
		if ( '' !== $snapshot->id_mask ) {
			/* translators: %s: citizen ID with all but the last 4 digits hidden. */
			$order->add_order_note( sprintf( __( 'Đã chụp thông tin người mua (cá nhân) để xuất hóa đơn, CCCD %s.', 'einvoice-matbao' ), $snapshot->id_mask ) );
		}

		self::enqueue( $repository, $order_id, false );
	}

	/**
	 * Sends the invoice of an order again from a stopped or final status (STOPPED after the order
	 * is completed again, or an admin resend, #9) in a new retry cycle. Earlier attempts still
	 * decide whether the run looks the invoice up by `MTChieu` first.
	 *
	 * @param int                     $order_id Order ID.
	 * @param string                  $from     Status the invoice must be in.
	 * @param (callable(): void)|null $on_claimed Runs only when this call won the restart, before the draft is queued.
	 * @return bool Whether this call restarted it; false when it is in another status or another call won.
	 */
	public static function restart( int $order_id, string $from, ?callable $on_claimed = null ): bool {
		$repository = new InvoiceRepository();
		$invoice    = $repository->find_by_order( $order_id );
		if ( null === $invoice || ! $repository->restart( $invoice->id, $from ) ) {
			return false;
		}

		if ( null !== $on_claimed ) {
			$on_claimed();
		}
		self::enqueue( $repository, $order_id, false );

		return true;
	}

	/**
	 * Queues the draft action of an order unless one is already pending or running. When queueing
	 * fails the row stays `pending` with QUEUE_FAILED and no alert, and the recovery sweep tries
	 * again; when the sweep cannot queue it either, QUEUE_FAILED becomes final and alerts.
	 *
	 * @param InvoiceRepository $repository Invoice storage.
	 * @param int               $order_id   Order ID.
	 * @param bool              $from_sweep Whether the recovery sweep is queueing it.
	 */
	private static function enqueue( InvoiceRepository $repository, int $order_id, bool $from_sweep ): bool {
		// Unique: a draft action already pending or running for the order is enough (0 then means "exists").
		if ( 0 !== as_enqueue_async_action( self::ACTION, array( $order_id ), self::GROUP, true ) || as_has_scheduled_action( self::ACTION, array( $order_id ), self::GROUP ) ) {
			return true;
		}

		if ( $from_sweep ) {
			self::record_error( $repository, $order_id, InvoiceErrorCode::QUEUE_FAILED, __( 'Không xếp được tác vụ tạo hóa đơn nháp vào hàng đợi, kể cả khi quét lại; cần admin gửi lại.', 'einvoice-matbao' ), null, InvoiceStatus::PENDING );
		} else {
			self::record_error( $repository, $order_id, InvoiceErrorCode::QUEUE_FAILED, __( 'Không xếp được tác vụ tạo hóa đơn nháp vào hàng đợi; tác vụ quét sẽ thử lại.', 'einvoice-matbao' ), InvoiceStatus::PENDING, InvoiceStatus::PENDING );
		}

		return false;
	}

	/**
	 * Reason for a buyer that no longer passes BuyerRules, naming the fields but never their values.
	 *
	 * @param array<int, string> $fields BuyerRules error keys.
	 */
	public static function invalid_buyer_reason( array $fields ): string {
		$labels = array(
			'type'          => __( 'loại người mua', 'einvoice-matbao' ),
			'full_name'     => __( 'họ tên', 'einvoice-matbao' ),
			'business_name' => __( 'tên doanh nghiệp', 'einvoice-matbao' ),
			'tax_code'      => __( 'mã số thuế', 'einvoice-matbao' ),
			'address'       => __( 'địa chỉ', 'einvoice-matbao' ),
			'id_number'     => __( 'CCCD', 'einvoice-matbao' ),
			'phone'         => __( 'số điện thoại', 'einvoice-matbao' ),
			'email'         => __( 'email', 'einvoice-matbao' ),
		);
		$names  = array_map( static fn( string $field ): string => $labels[ $field ] ?? $field, $fields );

		/* translators: %s: comma-separated list of invalid buyer fields. */
		return sprintf( __( 'Không tạo hóa đơn nháp: thông tin người mua của đơn hàng không hợp lệ (%s). Cần admin kiểm tra; gửi lại sau khi sửa thông tin.', 'einvoice-matbao' ), implode( ', ', $names ) );
	}

	/**
	 * A Mat Bao message with any 12-digit run (a citizen ID echoed back) masked to its last 4 digits.
	 *
	 * @param string $message Mat Bao message.
	 */
	private static function without_id_numbers( string $message ): string {
		return (string) preg_replace( '/(?<!\d)\d{8}(\d{4})(?!\d)/', '********$1', $message );
	}

	/**
	 * Sends the draft of one order. Hooked to the queued action.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function run( int $order_id ): void {
		( new self() )->send( $order_id );
	}

	/**
	 * Creates the services.
	 *
	 * @param InvoiceRepository   $repository Invoice storage.
	 * @param Settings            $settings   Invoicing settings.
	 * @param CredentialStore     $store      Mat Bao credentials.
	 * @param DraftPayloadBuilder $builder    Payload builder.
	 * @param TemplateCache       $templates  Cached Mat Bao templates list.
	 * @param BuyerSnapshotter    $snapshotter Buyer snapshot reader.
	 */
	public function __construct(
		private readonly InvoiceRepository $repository = new InvoiceRepository(),
		private readonly Settings $settings = new Settings(),
		private readonly CredentialStore $store = new CredentialStore(),
		private readonly DraftPayloadBuilder $builder = new DraftPayloadBuilder(),
		private readonly TemplateCache $templates = new TemplateCache(),
		private readonly BuyerSnapshotter $snapshotter = new BuyerSnapshotter(),
	) {
	}

	/**
	 * Claims the pending invoice of an order and sends it once.
	 *
	 * @param int $order_id Order ID.
	 */
	public function send( int $order_id ): void {
		// Buyer values of the order are masked in everything monitoring captures meanwhile.
		Monitor::with_order_context( $order_id, fn() => $this->claim_and_send( $order_id ) );
	}

	/**
	 * Body of send(), inside the order's monitoring context.
	 *
	 * @param int $order_id Order ID.
	 */
	private function claim_and_send( int $order_id ): void {
		$invoice = Monitor::span( 'function', 'invoice.claim', fn(): ?InvoiceRecord => $this->claim( $order_id ) );
		if ( null === $invoice ) {
			return;
		}
		Monitor::breadcrumb(
			'invoice.workflow',
			'claim',
			array(
				'order_id'   => $order_id,
				'invoice.id' => $invoice->id,
			)
		);

		try {
			$this->send_claimed( $invoice, $order_id );
		} catch ( \Throwable $failure ) {
			// Details may carry URLs or tokens, so the stored reason stays generic; monitoring
			// gets them masked.
			CaughtFailure::report( $failure, self::MONITORING_COMPONENT, 'draft send failed unexpectedly', $order_id );
			self::record_error( $this->repository, $order_id, InvoiceErrorCode::UNEXPECTED, __( 'Lỗi không xác định khi gửi hóa đơn nháp; cần admin kiểm tra.', 'einvoice-matbao' ), null, InvoiceStatus::SENDING );
		}
	}

	/**
	 * Claims the pending invoice of an order.
	 *
	 * @param int $order_id Order ID.
	 * @return InvoiceRecord|null The claimed invoice; null when there is none to send.
	 */
	private function claim( int $order_id ): ?InvoiceRecord {
		$invoice = $this->repository->find_by_order( $order_id );
		if ( null === $invoice || ! $this->repository->claim( $invoice->id, InvoiceStatus::PENDING, InvoiceStatus::SENDING ) ) {
			return null;
		}

		// Read again now that the claim is won: another action may have stored the template or
		// started a new retry cycle between the first read and the claim.
		return $this->repository->find_by_order( $order_id );
	}

	/**
	 * Puts rows stuck after a dead runner or a failed enqueue back through the lookup and queues them:
	 * `sending` older than the claim window, and `pending` with no queued action. A row that
	 * waits for a scheduled retry has an action and is left alone.
	 */
	public function recover_stuck(): void {
		foreach ( $this->repository->unchanged_for( InvoiceStatus::SENDING, self::STUCK_AFTER_SECONDS ) as $invoice ) {
			if ( $this->repository->claim_unchanged( $invoice, InvoiceStatus::PENDING ) ) {
				$this->mark_uncertain( $invoice, __( 'Tác vụ gửi dừng giữa chừng; sẽ tra cứu theo mã tham chiếu trước khi gửi lại.', 'einvoice-matbao' ) );
				self::enqueue( $this->repository, $invoice->order_id, true );
			}
		}

		foreach ( $this->repository->unchanged_for( InvoiceStatus::PENDING, self::STUCK_AFTER_SECONDS ) as $invoice ) {
			if ( ! as_has_scheduled_action( self::ACTION, array( $invoice->order_id ), self::GROUP ) && $this->repository->claim_unchanged( $invoice, InvoiceStatus::PENDING ) ) {
				$this->mark_uncertain( $invoice, __( 'Hóa đơn chờ gửi nhưng không có tác vụ; sẽ tra cứu theo mã tham chiếu trước khi gửi.', 'einvoice-matbao' ) );
				self::enqueue( $this->repository, $invoice->order_id, true );
			}
		}
	}

	/**
	 * Records why a stuck row is queued again. An attempt left open by a dead runner may have sent
	 * create-invoice, so it is closed as `abandoned` and the next run looks the invoice up first. No
	 * attempt is added: the sweep sends nothing, and the earlier attempts already decide whether a
	 * lookup is needed.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 * @param string        $reason  Admin-facing reason.
	 */
	private function mark_uncertain( InvoiceRecord $invoice, string $reason ): void {
		foreach ( $this->repository->attempts( $invoice->id ) as $attempt ) {
			if ( null === $attempt['outcome'] ) {
				$this->repository->finish_attempt( (int) $attempt['id'], 'abandoned', null, null, null, $reason );
			}
		}
		$this->repository->update_status( $invoice->id, InvoiceStatus::PENDING, $reason, array(), InvoiceStatus::PENDING );
	}

	/**
	 * Tries used in the current retry cycle (from `retry_cycle_start`): attempts that called Mat
	 * Bao and failed (`failed`, `lookup_failed`, `not_sent`). Attempts closed by the sweep
	 * (`abandoned`) are not counted.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 */
	private function tries( InvoiceRecord $invoice ): int {
		return self::tries_in_cycle( $this->repository, $invoice );
	}

	/**
	 * Tries used in the current retry cycle of an invoice (see tries()).
	 *
	 * @param InvoiceRepository $repository Invoice storage.
	 * @param InvoiceRecord     $invoice    Invoice.
	 */
	public static function tries_in_cycle( InvoiceRepository $repository, InvoiceRecord $invoice ): int {
		$tries = 0;
		foreach ( $repository->attempts( $invoice->id ) as $attempt ) {
			if ( (int) $attempt['id'] >= $invoice->retry_cycle_start && in_array( $attempt['outcome'], array( 'failed', 'lookup_failed', 'not_sent' ), true ) ) {
				++$tries;
			}
		}

		return $tries;
	}

	/**
	 * Whether an earlier run may have created the invoice at Mat Bao. Only attempts that never got
	 * as far as sending (`not_sent`) say nothing; any other attempt means "maybe created", including
	 * `success`: a row that is still unfinished after a `success` attempt was interrupted between
	 * closing the attempt and marking the row, and a lookup is cheap while a blind create is not.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 */
	private function may_have_been_created( InvoiceRecord $invoice ): bool {
		foreach ( $this->repository->attempts( $invoice->id ) as $attempt ) {
			if ( 'not_sent' !== $attempt['outcome'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sends an invoice this run has already claimed.
	 *
	 * @param InvoiceRecord $invoice  Claimed invoice.
	 * @param int           $order_id Order ID.
	 */
	private function send_claimed( InvoiceRecord $invoice, int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'completed' !== $order->get_status() ) {
			self::record_error( $this->repository, $order_id, InvoiceErrorCode::ORDER_NOT_COMPLETED, __( 'Đơn hàng không còn ở trạng thái hoàn thành khi gửi.', 'einvoice-matbao' ), null, InvoiceStatus::SENDING );
			return;
		}
		if ( (float) $order->get_total_refunded() > 0 ) {
			self::record_error( $this->repository, $order_id, InvoiceErrorCode::ORDER_REFUNDED, __( 'Đơn hàng đã hoàn tiền trước khi gửi.', 'einvoice-matbao' ), null, InvoiceStatus::SENDING );
			return;
		}

		$credentials = $this->store->matbao();
		if ( null === $credentials ) {
			self::record_error( $this->repository, $order_id, InvoiceErrorCode::CREDENTIALS_MISSING, __( 'Chưa cấu hình kết nối Mắt Bão.', 'einvoice-matbao' ), null, InvoiceStatus::SENDING );
			return;
		}
		$template = $this->settings->default_template();
		if ( null === $template ) {
			self::record_error( $this->repository, $order_id, InvoiceErrorCode::TEMPLATE_MISSING, __( 'Chưa chọn mẫu hóa đơn mặc định.', 'einvoice-matbao' ), null, InvoiceStatus::SENDING );
			return;
		}

		$snapshot = $this->snapshotter->load( $order );
		if ( null === $snapshot ) {
			self::record_error( $this->repository, $order_id, InvoiceErrorCode::BUYER_SNAPSHOT_INVALID, __( 'Đơn hàng chưa có thông tin người mua đã chụp khi hoàn thành.', 'einvoice-matbao' ), null, InvoiceStatus::SENDING );
			return;
		}

		$issued_on = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Ho_Chi_Minh' ) );
		try {
			$payload = Monitor::span( 'function', 'invoice.build_payload', fn() => $this->builder->build( $order, $invoice->reference, $snapshot->payload_fields(), $template, $issued_on ) );
		} catch ( InvoiceDataError $error ) {
			self::record_data_error( $this->repository, $order_id, $error, null, InvoiceStatus::SENDING );
			return;
		}

		Monitor::breadcrumb( 'invoice.workflow', 'payload', array( 'lines' => count( (array) ( $payload->fields['DSHHDVu'] ?? array() ) ) ) );

		$client = new MatbaoClient( $credentials );
		try {
			$template_available = $this->template_available( $client, $credentials, $template, $issued_on );
		} catch ( MatbaoError $error ) {
			// Before create-invoice: nothing can have been created, so a retry needs no lookup.
			$this->fail( $invoice, $this->repository->start_attempt( $invoice->id ), $error, 'not_sent', $template );
			return;
		}
		if ( ! $template_available ) {
			TemplateCache::forget();
			self::record_error(
				$this->repository,
				$order_id,
				InvoiceErrorCode::TEMPLATE_UNAVAILABLE,
				sprintf(
					/* translators: 1: template form number (KHMSHDon), 2: template series (KHHDon), 3: year. */
					__( 'Mẫu hóa đơn %1$s / %2$s không còn trong danh sách mẫu năm %3$s của Mắt Bão hoặc đã hết số; chọn lại mẫu mặc định.', 'einvoice-matbao' ),
					$template['form'],
					$template['series'],
					$issued_on->format( 'Y' )
				),
				null,
				InvoiceStatus::SENDING
			);
			return;
		}

		// An earlier create was sent with the template stored on the row; look it up there, never
		// under a default template changed since.
		$sent_template = '' !== $invoice->template_form && '' !== $invoice->template_series
			? array(
				'form'   => $invoice->template_form,
				'series' => $invoice->template_series,
			)
			: null;
		$look_up_first = $this->may_have_been_created( $invoice );
		$attempt       = $this->repository->start_attempt( $invoice->id );

		// Only an attempt that cannot have reached Mat Bao re-bases the state later changes are compared
		// with; after one that may have, the stored state describes what the existing draft was built from.
		if ( ! $look_up_first || '' === $invoice->order_state ) {
			// The buyer part stays with the snapshot this run sends: a buyer edit that did not re-capture
			// it (customer, cron, REST) must still be warned about once the draft exists.
			$this->repository->remember_order_state( $invoice->id, OrderState::with_buyer_of( OrderState::encode( $order ), $invoice->order_state ) );
		}

		$order_total = (int) round( (float) $order->get_total() );
		if ( $look_up_first ) {
			$lookup_template = $sent_template ?? $template;
			try {
				$settled = $this->settle_by_lookup( $client, $invoice, $attempt, $lookup_template, $order_total, $snapshot, $issued_on, $payload->tax_mismatch );
			} catch ( MatbaoError $error ) {
				$this->fail( $invoice, $attempt, $error, $error->target_sent ? 'lookup_failed' : 'not_sent', $lookup_template );
				return;
			}
			if ( $settled ) {
				return;
			}
			if ( $lookup_template !== $template ) {
				$this->stop_for_changed_template( $invoice, $attempt, $lookup_template, $template );
				return;
			}
		}

		$this->repository->remember_template( $invoice->id, $template['form'], $template['series'] );
		try {
			$invoice_id = $client->create_invoice( $payload->fields );
		} catch ( MatbaoError $error ) {
			if ( ! $error->target_sent ) {
				$this->fail( $invoice, $attempt, $error, 'not_sent', $template );
				return;
			}
			if ( $error->is_duplicate_reference() ) {
				// Already created under this MTChieu: look it up, never change the reference.
				try {
					$settled = $this->settle_by_lookup( $client, $invoice, $attempt, $template, $order_total, $snapshot, $issued_on, $payload->tax_mismatch );
				} catch ( MatbaoError ) {
					$settled = false;
				}
				if ( $settled ) {
					return;
				}
			}
			$this->fail( $invoice, $attempt, $error, 'failed', $template );
			return;
		}

		$this->repository->finish_attempt( $attempt, 'success' );
		$this->mark_created( $invoice, $invoice_id, $issued_on->format( 'Y-m-d' ), $template, $payload->tax_mismatch );
	}

	/**
	 * Stops a send whose default template changed after a create that may have reached Mat Bao
	 * under the stored template, and the lookup there found nothing. Creating under the new
	 * template could make a second invoice, so an admin decides.
	 *
	 * @param InvoiceRecord                       $invoice Invoice.
	 * @param int                                 $attempt Attempt ID; closed as `not_sent`.
	 * @param array{form: string, series: string} $sent    Template of the earlier create.
	 * @param array{form: string, series: string} $current Current default template.
	 */
	private function stop_for_changed_template( InvoiceRecord $invoice, int $attempt, array $sent, array $current ): void {
		$reason = sprintf(
			/* translators: 1: form (KHMSHDon) of the earlier send, 2: its series (KHHDon), 3: current default form, 4: current default series. */
			__( 'Hóa đơn đã được gửi với mẫu %1$s / %2$s nhưng mẫu mặc định nay là %3$s / %4$s, và không tìm thấy hóa đơn theo mẫu cũ. Không tự gửi bằng mẫu mới để tránh trùng; chọn lại mẫu %1$s / %2$s hoặc kiểm tra trên Mắt Bão rồi gửi lại.', 'einvoice-matbao' ),
			$sent['form'],
			$sent['series'],
			$current['form'],
			$current['series']
		);
		$this->repository->finish_attempt( $attempt, 'not_sent', null, null, null, $reason );
		self::record_error( $this->repository, $invoice->order_id, InvoiceErrorCode::TEMPLATE_CHANGED, $reason, null, InvoiceStatus::SENDING );
	}

	/**
	 * Looks the invoice up by `MTChieu` and settles the run when Mat Bao has something under it:
	 * adopts the single draft of this order, or stops for an admin when what Mat Bao returns may
	 * not be that draft (several rows, another `MTChieu`, not a draft, another total).
	 *
	 * @param MatbaoClient                        $client      Client.
	 * @param InvoiceRecord                       $invoice     Invoice.
	 * @param int                                 $attempt     Attempt ID.
	 * @param array{form: string, series: string} $template    Template the earlier create was sent with.
	 * @param int                                 $order_total Order total, VND.
	 * @param BuyerSnapshot                       $snapshot    Buyer the draft must carry.
	 * @param \DateTimeImmutable                  $issued_on   `NLap` of this run, used when Mat Bao reports none.
	 * @param TaxTotalMismatch|null               $tax_mismatch Tax difference of the payload this run built, if any.
	 * @return bool Whether the run is settled; false when Mat Bao has no invoice with the reference.
	 * @throws MatbaoError When the lookup fails or its answer is unusable.
	 */
	private function settle_by_lookup( MatbaoClient $client, InvoiceRecord $invoice, int $attempt, array $template, int $order_total, BuyerSnapshot $snapshot, \DateTimeImmutable $issued_on, ?TaxTotalMismatch $tax_mismatch = null ): bool {
		$found = $client->find_invoices_by_reference( $invoice->reference, $template['form'], $template['series'] );
		if ( array() === $found ) {
			return false;
		}

		$mismatch = $this->lookup_mismatch( $invoice, $found, $order_total, $snapshot );
		if ( null !== $mismatch ) {
			$this->repository->finish_attempt( $attempt, 'lookup_mismatch', null, null, null, $mismatch );
			self::record_error( $this->repository, $invoice->order_id, InvoiceErrorCode::MATBAO_LOOKUP_MISMATCH, $mismatch, InvoiceStatus::NEEDS_ATTENTION, InvoiceStatus::SENDING );
			return true;
		}

		$draft = $found[0];
		if ( '' === $draft->invoice_id ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Lookup response has no invoice ID.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered.
		}

		$this->repository->finish_attempt( $attempt, 'success', null, null, null, __( 'Hóa đơn nháp đã có trên Mắt Bão; đã nhận lại theo mã tham chiếu.', 'einvoice-matbao' ) );
		$this->mark_created( $invoice, $draft->invoice_id, $draft->issued_on ?? $issued_on->format( 'Y-m-d' ), $template, $tax_mismatch );

		return true;
	}

	/**
	 * Why the invoices Mat Bao found under the reference may not be this order's draft, or null
	 * when there is exactly one draft that matches. The reason names only the reference and the
	 * Mat Bao status of what was found.
	 *
	 * @param InvoiceRecord   $invoice     Invoice.
	 * @param MatbaoInvoice[] $found       Lookup rows, at least one.
	 * @param int             $order_total Order total, VND.
	 * @param BuyerSnapshot   $snapshot    Buyer the draft must carry.
	 */
	private function lookup_mismatch( InvoiceRecord $invoice, array $found, int $order_total, BuyerSnapshot $snapshot ): ?string {
		if ( count( $found ) > 1 ) {
			/* translators: 1: number of invoices, 2: reference (MTChieu). */
			return sprintf( __( 'Mắt Bão trả về %1$d hóa đơn cùng mã tham chiếu %2$s; cần admin kiểm tra trên Mắt Bão, không tự nhận hóa đơn nào.', 'einvoice-matbao' ), count( $found ), $invoice->reference );
		}

		$draft = reset( $found );
		if ( false === $draft ) {
			return null;
		}
		if ( $draft->reference !== $invoice->reference ) {
			/* translators: 1: reference returned by Mat Bao, 2: reference of this invoice. */
			return sprintf( __( 'Mắt Bão trả về hóa đơn có mã tham chiếu %1$s, khác %2$s; cần admin kiểm tra.', 'einvoice-matbao' ), $draft->reference, $invoice->reference );
		}
		if ( ! $draft->is_draft() ) {
			/* translators: 1: reference (MTChieu), 2: Mat Bao status name. */
			return sprintf( __( 'Hóa đơn mã tham chiếu %1$s trên Mắt Bão ở trạng thái "%2$s", không phải Nháp; cần admin kiểm tra.', 'einvoice-matbao' ), $invoice->reference, '' !== $draft->status_name ? $draft->status_name : (string) $draft->status );
		}
		if ( null !== $draft->total && $draft->total !== $order_total ) {
			/* translators: %s: reference (MTChieu). */
			return sprintf( __( 'Hóa đơn nháp mã tham chiếu %s trên Mắt Bão có tổng tiền khác tổng đơn hàng; cần admin kiểm tra.', 'einvoice-matbao' ), $invoice->reference );
		}

		// The lookup only has to agree where the response names the buyer at all (the demo answer does not),
		// and a tax code only counts when the snapshot has one (Mat Bao may fill it in for an individual).
		$snapshot_name = $snapshot->fields['NMua_Ten'] ?? $snapshot->buyer_name;
		$snapshot_tax  = self::tax_digits( $snapshot->fields['NMua_MST'] ?? '' );
		if (
			( null !== $draft->buyer_name && self::normalized_name( $draft->buyer_name ) !== self::normalized_name( $snapshot_name ) )
			|| ( null !== $draft->buyer_tax && '' !== $snapshot_tax && self::tax_digits( $draft->buyer_tax ) !== $snapshot_tax )
		) {
			/* translators: %s: reference (MTChieu). */
			return sprintf( __( 'Hóa đơn nháp mã tham chiếu %s trên Mắt Bão có người mua (tên hoặc mã số thuế) khác thông tin đã chụp của đơn hàng; cần admin kiểm tra.', 'einvoice-matbao' ), $invoice->reference );
		}

		return null;
	}

	/**
	 * A buyer name made comparable: single spaces, no edge whitespace, lower case, composed Unicode form when intl exists.
	 *
	 * @param string $name Name.
	 */
	private static function normalized_name( string $name ): string {
		if ( class_exists( \Normalizer::class ) ) {
			$composed = \Normalizer::normalize( $name, \Normalizer::FORM_C );
			$name     = false === $composed ? $name : $composed;
		}

		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $name ) ) );
	}

	/**
	 * A tax code reduced to its letters and digits, so `0123456789-001` and `0123456789001` compare equal.
	 *
	 * @param string $tax_code Tax code.
	 */
	private static function tax_digits( string $tax_code ): string {
		return (string) preg_replace( '/[^0-9A-Za-z]/', '', $tax_code );
	}

	/**
	 * Stores a created or adopted draft.
	 *
	 * @param InvoiceRecord                       $invoice    Invoice.
	 * @param string                              $invoice_id `maSoHDon`.
	 * @param string                              $issued_on  `NLap` date (Y-m-d).
	 * @param array{form: string, series: string} $template  Template of the draft.
	 * @param TaxTotalMismatch|null               $tax_mismatch Tax difference to warn about; the draft is stored either way.
	 */
	private function mark_created( InvoiceRecord $invoice, string $invoice_id, string $issued_on, array $template, ?TaxTotalMismatch $tax_mismatch = null ): void {
		$warning = null === $tax_mismatch ? array() : array(
			'error_code' => InvoiceErrorCode::TAX_TOTAL_MISMATCH->value,
			'error_kind' => InvoiceErrorCode::TAX_TOTAL_MISMATCH->kind()->value,
		);
		$this->repository->update_status(
			$invoice->id,
			InvoiceStatus::DRAFT_CREATED,
			null === $tax_mismatch ? '' : $tax_mismatch->reason(),
			array_merge(
				$warning,
				array(
					'matbao_invoice_id' => $invoice_id,
					'issued_on'         => $issued_on,
					'template_form'     => $template['form'],
					'template_series'   => $template['series'],
				)
			),
			InvoiceStatus::SENDING
		);

		Monitor::metric( 'counter', 'einvoice.invoice.created', 1 );
		$this->announce_draft_created( $invoice, $invoice_id );

		if ( null !== $tax_mismatch ) {
			$this->announce_tax_mismatch( $invoice );
		}

		// Changes made while the create call was in flight, or since an adopted draft was built, are
		// warned about now. A failure here must not turn a stored draft into an error.
		try {
			$stored = $this->repository->find( $invoice->id );
			if ( null !== $stored ) {
				OrderChangeWatcher::check_after_draft( $stored );
			}
		} catch ( \Throwable $failure ) {
			error_log( 'einvoice-matbao: order change check failed (' . get_class( $failure ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			CaughtFailure::report( $failure, self::MONITORING_COMPONENT, 'order change check failed', $invoice->order_id );
		}
	}

	/**
	 * Fires the draft-created hook with the stored row. A failing listener must not turn a stored
	 * draft into an error.
	 *
	 * @param InvoiceRecord $invoice    Invoice the draft was stored on.
	 * @param string        $invoice_id `maSoHDon` just stored.
	 */
	private function announce_draft_created( InvoiceRecord $invoice, string $invoice_id ): void {
		try {
			$stored = $this->repository->find( $invoice->id );
			if ( null !== $stored && InvoiceStatus::DRAFT_CREATED === $stored->status && $stored->matbao_invoice_id === $invoice_id ) {
				do_action( self::DRAFT_CREATED_HOOK, $stored ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- constant with the plugin prefix.
			}
		} catch ( \Throwable $failure ) {
			error_log( 'einvoice-matbao: draft_created listener failed (' . get_class( $failure ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			CaughtFailure::report( $failure, self::MONITORING_COMPONENT, 'draft_created listener failed', $invoice->order_id );
		}
	}

	/**
	 * Adds the order note and fires the needs-attention hook for a stored draft whose tax differs
	 * from the order's. Runs before the order change check so a later change replaces the code.
	 * A failure here must not turn a stored draft into an error.
	 *
	 * @param InvoiceRecord $invoice Invoice the draft was stored on.
	 */
	private function announce_tax_mismatch( InvoiceRecord $invoice ): void {
		try {
			$order = wc_get_order( $invoice->order_id );
			if ( $order instanceof WC_Order ) {
				$order->add_order_note( __( 'Tiền thuế trên hóa đơn nháp khác tiền thuế WooCommerce ghi trên đơn; hệ thống vẫn tạo nháp, kế toán kiểm tra trước khi ký.', 'einvoice-matbao' ) );
			}
		} catch ( \Throwable $failure ) {
			error_log( 'einvoice-matbao: tax mismatch note failed (' . get_class( $failure ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			CaughtFailure::report( $failure, self::MONITORING_COMPONENT, 'tax mismatch note failed', $invoice->order_id );
		}

		try {
			$stored = $this->repository->find( $invoice->id );
			if ( null !== $stored ) {
				do_action( 'einvoice_matbao_invoice_needs_attention', $stored, InvoiceErrorCode::TAX_TOTAL_MISMATCH );
			}
		} catch ( \Throwable $failure ) {
			error_log( 'einvoice-matbao: tax mismatch warning failed (' . get_class( $failure ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			CaughtFailure::report( $failure, self::MONITORING_COMPONENT, 'tax mismatch warning failed', $invoice->order_id );
		}
	}

	/**
	 * Whether Mat Bao still offers the default template for the invoice year with numbers left.
	 * A template of last year (series C25...) is no longer offered once the year changes. The list
	 * may be up to TemplateCache's lifetime old; a rejection on create drops it.
	 *
	 * @param MatbaoClient                        $client      Client.
	 * @param MatbaoCredentials                   $credentials Account of the client.
	 * @param array{form: string, series: string} $template    Default template.
	 * @param \DateTimeImmutable                  $issued_on   `NLap`, Vietnam time.
	 * @throws MatbaoError When the templates call fails.
	 */
	private function template_available( MatbaoClient $client, MatbaoCredentials $credentials, array $template, \DateTimeImmutable $issued_on ): bool {
		foreach ( $this->templates->templates( $client, $credentials, (int) $issued_on->format( 'Y' ) ) as $offered ) {
			if ( $offered->is_vat() && $offered->form === $template['form'] && $offered->series === $template['series'] ) {
				return $offered->has_remaining_numbers();
			}
		}

		return false;
	}

	/**
	 * Records a failed Mat Bao call on the attempt and the invoice. A code that is not auto-retried
	 * is final and alerts; a retryable one leaves the row `pending` and queues the same action after
	 * the next backoff delay, or, once the retries are used up, sets `needs_attention` and fires
	 * both hooks.
	 *
	 * @param InvoiceRecord                       $invoice  Invoice.
	 * @param int                                 $attempt  Attempt ID.
	 * @param MatbaoError                         $error    The failure.
	 * @param string                              $outcome  `failed` (create was sent), `lookup_failed` or `not_sent`.
	 * @param array{form: string, series: string} $template Template of the call.
	 */
	private function fail( InvoiceRecord $invoice, int $attempt, MatbaoError $error, string $outcome, array $template ): void {
		$message = self::without_id_numbers( $error->getMessage() );
		$this->repository->finish_attempt( $attempt, $outcome, $error->kind, $error->http_status, $error->api_code, $message );

		$code = InvoiceErrorCode::from_matbao( $error );
		if ( InvoiceErrorCode::TEMPLATE_REJECTED === $code ) {
			TemplateCache::forget();
			/* translators: 1: Mat Bao message, 2: template form number (KHMSHDon), 3: template series (KHHDon). */
			$reason = sprintf( __( 'Mắt Bão từ chối mẫu hóa đơn %2$s / %3$s (%1$s); chọn lại mẫu mặc định.', 'einvoice-matbao' ), $message, $template['form'], $template['series'] );
		} else {
			$reason = $message;
		}

		Monitor::with_failure_detail(
			fn(): FailureDetail => FailureDetail::for_matbao( $invoice->order_id, $code, $error ),
			fn() => $this->record_matbao_failure( $invoice, $code, $reason )
		);
	}

	/**
	 * Records a classified Mat Bao failure: final, retries used up, or the next retry.
	 *
	 * @param InvoiceRecord    $invoice Invoice.
	 * @param InvoiceErrorCode $code    Error code the failure was classified as.
	 * @param string           $reason  Vietnamese reason.
	 */
	private function record_matbao_failure( InvoiceRecord $invoice, InvoiceErrorCode $code, string $reason ): void {
		if ( ! $code->is_auto_retryable() ) {
			self::record_error( $this->repository, $invoice->order_id, $code, $reason, null, InvoiceStatus::SENDING );
			return;
		}

		$tries = $this->tries( $invoice );
		if ( $tries > count( self::BACKOFF_SECONDS ) ) {
			self::record_error(
				$this->repository,
				$invoice->order_id,
				$code,
				/* translators: %s: last Mat Bao error. */
				sprintf( __( 'Đã thử lại tối đa nhưng chưa tạo được hóa đơn nháp. Lỗi gần nhất: %s', 'einvoice-matbao' ), $reason ),
				InvoiceStatus::NEEDS_ATTENTION,
				InvoiceStatus::SENDING
			);
			try {
				do_action( 'einvoice_matbao_retries_exhausted', $invoice->order_id, $invoice->reference );
			} catch ( \Throwable $listener_error ) {
				// A failing alert listener must not overwrite the recorded status; only the class is logged.
				error_log( 'einvoice-matbao: retries_exhausted listener failed (' . get_class( $listener_error ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				CaughtFailure::report( $listener_error, self::MONITORING_COMPONENT, 'retries_exhausted listener failed', $invoice->order_id );
			}
			return;
		}

		$delay = self::BACKOFF_SECONDS[ $tries - 1 ];
		Monitor::breadcrumb(
			'invoice.workflow',
			'retry',
			array(
				'attempt' => $tries,
				'delay'   => $delay,
			)
		);
		self::record_error(
			$this->repository,
			$invoice->order_id,
			$code,
			/* translators: 1: seconds until the retry, 2: last Mat Bao error. */
			sprintf( __( 'Lỗi tạm thời, sẽ thử lại sau %1$d giây. Lỗi: %2$s', 'einvoice-matbao' ), $delay, $reason ),
			InvoiceStatus::PENDING,
			InvoiceStatus::SENDING
		);
		// Not unique: this runs inside the order's own action, which Action Scheduler still counts as
		// running, so a unique retry would never be queued. The claim prevents a double send.
		if ( 0 === as_schedule_single_action( time() + $delay, self::ACTION, array( $invoice->order_id ), self::GROUP ) ) {
			self::record_error( $this->repository, $invoice->order_id, InvoiceErrorCode::QUEUE_FAILED, __( 'Không xếp được lần thử lại vào hàng đợi; tác vụ quét sẽ thử lại.', 'einvoice-matbao' ), InvoiceStatus::PENDING, InvoiceStatus::PENDING );
		}
	}

	/**
	 * Records an invoice data error; the offending order line, when known, rides along to the
	 * needs-attention event.
	 *
	 * @param InvoiceRepository $repository Invoice storage.
	 * @param int               $order_id   Order ID.
	 * @param InvoiceDataError  $error      The data error.
	 * @param string|null       $status     InvoiceStatus to set instead of the one of the code's kind.
	 * @param string|null       $from       Status this run holds the row in, for the status log only.
	 */
	private static function record_data_error( InvoiceRepository $repository, int $order_id, InvoiceDataError $error, ?string $status, ?string $from ): void {
		if ( null === $error->line_failure ) {
			self::record_error( $repository, $order_id, $error->error_code, $error->getMessage(), $status, $from );
			return;
		}

		Monitor::with_failure_detail(
			static fn(): FailureDetail => FailureDetail::for_line( $order_id, $error->error_code, $error->line_failure ),
			static fn() => self::record_error( $repository, $order_id, $error->error_code, $error->getMessage(), $status, $from )
		);
	}

	/**
	 * Records an error on the invoice of an order and fires NEEDS_ATTENTION_ACTION when an admin
	 * has to act. A row left `pending` is still being retried or recovered, so nothing fires.
	 *
	 * @param InvoiceRepository $repository Invoice storage.
	 * @param int               $order_id   Order ID.
	 * @param InvoiceErrorCode  $code       Error code.
	 * @param string            $reason     Vietnamese reason.
	 * @param string|null       $status     InvoiceStatus to set instead of the one of the code's kind.
	 * @param string|null       $from       Status this run holds the row in, for the status log only.
	 */
	private static function record_error( InvoiceRepository $repository, int $order_id, InvoiceErrorCode $code, string $reason, ?string $status = null, ?string $from = null ): void {
		Monitor::metric( 'counter', 'einvoice.invoice.failed', 1, '', array( 'error_code' => $code->value ) );
		$invoice = $repository->find_by_order( $order_id );
		if ( null === $invoice ) {
			return;
		}

		$repository->record_error( $invoice->id, $code, $reason, $status, $from );
		$invoice = $repository->find_by_order( $order_id );
		if ( null !== $invoice && InvoiceStatus::PENDING !== $invoice->status && $code->needs_attention() ) {
			try {
				do_action( 'einvoice_matbao_invoice_needs_attention', $invoice, $code );
			} catch ( \Throwable $listener_error ) {
				// A failing alert listener must not overwrite the recorded error; only the class is logged.
				error_log( 'einvoice-matbao: needs_attention listener failed (' . get_class( $listener_error ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				CaughtFailure::report( $listener_error, self::MONITORING_COMPONENT, 'needs_attention listener failed', $order_id );
			}
		}
	}
}
