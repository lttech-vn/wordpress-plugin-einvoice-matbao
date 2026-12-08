## Context

Lớp giám sát hiện có (`src/Monitoring/`) đi qua facade `Monitor` với backend lười tạo (`SentryBackend`, hub riêng, không đăng ký hub toàn cục). `Monitor::span()` đã có, dùng cho `MatbaoClient` và `LarkClient`. Transaction mở bởi `ActionSchedulerTracing` (`queue.task`) và `RestTracing` (`http.server`), lồng nhau theo `$transaction_depth`. Transaction gửi đồng bộ ngay khi `finish_transaction()`; log buffer tới `flush_at_shutdown()` (D1: đóng response trước khi flush nếu có `fastcgi_finish_request`/`litespeed_finish_request` và còn dữ liệu chờ). `WpHttpClient` gửi mỗi envelope với timeout 3 s, connect timeout 2 s, breaker 60 s.

Spike E1 (Rustrak v0.38.1, SDK 4.36.0) xác nhận: envelope `trace_metric` dựng bằng `Event::createMetrics()->setMetrics()` và gửi qua `$hub->captureEvent()` được nhận; metric không đi qua `before_send*`; span `db.sql.query` có description template tạo issue N+1; trace context `data` được lưu nhưng không lọc được trong Performance. Kết quả nghiệp vụ và các quyết định user đã duyệt ở `brainstorm.md`; tài liệu này chỉ nêu cách làm.

## Goals / Non-Goals

**Goals:**
- Span nội bộ, span DB, data hàng đợi, mini-transaction request path, metric, cron monitor status sync, budget gửi ở `shutdown`, như brainstorm.
- Giữ nguyên các bảo đảm hiện có: không nạp SDK khi tắt, cô lập hub, mọi payload qua `Redactor`, không ném lỗi ra luồng nghiệp vụ.

**Non-Goals:**
- Bắt query qua filter `query` của `$wpdb`, span cho query WooCommerce.
- Đổi cơ chế lấy mẫu của Action Scheduler/REST.
- Lưu dữ liệu giám sát xuống DB hoặc gửi qua Action Scheduler.

## Decisions

### D1. Span DB trong `InvoiceRepository` qua một helper `query_span()`
Mỗi lời gọi `$wpdb` trong `InvoiceRepository` được bọc bằng `Monitor::span( 'db.sql.query', $template, … )`, trong đó `$template` là chuỗi SQL truyền cho `$wpdb->prepare()` với `%i` thay bằng tên bảng thật (`Schema::invoice_table()`, `Schema::attempt_table()`) và mọi placeholder giá trị (`%d`, `%s`) giữ nguyên. Với `$wpdb->update()`/`insert()` (không có SQL), description là template tương đương dựng từ tên cột cố định, ví dụ `UPDATE wp_einvoice_matbao_invoice SET status = %s, … WHERE id = %d`. `search()` dựng mệnh đề động từ danh sách cố định (số lượng status), nên template thay danh sách `IN (...)` bằng `IN (%s)` để shape ổn định.
Data span chỉ gồm `db.system = mysql` và `db.operation` (`SELECT`/`INSERT`/`UPDATE`). Không có `db.statement` hay giá trị.
Template trong code có literal cố định do code viết (`<> ''` trong `due_for_status_sync`, `CASE … IN ('…') THEN ''` và `= NULL` trong `record_matbao_status`) và danh sách placeholder động (`IN (%d,%d,…)`). Helper private `InvoiceRepository::describe( string $sql, string ...$tables ): string` chuẩn hóa template thành description: `%i` → tên bảng, mọi literal trong nháy → `%s`, `= NULL` → `= %s`, danh sách placeholder trong `IN (…)` → một placeholder (`IN (%d)`/`IN (%s)`). Nhờ đó không template nào rơi vào `[filtered]` của `SqlShape`, và mỗi method có số shape nhỏ, cố định (`record_matbao_status` có tối đa 2 shape theo nhánh guard `IS NULL`/`= %d` và 3 theo nhánh alert). `describe()` chỉ chạy khi `Monitor::is_active()`.
- *Vì sao không dùng câu SQL sau prepare rồi làm mờ:* template có sẵn trong code, không có giá trị theo cấu trúc; làm mờ là rủi ro PII (xem brainstorm Alternative B).
- *Vì sao tên bảng thật:* Rustrak gom theo shape, tên bảng phân biệt các bảng của plugin; prefix bảng không phải PII.
- Helper là private method trong `InvoiceRepository`, không tạo class mới (một nơi dùng).

