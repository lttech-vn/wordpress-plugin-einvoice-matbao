## Why

Giám sát lỗi (Sentry protocol, server Rustrak) hiện chỉ thấy Action Scheduler, REST transaction và recovery sweep. Lỗi Mắt Bão/Lark ở route admin, exception trong hook checkout/admin, activation, migration, uninstall và lỗi tải PDF lặp lại đều không thành issue; issue cũng thiếu breadcrumb nên không biết trước đó đã xảy ra gì. Flush đồng bộ ở `shutdown` còn giữ response khi server chậm. Change này lấp các khoảng trống đó (issue #68) mà không đổi hành vi người dùng thấy.

## What Changes

**Phạm vi lỗi thành event (`Plugin errors reported as issues`)**
- From: chỉ exception trước đây chỉ `error_log`/ghi `unexpected`, action Action Scheduler thất bại và alert needs-attention.
- To: thêm lỗi Mắt Bão/Lark ở route admin (event `warning`), exception không lường trước trong hook checkout/admin của plugin (issue `error`, rethrow), activation/migration/uninstall thất bại (issue `error`), lỗi tải PDF lặp lại 3 lần/24 giờ cho cùng đơn và lý do (issue `warning`).
- Reason: các đường này hiện vô hình với admin.
- Impact: non-breaking; UI, checkout và lifecycle giữ nguyên.

**Breadcrumb (mới)**
- Facade có API breadcrumb; mỗi log có cấu trúc cũng thành breadcrumb; workflow tạo nháp ghi breadcrumb từng bước. Breadcrumb được lọc PII khi thêm và bị xóa khi bắt đầu xử lý đơn/action mới.

**Tag allowlist**
- From: 10 tag. To: thêm `hook`, `route`.

**Flush không giữ response**
- From: flush đồng bộ ở `shutdown`, timeout 3 giây.
- To: khi SAPI hỗ trợ finish-request và có dữ liệu chờ, đóng response trước rồi mới gửi.

**Khác**: điền `Purpose` của spec `error-monitoring`; test hồi quy giám sát tắt; docs tiếng Việt, smoke sink, e2e.

Ngoài phạm vi: performance (span nội bộ, DB span, queue latency, metrics) thuộc change `monitoring-performance` (#69); lỗi JS; profiling; release health; user feedback; lỗi của WordPress/theme/plugin khác.

## Capabilities

### New Capabilities

(none)

### Modified Capabilities
- `error-monitoring`: điền Purpose; mở rộng `Plugin errors reported as issues`, `Tag allowlist`, `Monitoring never breaks invoicing`, `Structured logs`; thêm requirements cho lỗi route admin, hook checkout/admin, lifecycle, lỗi tải PDF lặp lại, breadcrumb và cách ly breadcrumb theo đơn.

`customer-invoice-view` và `plugin-lifecycle` không đổi requirement: lỗi tải PDF lẻ vẫn chỉ log cảnh báo, activation/uninstall giữ hành vi; phần báo cáo nằm trong `error-monitoring`.

## Impact

- **Code**: `src/Monitoring/` (`Monitor`, `Backend`, `SentryBackend`, `Scrubber`, `CaughtFailure`, helper mới cho hook guard và đếm lỗi PDF), `src/Admin/InvoiceController.php`, `src/Admin/SettingsController.php`, `src/Checkout/ClassicCheckout.php`, `src/Checkout/BlocksCheckout.php`, `src/Admin/ProductUnitField.php`, `src/Admin/OrderListInvoiceFilter.php`, `src/Privacy/BuyerPersonalData.php`, `src/Buyer/OrderRestPrivacy.php`, `src/Plugin.php`, `src/Invoice/Schema.php`, `uninstall.php`/`src/Uninstall/Uninstaller.php`, `src/Customer/InvoicePdfDownload.php`, `src/Invoice/DraftInvoiceWorkflow.php`.
- **Storage**: một transient đếm lỗi tải PDF cho mỗi cặp đơn/lý do khi giám sát bật (TTL 24 giờ); không thêm bảng hay option.
- **Dependencies**: không thêm.
- **Tests/docs**: `tests/integration/Monitoring/`, test checkout/admin/lifecycle liên quan, `docker/smoke/sentry-sink.php`, `tests/e2e/army/monitoring.army.ts`, `docs/huong-dan-su-dung.md`, `docs/phat-trien.md`.
