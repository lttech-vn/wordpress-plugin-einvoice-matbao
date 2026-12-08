## Why

Performance tracing hiện chỉ có transaction Action Scheduler/REST với span HTTP tới Mắt Bão và Lark. Thời gian còn lại trong transaction là khoảng trống, không có span DB nên Rustrak không phát hiện được N+1. Không có độ trễ hàng đợi, không có số liệu hóa đơn tạo/thất bại, status sync không có cron monitor, và hook của plugin trên checkout/order save không được đo. Rustrak v0.38.1 đã có Performance, N+1, Metrics và Crons; spike E1 xác nhận nhận được metric từ SDK PHP 4.36. Change này tận dụng các tính năng đó mà không làm chậm checkout.

## What Changes

**Performance tracing**
- From: transaction Action Scheduler/REST chỉ có span HTTP Mắt Bão/Lark.
- To: thêm span nội bộ (claim, dựng payload, gửi Lark), span DB `db.sql.query` cho mỗi truy vấn của `InvoiceRepository` với description là template SQL không có giá trị, và data `queue.latency_ms`, `queue.retry_count` trên transaction Action Scheduler.
- Reason: thấy thời gian từng bước, Rustrak gom query theo shape và phát hiện N+1.
- Impact: non-breaking; transaction gửi đi lớn hơn.

**Request path tracing (mới)**
- Mini-transaction chỉ bao code của plugin trên checkout (Classic, Blocks), order save (`OrderChangeWatcher`), hoàn thành đơn và bộ lọc danh sách đơn, lấy mẫu theo sample rate riêng (mặc định 0.1, có setting và hằng `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE`). Dữ liệu chỉ gửi sau khi response đã đóng; SAPI không đóng được response thì bỏ.

**Metrics (mới)**
- `einvoice.invoice.created`, `einvoice.invoice.failed` (counter theo `error_code`), `einvoice.matbao.request.duration` (distribution ms theo endpoint), `einvoice.queue.latency` (distribution ms theo hook), gửi qua hub riêng của plugin, đi qua bộ lọc dữ liệu nhạy cảm, attribute chỉ từ tập đóng.

**Status sync cron monitor (mới)**
- Check-in cho mỗi lần chạy `einvoice_matbao_status_sync`, lịch 1 giờ, slug cùng quy tắc với recovery sweep.

**Gửi ở cuối request**
- From: mỗi lần gửi có timeout tối đa 3 giây, gửi bao nhiêu lần cũng được.
- To: một budget tổng 3 giây cho mọi lần gửi ở `shutdown`, theo thứ tự event lỗi/check-in → log → metric → transaction; hết budget thì bỏ phần còn lại.
- Reason: giới hạn thời gian gửi khi có thêm metric và transaction.
- Impact: non-breaking cho người dùng; khi server giám sát chậm có thể mất dữ liệu ưu tiên thấp.

**Dev/test**
- Service `rustrak` (ghim `v0.38.1`) trong `compose.yaml` dưới profile riêng, kèm script kiểm chứng E2E qua API Rustrak. Docs tiếng Việt ghi Rustrak tối thiểu v0.38.1.

## Capabilities

### New Capabilities

Không có. Mọi hành vi mới thuộc capability `error-monitoring`.

### Modified Capabilities

- `error-monitoring`: sửa `Performance tracing`, `Monitoring settings form`, `wp-config constants override the UI`, `Monitoring never breaks invoicing`, `Sensitive data never sent`; thêm requirement cho span DB, request path tracing, độ trễ hàng đợi, metrics, cron monitor status sync và gửi theo budget.

## Impact

- **Code:** `src/Monitoring/` (`Backend`, `SentryBackend`, `Monitor`, `ActionSchedulerTracing`, `MonitoringConfig`, `MonitorSlug`, `WpHttpClient`, thêm class cho request tracing và metric), `src/Invoice/InvoiceRepository.php`, `src/Invoice/DraftInvoiceWorkflow.php`, `src/Invoice/MatbaoStatusSync.php`, `src/Invoice/OrderChangeWatcher.php`, `src/Checkout/*`, `src/Admin/OrderListInvoiceFilter.php`, `src/Matbao/MatbaoClient.php`, `src/Lark/LarkClient.php`, `src/Settings.php`, `src/Admin/SettingsController.php` và form giám sát.
- **Config:** option `request_sample_rate` trong settings, hằng `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE`.
- **Server:** Rustrak tối thiểu v0.38.1 để có Metrics và N+1; Sentry-compatible server cũ hơn chỉ bỏ qua metric.
- **Dependencies:** không thêm; dùng `sentry/sentry` 4.36 đã có.
- **Dev:** `compose.yaml` (profile `rustrak`), `scripts/`, `docs/phat-trien.md`, `docs/huong-dan-su-dung.md`, smoke sink, e2e.
