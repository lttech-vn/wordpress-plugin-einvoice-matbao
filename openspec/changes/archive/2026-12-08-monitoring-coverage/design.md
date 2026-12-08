## Context

Mọi instrumentation đi qua facade tĩnh `Monitor` (`src/Monitoring/Monitor.php`): backend `SentryBackend` chỉ được dựng lần đầu dùng khi giám sát bật, mọi lỗi của lớp giám sát bị nuốt qua `InternalFailure`. Giá trị người mua được che theo `with_order_context()` (stack `known_values`); trong context không đọc được giá trị thì mọi capture bị bỏ (fail closed). `CaughtFailure::report()` là đường chuẩn cho "bắt lỗi rồi đi tiếp" (issue + log `error`).

Hiện trạng liên quan:
- Event (`capture_exception`, `capture_message`) gửi đồng bộ ngay lúc capture; log được buffer và gửi ở `shutdown` (priority 100) hoặc khi transaction đóng.
- `SentryBackend` đã cấu hình `before_breadcrumb` → `scrub_breadcrumb()` nhưng không ai gọi `addBreadcrumb`; `scrub_event()` không lọc lại breadcrumb.
- Hub của plugin sống cả request; Action Scheduler chạy nhiều action (nhiều đơn) trong một request.
- Route admin bắt `MatbaoError`/`LarkError` rồi trả `Fragment` (`InvoiceController` dòng 163, 296, 327; `SettingsController` 208, 226, 251, 478).
- Checkout Classic cố ý ném `\Exception` và Blocks ném `RouteException` khi dữ liệu người mua không hợp lệ.
- `Schema::install()` dùng `dbDelta`, không ném lỗi; `uninstall.php` nạp `Uninstaller` trực tiếp, không cần `vendor/`, và uninstall xóa DSN.
- `InvoicePdfDownload` chỉ `Monitor::log('warn', …)` khi recheck hoặc download thất bại.
- `InvoiceRepository::changed()` đã log `invoice status changed` cho mọi chuyển trạng thái.

## Goals / Non-Goals

**Goals:** A1–A5, B1–B3, D1, D3, F1–F4 như `brainstorm.md`, giữ nguyên các requirement PII, isolation, never-break, backoff của `error-monitoring`.

**Non-Goals:** performance (span nội bộ, DB span, queue latency, metrics); gửi event bất đồng bộ; lỗi JS; bắt lỗi ngoài code plugin.

## Decisions

