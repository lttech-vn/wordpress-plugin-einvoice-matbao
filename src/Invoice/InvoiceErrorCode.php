<?php
/**
 * Stable codes of invoice errors.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

use LTTech\EinvoiceMatbao\Matbao\MatbaoError;

/**
 * Why a draft was not created. Stored in the `error_code` column next to the free-text
 * `status_reason`, so filters, alerts (#7) and retries (#6) never parse messages. Values are
 * stable; add new cases instead of renaming.
 */
enum InvoiceErrorCode: string {

	case CURRENCY_NOT_VND        = 'currency_not_vnd';
	case NO_LINES                = 'no_lines';
	case LINE_TYPE_UNSUPPORTED   = 'line_type_unsupported';
	case LINE_AMOUNT_INVALID     = 'line_amount_invalid';
	case AMOUNT_NOT_WHOLE_VND    = 'amount_not_whole_vnd';
	case LINE_TAX_NOT_CONFIGURED = 'line_tax_not_configured';
	case LINE_TAX_RATE_COUNT     = 'line_tax_rate_count';
	case TAX_RATE_MISMATCH       = 'tax_rate_mismatch';
	case TAX_RATE_NOT_STORED     = 'tax_rate_not_stored';
	case TAX_RATE_UNSUPPORTED    = 'tax_rate_unsupported';
	case UNTAXED_LINE_WITH_TAX   = 'untaxed_line_with_tax';
	case TOTALS_MISMATCH         = 'totals_mismatch';

	/** The draft's tax total differs from the tax WooCommerce recorded on the order; payment total matches. Warning only. */
	case TAX_TOTAL_MISMATCH = 'tax_total_mismatch';

	case REFERENCE_TOO_LONG = 'reference_too_long';

	/** The buyer of a completed order no longer passes BuyerRules (billing edited after checkout). */
	case BUYER_INVALID = 'buyer_invalid';

	/** The buyer snapshot is missing or unusable when the draft is sent. */
	case BUYER_SNAPSHOT_INVALID = 'buyer_snapshot_invalid';

	/** The stored citizen ID cannot be decrypted (corrupted, or another key). */
	case BUYER_ID_UNREADABLE = 'buyer_id_unreadable';

	/** The snapshot holds a citizen ID but no encryption key is configured when sending. */
	case BUYER_ID_KEY_MISSING = 'buyer_id_key_missing';

	case CREDENTIALS_MISSING  = 'credentials_missing';
	case TEMPLATE_MISSING     = 'template_missing';
	case TEMPLATE_UNAVAILABLE = 'template_unavailable';
	case TEMPLATE_REJECTED    = 'template_rejected';

	/**
	 * The default template changed after a create call that may have reached Mat Bao under the
	 * template stored on the row, and the lookup there found nothing. Never resent under the new one.
	 */
	case TEMPLATE_CHANGED = 'template_changed';

	case ORDER_NOT_COMPLETED = 'order_not_completed';
	case ORDER_REFUNDED      = 'order_refunded';

	/** Lines, totals, tax or fees of the order changed after the draft was created (#14). Warning only. */
	case ORDER_AMOUNTS_CHANGED = 'order_amounts_changed';

	/** The buyer of the order changed after the draft was created (or after a create that may have reached Mat Bao). Warning only. */
	case ORDER_BUYER_CHANGED = 'order_buyer_changed';

	/** The order was refunded after the draft was created. Warning only. */
	case ORDER_REFUNDED_AFTER_DRAFT = 'order_refunded_after_draft';

	/**
	 * The order changed after its invoice stopped being a draft (issued or in another state), so the
	 * draft cannot be overwritten. Warning only; the admin fixes it on Mat Bao.
	 */
	case ORDER_CHANGED_AFTER_ISSUE = 'order_changed_after_issue';

	/**
	 * Overwriting the draft after an order change failed (rejected, not found, invalid data).
	 * Warning only; the draft stays as it was sent.
	 */
	case DRAFT_UPDATE_FAILED = 'draft_update_failed';

	/** The request did not complete (DNS, TLS, timeout); create-invoice may or may not have run. */
	case MATBAO_TRANSPORT = 'matbao_transport';

