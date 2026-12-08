# Monitoring Performance Implementation Plan

> Executed via `/opsx-apply`, which chooses the executor.
> Spec reference: this change's `specs/` and `design.md`.

**Goal:** Đo sâu hiệu năng code của plugin cho Rustrak (span nội bộ, span DB, độ trễ hàng đợi, request path, metric, cron status sync) và giới hạn thời gian gửi lúc kết thúc request.

**Architecture:** Mọi thứ đi qua facade `Monitor` và interface `Backend`; `SentryBackend` là adapter điều phối, dùng hub riêng. Thêm các unit nhỏ một trách nhiệm: `MetricAttributes` (allowlist metric), `MetricBuffer` và `DeferredTransactions` (giữ metric/transaction chờ gửi, chứa kiểu SDK), `SqlShape` (lưới an toàn cho description span DB), `SendBudget` (deadline gửi), `RequestTracing` (lấy mẫu và mở mini-transaction request path). Transaction request path là `deferred`: giữ kèm end timestamp và chỉ gửi qua `send_deferred()` sau khi đóng response.

**Thứ tự chạy:** Task 1 ‖ Task 5 → Task 2 → Task 3 → Task 4 → Task 6 → Task 7 → Task 8 (các task sau Task 1 nối tiếp vì cùng sửa `Monitor.php`, `SentryBackend.php`, `ActionSchedulerTracing.php` hoặc `DraftInvoiceWorkflow.php`).

**Tech Stack:** PHP 8.2+, WordPress/WooCommerce, Action Scheduler, `sentry/sentry` 4.36.0 (scoped khi phát hành), PHPUnit + wp-phpunit, Rustrak v0.38.1 cho kiểm chứng E2E thủ công.

**Commands** (chạy trong stack của worktree, xem `docs/phat-trien.md`):
- `alias einv='docker-compose exec -T -w /var/www/html/wp-content/plugins/einvoice-matbao wordpress'`
- Test một file: `einv vendor/bin/phpunit -c phpunit.xml.dist --filter <TestClass>`
- Toàn bộ: `./scripts/check.sh`

## Global Constraints