### D2. Span nội bộ của workflow
`DraftInvoiceWorkflow::claim_and_send()` bọc claim (`find_by_order` + `claim`) trong span `function` mô tả `invoice.claim`; `send_claimed()` bọc `builder->build()` trong `invoice.build_payload`. `LarkClient::send_text()` bọc toàn bộ lời gọi trong span `function` `lark.send` bên ngoài span `http.client` hiện có. Mô tả là hằng chuỗi, không có ID.

### D3. Độ trễ hàng đợi và số lần retry
`ActionSchedulerTracing::on_begin()` lấy `$action->get_schedule()->get_date()` (thời điểm đến hạn). Độ trễ = `microtime(true)` − timestamp đến hạn, kẹp về ≥ 0, đơn vị ms. Retry lấy từ đối số action khi là action tạo nháp: số attempt `failed`/`lookup_failed`/`not_sent` trong chu kỳ hiện tại, đọc qua `InvoiceRepository` sau khi transaction mở (đã là span DB). Để không thêm truy vấn cho action khác, retry chỉ tính cho hook `einvoice_matbao_create_draft`; hook khác không có key `queue.retry_count`.
Ghi bằng `Backend::set_transaction_data( array )` (mới), áp dụng vào trace context data của transaction đang mở. Đồng thời gửi metric `einvoice.queue.latency` (distribution, ms, attribute `hook`).
- Đếm retry dùng lại logic `DraftInvoiceWorkflow::tries()`: tách thành method public static `tries_in_cycle( InvoiceRepository, InvoiceRecord ): int` để `ActionSchedulerTracing` gọi, tránh nhân bản quy tắc.

### D4. Metric: `Backend::metric()` và buffer riêng
`Backend` thêm `metric( string $type, string $name, float $value, string $unit, array $attrs, array $known ): void` (`type` ∈ `counter`, `distribution`; `$known` là giá trị người mua đã biết của context hiện tại). Buffer metric và hàng transaction deferred nằm trong hai class riêng `MetricBuffer` và `DeferredTransactions` (`src/Monitoring/`, chứa kiểu SDK nên thêm vào `SdkBoundaryTest::ALLOWED`) để `SentryBackend` chỉ điều phối. `CounterMetric`/`DistributionMetric` là `@internal` trong SDK; chấp nhận vì SDK được ghim và scope, `SdkBoundaryTest` gom chỗ dùng. `SentryBackend` dựng `CounterMetric`/`DistributionMetric` với trace ID/span ID của span hiện tại (như `trace_id()` của log), gắn `sentry.environment`, `sentry.release`, `site`, và các attribute đã qua `MetricAttributes::normalize()`. Buffer tối đa 100 metric như log; `has_pending()` tính cả metric; `flush()` gửi một envelope `trace_metric`. Không dùng `\Sentry\trace_metrics()` (hub toàn cục) và không dùng `MetricsAggregator` của SDK.
`MetricAttributes` (class mới, `src/Monitoring/`) giữ allowlist đóng: `error_code` ∈ `InvoiceErrorCode` values, `endpoint` ∈ danh sách path Mắt Bão do `MatbaoClient` khai báo (hằng `MatbaoClient::ENDPOINTS`), `status_class` ∈ `2xx`/`3xx`/`4xx`/`5xx`/`transport`, `hook` ∈ `DraftInvoiceWorkflow::ACTION`, `DraftInvoiceWorkflow::RECOVERY_ACTION`, `MatbaoStatusSync::ACTION`, `StatusSyncBackoff::RETRY_ACTION`; giá trị ngoài tập thành `other`, key ngoài allowlist bị bỏ. Không cần `Redactor` cho giá trị vì tập đóng, nhưng `normalize()` vẫn chạy `Redactor::text()` trên kết quả để phòng hồi quy (fail closed).
Điểm phát metric:
- `einvoice.invoice.created`: khi chuyển `draft_created` trong `DraftInvoiceWorkflow` (cạnh `announce_draft_created`).
- `einvoice.invoice.failed`: trong `DraftInvoiceWorkflow::record_error()` (một chỗ cho mọi mã), attribute `error_code`.
- `einvoice.matbao.request.duration`: trong `MatbaoClient::request()`, đo quanh `wp_remote_request` (dùng thời gian đo được, không phụ thuộc span có lấy mẫu hay không), attribute `endpoint` = path không query, `status_class` (`2xx`, `3xx`, `4xx`, `5xx`, `transport`).
- `einvoice.queue.latency`: D3.
Metric không lấy mẫu: phát kể cả khi transaction không được chọn.