	/** HTTP 5xx, 408 or 429. */
	case MATBAO_HTTP_TEMPORARY = 'matbao_http_temporary';

	/** HTTP 2xx whose body could not be understood (no Mat Bao rejection code). */
	case MATBAO_RESPONSE_UNREADABLE = 'matbao_response_unreadable';

	/** Any other HTTP error status (4xx). */
	case MATBAO_HTTP = 'matbao_http';

	/** Mat Bao answered `success` false with an `errorCode` (rejected invoice, login). */
	case MATBAO_API = 'matbao_api';

	/**
	 * Mat Bao already has an invoice with this `MTChieu` (error 305). Retried only through a lookup
	 * by `MTChieu`, which adopts the existing draft; the reference is never changed.
	 */
	case MATBAO_DUPLICATE_REFERENCE = 'matbao_duplicate_reference';

	/**
	 * The lookup by `MTChieu` returned something that may not be this order's draft (several
	 * invoices, another reference, not a draft, another total). Not adopted and not retried.
	 */
	case MATBAO_LOOKUP_MISMATCH = 'matbao_lookup_mismatch';

	/** The status sync found the invoice with a sign error on Mat Bao. Warning only. */
	case MATBAO_SIGN_FAILED = 'matbao_sign_failed';

	/** The tax authority did not issue a code or receive the invoice. Warning only. */
	case MATBAO_NOT_ELIGIBLE = 'matbao_not_eligible';

	/** Mat Bao confirmed the draft no longer exists. Warning only. */
	case MATBAO_DRAFT_DELETED = 'matbao_draft_deleted';

	/**
	 * Action Scheduler did not queue the action; nothing was sent. The row stays `pending` and the
	 * recovery sweep queues it again; when the sweep fails too, it is final and an admin may resend safely.
	 */
	case QUEUE_FAILED = 'queue_failed';

	/**
	 * An exception the workflow did not expect (database, bug). Whether create-invoice ran is
	 * unknown, so it is never auto-retried: an admin checks Mat Bao first.
	 */
	case UNEXPECTED = 'unexpected';

	/** Mat Bao `errorCode` values meaning the template (`KHMSHDon`/`KHHDon`) cannot be used. */
	private const MATBAO_TEMPLATE_CODES = array(
		308, // Không tìm thấy mẫu số kí hiệu.
		327, // Mẫu hóa đơn đã hết số.
	);

	/**
	 * Code of a failed Mat Bao call.
	 *
	 * @param MatbaoError $error Error.
	 */
	public static function from_matbao( MatbaoError $error ): self {
		if ( in_array( $error->api_code, self::MATBAO_TEMPLATE_CODES, true ) ) {
			return self::TEMPLATE_REJECTED;
		}

		if ( MatbaoError::KIND_TRANSPORT === $error->kind ) {
			return self::MATBAO_TRANSPORT;
		}
		if ( MatbaoError::KIND_HTTP === $error->kind ) {
			return $error->is_temporary_http_status() ? self::MATBAO_HTTP_TEMPORARY : self::MATBAO_HTTP;
		}

		if ( $error->is_duplicate_reference() ) {
			return self::MATBAO_DUPLICATE_REFERENCE;
		}

		return $error->is_unreadable_response() ? self::MATBAO_RESPONSE_UNREADABLE : self::MATBAO_API;
	}

	/**
	 * Whether the background retry may run again: only Mat Bao failures that look temporary
	 * (MatbaoError::is_retryable()). A create-invoice call that failed this way may still have
	 * created the draft, so the retry MUST look the invoice up by `MTChieu` before creating again.
	 * Rejections by Mat Bao, template codes and every data, config, order and system error need
	 * an admin first.
	 */
	public function is_auto_retryable(): bool {
		return match ( $this ) {
			self::MATBAO_TRANSPORT,
			self::MATBAO_HTTP_TEMPORARY,
			self::MATBAO_RESPONSE_UNREADABLE,
			self::MATBAO_DUPLICATE_REFERENCE => true,
			default                          => false,
		};
	}