- Không có giá trị SQL, PII người mua, credential, URL Lark hay DSN trong span, metric, attribute, trace data.
- Giám sát tắt → không nạp class `Sentry\…`, không request ra ngoài; tỉ lệ request path 0 → không nạp SDK do callback request path.
- Không dùng `\Sentry\trace_metrics()`, `\Sentry\init()`, `SentrySdk::getCurrentHub()` hay `MetricsAggregator` của SDK (hub toàn cục).
- Chỉ `SentryBackend`, `WpHttpClient`, `MetricBuffer` và `DeferredTransactions` được tham chiếu namespace `Sentry\` (`SdkBoundaryTest::ALLOWED`). `CounterMetric`/`DistributionMetric` là `@internal` trong SDK, chấp nhận vì SDK ghim 4.36.0 và scope.
- Lỗi lớp giám sát luôn bị nuốt qua `Monitor::guard`/`InternalFailure::report`; callback nghiệp vụ chạy đúng một lần.
- Tên/hằng: `einvoice.invoice.created`, `einvoice.invoice.failed`, `einvoice.matbao.request.duration`, `einvoice.queue.latency`, op `function.wp_hook`, op `db.sql.query`, hằng `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE`, setting `request_sample_rate` mặc định `0.1`, budget `3.0` giây, tối đa `10` transaction deferred và `100` metric buffer.
- Code comment, identifier, commit tiếng Anh; chuỗi UI tiếng Việt qua text domain `einvoice-matbao`; docs tiếng Việt.
- Không thêm dependency Composer/npm.

## Review Focus

- Truy vấn `search()` với danh sách status rỗng hoặc nhiều phần tử → description vẫn `IN (%s)`, không lộ giá trị (test trong Task 2).
- Callback request path chạy lồng nhau (REST → `woocommerce_update_order` → `on_order_completed`) → chỉ một transaction ngoài cùng, span con, `transaction_depth` cân bằng kể cả khi callback ném exception (test trong Task 7).
- `fastcgi_finish_request` ném exception → transaction deferred bị bỏ, log vẫn flush (test trong Task 6).
- Action Scheduler action có schedule `null`/`ActionScheduler_NullSchedule` hoặc ngày đến hạn ở tương lai (chạy thủ công) → `queue.latency_ms` = 0, không lỗi (test trong Task 3).
- `reconfigure()` khi đang có transaction deferred và metric chờ → bị bỏ, không gửi tới server cũ (test trong Task 1).

---

## Contracts

| Name | new / modified | Shape | public |
|---|---|---|---|
| `Backend::start_transaction` | modified | `start_transaction( string $name, string $op, array $known, bool $deferred = false ): void` | no |
| `Backend::metric` | new | `metric( string $type, string $name, float $value, string $unit, array $attrs, array $known ): void`; `$type` ∈ `'counter'`, `'distribution'`; `$unit` `''` = none | no |
| `Backend::set_transaction_data` | new | `set_transaction_data( array<string, int\|float\|string\|bool> $data ): void` — merge vào trace context data của transaction đang mở; không có transaction thì không làm gì | no |
| `Backend::discard_deferred` | new | `discard_deferred(): void` — bỏ transaction `deferred` và metric gắn cờ `deferred` | no |
| `Backend::send_deferred` | new | `send_deferred(): void` — gửi metric `deferred` rồi từng transaction `deferred` (`hub->setSpan($tx)`, `with_redactor($known, fn() => $tx->finish($end))`, `hub->setSpan(null)`); chỉ `Monitor::flush_at_shutdown()` gọi | no |
| `Backend::begin_send_budget` | new | `begin_send_budget( float $seconds ): void` (`INF` after the flush clears the budget; no new method) | no |
| `Backend::has_pending` | modified | true khi còn log, metric hoặc transaction `deferred` | no |
| `Backend::flush` | modified | gửi log rồi metric không `deferred`; KHÔNG gửi transaction `deferred` | no |
| `MetricFactory::build` | new | `static build( string $type, string $name, float $value, string $unit, array $attrs, Redactor $redactor, MonitoringConfig $config, TraceId $trace_id, SpanId $span_id ): Metric`; ném `InvalidArgumentException` khi type/unit lạ; thêm vào `SdkBoundaryTest::ALLOWED` | no |
| `MetricBuffer` | new | `add( Metric $metric, bool $deferred ): void` (giữ 100 mới nhất); `take( bool $deferred ): list<Metric>`; `drop_deferred(): void`; `is_empty(): bool` | no |
| `DeferredTransactions` | new | `hold( Transaction $tx, float $end, array<int, string> $known ): bool` (false khi đã đủ 10); `take(): list<array{tx: Transaction, end: float, known: array<int, string>}>` (`array<int, string>` thay `list<string>` vì phpcs từ chối `list<>` trong docblock tham số); `clear(): void`; `is_empty(): bool` | no |
| `SentryBackend::__construct` | modified | `__construct( MonitoringConfig $config, Redactor $redactor, ?HttpClientInterface $http = null, ?SendBudget $budget = null )` | no |
| `Monitor::start_transaction` | modified | `start_transaction( string $name, string $op, bool $deferred = false ): void` | no |
| `Monitor::metric` | new | `metric( string $type, string $name, float $value, string $unit = '', array $attrs = array() ): void` | no |
| `Monitor::set_transaction_data` | new | `set_transaction_data( array $data ): void` | no |
| `Monitor::has_open_transaction` | new | `has_open_transaction(): bool` (`transaction_depth > 0`, không chạm backend) | no |
| `Monitor::check_in` | modified | `check_in( string $status, ?string $id = null, ?float $duration = null, string $job = MonitorSlug::RECOVERY ): ?string` | no |
| `MetricAttributes::normalize` | new | `static normalize( array $attrs, Redactor $redactor ): array<string, string>`; hằng `KEYS = ['error_code','endpoint','status_class','hook']`, `OTHER = 'other'`, `STATUS_CLASSES = ['2xx','3xx','4xx','5xx','transport']`; tập `hook` = `DraftInvoiceWorkflow::ACTION`, `DraftInvoiceWorkflow::RECOVERY_ACTION`, `MatbaoStatusSync::ACTION`, `StatusSyncBackoff::RETRY_ACTION` | no |
| `InvoiceRepository::describe` | new (private) | `describe( string $sql, string ...$tables ): string` — `%i` → tên bảng theo thứ tự, literal trong nháy → `%s`, `= NULL` → `= %s`, `IN (%d,%d,…)`/`IN (%s,…)` → `IN (%d)`/`IN (%s)` | no |
| `MetricAttributes::status_class` | new | `static status_class( ?int $http_status ): string` (null → `transport`) | no |
| `SqlShape::of` | new | `static of( string $sql ): string` | no |
| `SendBudget` | new | `__construct( ?callable $now = null )`; `begin( float $seconds ): void`; `remaining(): ?float` (null = không có budget); `exhausted(): bool` (remaining ≤ 0.05) | no |
| `WpHttpClient::__construct` | modified | `__construct( ?callable $now = null, ?SendBudget $budget = null )` | no |
| `RequestTracing::measure` | new | `static measure( string $hook, callable $callback ): mixed`; seam test `static set_random_for_tests( ?\Closure $random ): void` (`Closure(): float` trong [0,1)) | no |
| `MonitorSlug::for_host` | modified | `for_host( string $host, string $job = self::RECOVERY ): string`; hằng `RECOVERY = 'recovery'`, `STATUS_SYNC = 'status-sync'`, `HOST_LENGTHS = [ RECOVERY => 16, STATUS_SYNC => 12 ]` | no |
| `MatbaoClient::ENDPOINTS` | new | `public const ENDPOINTS = ['/api/auth/login','/api/invoice/templates','/api/invoice/create-invoice','/api/invoice/invoice-detail-batch','/api/invoice/download-invoice']` | no |
| `DraftInvoiceWorkflow::tries_in_cycle` | new | `public static tries_in_cycle( InvoiceRepository $repository, InvoiceRecord $invoice ): int` | no |
| `MonitoringConfig` | modified | thêm `public readonly float $request_sample_rate`, `public readonly bool $request_rate_from_constant`, `public readonly bool $request_rate_constant_invalid`; hằng `REQUEST_SAMPLE_RATE_CONSTANT = 'EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE'` | yes (hằng wp-config) |
| Setting `request_sample_rate` | new | chuỗi số trong option settings, đọc bằng `Settings::request_sample_rate(): float` (mặc định 0.1, kẹp [0,1]); `Settings::save_monitoring( bool $enabled, float $rate, ?float $request_rate = null )` | no |
| Route `POST einvoice-matbao/v1/settings/monitoring` | modified | nhận thêm param `request_sample_rate` (số [0,1]); sai → notice lỗi, không ghi; bỏ qua khi hằng ghi đè | yes |
| Envelope item `trace_metric` | new | như `Sentry\Serializer\EnvelopItems\MetricsItem` của SDK 4.36 | no |
| Transaction trace data | new | `queue.latency_ms` (int ≥ 0), `queue.retry_count` (int, chỉ hook tạo nháp) | no |
| `SentrySink::metrics` | new (test support) | `metrics(): list<array{name: string, type: string, value: float, unit: ?string, trace_id: string, attributes: array<string, array{type: string, value: mixed}>}>` | no |
| compose profile `rustrak` | new | service `rustrak`, image `rustrak/rustrak-server:v0.38.1`, port `127.0.0.1:${EINV_RUSTRAK_PORT:-18099}:8080` | no |
| `scripts/rustrak-verify.sh` | new | không đối số; exit 0 khi mọi assert qua | no |

---

## Task 1: Backend metric and deferred transactions — implements 1

**Covers:** 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.7
**Difficulty:** Hard
**Blocked by:** none

**Files:**
- Create: `src/Monitoring/MetricAttributes.php`, `src/Monitoring/MetricBuffer.php`, `src/Monitoring/DeferredTransactions.php`, `tests/integration/Monitoring/MetricAttributesTest.php`, `tests/integration/Monitoring/MetricsTest.php`
- Modify: `src/Monitoring/Backend.php`, `src/Monitoring/SentryBackend.php`, `src/Monitoring/Monitor.php`, `src/Matbao/MatbaoClient.php` (chỉ thêm `ENDPOINTS` và dùng trong các lời gọi), `tests/integration/Support/SentrySink.php`, `tests/integration/Monitoring/SdkBoundaryTest.php` (`ALLOWED`), `tests/integration/Monitoring/MonitorTest.php`, `tests/integration/Monitoring/ShutdownFlushTest.php`, `tests/integration/Monitoring/HookFailureEventTest.php` (stub `Backend` thêm method mới)

**Interfaces:**
- Produces: `Backend::metric/set_transaction_data/discard_deferred/send_deferred/begin_send_budget`, `Backend::start_transaction(..., bool $deferred)`, `Monitor::metric/set_transaction_data/has_open_transaction`, `Monitor::start_transaction(..., bool $deferred)`, `MetricAttributes::normalize/status_class`, `MetricBuffer`, `DeferredTransactions`, `MatbaoClient::ENDPOINTS`, `SentrySink::metrics()` (xem Contracts).

- [ ] **Step 1:** Viết `MetricAttributesTest`: `test_unknown_key_dropped` (`order_id` biến mất), `test_unknown_error_code_becomes_other` (email → `other`), `test_known_error_code_kept` (`matbao_http`), `test_unknown_endpoint_becomes_other` (`/api/invoice/0312345678-001` → `other`), `test_hook_outside_plugin_becomes_other`, `test_status_class` (200→`2xx`, 503→`5xx`, null→`transport`).
- [ ] **Step 2:** Chạy `--filter MetricAttributesTest` → FAIL (class không tồn tại).
- [ ] **Step 3:** Thêm `MatbaoClient::ENDPOINTS` và thay các literal path trong `MatbaoClient` bằng hằng (path có query vẫn nối thêm query sau hằng). Viết `MetricAttributes` theo Contracts; `error_code` = `array_column( InvoiceErrorCode::cases(), 'value' )`.
- [ ] **Step 4:** Chạy lại → PASS.
- [ ] **Step 5:** Thêm `SentrySink::metrics()` (parse items type `trace_metric`, mỗi item payload có `items`). Viết `MetricsTest` (dùng `MonitoringFixture`, `SentrySink`): `test_counter_and_distribution_sent_as_trace_metric` (header `content_type` = `application/vnd.sentry.items.trace-metric+json`, `name`, `type`, `value`, `unit` = `millisecond`, attribute `sentry.environment`, `sentry.release`, `site`), `test_metric_has_no_user_or_server_address`, `test_metric_in_order_context_masks_buyer_value` (với `Monitor::with_order_context`, `error_code` = email người mua → attribute không chứa email), `test_metric_while_off_loads_no_sdk` (assert không class `Sentry\` mới trong `get_declared_classes()`, 0 request), `test_metric_carries_open_transaction_trace_id`, `test_buffer_keeps_last_100_metrics`, `test_reconfigure_drops_pending_metrics_and_deferred_transaction`.
- [ ] **Step 6:** Viết thêm trong `MetricsTest`: `test_deferred_transaction_not_sent_on_finish` (start deferred → finish → 0 transaction; `flush()` → vẫn 0; `send_deferred()` → 1 transaction, `sampled` dù `traces_sample_rate` = 0), `test_deferred_held_while_another_transaction_closes` (deferred đóng, rồi transaction thường start/finish → sink có transaction thường, chưa có deferred), `test_deferred_keeps_its_end_time_and_trace_header` (clock: đóng lúc t, `send_deferred()` lúc t+2s → `timestamp` của transaction ≈ t; header envelope `trace.trace_id` = `contexts.trace.trace_id`), `test_deferred_spans_masked_with_known_values_of_their_order` (span trong `with_order_context` chứa tên người mua → `[filtered]` dù gửi ngoài context), `test_at_most_ten_deferred_transactions_held` (12 → 10), `test_discard_deferred_drops_transactions_and_their_metrics` (metric ghi trong transaction deferred bị bỏ, metric ngoài giữ), `test_set_transaction_data_lands_in_trace_context`.
- [ ] **Step 7:** Chạy `--filter MetricsTest` → FAIL.
- [ ] **Step 8:** Mở rộng `Backend`, `SentryBackend`, `Monitor` theo Contracts và design D4/D5/D7. `SentryBackend`: metric dựng bằng `new CounterMetric|DistributionMetric( $name, $value, TraceId, SpanId, $attrs, microtime(true), $unit === '' ? null : Unit::{$unit}() )` với TraceId/SpanId từ span hiện tại hoặc propagation context; envelope gửi bằng `$this->hub->captureEvent( Event::createMetrics()->setMetrics( $metrics ) )` trong `with_redactor( $known )`; trace header của envelope đi qua `scrub_logs_event` (mở rộng điều kiện sang `EventType::metrics()`). `close_transaction()` của transaction không deferred gọi `flush()` (log + metric không deferred) trước như hiện có; transaction deferred khi đóng chỉ được `DeferredTransactions::hold( $tx, microtime(true), $this->trace_known )`, rồi `hub->setSpan(null)` và xóa `trace_known`; `send_deferred()` theo Contracts. `begin_send_budget()` là no-op ở task này; Task 6 nối nó với `SendBudget`. `Monitor::reconfigure()` gọi `discard_deferred()` trên backend cũ trước khi bỏ nó.
- [ ] **Step 9:** Cập nhật stub `Backend` trong `MonitorTest`, `ShutdownFlushTest`, `HookFailureEventTest` (method mới không làm gì).
- [ ] **Step 10:** Thêm `MetricBuffer.php`, `DeferredTransactions.php` vào `SdkBoundaryTest::ALLOWED`. Chạy `--filter 'MetricsTest|MetricAttributesTest|MonitorTest|ShutdownFlushTest|HookFailureEventTest|SdkBoundaryTest|MonitorIsolationTest'` → PASS; chạy `einv composer analyse` → 0 lỗi.
- [ ] **Step 11:** Commit `feat(monitoring): send trace metrics and deferred transactions through the plugin hub`.

---

## Task 2: Database spans and SQL shape — implements 2

**Covers:** 2.1, 2.2, 2.3, 2.4
**Difficulty:** Normal
**Blocked by:** Task 1

**Files:**
- Create: `src/Monitoring/SqlShape.php`, `tests/integration/Monitoring/SqlShapeTest.php`, `tests/integration/Monitoring/DatabaseSpanTest.php`, `tests/integration/InvoiceRepositoryDescribeTest.php`
- Modify: `src/Monitoring/SentryBackend.php` (`span()`, `scrub_spans()`), `src/Invoice/InvoiceRepository.php`

**Interfaces:**
- Consumes: `Monitor::span()` (có sẵn).
- Produces: `SqlShape::of( string ): string`; `InvoiceRepository::describe()` (private, test qua reflection); mọi method public của `InvoiceRepository` tạo span `db.sql.query`.

- [ ] **Step 0:** `InvoiceRepositoryDescribeTest` (gọi `describe()` qua `ReflectionMethod`): `test_status_sync_template_has_no_quotes` (template của `due_for_status_sync` với 3 status cuối → chứa `matbao_invoice_id <> %s`, `NOT IN (%d)`, không có `'`), `test_record_status_case_literals_become_placeholders` (`CASE WHEN error_code IN ('a','b') THEN '' ELSE x END`, `col = NULL` → `IN (%s)`, `THEN %s`, `= %s`), `test_touch_checked_in_list_collapses` (5 và 1 ID → cùng `IN (%d)`), `test_described_templates_survive_sql_shape` (`SqlShape::of( describe( … ) )` không phải `[filtered]` cho mọi template của repository).

