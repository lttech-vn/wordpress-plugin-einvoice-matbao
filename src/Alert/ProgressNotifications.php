<?php
/**
 * Lark progress messages: a draft was created, an invoice was issued or approved.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Alert;

use LTTech\EinvoiceMatbao\CredentialStore;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRecord;
use LTTech\EinvoiceMatbao\Invoice\MatbaoStatus;
use LTTech\EinvoiceMatbao\Invoice\MatbaoStatusSync;
use LTTech\EinvoiceMatbao\Lark\LarkClient;
use LTTech\EinvoiceMatbao\Lark\LarkError;
use LTTech\EinvoiceMatbao\Monitoring\CaughtFailure;
use LTTech\EinvoiceMatbao\Monitoring\LarkRedaction;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Settings;

/**
 * Only listens to the workflow's public hooks; it never changes an invoice. A hook listener just
 * queues an Action Scheduler action, so the run never waits for Lark. The queued action carries
 * all its state in its args and swallows every failure. Independent of the alert switch.
 */
final class ProgressNotifications {

	public const SEND_ACTION = 'einvoice_matbao_send_progress';

	private const EVENT_DRAFT  = 'draft_created';
	private const EVENT_STATUS = 'matbao_status';

	/**
	 * Hooks the workflow's draft and status hooks and the queued Lark action.
	 */
	public static function register(): void {
		add_action( DraftInvoiceWorkflow::DRAFT_CREATED_HOOK, array( self::class, 'on_draft_created' ), 10, 1 );
		add_action( MatbaoStatusSync::STATUS_CHANGED_HOOK, array( self::class, 'on_status_changed' ), 10, 3 );
		add_action( self::SEND_ACTION, array( self::class, 'send' ), 10, 4 );
	}

	/**
	 * Queues the "draft created" message when its switch is on.
	 *
	 * @param InvoiceRecord $invoice Invoice just stored as `draft_created`.
	 */
	public static function on_draft_created( InvoiceRecord $invoice ): void {
		if ( ( new Settings() )->lark_notify_draft() ) {
			self::enqueue( $invoice->order_id, self::EVENT_DRAFT, '', 0 );
		}
	}

	/**
	 * Queues the "completed" message when the new status is a milestone and its switch is on.
	 *
	 * @param InvoiceRecord $invoice Invoice with the new status.
	 * @param int|null      $from    Previous Mat Bao status code.
	 * @param int           $to      New Mat Bao status code.
	 */
	public static function on_status_changed( InvoiceRecord $invoice, ?int $from, int $to ): void {
		if ( true === MatbaoStatus::tryFrom( $to )?->is_milestone() && ( new Settings() )->lark_notify_issued() ) {
			self::enqueue( $invoice->order_id, self::EVENT_STATUS, (string) $to, 0 );
		}
	}