	/**
	 * Kind of the error.
	 */
	public function kind(): InvoiceErrorKind {
		return match ( $this ) {
			self::CURRENCY_NOT_VND,
			self::NO_LINES,
			self::LINE_TYPE_UNSUPPORTED,
			self::LINE_AMOUNT_INVALID,
			self::AMOUNT_NOT_WHOLE_VND,
			self::LINE_TAX_NOT_CONFIGURED,
			self::LINE_TAX_RATE_COUNT,
			self::TAX_RATE_MISMATCH,
			self::TAX_RATE_NOT_STORED,
			self::TAX_RATE_UNSUPPORTED,
			self::UNTAXED_LINE_WITH_TAX,
			self::TOTALS_MISMATCH,
			self::TAX_TOTAL_MISMATCH,
			self::REFERENCE_TOO_LONG,
			self::BUYER_INVALID,
			self::BUYER_SNAPSHOT_INVALID,
			self::BUYER_ID_UNREADABLE   => InvoiceErrorKind::DATA,
			self::BUYER_ID_KEY_MISSING,
			self::CREDENTIALS_MISSING,
			self::TEMPLATE_MISSING,
			self::TEMPLATE_UNAVAILABLE,
			self::TEMPLATE_REJECTED,
			self::TEMPLATE_CHANGED      => InvoiceErrorKind::CONFIG,
			self::ORDER_NOT_COMPLETED,
			self::ORDER_REFUNDED,
			self::ORDER_AMOUNTS_CHANGED,
			self::ORDER_BUYER_CHANGED,
			self::ORDER_REFUNDED_AFTER_DRAFT,
			self::ORDER_CHANGED_AFTER_ISSUE => InvoiceErrorKind::ORDER,
			self::MATBAO_TRANSPORT,
			self::MATBAO_HTTP_TEMPORARY,
			self::MATBAO_RESPONSE_UNREADABLE,
			self::MATBAO_HTTP,
			self::MATBAO_API,
			self::MATBAO_DUPLICATE_REFERENCE,
			self::MATBAO_LOOKUP_MISMATCH,
			self::MATBAO_SIGN_FAILED,
			self::MATBAO_NOT_ELIGIBLE,
			self::MATBAO_DRAFT_DELETED,
			self::DRAFT_UPDATE_FAILED        => InvoiceErrorKind::MATBAO,
			self::QUEUE_FAILED,
			self::UNEXPECTED            => InvoiceErrorKind::SYSTEM,
		};
	}

	/**
	 * Whether the code only warns about an order that changed after the draft exists: the row keeps
	 * its `draft_created` status and the draft is never updated, cancelled or recreated.
	 */
	public function is_post_draft_warning(): bool {
		return in_array( $this, array( self::ORDER_AMOUNTS_CHANGED, self::ORDER_BUYER_CHANGED, self::ORDER_REFUNDED_AFTER_DRAFT, self::ORDER_CHANGED_AFTER_ISSUE, self::DRAFT_UPDATE_FAILED ), true );
	}

	/**
	 * Whether the code warns about the data of a draft that was created: the row keeps its
	 * `draft_created` status and the draft is left as sent.
	 */
	public function is_draft_data_warning(): bool {
		return self::TAX_TOTAL_MISMATCH === $this;
	}

	/**
	 * Whether the code reports an abnormal Mat Bao status found by the status sync (see MatbaoStatus::alert_code()).
	 * Only the sync sets and clears these codes.
	 */
	public function is_matbao_status_warning(): bool {
		return in_array( $this, array( self::MATBAO_SIGN_FAILED, self::MATBAO_NOT_ELIGIBLE, self::MATBAO_DRAFT_DELETED ), true );
	}

	/**
	 * Whether an admin has to act. An order the shop cancelled or moved back on purpose needs no
	 * invoice and no alert. A partial refund keeps the order `completed`, so it is ORDER_REFUNDED
	 * and alerts: someone decides what to invoice. A full refund moves the order to `refunded`, so
	 * it is ORDER_NOT_COMPLETED and does not alert.
	 */
	public function needs_attention(): bool {
		return self::ORDER_NOT_COMPLETED !== $this;
	}

