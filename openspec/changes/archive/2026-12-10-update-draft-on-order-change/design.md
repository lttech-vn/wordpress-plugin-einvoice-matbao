## Context

`OrderChangeWatcher::warn()` hiện chỉ ghi cảnh báo khi đơn đổi sau nháp (`src/Invoice/OrderChangeWatcher.php`). `create-invoice` gửi `KTraMTChieuTrung=1` (`DraftPayloadBuilder.php:114`) và không gửi `MaTraCuu`. Spike demo: cùng `MTChieu`, `KTraMTChieuTrung=2`, không `MaTraCuu` ghi đè nháp tại chỗ, `maSoHDon` giữ nguyên, dòng hàng/người mua/MST bị thay hoàn toàn. Lookup theo `MTChieu` và `MatbaoInvoice::is_draft()` đã có (`MatbaoClient::find_invoices_by_reference`).

## Goals / Non-Goals

**Goals:**
- Một dịch vụ cập nhật nháp dùng chung cho nút thủ công và tác vụ nền tự động.
- Không bao giờ ghi đè hóa đơn không còn là nháp.
- Lần cập nhật thất bại không làm mất trạng thái `draft_created`.

**Non-Goals:**
- Xóa hoặc tạo lại nháp bị mất (đã có luồng "Gửi lại" có xác nhận).
- Cập nhật khi đơn hoàn tiền; điều chỉnh hóa đơn đã phát hành.
- Thông báo Lark riêng cho lần cập nhật; đổi hướng dẫn của `order_amounts_changed`/`order_buyer_changed`.

## Decisions

