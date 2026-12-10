## 1. Mã lỗi và công tắc

Blocked by: none

- [x] 1.1 Thêm `ORDER_CHANGED_AFTER_ISSUE` và `DRAFT_UPDATE_FAILED` vào `src/Invoice/InvoiceErrorCode.php` (kind `order` và `matbao`, label, hint tiếng Việt, `needs_attention()` true) và đưa cả hai vào `is_post_draft_warning()` để `InvoiceRecord` coi là cảnh báo giữ `draft_created`; cập nhật `tests/integration/InvoiceErrorCodeTest.php`.
- [x] 1.2 Thêm `Settings::auto_update_draft()` và `save_auto_update_draft()` (khóa `auto_update_draft`, `'1'`/`'0'`, mặc định tắt) trong `src/Settings.php`.
- [x] 1.3 Thêm route `POST /settings/draft-update` trong `src/Admin/SettingsController.php` và thẻ công tắc kèm cảnh báo mất chỉnh sửa tay trong `render_invoicing_panel()` của `src/Admin/SettingsPage.php`; test mới trong `tests/integration/SettingsInvoicingRestTest.php` (mặc định tắt, bật, tắt lại, người không phải admin bị từ chối).

## 2. Payload ghi đè

Blocked by: none

- [x] 2.1 `DraftPayloadBuilder::build()` nhận chế độ trùng `KTraMTChieuTrung` (mặc định 1, ghi đè 2) và không bao giờ gửi `MaTraCuu`; test trong `tests/integration/DraftInvoiceWorkflowTest.php` cho cả hai chế độ.

## 3. Dịch vụ cập nhật nháp

Blocked by: 1, 2

- [x] 3.1 Tạo `src/Invoice/DraftUpdater.php` (điều phối), `DraftUpdateLookup.php` (kiểm đúng một nháp) và `DraftUpdateRecorder.php` (ghi kết quả); thêm `InvoiceRepository::claim_update()`/`release_update()` (khóa atomic) và `record_warning()` (ghi lỗi giữ status, tăng `alert_cycle`). Luồng: điều kiện (`draft_created`, đơn chưa hoàn tiền, credentials), khóa đua atomic bằng `INSERT IGNORE`, lookup theo `MTChieu` và mẫu đã lưu, kiểm tra đúng một nháp, chụp lại snapshot và validate người mua, build payload ghi đè bằng mẫu và `NLap` đã lưu, gọi `create_invoice`.
- [x] 3.2 Ghi nhận kết quả: `updated` (attempt, xóa lỗi, lưu `maSoHDon`, `order_state`, ghi chú đơn không dữ liệu cá nhân, hook `einvoice_matbao_draft_updated`) và các nhánh `order_changed_after_issue`, `draft_update_failed`, kèm hook needs-attention một lần.
- [x] 3.3 Test `tests/integration/DraftUpdaterTest.php` phủ từng scenario của `draft-invoice-update` (still a draft, already issued, ambiguous lookup, not found, header payload, mẫu mặc định đã đổi, người mua và dòng hàng mới, buyer invalid, đơn không dựng được payload, đơn hoàn tiền, ghi đè thành công, lần ghi đè thứ hai, Mắt Bão từ chối, transport, đua đồng thời, không tính retry).

## 4. Tự động cập nhật khi đơn đổi

Blocked by: 1, 3

- [x] 4.1 `OrderChangeWatcher::warn()` và `check_after_draft()` xếp tác vụ Action Scheduler `einvoice_matbao_update_draft` (duy nhất cho mỗi đơn, nhóm `einvoice-matbao`) khi công tắc bật và khác biệt không gồm hoàn tiền; giữ cảnh báo và ghi chú cũ khi công tắc tắt, khi hoàn tiền hoặc khi không xếp được tác vụ.
- [x] 4.2 Đăng ký handler của tác vụ trong `DraftInvoiceWorkflow::register()` (hoặc nơi đăng ký action tương đương) gọi `DraftUpdater`; cập nhật `tests/integration/PostDraftOrderChangeTest.php` cho các scenario đã sửa của `order-change-handling` (công tắc tắt/bật, nhiều lần lưu, hoàn tiền, xếp tác vụ lỗi, sửa người mua lúc đang tạo, lần tự cập nhật thất bại không bị xếp lại khi đơn lưu lại mà không đổi).

## 5. Nút cập nhật trong chi tiết hóa đơn

Blocked by: 3

- [ ] 5.1 Thêm route `POST /invoices/{id}/update-draft` trong `src/Admin/InvoiceController.php` (cần `confirm=1`, 409 khi không phải `draft_created` hoặc đơn đã hoàn tiền, 409 khi thua đua, lỗi rõ ràng khi không còn là nháp).
- [ ] 5.2 `InvoicePage::render_detail()` hiện nút "Cập nhật nháp" kèm `hx-confirm` nêu ghi đè và mất chỉnh sửa tay, ẩn khi Mắt Bão đã ghi nhận trạng thái khác Nháp hoặc đơn đã hoàn tiền; thêm nhãn outcome `updated` và `update_failed` trong `outcome_label()`.
- [ ] 5.3 Test trong `tests/integration/InvoiceAdminActionsRestTest.php` và test render chi tiết cho từng scenario của `admin-invoice-management` đã thêm.

## 6. Tài liệu và e2e

Blocked by: 4, 5

- [ ] 6.1 Cập nhật `docs/phat-trien.md`, `docs/discovery.md` (dòng 21 và 73) và README theo hành vi mới, bằng tiếng Việt.
- [ ] 6.2 Thêm kịch bản e2e vào `tests/e2e/army/order-changes.army.ts` (bật công tắc, đổi người mua, nháp được cập nhật và có ghi chú; công tắc tắt thì chỉ cảnh báo; nút thủ công).