- [ ] **Step 1:** `SqlShapeTest`: `test_quoted_literal_filters_whole_description` (`SELECT * FROM wp_x WHERE email = 'a@b.vn'` → `[filtered]`; nháy kép cũng vậy), `test_standalone_numbers_become_placeholders` (`SELECT * FROM wp2_x WHERE id = 901399 LIMIT 100` → `SELECT * FROM wp2_x WHERE id = %d LIMIT %d`), `test_template_unchanged` (chuỗi chỉ có `%d`/`%s` giữ nguyên), `test_identifiers_with_digits_kept` (`utf8mb4`, `wp2_x`), `test_coalesce_shape` (`COALESCE(MAX(id), 0) + 1` → `COALESCE(MAX(id), %d) + %d`).
- [ ] **Step 2:** Chạy → FAIL.
- [ ] **Step 3:** Viết `SqlShape::of()`: nếu `preg_match( '/[\'"]/' )` → `'[filtered]'`; ngược lại `preg_replace( '/(?<![\w%])\d+(?:\.\d+)?(?!\w)/', '%d', $sql )`.
- [ ] **Step 4:** Chạy → PASS.
- [ ] **Step 5:** `DatabaseSpanTest` (extends `InvoiceWorkflowTestCase`, `MonitoringFixture`, `SentrySink`, `traces_sample_rate` 1.0, chạy action tạo nháp thật qua Action Scheduler như `TracingTest`): `test_claim_traced_as_template` (description đúng `UPDATE {$wpdb->prefix}einvoice_matbao_invoice SET status = %s, updated_at = %s WHERE id = %d AND status = %s`, data `db.system` = `mysql`, `db.operation` = `UPDATE`), `test_no_db_span_contains_order_or_invoice_id` (duyệt mọi span `db*`, không chứa order ID, invoice ID, reference, buyer name), `test_attempt_reads_share_one_description` (recovery sweep 8 hóa đơn → 8 span cùng `SELECT * FROM {prefix}einvoice_matbao_attempt WHERE invoice_id = %d ORDER BY id`), `test_woocommerce_queries_not_traced` (mọi span `db*` có description chứa `einvoice_matbao_`), `test_search_in_list_has_stable_shape` (`search()` với 1 và 3 status → cùng description chứa `IN (%s)`), `test_prepared_sql_span_filtered` (`Monitor::span( 'db.sql.query', "… = 'a@b.vn'", … )` → `[filtered]`), `test_span_failure_runs_claim_once` (backend `span()` ném trước khi gọi callback → `claim()` vẫn trả true đúng một lần, row đổi trạng thái một lần).
- [ ] **Step 6:** Chạy → FAIL.
- [ ] **Step 7:** `SentryBackend::span()` và `scrub_spans()`: khi op bắt đầu bằng `db`, description qua `SqlShape::of()` trước `Redactor::text()`. `InvoiceRepository`: private `query_span( \Closure $description, callable $query ): mixed` — khi `! Monitor::is_active()` chạy `$query()` thẳng (không dựng description); ngược lại gọi `Monitor::span( 'db.sql.query', $description(), $query, static fn(): array => array( 'db.system' => 'mysql', 'db.operation' => … ) )`. Description = `describe()` của chính chuỗi truyền cho `prepare()`; `update()`/`insert()` dùng template dựng từ `array_keys()` của mảng cột (`UPDATE t SET a = %s, b = %s WHERE id = %d`, `INSERT INTO t (a, b) VALUES (%s, %s)`).
- [ ] **Step 8:** Chạy `--filter 'DatabaseSpanTest|SqlShapeTest|InvoiceRepositoryDescribeTest|InvoiceRepositoryTest|MatbaoStatusSyncTest|TracingTest|ScrubberTest'` → PASS; `einv composer lint analyse`.
- [ ] **Step 9:** Commit `feat(monitoring): trace invoice repository queries as value-free SQL templates`.