	/**
	 * Sends one progress message. Never throws and never touches the invoice.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $event    `draft_created` or `matbao_status`.
	 * @param string $value    Status code for `matbao_status`, else empty.
	 * @param int    $attempt  Retries already used.
	 */
	public static function send( int $order_id, string $event, string $value, int $attempt ): void {
		try {
			Monitor::with_order_context( $order_id, static fn() => self::deliver( $order_id, $event, $value, $attempt ) );
		} catch ( \Throwable $failure ) {
			error_log( 'einvoice-matbao: Lark progress message failed (' . get_class( $failure ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Queues the send action; a queue failure is logged and nothing else.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $event    Event.
	 * @param string $value    Event value.
	 * @param int    $attempt  Retries already used.
	 */
	private static function enqueue( int $order_id, string $event, string $value, int $attempt ): void {
		try {
			$queued = 0 !== as_enqueue_async_action( self::SEND_ACTION, array( $order_id, $event, $value, $attempt ), DraftInvoiceWorkflow::GROUP );
		} catch ( \Throwable $failure ) {
			$queued = false;
		}
		if ( ! $queued ) {
			error_log( 'einvoice-matbao: Lark progress message could not be queued.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/**
	 * Body of send(), inside the order's monitoring context.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $event    Event.
	 * @param string $value    Event value.
	 * @param int    $attempt  Retries already used.
	 */
	private static function deliver( int $order_id, string $event, string $value, int $attempt ): void {
		try {
			$webhook = ( new CredentialStore() )->lark();
			$text    = self::switch_on( $event ) && null !== $webhook ? self::message( $order_id, $event, $value ) : null;
			if ( null === $text ) {
				return;
			}

			( new LarkClient( $webhook ) )->send_text( $text );
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof LarkError && $failure->retryable && self::schedule_retry( $order_id, $event, $value, $attempt ) ) {
				return;
			}
			self::report_failure( $failure, $order_id );
		}
	}

	/**
	 * Whether the switch of an event is on right now.
	 *
	 * @param string $event Event.
	 */
	private static function switch_on( string $event ): bool {
		$settings = new Settings();

		return match ( $event ) {
			self::EVENT_DRAFT => $settings->lark_notify_draft(),
			self::EVENT_STATUS => $settings->lark_notify_issued(),
			default => false,
		};
	}

	/**
	 * Lark text: order number, event label, status label and admin link. Nothing else.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $event    Event.
	 * @param string $value    Event value.
	 * @return string|null Null when the event is unknown or not a milestone.
	 */
	private static function message( int $order_id, string $event, string $value ): ?string {
		$order = wc_get_order( $order_id );
		$link  = $order instanceof \WC_Order ? $order->get_edit_order_url() : '';

		if ( self::EVENT_DRAFT === $event ) {
			/* translators: 1: order number, 2: admin link to the order. */
			return sprintf( __( 'Đã tạo hóa đơn nháp – Đơn #%1$d – Chờ ký trên Mắt Bão – %2$s', 'einvoice-matbao' ), $order_id, $link );
		}

		$status = self::EVENT_STATUS === $event ? MatbaoStatus::tryFrom( (int) $value ) : null;
		if ( null === $status || ! $status->is_milestone() ) {
			return null;
		}

		/* translators: 1: order number, 2: Mat Bao status label, 3: admin link to the order. */
		return sprintf( __( 'Hóa đơn đã hoàn tất – Đơn #%1$d – %2$s – %3$s', 'einvoice-matbao' ), $order_id, $status->label(), $link );
	}

	/**
	 * Queues another try after a temporary Lark failure.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $event    Event.
	 * @param string $value    Event value.
	 * @param int    $attempt  Retries already used.
	 * @return bool Whether a retry is queued; false when the retries are used up or queueing failed.
	 */
	private static function schedule_retry( int $order_id, string $event, string $value, int $attempt ): bool {
		if ( $attempt >= count( InvoiceAlerts::LARK_BACKOFF_SECONDS ) ) {
			return false;
		}

		// Not unique: this runs inside the very action being retried, which Action Scheduler
		// still counts as in progress, so a unique action would be refused (returns 0).
		$id = as_schedule_single_action(
			time() + InvoiceAlerts::LARK_BACKOFF_SECONDS[ $attempt ],
			self::SEND_ACTION,
			array( $order_id, $event, $value, $attempt + 1 ),
			DraftInvoiceWorkflow::GROUP
		);

		return 0 !== $id;
	}

	/**
	 * Logs and reports the final failure without the webhook or any personal data.
	 *
	 * @param \Throwable $failure  What failed.
	 * @param int        $order_id Order ID.
	 */
	private static function report_failure( \Throwable $failure, int $order_id ): void {
		error_log( 'einvoice-matbao: Lark progress message failed (' . get_class( $failure ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		Monitor::with_known_values(
			LarkRedaction::values( ... ),
			static fn() => CaughtFailure::report( $failure, 'progress_notifications', 'Lark progress message failed', $order_id )
		);
	}
}
