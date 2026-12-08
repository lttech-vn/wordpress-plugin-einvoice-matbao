## 1. Backend: metric, deferred transaction, nested transaction query

Blocked by: none

- [x] 1.1 Thêm `MetricAttributes` (`src/Monitoring/MetricAttributes.php`): allowlist key và tập giá trị đóng (`error_code` theo `InvoiceErrorCode`, `endpoint` theo `MatbaoClient::ENDPOINTS`, `status_class`, `hook` theo hằng action của plugin), giá trị lạ → `other`, kết quả qua `Redactor::text()`; test đơn vị cho từng scenario của `Metric attribute values`
- [x] 1.2 Thêm hằng public `MatbaoClient::ENDPOINTS` (5 path) và dùng nó trong các lời gọi hiện có
- [x] 1.3 Mở rộng `Backend` với `metric()`, `set_transaction_data()`, `discard_deferred()`, `begin_send_budget()` và tham số `bool $deferred` cho `start_transaction()`; cập nhật mọi implementation test của `Backend`
- [x] 1.4 `MetricBuffer` (`src/Monitoring/MetricBuffer.php`) và `SentryBackend::metric()`: dựng `CounterMetric`/`DistributionMetric` với trace ID/span ID hiện tại, attribute `sentry.environment`, `sentry.release`, `site` + `MetricAttributes::normalize()`, buffer tối đa 100, gắn cờ `deferred` khi transaction đang mở là `deferred`; `flush()` gửi log rồi metric không `deferred`; `has_pending()` tính cả metric và transaction `deferred`; thêm file mới vào `SdkBoundaryTest::ALLOWED`
- [x] 1.5 `DeferredTransactions` (`src/Monitoring/DeferredTransactions.php`) và `SentryBackend`: transaction `deferred` (`setSampled(true)`, lúc đóng giữ `(tx, end timestamp, known)` tối đa 10), `send_deferred()` gửi metric `deferred` rồi finish từng transaction với end timestamp đã lưu và span hub trỏ về nó, `discard_deferred()` bỏ transaction và metric `deferred`; `set_transaction_data()` ghi vào trace context data; `begin_send_budget()` no-op (nối ở 6.1)
- [x] 1.6 `Monitor`: `metric()`, `set_transaction_data()`, `has_open_transaction()`, `start_transaction( …, bool $deferred = false )`; khi tắt không nạp SDK
- [x] 1.7 Thêm `SentrySink::metrics()` (items `trace_metric`) và test tích hợp với `SentrySink`: envelope `trace_metric` (header, item, attribute), metric không có `user.*`/`server.address`, metric khi tắt không nạp SDK, metric trong context đơn bị che giá trị người mua

## 2. Database spans and SQL shape

Blocked by: 1

- [ ] 2.0 `InvoiceRepository::describe()`: `%i` → tên bảng, literal trong nháy → `%s`, `= NULL` → `= %s`, danh sách placeholder trong `IN (…)` → một placeholder; test với template của `due_for_status_sync`, `record_matbao_status`, `touch_matbao_checked`
- [ ] 2.1 Thêm `SqlShape::of()` (`src/Monitoring/SqlShape.php`): literal trong nháy → `[filtered]`, token số đứng riêng → `%d`; test các scenario của `Database span values filtered`
- [ ] 2.2 `SentryBackend::span()` và `scrub_spans()` áp `SqlShape` cho span op `db*`
- [ ] 2.3 `InvoiceRepository`: helper private `query_span()` bọc mọi lời gọi `$wpdb` bằng span `db.sql.query` (template với tên bảng thật, `IN (%s)` cho danh sách động, template dựng từ tên cột cho `update()`/`insert()`), data `db.system`/`db.operation`
- [ ] 2.4 Test `TracingTest`: claim, attempts lặp có cùng description, không span DB nào chứa ID/giá trị, không span cho truy vấn WooCommerce, lỗi tạo span không làm claim chạy hai lần

## 3. Workflow spans, queue latency and invoice metrics

Blocked by: 1, 2

- [ ] 3.1 `DraftInvoiceWorkflow`: span `invoice.claim` và `invoice.build_payload`; tách `tries_in_cycle()` public static dùng chung với `tries()`
- [ ] 3.2 `DraftInvoiceWorkflow`: metric `einvoice.invoice.created` khi chuyển `draft_created`, `einvoice.invoice.failed` (`error_code`) trong `record_error()`
- [ ] 3.3 `LarkClient::send_text()`: span `lark.send` bao span `http.client` hiện có
- [ ] 3.4 `MatbaoClient::request()`: metric `einvoice.matbao.request.duration` (`endpoint`, `status_class`) đo quanh `wp_remote_request`, kể cả lỗi transport
- [ ] 3.5 `ActionSchedulerTracing::on_begin()`: `queue.latency_ms` từ schedule date, `queue.retry_count` cho hook tạo nháp, metric `einvoice.queue.latency`
- [ ] 3.6 Test tích hợp các scenario `Performance tracing`, `Queue latency and retries`, `Queue latency metric`, `Invoice outcome metrics`, `Mat Bao latency metric`

## 4. Status sync cron monitor

Blocked by: 1, 3

