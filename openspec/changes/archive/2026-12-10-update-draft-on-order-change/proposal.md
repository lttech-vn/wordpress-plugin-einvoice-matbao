## Why

Khi đơn đổi sau lúc đã có hóa đơn nháp (người mua, MST, dòng hàng, tiền), plugin chỉ cảnh báo và kế toán phải sửa tay từng nháp trên Mắt Bão (ví dụ alert `order_buyer_changed` của đơn #936044). Spike trên demo (`docs/research/demo-overwrite-draft.md`) chứng minh gửi lại `create-invoice` với `KTraMTChieuTrung=2` ghi đè nháp tại chỗ, nên plugin có thể đồng bộ nháp từ đơn một cách an toàn, miễn là hóa đơn vẫn còn là nháp.

## What Changes

**Đồng bộ nháp từ đơn hàng**
- From: đơn đổi sau nháp → chỉ cảnh báo, không bao giờ cập nhật nháp.
- To: có thể cập nhật (ghi đè) nháp từ đơn hiện tại, bằng nút thủ công hoặc tự động khi công tắc bật.
- Reason: bớt việc sửa tay; vẫn giữ mặc định an toàn vì ghi đè làm mất chỉnh sửa tay trên Mắt Bão.
- Impact: non-breaking; công tắc mặc định tắt nên hành vi cũ giữ nguyên cho tới khi admin bật.

**Chi tiết**
- Công tắc "Tự động cập nhật nháp khi đơn đổi" trong cài đặt hóa đơn, mặc định tắt.
- Nút "Cập nhật nháp" trong chi tiết hóa đơn (có xác nhận), dùng được cả khi công tắc tắt.
- Chỉ áp dụng khi Mắt Bão xác nhận hóa đơn còn là nháp; nếu không thì không gọi create, ghi lỗi mới `order_changed_after_issue` và báo cần xử lý tay.
- Thông báo rõ ràng khi ghi đè: ghi chú đơn không chứa dữ liệu cá nhân, dòng `updated` trong lịch sử gửi, hook `einvoice_matbao_draft_updated`.
- Hoàn tiền sau nháp vẫn chỉ cảnh báo; thêm mã lỗi `draft_update_failed` khi lần cập nhật thất bại hoặc người mua không còn hợp lệ (nháp giữ nguyên `draft_created`).
- Requirement "Post-draft order change only warns" giữ tên nhưng đổi nội dung; ba requirement liên quan ("Warning code priority", "Warning notifies once per change without personal data", "Changes during creation are warned after the draft exists") chỉ được giới hạn phạm vi cho nhánh cảnh báo. Các requirement khác giữ nguyên.

## Capabilities

### New Capabilities
- `draft-invoice-update`: dịch vụ cập nhật (ghi đè) hóa đơn nháp từ đơn hiện tại: điều kiện, kiểm tra còn là nháp, payload `KTraMTChieuTrung=2`, kết quả, thông báo và lịch sử.

### Modified Capabilities
- `order-change-handling`: đơn đổi sau nháp chỉ còn cảnh báo khi công tắc tắt hoặc là hoàn tiền; công tắc bật thì xếp tác vụ cập nhật nền.
- `admin-invoice-management`: thêm nút "Cập nhật nháp" có xác nhận trong chi tiết hóa đơn và nhãn lịch sử `updated`.
- `admin-settings`: thêm công tắc tự động cập nhật nháp.
- `failure-alerts`: thêm hướng dẫn xử lý cho `order_changed_after_issue` và `draft_update_failed`.

## Impact

- Code: `src/Invoice/` (dịch vụ mới `DraftUpdater`, `InvoiceErrorCode`, `OrderChangeWatcher`, `DraftPayloadBuilder`, `InvoiceRecord`), `src/Settings.php`, `src/Admin/` (`InvoiceController`, `InvoicePage`, `SettingsController`, `SettingsPage`).
- API Mắt Bão: không endpoint mới; `create-invoice` với `KTraMTChieuTrung=2` và không `MaTraCuu`.
- Public contract mới: hook `einvoice_matbao_draft_updated`, hai mã lỗi, hai route REST, một khóa cài đặt. Không đổi schema DB.
- Test: integration tests mới/sửa quanh `PostDraftOrderChangeTest`, `InvoiceAdminActionsRestTest`, `SettingsInvoicingRestTest`; e2e `order-changes.army.ts`.