### D5. Request path tracing: `RequestTracing::measure()`
Class mới `RequestTracing` với `measure( string $name, callable $callback ): mixed`:
0. `Monitor` thêm `has_open_transaction(): bool` (`$transaction_depth > 0`) để bước 2 không cần đụng backend.
1. Nếu giám sát tắt → chạy `$callback` (không nạp SDK; `Monitor::is_active()` chỉ đọc config).
2. Nếu đã có transaction mở (REST, Action Scheduler) → `Monitor::span( 'function', $name, $callback )`.
3. Ngược lại quyết định lấy mẫu bằng `mt_rand()/mt_getrandmax() < request_sample_rate` trước khi đụng tới backend; không chọn → chạy `$callback`.
4. Được chọn → `Monitor::start_transaction( $name, 'function.wp_hook' )` với cờ `deferred`, chạy callback, `finish_transaction()`.
Transaction `deferred` không gửi khi đóng mà được giữ trong `DeferredTransactions` (tối đa 10 transaction/request, quá thì bỏ cái mới). Lúc đóng, backend lưu bộ `(Transaction, end timestamp = microtime(true), known values của trace)` và đặt span của hub về null. Lúc gửi, với từng bộ: `hub->setSpan( $tx )`, `with_redactor( $known, fn() => $tx->finish( $end ) )`, rồi `hub->setSpan( null )`. Nhờ vậy duration không tính thời gian chờ tới shutdown, trace header của envelope là DSC của chính transaction đó, và span được lọc với giá trị người mua đã biết lúc đo.
Transaction `deferred` chỉ được gửi trong `flush_at_shutdown()`, **sau** khi `finish_response()` thực sự đóng được response. Không có finish-request thì bỏ, không ghi client report. Metric phát trong transaction `deferred` cũng bị gắn cờ và cùng số phận; metric ngoài request path (Action Scheduler, REST) không bị ảnh hưởng.
Tên transaction là tên hook cố định. Điểm gắn (bên trong `HookGuard::run` khi có): `ClassicCheckout::save_to_order`, `BlocksCheckout::save_to_order`, `OrderChangeWatcher::flush` (theo từng order), `DraftInvoiceWorkflow::on_order_completed`, `OrderListInvoiceFilter` (các filter clause/query). `OrderChangeWatcher::flush` chạy ở `shutdown` priority 5, trước `flush_at_shutdown` (PHP_INT_MAX), nên vẫn kịp vào buffer.
- `Monitor::start_transaction()` và `Backend::start_transaction()` nhận thêm `bool $deferred = false`. Khi `true`, backend đặt `TransactionContext::setSampled(true)` (quyết định đã chốt ở plugin, không lấy mẫu lần hai theo `traces_sample_rate`) và `finish_transaction()` đưa transaction vào buffer `deferred` thay vì gửi. `Backend` thêm `discard_deferred(): void`, được `flush_at_shutdown()` gọi khi không đóng được response.
- *Vì sao lấy mẫu ở plugin, không dùng `traces_sampler`:* quyết định phải có trước khi tạo backend để rate 0 không nạp SDK chỉ vì hook chạy.

