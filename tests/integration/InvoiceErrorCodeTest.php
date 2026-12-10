<?php
/**
 * Kind, status and auto-retry decision of every invoice error code.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Matbao\MatbaoError;
use WP_UnitTestCase;

/**
 * Expectations are literal stored values, so a change to the classification shows up here.
 */
final class InvoiceErrorCodeTest extends WP_UnitTestCase {

	/**
	 * Every code with its stored kind, the invoice status it sets and whether a background
	 * retry may resend the draft.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function codes(): array {
		return array(
			'currency_not_vnd'           => array( 'currency_not_vnd', 'data', 'failed', false ),
			'no_lines'                   => array( 'no_lines', 'data', 'failed', false ),
			'line_type_unsupported'      => array( 'line_type_unsupported', 'data', 'failed', false ),
			'line_amount_invalid'        => array( 'line_amount_invalid', 'data', 'failed', false ),
			'amount_not_whole_vnd'       => array( 'amount_not_whole_vnd', 'data', 'failed', false ),
			'line_tax_not_configured'    => array( 'line_tax_not_configured', 'data', 'failed', false ),
			'line_tax_rate_count'        => array( 'line_tax_rate_count', 'data', 'failed', false ),
			'tax_rate_mismatch'          => array( 'tax_rate_mismatch', 'data', 'failed', false ),
			'tax_rate_not_stored'        => array( 'tax_rate_not_stored', 'data', 'failed', false ),
			'tax_rate_unsupported'       => array( 'tax_rate_unsupported', 'data', 'failed', false ),
			'untaxed_line_with_tax'      => array( 'untaxed_line_with_tax', 'data', 'failed', false ),
			'totals_mismatch'            => array( 'totals_mismatch', 'data', 'failed', false ),
			'tax_total_mismatch'         => array( 'tax_total_mismatch', 'data', 'failed', false ),
			'reference_too_long'         => array( 'reference_too_long', 'data', 'failed', false ),
			'buyer_invalid'              => array( 'buyer_invalid', 'data', 'failed', false ),
			'buyer_snapshot_invalid'     => array( 'buyer_snapshot_invalid', 'data', 'failed', false ),
			'buyer_id_unreadable'        => array( 'buyer_id_unreadable', 'data', 'failed', false ),
			'buyer_id_key_missing'       => array( 'buyer_id_key_missing', 'config', 'not_configured', false ),
			'credentials_missing'        => array( 'credentials_missing', 'config', 'not_configured', false ),
			'template_missing'           => array( 'template_missing', 'config', 'not_configured', false ),
			'template_unavailable'       => array( 'template_unavailable', 'config', 'not_configured', false ),
			'template_rejected'          => array( 'template_rejected', 'config', 'not_configured', false ),
			'template_changed'           => array( 'template_changed', 'config', 'not_configured', false ),
			'order_not_completed'        => array( 'order_not_completed', 'order', 'stopped', false ),
			'order_refunded'             => array( 'order_refunded', 'order', 'stopped', false ),
			'order_amounts_changed'      => array( 'order_amounts_changed', 'order', 'stopped', false ),
			'order_buyer_changed'        => array( 'order_buyer_changed', 'order', 'stopped', false ),
			'order_refunded_after_draft' => array( 'order_refunded_after_draft', 'order', 'stopped', false ),
			'order_changed_after_issue'  => array( 'order_changed_after_issue', 'order', 'stopped', false ),
			'draft_update_failed'        => array( 'draft_update_failed', 'matbao', 'failed', false ),
			'matbao_transport'           => array( 'matbao_transport', 'matbao', 'failed', true ),
			'matbao_http_temporary'      => array( 'matbao_http_temporary', 'matbao', 'failed', true ),
			'matbao_response_unreadable' => array( 'matbao_response_unreadable', 'matbao', 'failed', true ),
			'matbao_http'                => array( 'matbao_http', 'matbao', 'failed', false ),
			'matbao_api'                 => array( 'matbao_api', 'matbao', 'failed', false ),
			'matbao_duplicate_reference' => array( 'matbao_duplicate_reference', 'matbao', 'failed', true ),
			'matbao_lookup_mismatch'     => array( 'matbao_lookup_mismatch', 'matbao', 'failed', false ),
			'matbao_sign_failed'         => array( 'matbao_sign_failed', 'matbao', 'failed', false ),
			'matbao_not_eligible'        => array( 'matbao_not_eligible', 'matbao', 'failed', false ),
			'matbao_draft_deleted'       => array( 'matbao_draft_deleted', 'matbao', 'failed', false ),
			'queue_failed'               => array( 'queue_failed', 'system', 'failed', false ),
			'unexpected'                 => array( 'unexpected', 'system', 'failed', false ),
		);
	}

	/**
	 * Failed Mat Bao calls with the code they are recorded as.
	 *
	 * @return array<string, array{0: MatbaoError, 1: string}>
	 */
	public static function matbao_errors(): array {
		return array(
			'request did not complete'           => array( new MatbaoError( MatbaoError::KIND_TRANSPORT, 'Request did not complete (http_request_failed).' ), 'matbao_transport' ),
			'HTTP 500'                           => array( new MatbaoError( MatbaoError::KIND_HTTP, 'HTTP 500', null, 500 ), 'matbao_http_temporary' ),
			'HTTP 503'                           => array( new MatbaoError( MatbaoError::KIND_HTTP, 'HTTP 503', null, 503 ), 'matbao_http_temporary' ),
			'HTTP 408'                           => array( new MatbaoError( MatbaoError::KIND_HTTP, 'HTTP 408', null, 408 ), 'matbao_http_temporary' ),
			'HTTP 429'                           => array( new MatbaoError( MatbaoError::KIND_HTTP, 'HTTP 429', null, 429 ), 'matbao_http_temporary' ),
			'HTTP 400'                           => array( new MatbaoError( MatbaoError::KIND_HTTP, 'HTTP 400', 400, 400 ), 'matbao_http' ),
			'HTTP 401'                           => array( new MatbaoError( MatbaoError::KIND_HTTP, 'Unauthorized', null, 401 ), 'matbao_http' ),
			'HTTP 404'                           => array( new MatbaoError( MatbaoError::KIND_HTTP, 'HTTP 404', null, 404 ), 'matbao_http' ),
			'unreadable body'                    => array( new MatbaoError( MatbaoError::KIND_API, 'Unexpected response.', null, 200 ), 'matbao_response_unreadable' ),
			'create response without an ID'      => array( new MatbaoError( MatbaoError::KIND_API, 'Create-invoice response has no invoice ID.', 200 ), 'matbao_response_unreadable' ),
			'invoice rejected by Mat Bao'        => array( new MatbaoError( MatbaoError::KIND_API, 'Sai thông tin', 400 ), 'matbao_api' ),
			'rejected without an errorCode'      => array( new MatbaoError( MatbaoError::KIND_API, 'Hóa đơn không hợp lệ', null, null, true, true ), 'matbao_api' ),
			'login rejected inside the envelope' => array( new MatbaoError( MatbaoError::KIND_API, 'Sai mật khẩu', 401, 200 ), 'matbao_api' ),
			'template not found (308)'           => array( new MatbaoError( MatbaoError::KIND_API, 'Không tìm thấy mẫu số kí hiệu', 308 ), 'template_rejected' ),
			'template out of numbers (327)'      => array( new MatbaoError( MatbaoError::KIND_API, 'Mẫu hóa đơn đã hết số', 327 ), 'template_rejected' ),
			'template code on an HTTP error'     => array( new MatbaoError( MatbaoError::KIND_HTTP, 'Không tìm thấy mẫu số kí hiệu', 308, 400 ), 'template_rejected' ),
			'duplicate reference (305)'          => array( new MatbaoError( MatbaoError::KIND_API, 'Trùng mã tham chiếu', 305 ), 'matbao_duplicate_reference' ),
		);
	}