### D1. Facade mở rộng, không thêm đường gọi SDK mới
- `Monitor::capture_message()` public mới (tag, fingerprint, contexts, known values hiện tại) cho event không có exception (thiếu bảng, lỗi PDF lặp lại).
- `Monitor::capture_exception()` thêm tham số tùy chọn `$level` (mặc định `error`) và `$fingerprint` (mặc định rỗng); `Backend::capture_exception()` nhận theo. Lý do: A1 cần event `warning` có fingerprint mà vẫn giữ stacktrace; tạo method riêng sẽ lặp logic scope.
- `Monitor::breadcrumb(string $category, string $message, array $data = array(), string $level = 'info')` → `Backend::add_breadcrumb(...)`.
- `Monitor::with_known_values(\Closure $values, callable $callback)`: tổng quát hóa `with_order_context()` (nay gọi lại nó với `OrderRedaction::values_for()`); closure chạy trong guard, ném lỗi → fail closed như hiện nay.
- `Monitor::warm_up()`: dựng backend ngay khi giám sát bật (dùng trước uninstall).
- `Backend::clear_breadcrumbs()` và `Backend::has_pending(): bool` (= còn log trong buffer; chỉ log được gửi ở `shutdown`, transaction tự gửi khi đóng).
- `SdkBoundaryTest` tiếp tục bảo đảm chỉ `SentryBackend`/`WpHttpClient` import `Sentry\`.
- Alternative bị loại: gọi `Hub` trực tiếp từ helper mới → phá seam `Backend`, làm khó D3.

### D2. Breadcrumb: lọc lúc thêm, lọc lại lúc gửi, xóa khi đổi đơn
- `SentryBackend::add_breadcrumb()` lọc message và data bằng redactor kèm known values hiện tại rồi mới `addBreadcrumb` (`before_breadcrumb` vẫn chạy); `scrub_event()` lọc lại breadcrumb của event bằng redactor active (giá trị người mua của event). Lý do: breadcrumb thêm ngoài context đơn vẫn được che nếu sau đó dùng trong event có context.
- `max_breadcrumbs` = 50 để giới hạn kích thước envelope.
- Cách ly: helper `BreadcrumbOwner` (tránh phình `Monitor`) giữ order ID sở hữu breadcrumb hiện tại hoặc null. Vào `with_order_context(X)`: owner là một đơn khác X → `clear_breadcrumbs()`; owner null → không xóa (breadcrumb ghi trước khi biết đơn, vd. request Mắt Bão trong route admin, thuộc về đơn đó); sau đó owner = X; `ActionSchedulerTracing::on_begin()` của action plugin → xóa và owner = null. **Không** xóa khi thoát context, vì issue của action thất bại (`on_failed`) được capture sau khi exception đã ra khỏi context và cần breadcrumb của chính đơn đó. `CaughtFailure` mở lại context cùng đơn nên không xóa.
- Alternative bị loại: scope riêng cho mỗi context (`pushScope`) → transaction/log hiện gắn với scope gốc, đổi cấu trúc nhiều.

### D3. Nguồn breadcrumb (B1, B2)
- **B2**: `Monitor::log()` thêm một breadcrumb category `log`, message là message log, data là attribute đã chuẩn hóa, level ánh xạ `trace`→`debug`, `warn`→`warning`, còn lại giữ. Nhờ đó chuyển trạng thái (`invoice status changed`) tự thành breadcrumb.
- **B1** (category `invoice.workflow`): `claim` (order_id, invoice.id) sau khi thắng claim; `payload` (số dòng) sau khi dựng payload; `retry` (lần N, độ trễ giây) khi lên lịch retry; `matbao` (path, HTTP status, `api_code`, loại lỗi) cho mỗi request Mắt Bão trong `MatbaoClient` ngay cạnh span hiện có. Chỉ dữ liệu không nhạy cảm; không body, header, token, mã tra cứu.

### D4. A1: lỗi route admin
- Helper `AdminFailure::report(\Throwable $e, string $route, ?int $order_id = null)` (khi có đơn thì chạy trong `Monitor::with_order_context($order_id, …)` để che giá trị người mua; tuyến `invoices.*` luôn truyền `order_id` của hóa đơn) gọi `Monitor::capture_exception($e, $tags, null, 'warning', $fingerprint)` với tag `component=admin`, `route`, `error_kind` (loại `MatbaoError`, hoặc `lark`), `matbao.api_code` khi có; fingerprint `['admin-matbao'|'admin-lark', route, kind]`.
- `route` là khóa cố định, không phải pattern REST: `invoices.check_status`, `invoices.resend_lost_draft`, `invoices.resend_template_change`, `settings.test_matbao`, `settings.list_templates`, `settings.save_template`, `settings.test_lark`. Đây là đủ bảy chỗ `catch` hiện có; danh sách đóng.
- Response giữ nguyên byte-by-byte.
- `check_status` của hóa đơn `draft_created` đi qua `MatbaoStatusSync::sync_one` (không có catch, lỗi đã là log warning theo requirement hiện có); A1 chỉ áp cho nhánh tra cứu theo mã tham chiếu.

### D5. A2/A3: guard hook
- `HookGuard::run(string $hook, callable $callback, ?\Closure $known = null): mixed`: `try { return $callback(); } catch (\Throwable $e) { report; throw $e; }`. Report = `Monitor::with_known_values($known ?? fn() => [], fn() => capture_exception($e, ['component' => 'hook', 'hook' => $hook]))`. Không tạo gì khi không có exception → overhead gần 0 khi giám sát tắt.
- Guard đặt **trong thân method** đã đăng ký (giữ callback identity, `has_action`/`remove_action` của bên thứ ba vẫn đúng).
- Exception validation cố ý ở checkout được ném **bên ngoài** đoạn được guard (validate trả lỗi, guard bọc phần còn lại), nên không thành issue và message người mua không đi vào giám sát.
- Exception đã báo bởi guard rồi nổi lên action Action Scheduler có thể bị báo lần hai; chấp nhận (hiếm, và các hook được guard không chạy trong action của plugin), không đánh dấu dedupe.
- Known values: checkout dùng `OrderRedaction::values_for_order(WC_Order)` (tách từ `values_for()`, đọc billing/shipping trên object kể cả đơn chưa lưu) cộng các trường plugin đã post (tên công ty, MST, CCCD); `OrderRestPrivacy`/`BuyerPersonalData` theo đơn dùng `values_for($order_id)`, eraser/exporter thêm email được truyền vào; `ProductUnitField`, `OrderListInvoiceFilter` không cần.
- Hook được guard, tag `hook` = tên hook đã đăng ký: Classic `render_fields`, `validate` (phần không cố ý), `save_to_order`, `enqueue_script`; Blocks `register_extension`, `save_to_order`, `register_integration`, `register_block`; `ProductUnitField` (render/save/variation), `OrderListInvoiceFilter` (mọi callback), `OrderRestPrivacy::filter_response` (tag `hook` = `current_filter()`: `woocommerce_rest_prepare_shop_order_object` ở REST v3, `woocommerce_rest_api_v4_orders_item_response` ở v4), `BuyerPersonalData::on_woocommerce_order_anonymized`. Exporter/eraser là callback WordPress gọi qua registry → `hook` = `wp_privacy_personal_data_exporters` / `wp_privacy_personal_data_erasers`.

### D6. A4: lifecycle
- Activation: `register_activation_hook` trỏ tới `Plugin::activate()` mới → `SchemaGuard::install('activate')`; nâng cấp khi `plugins_loaded` qua `SchemaGuard::maybe_upgrade()` → `SchemaGuard::install('upgrade')` khi version khác (xem dòng Upgrade dưới). `SchemaGuard::install($hook)`: chạy `Schema::install()` trong try/catch (phòng vệ: `dbDelta` hiếm khi ném, nhưng `require` hay lỗi PHP vẫn có thể) (capture `error`, tag `component=lifecycle`, `hook`, rồi rethrow), sau đó `Schema::missing_tables()` (`SHOW TABLES LIKE`) — thiếu bảng → `capture_message('Plugin schema tables missing after install', 'error', …, fingerprint ['lifecycle','schema_missing'])`, context `schema` liệt kê tên bảng thiếu (không prefix site). Khi giám sát tắt, bước kiểm tra bảng bị bỏ (`Monitor::is_active()`), tránh thêm query. Hành vi activation (kể cả fail khi thiếu WooCommerce) không đổi.
- Upgrade: `Plugin::boot()` gọi `SchemaGuard::maybe_upgrade()` thay cho `Schema::maybe_install()` (Schema không phụ thuộc Monitoring); `Schema::maybe_install()` giữ nguyên cho test cũ. `Schema::missing_tables(?callable $exists = null)` nhận seam kiểm tra bảng vì test WP dùng bảng TEMPORARY mà `SHOW TABLES` không liệt kê.
- Uninstall: `uninstall.php` mỏng, `require` file `src/Uninstall/UninstallEntry.php` (nạp trực tiếp như `Uninstaller.php`) rồi gọi `UninstallEntry::run(__DIR__)`. Khi `vendor/autoload.php` tồn tại: định nghĩa `EINVOICE_MATBAO_FILE`/`EINVOICE_MATBAO_VERSION` nếu thiếu (WordPress không nạp file plugin chính khi uninstall; version đọc từ header bằng `get_file_data`), nạp autoload, gọi `Monitor::warm_up()` trước `Uninstaller::run()` (backend giữ DSN trong bộ nhớ trước khi option bị xóa); `Uninstaller::run()` bọc trong try/catch: capture `error` (component=lifecycle, hook=`uninstall`), `Monitor::flush()`, xóa lại `Uninstaller::SENTRY_BACKOFF_OPTION` (lần gửi thất bại có thể ghi lại nó), rethrow. `Monitor::warm_up()` khi giám sát tắt chỉ đọc cấu hình, không nạp SDK (giống `backend_or_null()`). Không có `vendor/` → giữ nguyên như hiện nay. Multisite: dùng cấu hình của site đang chạy uninstall.

### D7. A5: lỗi tải PDF lặp lại
- `PdfFailureCounter::record(int $order_id, string $reason): void`, chỉ chạy khi `Monitor::is_active()`. Transient `einvoice_matbao_pdf_fail_<md5(order_id|reason)>` chứa `count` và `first`; transient hết hạn tại `first + WINDOW` (tức còn `first + WINDOW - now` giây khi ghi), và code tự so `now - first > WINDOW` (không dựa vào hết hạn transient) nên giá trị hỏng/cũ được coi là bắt đầu lại. `recheck()` trả về `InvoiceRecord|string|null` (string = lý do `recheck_<outcome>` khi tra cứu không xác nhận, null khi bản ghi đọc lại không hợp lệ). Khi `count` đạt đúng **3** → một `capture_message('Customer invoice download keeps failing', 'warning')` với tag `component=customer_pdf`, `order_id`, `error_kind`=reason, fingerprint `['pdf-download', reason]`. Lần 4+ trong cửa sổ không gửi thêm; cửa sổ hết thì đếm lại.
- Lý do được đếm: `recheck_<outcome>`, `download_<kind>` (`MatbaoError`), `no_client` (không dựng được client; nhánh này hiện không log, giữ nguyên, chỉ thêm đếm). Không đếm: chưa đăng nhập, nonce sai, không phải chủ đơn, hóa đơn không ở trạng thái đã phát hành, bản ghi đọc lại sau tra cứu đã đổi/không còn issued/thiếu mã tra cứu. `InvoicePdfDownload` truyền lý do vào `fail()` để một chỗ quyết định đếm.
- Prefix transient `einvoice_matbao_` → uninstall dọn sẵn qua `delete_transients()`. Đếm không atomic; lệch một lần khi đồng thời là chấp nhận được.
- Log `customer invoice download failed` giữ nguyên (requirement `PDF served without storing it` không đổi).

### D8. D1: flush sau khi đóng response
- `backend_or_null()` đăng ký `shutdown` ở priority `PHP_INT_MAX` tới `Monitor::flush_at_shutdown()`: nếu `has_pending()` và tồn tại `fastcgi_finish_request` → gọi nó, hoặc `litespeed_finish_request`; sau đó `flush()`. Không có hàm nào → flush đồng bộ như cũ. `flush()` gọi ở nơi khác (đóng transaction) không đổi.
- Không dùng `register_shutdown_function` (giữ requirement isolation).
- Alternative B/C: xem `brainstorm.md`.

### D9. F1: tag allowlist
`Scrubber::TAG_ALLOWLIST` thêm `hook`, `route`. Giá trị vẫn qua bộ lọc.

### D10. Purpose của spec
Delta không diễn đạt được `## Purpose`; task tài liệu sửa trực tiếp `openspec/specs/error-monitoring/spec.md` (chỉ phần Purpose) trong cùng branch.