### D6. Sample rate request path
`Settings::request_sample_rate()` (mặc định `0.1`), lưu cùng route `POST einvoice-matbao/v1/settings/monitoring` với trường `request_sample_rate`, kiểm tra [0, 1] như `traces_sample_rate`. `MonitoringConfig` thêm `request_sample_rate` và hằng `REQUEST_SAMPLE_RATE_CONSTANT = 'EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE'`; hằng hợp lệ (số trong [0,1]) ghi đè, không hợp lệ bị bỏ qua kèm cảnh báo trong form như hằng DSN. Form hiện trường chỉ đọc với nhãn "Đặt trong wp-config" khi bị ghi đè.

### D7. Budget gửi ở `shutdown`
`WpHttpClient` nhận một `SendBudget` (class mới, giữ deadline `float`): `begin( float $seconds )` đặt deadline; mỗi `post()` dùng `timeout = min( TIMEOUT, remaining )` và `connect_timeout = min( CONNECT_TIMEOUT, remaining )`; khi `remaining <= 0.05` trả `Response( 0, [], 'einvoice_matbao_monitoring_budget' )` mà không gửi và **không** mở breaker. `Backend::flush()` chỉ gửi log và metric không `deferred` (dùng bởi `close_transaction()` của transaction thường, `Monitor::flush()` và `UninstallReporter`), nên đóng một transaction Action Scheduler/REST giữa request không làm lộ transaction request path đang giữ. `Backend` thêm `send_deferred(): void` gửi metric `deferred` rồi transaction `deferred`, chỉ `flush_at_shutdown()` gọi. `Monitor::flush_at_shutdown()` theo thứ tự: (1) `has_pending()` (log, metric, transaction `deferred`); (2) nếu có, `finish_response()` trả `bool`; nếu không đóng được response thì `discard_deferred()`; (3) `begin_send_budget( 3.0 )`; (4) `flush()`; (5) `send_deferred()`. Mỗi bước một guard riêng.
Budget bắt đầu từ `flush_at_shutdown()` (priority `PHP_INT_MAX`). Event lỗi gửi sớm hơn trong `shutdown` (ví dụ từ `OrderChangeWatcher::flush` ở priority 5) giữ timeout 3 s mỗi lần và `Send backoff`; spec nêu rõ phạm vi này. `SendBudget` là một instance mỗi backend, truyền vào `WpHttpClient` qua constructor; `SentryBackend::__construct()` nhận thêm `?SendBudget $budget = null` để test tiêm clock giả và dựng backend qua `Monitor::reset_for_tests( $backend )`; `Backend` thêm `begin_send_budget( float $seconds ): void`. Event lỗi và check-in vẫn gửi ngay khi phát sinh (trước `shutdown`), nên tự nhiên đứng trước; event phát sinh trong lúc `shutdown` (sau `begin`) dùng chung budget.
Ngoài `shutdown` không có budget: hành vi 3 s mỗi lần gửi giữ nguyên cho event lỗi và transaction không `deferred`, kể cả giữa các action của một batch Action Scheduler; `Send backoff` đã giới hạn tổng thời gian khi server chậm (lần gửi lỗi đầu tiên dừng mọi lần gửi sau trong 60 s).
- Transaction Action Scheduler/REST không bị chuyển sang `deferred`: chúng đóng giữa request (một batch nhiều action), và hành vi hiện có đã được spec bảo đảm; chỉ request path cần chờ.

### D8. Cron monitor status sync
`MonitorSlug::for_host( string $host, string $job = 'recovery' )`: prefix `einvoice-matbao-<job>-`, độ dài host ghim theo job trong hằng `HOST_LENGTHS` (`recovery` 16, giữ nguyên slug hiện có; `status-sync` 12, slug tối đa 49 ký tự). `Monitor::check_in()` nhận thêm `string $job` với lịch theo job: status sync `interval 1 hour`, `checkin_margin 30`, `max_runtime 20`, `failure_issue_threshold 2`, `recovery_threshold 1`. `ActionSchedulerTracing` coi `MatbaoStatusSync::ACTION` như recovery (check-in `in_progress` rồi `ok`/`error`); `StatusSyncBackoff::RETRY_ACTION` không check-in (không theo lịch).