---

## Task 3: Workflow spans, queue latency and invoice metrics — implements 3

**Covers:** 3.1, 3.2, 3.3, 3.4, 3.5, 3.6
**Difficulty:** Hard
**Blocked by:** Task 1, Task 2

**Files:**
- Create: `tests/integration/Monitoring/WorkflowPerformanceTest.php`
- Modify: `src/Invoice/DraftInvoiceWorkflow.php`, `src/Lark/LarkClient.php`, `src/Matbao/MatbaoClient.php`, `src/Monitoring/ActionSchedulerTracing.php`

**Interfaces:**
- Consumes: `Monitor::metric`, `Monitor::set_transaction_data`, `MetricAttributes::status_class`, `MatbaoClient::ENDPOINTS` (Task 1); span DB (Task 2).
- Produces: `DraftInvoiceWorkflow::tries_in_cycle()`.

- [ ] **Step 1:** `WorkflowPerformanceTest` (cùng khung `TracingTest`): `test_draft_run_has_internal_and_db_spans` (span `invoice.claim`, `invoice.build_payload`, ≥ 1 `db.sql.query`, span `/api/auth/login`, `/api/invoice/create-invoice`), `test_lark_send_wraps_webhook_span` (cấu hình Lark tiến độ bằng `LarkFixture`; span `lark.send` là cha của `POST lark-webhook`), `test_late_retry_has_latency_and_retry_count` (tạo 2 attempt `failed` trong chu kỳ, lên lịch action đến hạn `time() - 4`; `queue.latency_ms` ≥ 4000 và < 5500 vì ngày đến hạn của Action Scheduler có độ phân giải 1 giây, `queue.retry_count` = 2), `test_latency_metric_without_sampling` (`traces_sample_rate` 0, recovery sweep đến hạn `time() - 1`: 0 transaction, metric `einvoice.queue.latency` attribute `hook` = `einvoice_matbao_recover_stuck_invoices`), `test_future_or_missing_schedule_latency_zero`, `test_draft_created_counted` (rate 0 → `einvoice.invoice.created` = 1 và `einvoice.matbao.request.duration` `endpoint` `/api/invoice/create-invoice`, `status_class` `2xx`), `test_failure_counted_by_error_code` (create-invoice 503 → `einvoice.invoice.failed` `error_code` = `matbao_http`), `test_transport_failure_latency` (`fake_create_invoice_timeout()` → `status_class` = `transport`), `test_metric_in_action_trace` (trace_id metric = trace_id transaction), `test_metrics_while_off_load_no_sdk`.
- [ ] **Step 2:** Chạy → FAIL.
- [ ] **Step 3:** `DraftInvoiceWorkflow`: span `Monitor::span( 'function', 'invoice.claim', … )` quanh `find_by_order` + `claim` trong `claim_and_send()`; span `'invoice.build_payload'` quanh `$this->builder->build()` (giữ nguyên bắt `InvoiceDataError` bên ngoài span); `tries_in_cycle()` chứa logic hiện có của `tries()`, `tries()` gọi nó; `Monitor::metric( 'counter', 'einvoice.invoice.created', 1 )` cạnh `announce_draft_created()`; `Monitor::metric( 'counter', 'einvoice.invoice.failed', 1, '', array( 'error_code' => $code->value ) )` đầu `record_error()`.
- [ ] **Step 4:** `LarkClient::send_text()`: bọc thân hàm trong `Monitor::span( 'function', 'lark.send', … )`. `MatbaoClient::request()`: đo `hrtime(true)` quanh `wp_remote_request` bên trong closure của span, sau đó `Monitor::metric( 'distribution', 'einvoice.matbao.request.duration', $ms, 'millisecond', array( 'endpoint' => explode( '?', $path, 2 )[0], 'status_class' => MetricAttributes::status_class( is_wp_error( $response ) ? null : $status ) ) )`.
- [ ] **Step 5:** `ActionSchedulerTracing::on_begin()`: sau `start_transaction`, tách private method `queue_data( ActionScheduler_Action $action, string $hook, ?int $order_id ): array` tính `queue.latency_ms` = `max( 0, (int) round( ( microtime(true) - $due ) * 1000 ) )` với `$due` từ `$action->get_schedule()->get_date()?->getTimestamp()` (null → 0 latency) và `queue.retry_count` qua `tries_in_cycle()` khi hook là `DraftInvoiceWorkflow::ACTION` và có hóa đơn; gọi `Monitor::set_transaction_data()` và `Monitor::metric( 'distribution', 'einvoice.queue.latency', $ms, 'millisecond', array( 'hook' => $hook ) )`.
- [ ] **Step 6:** Chạy `--filter 'WorkflowPerformanceTest|TracingTest|WorkflowMonitoringTest|DraftInvoiceRetryTest|ProgressNotificationTest|MatbaoLookupTest'` → PASS; `einv composer lint analyse`.
- [ ] **Step 7:** Commit `feat(monitoring): trace workflow steps, queue latency and invoice metrics`.