### D11. Hợp đồng nội bộ
Các method mới trên `Monitor`/`Backend` là API nội bộ plugin, không phải public API cho bên thứ ba; hình dạng đầy đủ ghi ở `plan.md` mục Contracts.

## Risks / Trade-offs

- [Event A1/A5 vẫn gửi đồng bộ trong request admin/khách] → backoff 60 giây + timeout 3 giây giới hạn ảnh hưởng; A1 xảy ra khi Mắt Bão đã lỗi (request vốn chậm); A5 chỉ gửi một lần mỗi 24 giờ cho mỗi đơn/lý do. Gửi bất đồng bộ để cho change khác nếu cần.
- [`fastcgi_finish_request` làm hook `shutdown` chạy sau (cùng `PHP_INT_MAX`) không gửi được output] → chỉ gọi khi có dữ liệu chờ; ghi chú trong `docs/phat-trien.md`.
- [Breadcrumb cũ của đơn trước đi vào event không thuộc đơn nào (vd. lỗi sweep)] → đã lọc theo giá trị đơn trước lúc thêm; không chứa PII; chấp nhận vì hữu ích cho chẩn đoán.
- [Checkout Classic: giá trị người mua không có trên object] → kết hợp billing trên object + trường plugin đã post; thu thập lỗi → fail closed (không gửi).
- [Lỗi credentials sai ở "Test kết nối" thành warning] → gom theo fingerprint nên chỉ một issue; chấp nhận.
- [Uninstall multisite chỉ báo về DSN của site chạy uninstall] → ghi trong docs.

## Migration Plan

Không đổi schema, không thêm option; transient tự hết hạn. Rollback = revert code; transient còn lại bị uninstall dọn hoặc tự hết hạn.

## Open Questions

Không còn.