	public function test_the_table_lists_every_code(): void {
		$listed = array_column( self::codes(), 0 );
		$cases  = array_map( static fn( InvoiceErrorCode $code ): string => $code->value, InvoiceErrorCode::cases() );

		sort( $listed );
		sort( $cases );
		$this->assertSame( $listed, $cases );
		$this->assertCount( 42, $cases );
	}

	/**
	 * Kind, status and retry decision of one code.
	 *
	 * @dataProvider codes
	 *
	 * @param string $value     Stored code.
	 * @param string $kind      Stored kind.
	 * @param string $status    Invoice status.
	 * @param bool   $retryable Whether a background retry may resend.
	 */
	public function test_code_has_its_kind_status_and_retry_decision( string $value, string $kind, string $status, bool $retryable ): void {
		$code = InvoiceErrorCode::from( $value );

		$this->assertSame( $kind, $code->kind()->value );
		$this->assertSame( $status, $code->kind()->status() );
		$this->assertSame( $retryable, $code->is_auto_retryable() );
		$this->assertNotSame( '', $code->label() );
	}

	/**
	 * Code of one failed Mat Bao call.
	 *
	 * @dataProvider matbao_errors
	 *
	 * @param MatbaoError $error    Failed call.
	 * @param string      $expected Stored code.
	 */
	public function test_matbao_error_maps_to_its_code( MatbaoError $error, string $expected ): void {
		$code = InvoiceErrorCode::from_matbao( $error );

		$this->assertSame( $expected, $code->value );
		if ( 'template_rejected' !== $expected ) {
			$this->assertSame( $error->is_retryable(), $code->is_auto_retryable(), 'MatbaoError and InvoiceErrorCode disagree on retry' );
		}
	}