1. **Ghi đè bằng `create-invoice` + `KTraMTChieuTrung=2`, không `delete-invoice`.** Một request, `maSoHDon` không đổi nên không có cửa sổ mất nháp; đã kiểm chứng. `DraftPayloadBuilder::build()` nhận thêm tham số chế độ trùng (`DUPLICATE_SKIP=1` mặc định, `DUPLICATE_OVERWRITE=2`) thay vì sửa payload sau khi build.
2. **Kiểm tra "còn là nháp" bằng lookup ngay trước khi ghi đè**, theo `MTChieu` và mẫu đã lưu trên hàng. Đúng một dòng, `MTChieu` khớp và `is_draft()` thì mới gửi. Có hóa đơn nhưng không phải nháp (hoặc nhiều dòng, hoặc `MTChieu` khác) → không gọi create, ghi `order_changed_after_issue`. Không thấy hóa đơn → không gọi create, ghi `draft_update_failed` với lý do không tìm thấy nháp, hướng dẫn "Kiểm tra trạng thái". Cửa sổ race giữa lookup và create chấp nhận được: Mắt Bão từ chối ghi đè hóa đơn đã phát hành (theo tài liệu), lỗi đó đi vào `draft_update_failed`.
3. **Dùng mẫu và `NLap` đã lưu của hàng** (`template_form/series`, `issued_on`), không theo mẫu mặc định hiện tại: tránh đổi số/ký hiệu của một nháp đã có.
4. **Snapshot người mua chụp lại từ đơn hiện tại** qua `BuyerSnapshotter::validate()` rồi `capture()` trước khi build. Không hợp lệ → không gửi, snapshot cũ giữ nguyên, ghi `draft_update_failed` kèm tên trường lỗi (không dùng `buyer_invalid` vì hướng dẫn của mã đó nói "Gửi lại", bị chặn cho nháp).
5. **Lịch sử gửi**: mỗi lần cập nhật mở một attempt (`start_attempt`) và đóng bằng outcome `updated` hoặc `update_failed`. Cả hai không nằm trong tập đếm retry của `tries_in_cycle` nên không ảnh hưởng chu kỳ retry.
6. **Chống đua và ghi nhận trạng thái đơn**: khóa theo hóa đơn bằng `INSERT IGNORE` vào bảng options (atomic, kiểm `rows_affected`; khóa quá 5 phút là bỏ dở, được lấy lại và đóng các attempt đang mở thành `abandoned`). `OrderState::encode()` được lấy **trước** khi dựng payload; khi lần xử lý đã tới bước quyết định (thành công, từ chối, không còn là nháp) thì `order_state` được thay bằng giá trị đó bằng compare-and-swap, để thay đổi xen giữa không bị nuốt và lần lưu đơn sau không đổi gì thì không xếp tác vụ lại (chống vòng lặp). Cập nhật thủ công khi trạng thái không đổi vẫn được phép (ghi đè là idempotent). Ghi lỗi (`record_warning`) và thay `order_state` (CAS) là hai `UPDATE` tách biệt có chủ đích: gộp vào một CAS sẽ làm cảnh báo thất bại bị nuốt khi có thay đổi xen giữa; nếu crash giữa hai lệnh thì lần lưu đơn sau chỉ xếp lại tác vụ.
7. **Tự động chạy nền**: khi công tắc bật và `warn()` thấy khác biệt `amounts` hoặc `buyer` mà không có `refunded`, thay vì ghi cảnh báo, xếp một action Action Scheduler duy nhất cho đơn (`einvoice_matbao_update_draft`, nhóm `einvoice-matbao`, bỏ qua nếu đã có action đang chờ). Không gọi HTTP trong `shutdown`. `order_state` được giữ nguyên cho tới khi action chạy. Handler `DraftUpdater::run()` kiểm tra lại công tắc: action xếp lúc bật mà admin đã tắt thì không làm gì; nút thủ công không phụ thuộc công tắc.
8. **Thất bại**: lỗi Mắt Bão hoặc transport → hàng giữ `draft_created`, lưu `draft_update_failed` kèm lý do (không dữ liệu cá nhân), phát hook needs-attention một lần. Alert dedupe theo `(đơn, mã, alert_cycle)` nên ghi lỗi dùng `InvoiceRepository::record_warning()` mới: một `UPDATE` ghi lỗi, giữ status và tăng `alert_cycle`; áp dụng cho `draft_update_failed`, `order_changed_after_issue` và lỗi dữ liệu của lần cập nhật. Không tự retry; admin dùng nút thủ công. `order_buyer_changed`/`order_amounts_changed` giữ nguyên khi công tắc tắt. Hai mã mới là cảnh báo kiểu "giữ `draft_created`", nên `InvoiceErrorCode::is_post_draft_warning()` bao gồm cả hai.
9. **Thành công**: `update_status(DRAFT_CREATED, ...)` xóa lỗi cũ (kể cả cảnh báo order_*). Chỉ truyền `matbao_invoice_id` khi `maSoHDon` trả về khác giá trị đã lưu, vì `update_status` reset các cột trạng thái Mắt Bão mỗi khi có khóa đó. Ghi chú đơn, phát `einvoice_matbao_draft_updated` (nhận `InvoiceRecord`), không gửi dữ liệu cá nhân.
10. **Công tắc** lưu qua `Settings` (`auto_update_draft`, `'1'` bật hoặc `''` tắt, mặc định tắt) với route riêng `POST /settings/draft-update` trong `SettingsController`, theo mẫu `UninstallSettingsController`.
11. **Tách trách nhiệm**: `DraftUpdater` chỉ điều phối; `DraftUpdateLookup` kiểm tra đúng một nháp trên Mắt Bão; `DraftUpdateRecorder` ghi kết quả (attempt, trạng thái, ghi chú đơn, hook). `NLap` lấy từ `issued_on` của hàng (cột `date`, có thể null → ngày hôm nay theo Asia/Ho_Chi_Minh).
12. **Nút thủ công** là route `POST /invoices/{id}/update-draft` (cùng quyền `check_permission`, cần `confirm=1`), chỉ hiện khi `draft_created` và Mắt Bão chưa ghi nhận trạng thái khác Nháp. Từ chối khi đơn đã hoàn tiền.

## Risks / Trade-offs

- [Ghi đè mất chỉnh sửa tay của kế toán] → công tắc mặc định tắt; hộp xác nhận nêu rõ; ghi chú đơn và lịch sử ghi lại lần ghi đè.
- [Hóa đơn bị ký giữa lúc lookup và create] → Mắt Bão từ chối (tài liệu), vào `draft_update_failed`; chưa kiểm chứng trên demo vì không ký thử.
- [Địa chỉ người mua có bị ghi đè không chưa kiểm chứng] → test integration với client giả; kiểm tay trên demo khi apply.
- [Tác vụ nền bị trễ, đơn đổi tiếp] → action xây payload từ đơn lúc chạy nên luôn lấy dữ liệu mới nhất; nhiều lần lưu gộp thành một action.
- [Trùng `KTraMTChieuTrung=2` với `MaTraCuu`] → payload không bao giờ có `MaTraCuu` (đã có test), nếu có sẽ nhận 304.

## Migration Plan

Không đổi schema. Công tắc mặc định tắt nên nâng cấp không đổi hành vi. Rollback: tắt công tắc và gỡ nút bằng cách quay lại phiên bản trước; các hàng đã ghi `updated` trong lịch sử vẫn đọc được vì `outcome` là text tự do.