	/**
	 * Short Vietnamese label; the stored `status_reason` carries the details.
	 */
	public function label(): string {
		return match ( $this ) {
			self::CURRENCY_NOT_VND      => __( 'Tiền tệ không phải VND', 'einvoice-matbao' ),
			self::NO_LINES              => __( 'Không có dòng hàng hóa', 'einvoice-matbao' ),
			self::LINE_TYPE_UNSUPPORTED => __( 'Loại dòng không hỗ trợ', 'einvoice-matbao' ),
			self::LINE_AMOUNT_INVALID   => __( 'Số tiền hoặc số lượng không hợp lệ', 'einvoice-matbao' ),
			self::AMOUNT_NOT_WHOLE_VND  => __( 'Số tiền không nguyên đồng', 'einvoice-matbao' ),
			self::LINE_TAX_NOT_CONFIGURED => __( 'Sản phẩm chưa được cài đặt thuế', 'einvoice-matbao' ),
			self::LINE_TAX_RATE_COUNT   => __( 'Sản phẩm có quá nhiều dòng thuế', 'einvoice-matbao' ),
			self::TAX_RATE_MISMATCH     => __( 'Thuế không khớp với thông tin thuế gửi tới Mắt Bão', 'einvoice-matbao' ),
			self::TAX_RATE_NOT_STORED   => __( 'Thiếu thuế suất đã lưu', 'einvoice-matbao' ),
			self::TAX_RATE_UNSUPPORTED  => __( 'Thuế suất không hỗ trợ', 'einvoice-matbao' ),
			self::UNTAXED_LINE_WITH_TAX => __( 'Dòng không chịu thuế có tiền thuế', 'einvoice-matbao' ),
			self::TOTALS_MISMATCH       => __( 'Tổng tiền lệch tổng đơn hàng', 'einvoice-matbao' ),
			self::TAX_TOTAL_MISMATCH    => __( 'Tiền thuế hóa đơn lệch tiền thuế đơn hàng', 'einvoice-matbao' ),
			self::REFERENCE_TOO_LONG    => __( 'Mã tham chiếu quá dài', 'einvoice-matbao' ),
			self::BUYER_INVALID         => __( 'Thông tin người mua không hợp lệ', 'einvoice-matbao' ),
			self::BUYER_SNAPSHOT_INVALID => __( 'Thiếu thông tin người mua đã chụp', 'einvoice-matbao' ),
			self::BUYER_ID_UNREADABLE   => __( 'Không giải mã được CCCD', 'einvoice-matbao' ),
			self::BUYER_ID_KEY_MISSING  => __( 'Thiếu khóa mã hóa để đọc CCCD', 'einvoice-matbao' ),
			self::CREDENTIALS_MISSING   => __( 'Chưa cấu hình kết nối Mắt Bão', 'einvoice-matbao' ),
			self::TEMPLATE_MISSING      => __( 'Chưa chọn mẫu hóa đơn', 'einvoice-matbao' ),
			self::TEMPLATE_UNAVAILABLE  => __( 'Mẫu hóa đơn hết hiệu lực', 'einvoice-matbao' ),
			self::TEMPLATE_REJECTED     => __( 'Mắt Bão từ chối mẫu hóa đơn', 'einvoice-matbao' ),
			self::TEMPLATE_CHANGED      => __( 'Mẫu hóa đơn đã đổi giữa các lần gửi', 'einvoice-matbao' ),
			self::ORDER_NOT_COMPLETED   => __( 'Đơn hàng không còn hoàn thành', 'einvoice-matbao' ),
			self::ORDER_REFUNDED        => __( 'Đơn hàng đã hoàn tiền', 'einvoice-matbao' ),
			self::ORDER_AMOUNTS_CHANGED => __( 'Số tiền đơn hàng đổi sau khi có nháp', 'einvoice-matbao' ),
			self::ORDER_BUYER_CHANGED   => __( 'Người mua đổi sau khi có nháp', 'einvoice-matbao' ),
			self::ORDER_REFUNDED_AFTER_DRAFT => __( 'Đơn hàng hoàn tiền sau khi có nháp', 'einvoice-matbao' ),
			self::ORDER_CHANGED_AFTER_ISSUE => __( 'Đơn hàng đổi sau khi hóa đơn đã phát hành', 'einvoice-matbao' ),
			self::DRAFT_UPDATE_FAILED   => __( 'Cập nhật nháp thất bại', 'einvoice-matbao' ),
			self::MATBAO_TRANSPORT      => __( 'Không kết nối được Mắt Bão', 'einvoice-matbao' ),
			self::MATBAO_HTTP_TEMPORARY => __( 'Mắt Bão tạm thời lỗi', 'einvoice-matbao' ),
			self::MATBAO_RESPONSE_UNREADABLE => __( 'Không đọc được phản hồi Mắt Bão', 'einvoice-matbao' ),
			self::MATBAO_HTTP           => __( 'Mắt Bão trả lỗi HTTP', 'einvoice-matbao' ),
			self::MATBAO_API            => __( 'Mắt Bão từ chối hóa đơn', 'einvoice-matbao' ),
			self::MATBAO_DUPLICATE_REFERENCE => __( 'Trùng mã tham chiếu tại Mắt Bão', 'einvoice-matbao' ),
			self::MATBAO_LOOKUP_MISMATCH     => __( 'Hóa đơn tìm thấy không khớp đơn hàng', 'einvoice-matbao' ),
			self::MATBAO_SIGN_FAILED    => __( 'Lỗi ký trên Mắt Bão', 'einvoice-matbao' ),
			self::MATBAO_NOT_ELIGIBLE   => __( 'Không đủ điều kiện cấp mã/tiếp nhận', 'einvoice-matbao' ),
			self::MATBAO_DRAFT_DELETED  => __( 'Nháp đã bị xóa trên Mắt Bão', 'einvoice-matbao' ),
			self::QUEUE_FAILED          => __( 'Không xếp được hàng đợi', 'einvoice-matbao' ),
			self::UNEXPECTED            => __( 'Lỗi không xác định', 'einvoice-matbao' ),
		};
	}