	public function test_every_code_has_a_hint(): void {
		foreach ( InvoiceErrorCode::cases() as $code ) {
			$this->assertNotSame( '', trim( $code->hint() ), $code->value );
		}
	}

	public function test_matbao_status_hints_verbatim(): void {
		$this->assertSame( 'Hóa đơn bị lỗi ký trên Mắt Bão. Mở hóa đơn trên Mắt Bão, kiểm tra chữ ký số rồi ký lại; trạng thái tự cập nhật ở lần đồng bộ sau.', InvoiceErrorCode::MATBAO_SIGN_FAILED->hint() );
		$this->assertSame( 'Cơ quan thuế không cấp mã/tiếp nhận hóa đơn. Xem ghi chú CQT trong chi tiết hóa đơn và xử lý trên Mắt Bão (điều chỉnh hoặc thay thế).', InvoiceErrorCode::MATBAO_NOT_ELIGIBLE->hint() );
		$this->assertSame( 'Hóa đơn nháp không còn trên Mắt Bão. Kiểm tra trên Mắt Bão; nếu nháp bị xóa nhầm, mở chi tiết hóa đơn, bấm "Kiểm tra trạng thái" rồi xác nhận tạo lại.', InvoiceErrorCode::MATBAO_DRAFT_DELETED->hint() );
		$this->assertSame( 'Lỗi ký trên Mắt Bão', InvoiceErrorCode::MATBAO_SIGN_FAILED->label() );
		$this->assertSame( 'Không đủ điều kiện cấp mã/tiếp nhận', InvoiceErrorCode::MATBAO_NOT_ELIGIBLE->label() );
		$this->assertSame( 'Nháp đã bị xóa trên Mắt Bão', InvoiceErrorCode::MATBAO_DRAFT_DELETED->label() );
	}

