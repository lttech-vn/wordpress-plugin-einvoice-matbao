## Why

Hiện plugin chỉ nhắn Lark khi hóa đơn lỗi. Kế toán và chủ shop phải mở wp-admin hoặc Mắt Bão mới biết nháp đã có để ký hay hóa đơn đã được cơ quan thuế cấp mã/phê duyệt. Change này gửi tin tiến độ vào cùng group Lark, để người dùng nắm các mốc quan trọng mà không phải tự đi kiểm tra.

## What Changes

- Thêm tin Lark "Đã tạo hóa đơn nháp", gửi mỗi khi hóa đơn của đơn nhận một nháp trên Mắt Bão: tạo mới, nhận lại qua tra cứu, hoặc tạo lại sau khi nháp bị xóa.
- Thêm tin Lark khi trạng thái Mắt Bão chuyển sang 4 "Đã cấp mã/tiếp nhận" hoặc 9 "[Mẫu 04/SS] CQT đã phê duyệt". Nguồn phát hiện có thể là đồng bộ hằng giờ, nút "Kiểm tra trạng thái" hoặc lần tra cứu khi khách tải PDF. Mỗi lần chuyển trạng thái chỉ gửi một tin.
- Thêm hai công tắc trong form Lark của tab Thông báo: "Báo khi tạo nháp" và "Báo khi hóa đơn được cấp mã/phê duyệt". Cả hai mặc định tắt và dùng chung webhook/secret hiện có.
- Thêm hai action hook public để bên thứ ba dùng được: `einvoice_matbao_draft_created` và `einvoice_matbao_matbao_status_changed`.

**Phạm vi công tắc "Bật cảnh báo Lark"**
- From: spec không nói rõ công tắc này áp dụng cho loại tin nào (lúc đó chỉ có alert lỗi).
- To: công tắc chỉ điều khiển alert lỗi. Tin tiến độ theo hai công tắc riêng. Bật bất kỳ công tắc nào trong ba công tắc đều cần có webhook.
- Reason: tách "cần xử lý" khỏi "để biết", để người dùng tắt được từng loại tin.
- Impact: non-breaking. Site đang chạy giữ nguyên hành vi alert và không nhận thêm tin cho tới khi tự bật.

Ngoài phạm vi: webhook hoặc group Lark thứ hai, gom tin, cho chọn danh sách trạng thái, admin notice cho tin tiến độ, gửi bù sự kiện cũ.

## Capabilities

### New Capabilities
- `lark-progress-notifications`: tin Lark tiến độ (đã tạo nháp, đã cấp mã/phê duyệt), hai công tắc, nội dung và privacy của tin, gửi bất đồng bộ và thử lại, hai hook public.

### Modified Capabilities
- `failure-alerts`: requirement "Lark alert switch" làm rõ rằng công tắc chỉ điều khiển alert lỗi, và quy tắc cần có webhook áp dụng khi bật bất kỳ công tắc Lark nào.
- `admin-settings`: requirement "Settings grouped by tab", scenario "Notifications tab contents" liệt kê thêm hai công tắc mới trong form Lark.

## Impact

- Code: `src/Invoice/DraftInvoiceWorkflow.php` (`mark_created` phát hook), `src/Invoice/MatbaoStatusSync.php` (`apply` phát hook khi trạng thái đổi), `src/Settings.php` (hai khóa cài đặt mới), `src/Admin/SettingsController.php` và `src/Admin/SettingsPage.php` (form Lark), lớp mới `src/Alert/ProgressNotifications.php`, `src/Plugin.php` (đăng ký).
- API: route `POST einvoice-matbao/v1/settings/lark` nhận thêm hai tham số. Thêm hai action hook public.
- Không thêm dependency, không đổi schema DB. Action gửi tin thuộc nhóm action của plugin nên bị hủy khi plugin bị vô hiệu hóa.
- Tài liệu: `docs/huong-dan-su-dung.md`, mục Cảnh báo Lark.