### D9. Allowlist data span và trace context
`LogAttributes::normalize()` đã chạy trên data span. Class mới `SqlShape::of( string $sql ): string` chuẩn hóa description của span có op bắt đầu bằng `db`, chạy ngay lúc tạo span trong `SentryBackend::span()` và lại trong `scrub_spans()`: có literal trong nháy đơn/kép → cả description thành `[filtered]`; token số đứng riêng (regex `/(?<![\w%])\d+(\.\d+)?(?![\w])/`) → `%d`, nên `LIMIT 100`, `COALESCE(MAX(id), 0) + 1` thành `LIMIT %d`, `COALESCE(MAX(id), %d) + %d` và shape vẫn ổn định; định danh có số bên trong (`wp2_x`, `utf8mb4`) giữ nguyên. Đây là lưới an toàn phòng ai đó truyền SQL đã prepare (`Redactor` vẫn chạy sau đó).
Trace data mới (`queue.latency_ms`, `queue.retry_count`) là số nguyên, đi qua `TraceRedaction::trace_context()` như hiện có.

### D10. Rustrak local
`compose.yaml` thêm service `rustrak` với `profiles: ["rustrak"]`, image `rustrak/rustrak-server:v0.38.1`, cổng `127.0.0.1:${EINV_RUSTRAK_PORT:-18099}:8080`, volume riêng, `RUSTRAK_TELEMETRY=off`, `RUSTRAK_N_PLUS_ONE_MIN_DURATION_MS=10` (query local nhanh). Script `scripts/rustrak-verify.sh`: đăng nhập, tạo project, in DSN dùng được từ container `wordpress` (`http://<key>@rustrak:8080/<id>`), chạy luồng tạo nháp bằng WP-CLI, rồi assert qua API (`/metrics`, `/issues?category=performance`, `/transactions`, `/monitors`). Không chạy trong CI.

## Risks / Trade-offs

- [Span DB làm transaction lớn: recovery sweep có thể sinh hàng trăm span] → SDK giới hạn 1000 span/transaction; chấp nhận, đó chính là dữ liệu N+1 cần thấy.
- [`SentryBackend` phình thêm trách nhiệm] → buffer metric và transaction deferred tách thành `MetricBuffer`, `DeferredTransactions`; `SentryBackend` chỉ điều phối.
- [Đếm retry trong `on_begin` thêm một truy vấn mỗi action tạo nháp] → chỉ khi giám sát bật và chỉ cho hook tạo nháp; truy vấn đã có index `invoice_id`.
- [Template của `$wpdb->update()` dựng tay có thể lệch SQL thật] → chỉ dùng cho tên/shape; test so sánh danh sách cột với mảng truyền vào.
- [Metric theo `error_code` không lấy mẫu có thể nhiều] → mỗi hóa đơn tối đa vài metric; buffer 100 và breaker giới hạn.
- [Budget 3 s cắt mất transaction khi server chậm] → transaction ưu tiên thấp nhất; event lỗi đã gửi trước.
- [Host không có finish-request mất toàn bộ trace request path] → đã chấp nhận ở brainstorm; tài liệu ghi rõ.
- [`mt_rand` lấy mẫu không mã hóa] → không cần bảo mật cho lấy mẫu.
- [Server Sentry khác không hiểu `trace_metric`] → envelope bị bỏ phía server; không ảnh hưởng plugin.

## Migration Plan

Không có migration DB. Option settings mới có mặc định khi thiếu. Rollback = cài lại bản trước; option `request_sample_rate` thừa vô hại và bị xóa khi gỡ cài đặt như các setting khác.

## Open Questions

Không có.