	public function test_matbao_status_codes_need_attention_and_are_status_warnings(): void {
		foreach ( array( InvoiceErrorCode::MATBAO_SIGN_FAILED, InvoiceErrorCode::MATBAO_NOT_ELIGIBLE, InvoiceErrorCode::MATBAO_DRAFT_DELETED ) as $code ) {
			$this->assertTrue( $code->needs_attention(), $code->value );
			$this->assertTrue( $code->is_matbao_status_warning(), $code->value );
			$this->assertFalse( $code->is_post_draft_warning(), $code->value );
			$this->assertFalse( $code->is_auto_retryable(), $code->value );
		}
		$this->assertFalse( InvoiceErrorCode::ORDER_AMOUNTS_CHANGED->is_matbao_status_warning() );
		$this->assertFalse( InvoiceErrorCode::MATBAO_API->is_matbao_status_warning() );
	}

	public function test_draft_update_codes_are_post_draft_warnings_that_need_attention(): void {
		foreach ( array( InvoiceErrorCode::ORDER_CHANGED_AFTER_ISSUE, InvoiceErrorCode::DRAFT_UPDATE_FAILED ) as $code ) {
			$this->assertTrue( $code->needs_attention(), $code->value );
			$this->assertTrue( $code->is_post_draft_warning(), $code->value );
			$this->assertFalse( $code->is_matbao_status_warning(), $code->value );
			$this->assertFalse( $code->is_draft_data_warning(), $code->value );
		}
	}

	public function test_draft_update_code_texts_verbatim(): void {
		$this->assertSame( 'Hóa đơn không còn là nháp nên hệ thống không tự cập nhật. Kiểm tra và xử lý tay trên Mắt Bão (điều chỉnh hoặc thay thế).', InvoiceErrorCode::ORDER_CHANGED_AFTER_ISSUE->hint() );
		$this->assertSame( 'Cập nhật nháp thất bại. Bấm "Kiểm tra trạng thái" rồi "Cập nhật nháp", hoặc sửa tay trên Mắt Bão.', InvoiceErrorCode::DRAFT_UPDATE_FAILED->hint() );
		$this->assertSame( 'Đơn hàng đổi sau khi hóa đơn đã phát hành', InvoiceErrorCode::ORDER_CHANGED_AFTER_ISSUE->label() );
		$this->assertSame( 'Cập nhật nháp thất bại', InvoiceErrorCode::DRAFT_UPDATE_FAILED->label() );
	}

	public function test_tax_total_mismatch_hint_verbatim(): void {
		$this->assertSame( 'Tiền thuế trên hóa đơn nháp khác tiền thuế WooCommerce ghi trên đơn; tổng thanh toán đã khớp đơn. Đối chiếu tiền thuế từng dòng của nháp trên Mắt Bão và sửa trên nháp nếu cần trước khi ký.', InvoiceErrorCode::TAX_TOTAL_MISMATCH->hint() );
		$this->assertSame( 'Tiền thuế hóa đơn lệch tiền thuế đơn hàng', InvoiceErrorCode::TAX_TOTAL_MISMATCH->label() );
	}

	public function test_tax_total_mismatch_is_a_draft_data_warning(): void {
		foreach ( InvoiceErrorCode::cases() as $code ) {
			$this->assertSame( InvoiceErrorCode::TAX_TOTAL_MISMATCH === $code, $code->is_draft_data_warning(), $code->value );
		}
		$this->assertTrue( InvoiceErrorCode::TAX_TOTAL_MISMATCH->needs_attention() );
		$this->assertFalse( InvoiceErrorCode::TOTALS_MISMATCH->is_draft_data_warning() );
		$this->assertFalse( InvoiceErrorCode::ORDER_AMOUNTS_CHANGED->is_draft_data_warning() );
	}

	public function test_data_error_hint(): void {
		$hint = InvoiceErrorCode::LINE_TAX_RATE_COUNT->hint();

		$this->assertStringContainsString( 'thuế', $hint );
		$this->assertStringContainsString( 'Gửi lại', $hint );
		$this->assertStringContainsString( 'Tính lại', $hint );
	}

