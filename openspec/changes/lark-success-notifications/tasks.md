## 1. Hook public từ workflow và đồng bộ

Blocked by: none

- [x] 1.1 Thêm `MatbaoStatus::is_milestone()`, trả true đúng với 4 và 9; viết test trong `tests/integration/MatbaoStatusTest.php`
- [x] 1.2 `DraftInvoiceWorkflow::mark_created()` phát `einvoice_matbao_draft_created` với bản ghi đọc lại (status `draft_created`, đúng `matbao_invoice_id`), trước phần cảnh báo thuế. Bọc try/catch và báo lỗi qua `CaughtFailure`. Viết test cho tạo mới, nhận lại qua tra cứu, tạo lại, create lỗi và listener ném exception
- [x] 1.3 `MatbaoStatusSync::apply()` phát `einvoice_matbao_matbao_status_changed( InvoiceRecord, ?int $from, int $to )` khi `RecordResult::WRITTEN` và trạng thái mới khác trạng thái đã đọc. Bọc try/catch như `notify()`. Viết test cho payload 1→3, trạng thái không đổi, phát hiện đồng thời và listener ném exception

## 2. Công tắc tin tiến độ trong cài đặt

Blocked by: none

- [x] 2.1 `Settings`: thêm `lark_notify_draft()`, `lark_notify_issued()`, `save_lark_notify( bool $draft, bool $issued )`, mặc định tắt; viết test trong `tests/integration/SettingsLarkSwitchTest.php`
- [x] 2.2 `SettingsController::save_lark()`: nhận `notify_draft`/`notify_issued`; nhánh tắt chỉ áp dụng khi cả ba công tắc đều tắt; mọi công tắc bật đều cần webhook. Viết test REST trong `tests/integration/SettingsCredentialsRestTest.php`, kèm hồi quy cho các test Lark hiện có
- [x] 2.3 `SettingsPage::render_lark_panel()`: thêm hai checkbox; cập nhật test `test_notifications_tab_contents` và test trạng thái checkbox trong `tests/integration/SettingsPageTest.php`

## 3. Gửi tin tiến độ qua Lark

Blocked by: 1, 2

- [x] 3.1 Lớp mới `src/Alert/ProgressNotifications.php`: đăng ký listener cho hai hook; kiểm tra công tắc rồi xếp action `einvoice_matbao_send_progress` trong `DraftInvoiceWorkflow::GROUP`; queue lỗi (exception hoặc trả 0) chỉ log
- [x] 3.2 Hàm gửi: kiểm tra lại công tắc và webhook, soạn tin (số đơn, nhãn, liên kết admin), gửi qua `LarkClient`, thử lại theo `InvoiceAlerts::LARK_BACKOFF_SECONDS`; lỗi cuối cùng gọi `error_log` và `CaughtFailure::report(..., 'progress_notifications', ...)`
- [x] 3.3 Đăng ký trong `src/Plugin.php`
- [x] 3.4 Trích `configure_lark()` và `run_actions( string $hook )` vào trait `tests/integration/Support/LarkFixture.php`, dùng trong `InvoiceAlertTest`, `SameHintEverywhereTest`, `WorkflowMonitoringTest` và test mới
- [x] 3.5 Viết test tích hợp mới `tests/integration/ProgressNotificationTest.php` cho các scenario của `lark-progress-notifications` (nháp, hoàn tất, privacy, async, thử lại, công tắc, vô hiệu hóa) và scenario "Alerts off, progress on" của `failure-alerts`

## 4. Tài liệu

Blocked by: 3

- [x] 4.1 Cập nhật mục "Cảnh báo Lark" trong `docs/huong-dan-su-dung.md`: hai công tắc mới, nội dung tin, mặc định tắt
- [x] 4.2 Ghi hai hook public trong `docs/phat-trien.md`: tham số, lưu ý payload là bản ghi đầy đủ, phát bất kể công tắc