	/**
	 * Resolution hint: what the admin does next, naming the screens and buttons as they appear in the UI.
	 */
	public function hint(): string {
		return match ( $this ) {
			self::CURRENCY_NOT_VND => __( 'Plugin chỉ xuất hóa đơn VND. Xuất tay trên Mắt Bão, hoặc đổi đơn sang VND rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::NO_LINES => __( 'Đơn không có dòng hàng. Thêm sản phẩm vào đơn rồi bấm "Gửi lại", hoặc bỏ qua nếu không cần hóa đơn.', 'einvoice-matbao' ),
			self::LINE_TYPE_UNSUPPORTED => __( 'Đơn có loại dòng plugin không hỗ trợ. Xóa hoặc đổi dòng đó trong đơn rồi bấm "Gửi lại", hoặc xuất tay trên Mắt Bão.', 'einvoice-matbao' ),
			self::LINE_AMOUNT_INVALID => __( 'Sửa số tiền âm hoặc số lượng của dòng bị nêu trong đơn rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::AMOUNT_NOT_WHOLE_VND => __( 'Sửa giá hoặc thuế của dòng bị nêu thành số nguyên đồng rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::LINE_TAX_NOT_CONFIGURED => __( 'Cài thuế cho sản phẩm (cả biến thể), phí hoặc phương thức vận chuyển của dòng bị nêu: trạng thái thuế "Chịu thuế" và lớp thuế có thuế suất. Sau đó bấm "Tính lại" trong đơn rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::LINE_TAX_RATE_COUNT => __( 'Lớp thuế của sản phẩm chỉ được có một thuế suất áp dụng cho đơn. Sửa lớp thuế, bấm "Tính lại" trong đơn rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TAX_RATE_MISMATCH => __( 'Mở tab "Xuất hóa đơn", bảng "Ánh xạ thuế Mắt Bão": thêm thuế suất của dòng vào đúng nhóm, hoặc sửa thuế suất trong WooCommerce cho khớp nhóm. Bấm "Tính lại" trong đơn nếu đã sửa thuế, rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TAX_RATE_NOT_STORED => __( 'Mở tab "Xuất hóa đơn", bảng "Ánh xạ thuế Mắt Bão": kiểm tra thuế suất của dòng nằm đúng nhóm, bấm "Tính lại" trong đơn rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TAX_RATE_UNSUPPORTED => __( 'Mở tab "Xuất hóa đơn", bảng "Ánh xạ thuế Mắt Bão": kiểm tra thuế suất của dòng nằm đúng nhóm, bấm "Tính lại" trong đơn rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::UNTAXED_LINE_WITH_TAX => __( 'Mở tab "Xuất hóa đơn", bảng "Ánh xạ thuế Mắt Bão": kiểm tra thuế suất của dòng nằm đúng nhóm, bấm "Tính lại" trong đơn rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TOTALS_MISMATCH => __( 'Tính lại tổng đơn (nút "Tính lại") để tổng các dòng khớp tổng đơn rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TAX_TOTAL_MISMATCH => __( 'Tiền thuế trên hóa đơn nháp khác tiền thuế WooCommerce ghi trên đơn; tổng thanh toán đã khớp đơn. Đối chiếu tiền thuế từng dòng của nháp trên Mắt Bão và sửa trên nháp nếu cần trước khi ký.', 'einvoice-matbao' ),
			self::REFERENCE_TOO_LONG => __( 'Mã tham chiếu của đơn này đã cố định nên không thể gửi lại. Xuất tay trên Mắt Bão. Rút ngắn tiền tố ở tab "Xuất hóa đơn" để các đơn sau không bị lỗi này.', 'einvoice-matbao' ),
			self::BUYER_INVALID => __( 'Sửa thông tin thanh toán của đơn theo các trường bị nêu rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::BUYER_SNAPSHOT_INVALID => __( 'Kiểm tra thông tin thanh toán của đơn rồi bấm "Gửi lại" để chụp lại thông tin người mua.', 'einvoice-matbao' ),
			self::BUYER_ID_UNREADABLE => __( 'Khóa mã hóa đã đổi hoặc dữ liệu CCCD hỏng. Khôi phục khóa `EINVOICE_MATBAO_ENCRYPTION_KEY` cũ, hoặc xuất tay trên Mắt Bão.', 'einvoice-matbao' ),
			self::BUYER_ID_KEY_MISSING => __( 'Khai báo `EINVOICE_MATBAO_ENCRYPTION_KEY` trong wp-config.php rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::CREDENTIALS_MISSING => __( 'Nhập tài khoản ở tab "Kết nối Mắt Bão", bấm "Kiểm tra kết nối" rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TEMPLATE_MISSING => __( 'Chọn mẫu hóa đơn mặc định ở tab "Kết nối Mắt Bão" rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TEMPLATE_UNAVAILABLE => __( 'Mẫu hóa đơn hết hiệu lực hoặc hết số. Chọn lại mẫu mặc định ở tab "Kết nối Mắt Bão" rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TEMPLATE_REJECTED => __( 'Mắt Bão từ chối mẫu. Chọn lại mẫu mặc định ở tab "Kết nối Mắt Bão" rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::TEMPLATE_CHANGED => __( 'Kiểm tra trên Mắt Bão xem đã có hóa đơn với mẫu cũ chưa. Nếu chưa, dùng "Gửi lại" kèm xác nhận ở chi tiết hóa đơn.', 'einvoice-matbao' ),
			self::ORDER_NOT_COMPLETED => __( 'Đơn không còn hoàn thành. Chuyển đơn về "Hoàn thành" nếu vẫn cần xuất hóa đơn.', 'einvoice-matbao' ),
			self::ORDER_REFUNDED => __( 'Đơn đã hoàn tiền nên không xuất hóa đơn. Xử lý tay nếu vẫn cần.', 'einvoice-matbao' ),
			self::ORDER_AMOUNTS_CHANGED => __( 'Số tiền đơn đổi sau khi có nháp. Sửa hoặc hủy nháp trực tiếp trên Mắt Bão cho khớp đơn.', 'einvoice-matbao' ),
			self::ORDER_BUYER_CHANGED => __( 'Người mua đổi sau khi có nháp. Sửa thông tin người mua trên nháp trực tiếp trên Mắt Bão.', 'einvoice-matbao' ),
			self::ORDER_REFUNDED_AFTER_DRAFT => __( 'Đơn hoàn tiền sau khi có nháp. Hủy hoặc điều chỉnh nháp trực tiếp trên Mắt Bão.', 'einvoice-matbao' ),
			self::ORDER_CHANGED_AFTER_ISSUE => __( 'Hóa đơn không còn là nháp nên hệ thống không tự cập nhật. Kiểm tra và xử lý tay trên Mắt Bão (điều chỉnh hoặc thay thế).', 'einvoice-matbao' ),
			self::DRAFT_UPDATE_FAILED => __( 'Cập nhật nháp thất bại. Bấm "Kiểm tra trạng thái" rồi "Cập nhật nháp", hoặc sửa tay trên Mắt Bão.', 'einvoice-matbao' ),
			self::MATBAO_TRANSPORT => __( 'Không kết nối được Mắt Bão. Bấm "Kiểm tra kết nối" ở tab "Kết nối Mắt Bão", sau đó "Kiểm tra trạng thái" rồi "Gửi lại".', 'einvoice-matbao' ),
			self::MATBAO_HTTP_TEMPORARY => __( 'Mắt Bão đang lỗi tạm thời. Chờ vài phút, bấm "Kiểm tra trạng thái" rồi "Gửi lại".', 'einvoice-matbao' ),
			self::MATBAO_RESPONSE_UNREADABLE => __( 'Không đọc được phản hồi Mắt Bão. Bấm "Kiểm tra trạng thái" trước khi bấm "Gửi lại" để tránh tạo trùng.', 'einvoice-matbao' ),
			self::MATBAO_HTTP => __( 'Mắt Bão trả lỗi HTTP. Bấm "Kiểm tra kết nối" ở tab "Kết nối Mắt Bão" rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::MATBAO_API => __( 'Đọc lý do Mắt Bão trả về, sửa dữ liệu hoặc cấu hình tương ứng rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::MATBAO_DUPLICATE_REFERENCE => __( 'Mắt Bão đã có hóa đơn cùng mã tham chiếu. Bấm "Kiểm tra trạng thái" để đối chiếu, rồi "Gửi lại": hệ thống tra cứu và nhận nháp đã có, không tạo trùng.', 'einvoice-matbao' ),
			self::MATBAO_LOOKUP_MISMATCH => __( 'Hóa đơn tìm thấy trên Mắt Bão không khớp đơn. Đối chiếu trực tiếp trên Mắt Bão theo mã tham chiếu, rồi xử lý tay.', 'einvoice-matbao' ),
			self::MATBAO_SIGN_FAILED => __( 'Hóa đơn bị lỗi ký trên Mắt Bão. Mở hóa đơn trên Mắt Bão, kiểm tra chữ ký số rồi ký lại; trạng thái tự cập nhật ở lần đồng bộ sau.', 'einvoice-matbao' ),
			self::MATBAO_NOT_ELIGIBLE => __( 'Cơ quan thuế không cấp mã/tiếp nhận hóa đơn. Xem ghi chú CQT trong chi tiết hóa đơn và xử lý trên Mắt Bão (điều chỉnh hoặc thay thế).', 'einvoice-matbao' ),
			self::MATBAO_DRAFT_DELETED => __( 'Hóa đơn nháp không còn trên Mắt Bão. Kiểm tra trên Mắt Bão; nếu nháp bị xóa nhầm, mở chi tiết hóa đơn, bấm "Kiểm tra trạng thái" rồi xác nhận tạo lại.', 'einvoice-matbao' ),
			self::QUEUE_FAILED => __( 'Không xếp được tác vụ nền. Kiểm tra Action Scheduler (Công cụ > Tác vụ đã lên lịch) rồi bấm "Gửi lại".', 'einvoice-matbao' ),
			self::UNEXPECTED => __( 'Lỗi không xác định. Bấm "Kiểm tra trạng thái" trên Mắt Bão trước khi bấm "Gửi lại", và xem event trên máy chủ giám sát nếu đã bật.', 'einvoice-matbao' ),
		};
	}
}