	public function test_tax_hints_match_the_design(): void {
		$this->assertSame( 'Cài thuế cho sản phẩm (cả biến thể), phí hoặc phương thức vận chuyển của dòng bị nêu: trạng thái thuế "Chịu thuế" và lớp thuế có thuế suất. Sau đó bấm "Tính lại" trong đơn rồi bấm "Gửi lại".', InvoiceErrorCode::LINE_TAX_NOT_CONFIGURED->hint() );
		$this->assertSame( 'Lớp thuế của sản phẩm chỉ được có một thuế suất áp dụng cho đơn. Sửa lớp thuế, bấm "Tính lại" trong đơn rồi bấm "Gửi lại".', InvoiceErrorCode::LINE_TAX_RATE_COUNT->hint() );
		$this->assertSame( 'Mở tab "Xuất hóa đơn", bảng "Ánh xạ thuế Mắt Bão": thêm thuế suất của dòng vào đúng nhóm, hoặc sửa thuế suất trong WooCommerce cho khớp nhóm. Bấm "Tính lại" trong đơn nếu đã sửa thuế, rồi bấm "Gửi lại".', InvoiceErrorCode::TAX_RATE_MISMATCH->hint() );
		$this->assertSame( 'Sản phẩm chưa được cài đặt thuế', InvoiceErrorCode::LINE_TAX_NOT_CONFIGURED->label() );
		$this->assertSame( 'Sản phẩm có quá nhiều dòng thuế', InvoiceErrorCode::LINE_TAX_RATE_COUNT->label() );
		$this->assertSame( 'Thuế không khớp với thông tin thuế gửi tới Mắt Bão', InvoiceErrorCode::TAX_RATE_MISMATCH->label() );
		$this->assertSame( 'Thiếu thuế suất đã lưu', InvoiceErrorCode::TAX_RATE_NOT_STORED->label() );
		$this->assertSame( 'Thuế suất không hỗ trợ', InvoiceErrorCode::TAX_RATE_UNSUPPORTED->label() );
		$this->assertSame( 'Dòng không chịu thuế có tiền thuế', InvoiceErrorCode::UNTAXED_LINE_WITH_TAX->label() );
	}

	public function test_legacy_tax_codes_point_to_the_mapping_table(): void {
		$expected = 'Mở tab "Xuất hóa đơn", bảng "Ánh xạ thuế Mắt Bão": kiểm tra thuế suất của dòng nằm đúng nhóm, bấm "Tính lại" trong đơn rồi bấm "Gửi lại".';

		$this->assertSame( $expected, InvoiceErrorCode::TAX_RATE_NOT_STORED->hint() );
		$this->assertSame( $expected, InvoiceErrorCode::TAX_RATE_UNSUPPORTED->hint() );
		$this->assertSame( $expected, InvoiceErrorCode::UNTAXED_LINE_WITH_TAX->hint() );
	}

	public function test_config_error_hint(): void {
		$hint = InvoiceErrorCode::CREDENTIALS_MISSING->hint();

		$this->assertStringContainsString( 'Kết nối Mắt Bão', $hint );
		$this->assertStringContainsString( 'Kiểm tra kết nối', $hint );
	}

	public function test_uncertain_send_hint(): void {
		$hint = InvoiceErrorCode::UNEXPECTED->hint();

		$this->assertStringContainsString( 'Kiểm tra trạng thái', $hint );
		$this->assertStringContainsString( 'Gửi lại', $hint );
		$this->assertLessThan( strpos( $hint, 'Gửi lại' ), strpos( $hint, 'Kiểm tra trạng thái' ) );
	}

	/**
	 * A duplicate reference has its own code and is retried, because the retry first looks the
	 * invoice up by `MTChieu` and adopts the existing draft (DraftInvoiceRetryTest).
	 */
	public function test_duplicate_reference_305_has_its_own_code_and_is_retried_through_the_lookup(): void {
		$error = new MatbaoError( MatbaoError::KIND_API, 'Trùng mã tham chiếu', 305 );
		$code  = InvoiceErrorCode::from_matbao( $error );

		$this->assertSame( 'matbao_duplicate_reference', $code->value );
		$this->assertTrue( $code->is_auto_retryable() );
		$this->assertTrue( $error->is_retryable() );
	}
}