- [ ] 4.1 `MonitorSlug::for_host( $host, $job )` với prefix theo job, độ dài host ghim theo job (recovery 16, status-sync 12); slug recovery giữ nguyên
- [ ] 4.2 `Monitor::check_in()` nhận job, lịch status sync (1 giờ, margin 30, max runtime 20)
- [ ] 4.3 `ActionSchedulerTracing`: check-in cho `MatbaoStatusSync::ACTION`, không cho `StatusSyncBackoff::RETRY_ACTION`
- [ ] 4.4 Test `MonitorSlugTest`, `RecoveryMonitorTest` (thêm status sync): slug, `in_progress`/`ok`/`error`, lookup 503 vẫn `ok`, retry action không check-in, slug dài ≤ 50

## 5. Request sample rate setting and constant

Blocked by: none

- [x] 5.1 `Settings::request_sample_rate()` (mặc định 0.1) và lưu trong `save_monitoring()`
- [x] 5.2 `MonitoringConfig`: `request_sample_rate`, hằng `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE` (hợp lệ ghi đè, không hợp lệ bỏ qua + cờ cảnh báo)
- [x] 5.3 `SettingsController::save_monitoring()`: validate [0, 1], bỏ qua giá trị khi hằng ghi đè
- [x] 5.4 `SettingsPage::render_monitoring_panel()`: trường tỉ lệ request path, chỉ đọc + nhãn "Đặt trong wp-config", cảnh báo hằng không hợp lệ (chuỗi tiếng Việt qua text domain)
- [x] 5.5 Test `SettingsMonitoringRestTest`, `MonitoringConfigTest` cho các scenario mới của `Monitoring settings form` và `wp-config constants override the UI`

## 6. Send budget at shutdown

Blocked by: 1, 2, 4

- [ ] 6.1 `SendBudget` (`src/Monitoring/SendBudget.php`) với clock inject được; `SentryBackend::__construct()` nhận `?SendBudget` và truyền cho `WpHttpClient`; `WpHttpClient` nhận budget, dùng `min(TIMEOUT, remaining)` và `min(CONNECT_TIMEOUT, remaining)`, trả response `budget` mà không mở breaker khi hết
- [ ] 6.2 `Monitor::flush_at_shutdown()`: `has_pending` → `finish_response` (trả `bool`) → `discard_deferred` khi không đóng được → `begin_send_budget(3.0)` → `flush` → `send_deferred`
- [ ] 6.3 Test `WpHttpClientTest`, `ShutdownFlushTest`: tổng thời gian ≤ 3 s với server chậm (clock giả), transaction bị bỏ trước, hết budget không mở backoff, scenario cũ của `Monitoring never breaks invoicing` vẫn qua

## 7. Request path tracing

Blocked by: 1, 3, 5, 6

- [ ] 7.1 `RequestTracing::measure()` (`src/Monitoring/RequestTracing.php`): tắt → chạy thẳng; có transaction mở → span con; lấy mẫu theo `request_sample_rate` trước khi đụng backend (seam random inject được); được chọn → transaction `deferred` op `function.wp_hook`
- [ ] 7.2 Gắn vào `ClassicCheckout::save_to_order`, `BlocksCheckout::save_to_order`, `OrderChangeWatcher::flush` (theo từng đơn), `DraftInvoiceWorkflow::on_order_completed`, các filter của `OrderListInvoiceFilter`, bên trong `HookGuard::run` khi có
- [ ] 7.3 Test tích hợp các scenario `Request path tracing`, `Request path nested in a plugin transaction`, `Request path data sent after the response` (seam finish-request có/không, rate 0 không nạp SDK, 12 đơn → 10 transaction, giữ khi transaction khác đóng và thời lượng/trace header đúng qua luồng hook thật (mức backend đã test ở 1.7), lỗi vẫn gửi trên SAPI không có finish-request)

## 8. Rustrak dev service, docs and end-to-end checks

Blocked by: 3, 4, 7

- [ ] 8.1 `compose.yaml`: service `rustrak` profile `rustrak`, image `rustrak/rustrak-server:v0.38.1`, cổng `${EINV_RUSTRAK_PORT:-18099}`, volume riêng, `RUSTRAK_TELEMETRY=off`, `RUSTRAK_N_PLUS_ONE_MIN_DURATION_MS=10`; `.env.example` thêm `EINV_RUSTRAK_PORT`
- [ ] 8.2 `scripts/rustrak-verify.sh`: đăng nhập, tạo project, cấu hình DSN cho site, chạy luồng tạo nháp và status sync qua WP-CLI với fake Mắt Bão, assert qua API Rustrak (metric, issue N+1, transaction có data hàng đợi, check-in)
- [ ] 8.3 Smoke zip (`scripts/smoke-zip.sh`; `docker/smoke/sentry-sink.php` đã lưu mọi envelope, không cần sửa): kiểm tra thêm item `trace_metric` trong envelope từ zip đã scope
- [ ] 8.4 E2E `tests/e2e/army/monitoring.army.ts`: trường tỉ lệ request path lưu được và hiện chỉ đọc khi hằng đặt; ghi lại cache replay
- [ ] 8.5 Docs tiếng Việt: `docs/huong-dan-su-dung.md` (Rustrak ≥ 0.38.1, tỉ lệ request path, mất trace request path trên host không có finish-request, metric và cron mới), `docs/phat-trien.md` (module Monitoring mới, `SentrySink` cho metric, profile `rustrak` và script verify)
- [ ] 8.6 Chạy `./scripts/check.sh` và `scripts/rustrak-verify.sh`; ghi kết quả verify