---

## Task 4: Status sync cron monitor — implements 4

**Covers:** 4.1, 4.2, 4.3, 4.4
**Difficulty:** Normal
**Blocked by:** Task 1, Task 3 (cùng sửa `ActionSchedulerTracing::on_begin`)

**Files:**
- Modify: `src/Monitoring/MonitorSlug.php`, `src/Monitoring/Monitor.php` (`check_in`, lịch), `src/Monitoring/ActionSchedulerTracing.php` (chỉ nhánh check-in trong `on_begin`/`close`), `tests/integration/Monitoring/MonitorSlugTest.php`, `tests/integration/Monitoring/RecoveryMonitorTest.php`, `tests/integration/MatbaoStatusSyncTest.php`

**Interfaces:**
- Consumes: không gì mới ngoài `Backend` của Task 1.
- Produces: `MonitorSlug::RECOVERY`, `MonitorSlug::STATUS_SYNC`, `Monitor::check_in( …, string $job )`.

- [ ] **Step 1:** `MonitorSlugTest`: `test_status_sync_slug` (`shop.example.vn` → `einvoice-matbao-status-sync-shop-example-` + `substr( sha1( 'shop.example.vn' ), 0, 8 )`), `test_status_sync_long_host_within_50`, `test_recovery_slug_unchanged` (các test hiện có giữ nguyên). `RecoveryMonitorTest`: `test_status_sync_run_checks_in` (`in_progress` có `monitor_config.schedule` interval 1 `hour`, rồi `ok` có `duration`), `test_status_sync_failure_checks_in_error`, `test_status_sync_lookup_503_still_ok`, `test_status_sync_retry_action_has_no_check_in` (`StatusSyncBackoff::RETRY_ACTION`).
  - Lệch plan: `test_status_sync_lookup_503_still_ok` nằm ở `MatbaoStatusSyncTest` thay vì `RecoveryMonitorTest`, vì cần helper `draft()` và `fail_lookups()` (private) của file đó.
- [ ] **Step 2:** Chạy → FAIL.
- [ ] **Step 3:** `MonitorSlug::for_host( $host, $job )`: prefix `'einvoice-matbao-' . $job . '-'`, độ dài host = `HOST_LENGTHS[ $job ]` (recovery 16, status-sync 12). `Monitor`: `CHECK_IN_SCHEDULES` keyed by job (recovery giữ nguyên; status-sync `interval 1`, `unit hour`, `checkin_margin 30`, `max_runtime 20`, `failure_issue_threshold 2`, `recovery_threshold 1`, `timezone UTC`), slug tính theo job. `ActionSchedulerTracing`: `$runs[...]['job']` = `MonitorSlug::RECOVERY` cho `RECOVERY_ACTION`, `MonitorSlug::STATUS_SYNC` cho `MatbaoStatusSync::ACTION`, null cho hook khác.
- [ ] **Step 4:** Chạy `--filter 'MonitorSlugTest|RecoveryMonitorTest|MatbaoStatusSyncTest'` → PASS.
- [ ] **Step 5:** Commit `feat(monitoring): add the status sync cron monitor`.

---

## Task 5: Request sample rate setting and constant — implements 5

**Covers:** 5.1, 5.2, 5.3, 5.4, 5.5
**Difficulty:** Normal
**Blocked by:** none

**Files:**
- Modify: `src/Settings.php`, `src/Monitoring/MonitoringConfig.php`, `src/Admin/SettingsController.php` (`save_monitoring`), `src/Admin/SettingsPage.php` (`render_monitoring_panel`), `tests/integration/SettingsMonitoringRestTest.php`, `tests/integration/Monitoring/MonitoringConfigTest.php`

**Interfaces:**
- Produces: `Settings::request_sample_rate()`, `MonitoringConfig::$request_sample_rate`, `$request_rate_from_constant`, `$request_rate_constant_invalid`, `MonitoringConfig::REQUEST_SAMPLE_RATE_CONSTANT`.

- [ ] **Step 1:** Test: `test_default_request_sample_rate_is_point_one`, `test_request_rate_out_of_range_rejected` (-0.1 → notice lỗi, giá trị cũ giữ), `test_request_rate_saved` (0.25), `test_request_rate_constant_wins` (hằng 0 qua filter `einvoice_matbao_monitoring_constants`, UI 1.0 → config 0, form có `readonly`/nhãn "Đặt trong wp-config", POST giá trị khác không đổi option), `test_invalid_request_rate_constant_ignored` (`"cao"` → config dùng UI 0.2, form có cảnh báo), `test_existing_save_without_request_rate_keeps_it` (POST cũ không có trường → giá trị lưu giữ nguyên).
- [ ] **Step 2:** Chạy → FAIL.
- [ ] **Step 3:** Hiện thực theo Contracts và design D6; `MonitoringConfig::constants()` đọc thêm hằng mới; hằng hợp lệ khi `is_numeric` và trong [0, 1]. Form: input `name="request_sample_rate"` `type="number" min="0" max="1" step="any"`, nhãn "Tỉ lệ lấy mẫu checkout/lưu đơn", mô tả ngắn tiếng Việt rằng dữ liệu này chỉ gửi trên máy chủ hỗ trợ đóng response sớm (PHP-FPM, LiteSpeed).
- [ ] **Step 4:** Chạy `--filter 'SettingsMonitoringRestTest|MonitoringConfigTest|SettingsPageTest'` → PASS; `bun run build` nếu class Tailwind mới (kiểm tra `docs/phat-trien.md`).
- [ ] **Step 5:** Commit `feat(monitoring): add the request path sample rate setting and constant`.

---

## Task 6: Send budget at shutdown — implements 6

**Covers:** 6.1, 6.2, 6.3
**Difficulty:** Normal
**Blocked by:** Task 1, Task 2, Task 4 (cùng sửa `SentryBackend.php`, `Monitor.php`)

**Files:**
- Create: `src/Monitoring/SendBudget.php`, `tests/integration/Monitoring/SendBudgetTest.php`
- Modify: `src/Monitoring/WpHttpClient.php`, `src/Monitoring/SentryBackend.php` (constructor truyền `SendBudget` cho `WpHttpClient`, `begin_send_budget`), `src/Monitoring/Monitor.php` (`flush_at_shutdown`), `tests/integration/Monitoring/WpHttpClientTest.php`, `tests/integration/Monitoring/ShutdownFlushTest.php`

**Interfaces:**
- Consumes: `Backend::discard_deferred/begin_send_budget/has_pending` (Task 1).
- Produces: `SendBudget`, `WpHttpClient::__construct( ?callable $now, ?SendBudget $budget )`, `SentryBackend::__construct( …, ?SendBudget $budget = null )`.

- [ ] **Step 1:** `SendBudgetTest` (clock giả): `test_no_budget_means_null_remaining`, `test_remaining_counts_down`, `test_exhausted_below_fifty_ms`. `WpHttpClientTest`: `test_budget_caps_timeout_and_connect_timeout` (remaining 1.2 → `timeout` 1.2, `connect_timeout` 1.2 qua hook `requests-requests.before_request`), `test_exhausted_budget_sends_nothing_and_keeps_breaker_closed` (response body `einvoice_matbao_monitoring_budget`; 10 giây sau request khác gửi được). `ShutdownFlushTest`: `test_slow_server_total_under_three_seconds` (dựng `new SentryBackend( $config, new Scrubber(), $http_with_fake_clock, new SendBudget( $clock ) )` và `Monitor::reset_for_tests( $backend, $finish )`; mỗi POST tăng clock 2 s; log, metric, 2 transaction deferred; tổng ≤ 3 s, transaction không gửi), `test_no_finish_request_discards_deferred_but_sends_logs`, `test_throwing_finish_discards_deferred_and_flushes`, các test hiện có vẫn qua.
- [ ] **Step 2:** Chạy → FAIL.
- [ ] **Step 3:** Hiện thực theo Contracts và design D7. `Monitor::finish_response()` trả `bool` (đã gọi được finish-request hay chưa); `flush_at_shutdown()`: `$pending = has_pending()`; nếu `$pending` thì `$closed = guard( finish_response )`; nếu không `true === $closed` thì `guard( discard_deferred )`; `guard( begin_send_budget( 3.0 ) )`; `guard( flush )`; `guard( send_deferred )` — mỗi bước một guard riêng.
- [ ] **Step 4:** Chạy `--filter 'SendBudgetTest|WpHttpClientTest|ShutdownFlushTest|MonitorTest'` → PASS.
- [ ] **Step 5:** Commit `feat(monitoring): bound the shutdown flush with a total send budget`.

---

## Task 7: Request path tracing — implements 7

**Covers:** 7.1, 7.2, 7.3
**Difficulty:** Hard
**Blocked by:** Task 1, Task 3 (cùng sửa `DraftInvoiceWorkflow.php`), Task 5, Task 6

**Files:**
- Create: `src/Monitoring/RequestTracing.php`, `tests/integration/Monitoring/RequestTracingTest.php`
- Modify: `src/Checkout/ClassicCheckout.php`, `src/Checkout/BlocksCheckout.php`, `src/Invoice/OrderChangeWatcher.php`, `src/Invoice/DraftInvoiceWorkflow.php` (`on_order_completed` only), `src/Admin/OrderListInvoiceFilter.php`

**Interfaces:**
- Consumes: `Monitor::is_active/has_open_transaction/start_transaction( …, true )/finish_transaction/span`, `MonitoringConfig::$request_sample_rate`, seam finish-request của `Monitor::reset_for_tests`.
- Produces: `RequestTracing::measure()`, `RequestTracing::set_random_for_tests()`.

- [ ] **Step 1:** `RequestTracingTest`: `test_classic_checkout_sampled` (rate 1.0, finish-request seam có → transaction `woocommerce_checkout_create_order` op `function.wp_hook`), `test_blocks_checkout_sampled`, `test_request_rate_zero_loads_no_sdk` (rate 0, checkout Blocks: không class `Sentry\` mới, 0 request), `test_independent_of_action_sample_rate` (`traces_sample_rate` 1.0, request 0, lưu đơn admin → không transaction `woocommerce_update_order`), `test_nested_in_rest_request_is_child_span` (route resend làm chạy `woocommerce_update_order` → span con trong transaction route, không transaction riêng), `test_nested_in_unsampled_rest_request_sends_nothing`, `test_sent_after_response_on_fpm` (thứ tự: finish-request được gọi trước request tới sink), `test_dropped_without_finish_request`, `test_error_still_reported_without_finish_request` (callback ném → issue có, transaction không), `test_twelve_orders_send_ten_transactions`, `test_held_while_action_transaction_closes` (giữ transaction checkout, chạy một action AS của plugin trong cùng request → sink có transaction action, transaction checkout chỉ xuất hiện sau `flush_at_shutdown`), `test_held_transaction_keeps_its_own_timing` (clock: callback 50 ms, shutdown sau 2 s → duration < 1 s, header `trace_id` trùng), `test_depth_balanced_when_callback_throws` (sau exception, `Monitor::has_open_transaction()` false), `test_order_list_filter_traced`.
- [ ] **Step 2:** Chạy → FAIL.
- [ ] **Step 3:** `RequestTracing::measure()` theo design D5 (op hằng `function.wp_hook`; `finish_transaction( 'internal_error' )` trong `catch` rồi rethrow, `finish_transaction()` khi thành công; lấy mẫu `random() < rate` với `random` mặc định `mt_rand() / ( mt_getrandmax() + 1 )`; đọc rate bằng `MonitoringConfig::current()` trong `try`, lỗi → chạy callback không đo).
- [ ] **Step 4:** Gắn: `ClassicCheckout::save_to_order` và `BlocksCheckout::save_to_order` bọc closure bên trong `HookGuard::run( HOOK, fn() => RequestTracing::measure( HOOK, … ) )`; `OrderChangeWatcher::flush` bọc mỗi `self::check( $order_id )` bằng `RequestTracing::measure( 'woocommerce_update_order', … )` (giữ `try/catch` hiện có bên ngoài); `DraftInvoiceWorkflow::on_order_completed` bọc thân bằng `measure( 'woocommerce_order_status_completed', … )`; `OrderListInvoiceFilter` bọc thân của 4 filter query/clause bên trong `HookGuard::run` bằng `measure()` với tên hook tương ứng.
- [ ] **Step 5:** Chạy `--filter 'RequestTracingTest|ClassicCheckoutBuyerTest|BlocksCheckoutBuyerTest|PostDraftOrderChangeTest|OrderListInvoiceFilterTest|HookFailureEventTest|DraftInvoiceWorkflowTest'` → PASS; `einv composer lint analyse`.
- [ ] **Step 6:** Commit `feat(monitoring): trace plugin hooks on the request path with their own sample rate`.

---

## Task 8: Rustrak dev service, docs and end-to-end checks — implements 8

**Covers:** 8.1, 8.2, 8.3, 8.4, 8.5, 8.6
**Difficulty:** Normal
**Blocked by:** Task 3, Task 4, Task 7

**Files:**
- Create: `scripts/rustrak-verify.sh`
- Modify: `compose.yaml`, `.env.example`, `scripts/smoke-zip.sh`, `tests/e2e/army/monitoring.army.ts` (+ cache replay trong `tests/e2e/army-cache/`), `docs/huong-dan-su-dung.md`, `docs/phat-trien.md`

**Interfaces:**
- Consumes: mọi thứ từ Task 1–7.

- [ ] **Step 1:** `compose.yaml`: service `rustrak` (`profiles: ["rustrak"]`, image `rustrak/rustrak-server:v0.38.1`, `ports: ["127.0.0.1:${EINV_RUSTRAK_PORT:-18099}:8080"]`, volume `rustrak`, env `SESSION_SECRET_KEY` cố định chỉ cho dev, `CREATE_SUPERUSER=dev@example.com:devpassword123`, `PUBLIC_URL=http://rustrak:8080`, `RUSTRAK_TELEMETRY=off`, `RUSTRAK_N_PLUS_ONE_MIN_DURATION_MS=10`, healthcheck HTTP `/`). `.env.example` thêm `EINV_RUSTRAK_PORT=18099`. Kiểm tra `docker-compose config` hợp lệ và `docker-compose up -d` (không profile) không khởi động `rustrak`.
- [ ] **Step 2:** `scripts/rustrak-verify.sh` (bash, `set -euo pipefail`): `docker-compose --profile rustrak up -d --wait rustrak`; đăng nhập `POST /auth/login` (cookie jar trong `mktemp -d`), tạo project `einv-verify-<epoch>`, lấy DSN; đặt hằng DSN/enabled/`EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE=1` bằng `wp config set`; dùng fake Mắt Bão của `tests/e2e` để chạy: tạo đơn completed, `wp action-scheduler run`, recovery sweep có ≥ 5 hóa đơn, `einvoice_matbao_status_sync`; rồi assert qua API: `/api/projects/<id>/metrics` có 4 metric, `/issues?category=performance` có ≥ 1 issue N+1 với title chứa `einvoice_matbao_attempt`, transaction `einvoice_matbao_create_draft` có `queue.latency_ms`, monitor status sync có check-in `ok`; dọn hằng ở `trap`. In từng assert PASS/FAIL, exit ≠ 0 khi có FAIL.
- [ ] **Step 3:** `scripts/smoke-zip.sh`: trong khối `wp eval`, ghi `Monitor::metric( 'counter', 'einvoice.invoice.created', 1 )` trước `Monitor::flush()` và thêm `"\"type\":\"trace_metric\""` vào danh sách item phải có.
- [ ] **Step 4:** `monitoring.army.ts`: test lưu tỉ lệ request path 0.3 rồi mở lại form thấy 0.3; test hằng ghi đè (qua seam hiện có của suite) hiện chỉ đọc kèm "Đặt trong wp-config". Ghi cache theo skill `e2e-army-testing`.
- [ ] **Step 5:** Docs: `docs/huong-dan-su-dung.md` mục Giám sát lỗi — Rustrak tối thiểu v0.38.1 cho Metrics/N+1, tỉ lệ request path và hằng, host không có `fastcgi_finish_request`/`litespeed_finish_request` không gửi trace checkout, danh sách metric và monitor status sync. `docs/phat-trien.md` mục Monitoring — `MetricAttributes`, `SqlShape`, `SendBudget`, `RequestTracing`, transaction deferred, `SentrySink::metrics()`, profile `rustrak` và `scripts/rustrak-verify.sh`.
- [ ] **Step 6:** Chạy `./scripts/check.sh` → mọi job PASS; chạy `scripts/rustrak-verify.sh` → mọi assert PASS; chạy `scripts/build-zip.sh` rồi `scripts/smoke-zip.sh dist/einvoice-matbao-*.zip` → PASS.
- [ ] **Step 7:** Commit `chore(monitoring): add a pinned Rustrak dev service, verification script and docs`.

---

## Scenario → test

**Database spans without values**
- Claim query traced as a template → `DatabaseSpanTest::test_claim_traced_as_template`, `test_no_db_span_contains_order_or_invoice_id`
- Repeated query has one shape → `DatabaseSpanTest::test_attempt_reads_share_one_description`
- WooCommerce query not traced → `DatabaseSpanTest::test_woocommerce_queries_not_traced`

**Database span values filtered**
- Prepared SQL never sent → `SqlShapeTest::test_quoted_literal_filters_whole_description`, `DatabaseSpanTest::test_prepared_sql_span_filtered`
- Numeric value never sent → `SqlShapeTest::test_standalone_numbers_become_placeholders`

**Queue latency and retries**
- Late retry → `WorkflowPerformanceTest::test_late_retry_has_latency_and_retry_count`

**Queue latency metric**
- Latency metric without sampling → `WorkflowPerformanceTest::test_latency_metric_without_sampling`

**Request path tracing**
- Checkout sampled → `RequestTracingTest::test_classic_checkout_sampled`
- Request rate zero → `RequestTracingTest::test_request_rate_zero_loads_no_sdk`
- Blocks checkout sampled → `RequestTracingTest::test_blocks_checkout_sampled`
- Independent of the action sample rate → `RequestTracingTest::test_independent_of_action_sample_rate`

**Request path nested in a plugin transaction**
- Nested in a REST request → `RequestTracingTest::test_nested_in_rest_request_is_child_span`
- Nested in an unsampled REST request → `RequestTracingTest::test_nested_in_unsampled_rest_request_sends_nothing`

**Request path data sent after the response**
- Checkout on PHP-FPM → `RequestTracingTest::test_sent_after_response_on_fpm`
- Checkout on mod_php → `RequestTracingTest::test_dropped_without_finish_request`
- At most ten held transactions → `RequestTracingTest::test_twelve_orders_send_ten_transactions`, `MetricsTest::test_at_most_ten_deferred_transactions_held`
- Held while another transaction closes → `RequestTracingTest::test_held_while_action_transaction_closes`, `MetricsTest::test_deferred_held_while_another_transaction_closes`
- Held transaction keeps its own timing → `RequestTracingTest::test_held_transaction_keeps_its_own_timing`, `MetricsTest::test_deferred_keeps_its_end_time_and_trace_header`
- Error still reported on mod_php → `RequestTracingTest::test_error_still_reported_without_finish_request`

**Invoice outcome metrics**
- Draft created counted → `WorkflowPerformanceTest::test_draft_created_counted`
- Failure counted by error code → `WorkflowPerformanceTest::test_failure_counted_by_error_code`
- Metrics while off → `WorkflowPerformanceTest::test_metrics_while_off_load_no_sdk`, `MetricsTest::test_metric_while_off_loads_no_sdk`

**Mat Bao latency metric**
- Create-invoice latency → `WorkflowPerformanceTest::test_draft_created_counted`
- Transport failure latency → `WorkflowPerformanceTest::test_transport_failure_latency`
- Metric in the action trace → `WorkflowPerformanceTest::test_metric_in_action_trace`, `MetricsTest::test_metric_carries_open_transaction_trace_id`

**Metric attribute allowlist**
- Extra attribute dropped → `MetricAttributesTest::test_unknown_key_dropped`
- No user or server data → `MetricsTest::test_metric_has_no_user_or_server_address`

**Metric attribute values**
- Unknown error code → `MetricAttributesTest::test_unknown_error_code_becomes_other`
- Unknown endpoint → `MetricAttributesTest::test_unknown_endpoint_becomes_other`

**Status sync cron monitor**
- Sync runs → `RecoveryMonitorTest::test_status_sync_run_checks_in`, `MonitorSlugTest::test_status_sync_slug`
- Sync fails → `RecoveryMonitorTest::test_status_sync_failure_checks_in_error`
- Lookup errors still ok → `MatbaoStatusSyncTest::test_status_sync_lookup_503_still_ok`
- Sync retry action has no check-in → `RecoveryMonitorTest::test_status_sync_retry_action_has_no_check_in`
- Status sync slug length → `MonitorSlugTest::test_status_sync_long_host_within_50`

**Send budget at shutdown**
- Slow server at shutdown → `ShutdownFlushTest::test_slow_server_total_under_three_seconds`
- Budget exhausted is not a failure → `WpHttpClientTest::test_exhausted_budget_sends_nothing_and_keeps_breaker_closed`

**Monitoring settings form (modified)**
- Save valid settings → `SettingsMonitoringRestTest` (test hiện có)
- Default request sample rate → `SettingsMonitoringRestTest::test_default_request_sample_rate_is_point_one`
- Request sample rate out of range → `SettingsMonitoringRestTest::test_request_rate_out_of_range_rejected`

**wp-config constants override the UI (modified)**
- DSN constant wins, DSN constant alone does not enable, Enabled constant false wins, Overridden field ignored on save, Invalid DSN constant → `MonitoringConfigTest` / `SettingsMonitoringRestTest` (test hiện có)
- Request sample rate constant wins → `SettingsMonitoringRestTest::test_request_rate_constant_wins`
- Invalid request sample rate constant → `SettingsMonitoringRestTest::test_invalid_request_rate_constant_ignored`

**Performance tracing (modified)**
- Draft run traced → `WorkflowPerformanceTest::test_draft_run_has_internal_and_db_spans`
- Lark send traced → `WorkflowPerformanceTest::test_lark_send_wraps_webhook_span`
- Sampling off, Other plugin's action → `TracingTest` (test hiện có)

**Sensitive data never sent (modified)**
- Buyer name and address in exception message, Buyer data in log attribute → `MonitorRedactionTest` (test hiện có)
- Buyer data in a metric → `MetricsTest::test_metric_in_order_context_masks_buyer_value`

**Monitoring never breaks invoicing (modified)**
- Monitoring internal error, Pending logs on PHP-FPM, SAPI without finish request, Nothing pending, Guard reporting fails → `ShutdownFlushTest`, `MonitorTest`, `HookFailureEventTest` (test hiện có)
- Span instrumentation fails → `DatabaseSpanTest::test_span_failure_runs_claim_once`
