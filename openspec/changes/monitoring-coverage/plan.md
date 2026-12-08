# Monitoring coverage Implementation Plan

> Executed via `/opsx-apply`, which chooses the executor.
> Spec reference: this change's `specs/error-monitoring/spec.md` and `design.md`.

**Goal:** Report admin, checkout-hook, lifecycle and repeated PDF failures to the plugin's Sentry/Rustrak client, add order-scoped breadcrumbs, and flush after the response is closed, without changing user-visible behaviour.

**Architecture:** Every new path goes through the static `Monitor` facade and the `Backend` seam (only `SentryBackend`/`WpHttpClient` touch the SDK). Small single-purpose helpers in `src/Monitoring/` (`AdminFailure`, `HookGuard`, `SchemaGuard`, `UninstallReporter`, `PdfFailureCounter`) are called from the existing catch sites and hook callbacks. Breadcrumbs are scrubbed on add and on send and cleared when the order/action changes.

**Tech Stack:** PHP 8.2+, WordPress, WooCommerce, scoped Sentry PHP SDK, PHPUnit (wp-phpunit), e2e Army (TypeScript, bun).

## Global Constraints

- Monitoring off or without a valid DSN → no Sentry SDK class loaded, no request to the monitoring server, no PDF counter transient.
- Never send buyer personal data, Mat Bao credentials/tokens, Lark webhook URL/secret, DSN, lookup code, PDF bytes or response bodies; every string (event, log, breadcrumb, tag, context) goes through `Scrubber`/known values.
- Never replace the Sentry hub/client of the site; never call `register_shutdown_function`, `set_error_handler`, `set_exception_handler`.
- A monitoring failure never changes a result or throws into invoicing, checkout, admin routes, hooks, activation or uninstall; failures go to `InternalFailure::report()` (class name only).
- Send timeout ≤ 3 s; backoff behaviour of `WpHttpClient` unchanged.
- Code, comments, commits in English; user-facing strings stay Vietnamese (text domain `einvoice-matbao`); docs Vietnamese.
- Commands run in the dev container: `alias einv='docker compose exec -T -w /var/www/html/wp-content/plugins/einvoice-matbao wordpress'`. Full check: `einv composer check`.

## Review Focus

1. A capture inside an unreadable order context (`with_known_values` closure throws) must drop the event, not send unmasked data → test in Task 1 (`test_known_values_failure_drops_capture_and_runs_callback`).
2. `HookGuard` whose own capture throws must still rethrow the callback's original exception → test in Task 5 (`test_reporting_failure_rethrows_original`).
3. A breadcrumb added outside any order context and later attached to an order event must still be masked for that order's values → test in Task 1 (`test_breadcrumb_rescrubbed_with_event_known_values`).
4. Admin route responses must be byte-identical with monitoring on and off, including the redacted detail string → test in Task 4 (`test_response_identical_on_and_off`).
5. PDF counter when the transient write fails or holds garbage must not throw into the download flow → test in Task 7 (`test_corrupt_counter_restarts`).

---

## Contracts

| Name | new / modified | Shape | public |
|---|---|---|---|
| `Monitor::capture_exception` | modified | `capture_exception(\Throwable $e, array $tags = array(), ?\Closure $contexts = null, string $level = 'error', array $fingerprint = array()): ?string` | no |
| `Monitor::capture_message` | new | `capture_message(string $msg, string $level, array $tags = array(), array $fingerprint = array(), ?\Closure $contexts = null): ?string` — uses current known values | no |
| `BreadcrumbOwner` | new | `final class Monitoring\BreadcrumbOwner { public function enter_order(int $order_id): bool /* true = caller must clear */; public function reset(): void }` — clear only when the owner is a different order; null owner adopts | no |
| `Monitor::breadcrumb` | new | `breadcrumb(string $category, string $message, array $data = array(), string $level = 'info'): void` — level ∈ `debug`,`info`,`warning`,`error`,`fatal` | no |
| `Monitor::with_known_values` | new | `with_known_values(\Closure $values, callable $callback): mixed` — `$values: Closure(): list<string>`; throws inside → context unreadable (captures dropped), `$callback` still runs once; rethrows callback exception unchanged | no |
| `Monitor::with_order_context` | modified | same signature; delegates to `with_known_values(fn() => OrderRedaction::values_for($order_id), …)` and sets breadcrumb owner to `$order_id` | no |
| `Monitor::begin_unit` | new | `begin_unit(): void` — clears breadcrumbs, owner = null | no |
| `Monitor::warm_up` | new | `warm_up(): void` — resolves the backend now (no SDK when inactive) | no |
| `Monitor::flush_at_shutdown` | new | `flush_at_shutdown(): void` — hooked on `shutdown` at `PHP_INT_MAX` by `backend_or_null()` | no |
| finish-request seam | new | `reset_for_tests(?Backend $b = null, \Closure|false|null $finish_request = null)`; `null` → first existing of `fastcgi_finish_request`, `litespeed_finish_request`; `false` → none available | no |
| `Backend::capture_exception` | modified | `capture_exception(\Throwable $e, array $tags, array $known, array $contexts, string $level, array $fingerprint): ?string` | no |
| `Backend::add_breadcrumb` | new | `add_breadcrumb(string $category, string $message, array $data, string $level, array $known): void` | no |
| `Backend::clear_breadcrumbs` | new | `clear_breadcrumbs(): void` | no |
| `Backend::has_pending` | new | `has_pending(): bool` — buffered logs non-empty | no |
| `Scrubber::TAG_ALLOWLIST` | modified | adds `'hook'`, `'route'` | no |
| `SentryBackend` option | modified | `'max_breadcrumbs' => 50` | no |
| `AdminFailure::report` | new | `final class Monitoring\AdminFailure { public static function report(\Throwable $e, string $route, ?int $order_id = null): void }` — `$route` ∈ `AdminFailure::ROUTES` (`invoices.check_status`, `invoices.resend_lost_draft`, `invoices.resend_template_change`, `settings.test_matbao`, `settings.list_templates`, `settings.save_template`, `settings.test_lark`); level `warning`; tags `component=admin`, `route`, `error_kind` (MatbaoError kind or `lark`), `matbao.api_code` when set; fingerprint `[source, route, kind]` with source `admin-matbao`/`admin-lark` | no |
| `HookGuard::run` | new | `final class Monitoring\HookGuard { public static function run(string $hook, callable $callback, ?\Closure $known = null): mixed }` — level `error`, tags `component=hook`, `hook` | no |
| `OrderRedaction::values_for_order` | new | `values_for_order(\WC_Order $order): list<string>`; `values_for(int)` loads the order and delegates | no |
| `SchemaGuard` | new | `final class Monitoring\SchemaGuard { public static function install(string $hook, ?callable $exists = null): void; public static function maybe_upgrade(): void }` — `$hook` ∈ `activate`,`upgrade` | no |
| `Schema::missing_tables` | new | `missing_tables(?callable $exists = null): list<string>` — `$exists: callable(string $prefixed_table): bool`, default `SHOW TABLES LIKE`; returns unprefixed names from `Uninstaller::TABLES` | no |
| `UninstallEntry::run` | new | `final class Uninstall\UninstallEntry { public static function run(string $plugin_dir): void }` in `src/Uninstall/UninstallEntry.php`, required directly by `uninstall.php`; defines missing `EINVOICE_MATBAO_FILE`/`EINVOICE_MATBAO_VERSION` only when `vendor/autoload.php` exists; `public static function version_from_header(string $file): string` reads `Version` via `get_file_data` | no |
| `Plugin::activate` | new | `activate(): void` — activation hook target | no |
| `UninstallReporter::run` | new | `final class Monitoring\UninstallReporter { public static function run(callable $uninstall): void }` | no |
| `InvoicePdfDownload` constructor | modified | adds trailing `?PdfFailureCounter $counter = null`; `recheck()` returns `InvoiceRecord|string|null` (string = `recheck_<outcome>`); `fail(int $order_id, ?MatbaoError $error, ?string $reason)` | no |
| `PdfFailureCounter` | new | `final class Monitoring\PdfFailureCounter { public const THRESHOLD = 3; public const WINDOW = DAY_IN_SECONDS; public function __construct(?callable $now = null); public function record(int $order_id, string $reason): void }`; transient `einvoice_matbao_pdf_fail_<md5("$order_id|$reason")>` = `array{count:int, first:int}`, expiry `first + WINDOW - now` | no |
| PDF failure event | new | message `Customer invoice download keeps failing`, level `warning`, tags `component=customer_pdf`, `order_id`, `error_kind`=reason, fingerprint `['pdf-download', reason]` | no |
| Breadcrumb categories | new | `log` (from `Monitor::log`, level map `trace→debug`, `warn→warning`), `invoice.workflow` (messages `claim`, `payload` `{lines}`, `retry` `{attempt, delay}`), `matbao` (message `<METHOD> <path>`, data `{status, api_code, error_kind}`) | no |
| Lifecycle events | new | tags `component=lifecycle`, `hook` ∈ `activate`,`upgrade`,`uninstall`; missing tables: message `Plugin schema tables missing after install`, level `error`, fingerprint `['lifecycle','schema_missing']`, context `schema` `{missing: list<string>}` | no |

---

## Task 1: Monitor facade and backend — implements 1

**Covers:** 1.1, 1.2, 1.3, 1.4, 1.5, 1.6
**Difficulty:** Hard
**Blocked by:** none

**Files:**
- Create: `src/Monitoring/BreadcrumbOwner.php`
- Modify: `src/Monitoring/Scrubber.php`, `src/Monitoring/Backend.php`, `src/Monitoring/SentryBackend.php`, `src/Monitoring/Monitor.php`, `src/Monitoring/ActionSchedulerTracing.php`
- Test: `tests/integration/Monitoring/ScrubberTest.php`, `tests/integration/Monitoring/MonitorTest.php` (update the two anonymous `Backend` classes), new `tests/integration/Monitoring/BreadcrumbTest.php`

**Interfaces:** Produces every `Monitor`/`Backend`/`Scrubber` contract above.

- [ ] **Step 1: Failing tests** in `BreadcrumbTest` (uses `MonitoringFixture`, `SentrySink`):
  - `test_hook_and_route_tags_kept` — capture with tags `hook=woocommerce_checkout_create_order`, `route=invoices.check_status`, `foo=x` → event tags contain both, no `foo`, has `site`.
  - `test_log_becomes_breadcrumb` — `Monitor::log('warn','m',['a'=>1])` then capture → breadcrumb `category=log`, `level=warning`, message `m`, data `a=1`.
  - `test_buyer_value_masked_in_breadcrumb` — inside `with_order_context($order)` add breadcrumb with billing address → `[filtered]`.
  - `test_patterns_masked_in_breadcrumb` — message `x a@b.vn Bearer abc.def` → `x [filtered] [filtered]`.
  - `test_breadcrumb_rescrubbed_with_event_known_values` — breadcrumb with buyer email added outside context, capture inside that order's context → masked.
  - `test_breadcrumb_limit_50` — 60 breadcrumbs → event has 50, last one is #60.
  - `test_other_order_breadcrumbs_cleared` — context A adds `a`, context B captures → no `a`.
  - `test_same_order_context_reentry_keeps_breadcrumbs` — context A adds `a`, exits, `CaughtFailure::report($e,'c','w',A)` → event has `a`.
  - `test_begin_unit_clears` — add, `begin_unit()`, capture → none.
  - `test_capture_exception_level_and_fingerprint` — level `warning`, fingerprint `['x','y']` reach the event.
  - `test_capture_message_tags_fingerprint_contexts` — `capture_message('m','error',['component'=>'lifecycle'],['a'],fn()=>['schema'=>['missing'=>['t']]])` → event level, tag, fingerprint, context.
  - `test_admin_breadcrumb_before_order_context_kept` — no owner, add `matbao` breadcrumb, then capture inside `with_order_context(A)` → breadcrumb present.
  - `test_action_failure_keeps_own_breadcrumbs_and_next_action_starts_clean` — drive `ActionSchedulerTracing` via `do_action('action_scheduler_begin_execute', $id_a)`, add breadcrumb in `with_order_context(A)`, `do_action('action_scheduler_failed_execution', $id_a, $e)` → event has A's breadcrumb; then begin action B, fail it → no A breadcrumb (real scheduled actions in group `einvoice-matbao`, as in `TracingTest`).
  - `test_known_values_failure_drops_capture_and_runs_callback` — `with_known_values(fn() => throw …, cb)` → cb ran once, sink empty.
  - `MonitorTest::test_disabled_sends_nothing_and_loads_no_sdk` extended with `Monitor::breadcrumb(...)`, `Monitor::with_known_values(...)`, `Monitor::warm_up()`; still asserts no `Sentry\` class loaded.
- [ ] **Step 2: Run** `einv vendor/bin/phpunit -c phpunit.xml.dist --filter 'BreadcrumbTest|MonitorTest'` → FAIL (undefined methods).
- [ ] **Step 3: Implement** the contracts. `SentryBackend::add_breadcrumb` scrubs with `$this->redactor->with_known_values($known)` then `$this->hub->addBreadcrumb(new Breadcrumb(level, Breadcrumb::TYPE_DEFAULT, category, message, data))`; `scrub_event` maps `$event->getBreadcrumbs()` through `scrub_breadcrumb` with the active redactor; `clear_breadcrumbs` uses `configureScope(fn(Scope $s) => $s->clearBreadcrumbs())`; `has_pending` = buffered logs non-empty (only). `Monitor` holds one `BreadcrumbOwner` instance; `with_order_context` calls `enter_order($order_id)` and clears breadcrumbs when it returns true; `begin_unit()` clears and calls `reset()`. `ActionSchedulerTracing::on_begin` calls `Monitor::begin_unit()` for plugin actions only. `reset_for_tests`/`reconfigure` reset the owner. Event level for `capture_exception` via `$scope->setLevel()`; scrubbed breadcrumbs written back with `$event->setBreadcrumb()`; a scrub failure in `add_breadcrumb` drops the breadcrumb (caught by the `Monitor` guard).
- [ ] **Step 4: Run** the same filter plus `--filter 'ScrubberTest|SdkBoundaryTest|MonitorRedactionTest|MonitorIsolationTest'` → PASS.
- [ ] **Step 5: Run** `einv composer lint && einv composer analyse` → no errors.
- [ ] **Step 6: Commit** `feat(monitoring): add breadcrumbs, capture level and known-values scope`.

---

## Task 2: Flush after the response — implements 2

**Covers:** 2.1, 2.2
**Difficulty:** Normal
**Blocked by:** Task 1

**Files:**
- Modify: `src/Monitoring/Monitor.php`
- Test: new `tests/integration/Monitoring/ShutdownFlushTest.php`

**Interfaces:** Consumes `Backend::has_pending`. Produces `Monitor::flush_at_shutdown`, `reset_for_tests(..., $finish_request)`.

- [ ] **Step 1: Failing tests** (recording backend + recording finish callable that appends `'finish'` to a shared list, backend `flush()` appends `'flush'`):
  - `test_pending_logs_finish_then_flush` → order `['finish','flush']`.
  - `test_no_finish_function_flushes_synchronously` → finish seam returns "unavailable" (pass `false`) → `['flush']`.
  - `test_nothing_pending_does_not_finish` → `[]` finish calls.
  - `test_registered_at_php_int_max` → after first capture, `has_action('shutdown', [Monitor::class,'flush_at_shutdown']) === PHP_INT_MAX`; old priority-100 `flush` hook no longer registered.
- [ ] **Step 2: Run** `--filter ShutdownFlushTest` → FAIL.
- [ ] **Step 3: Implement** `flush_at_shutdown()`: guard; if `has_pending()` call the finish seam when available, then `flush()`. Seam `false` = none available, `null` = resolve from `function_exists`.
- [ ] **Step 4: Run** `--filter 'ShutdownFlushTest|MonitorTest|TracingTest'` → PASS.
- [ ] **Step 5: Commit** `feat(monitoring): flush after closing the response when the SAPI allows`.

---

## Task 3: Workflow breadcrumbs — implements 3

**Covers:** 3.1, 3.2, 3.3
**Difficulty:** Normal
**Blocked by:** Task 1

**Files:**
- Modify: `src/Invoice/DraftInvoiceWorkflow.php` (`claim_and_send` after the re-read, `send_claimed` after the payload is built, `record_matbao_failure` retry branch before `as_schedule_single_action`), `src/Matbao/MatbaoClient.php` (`request`, after status/api code are known and in the `is_wp_error` branch)
- Test: `tests/integration/Monitoring/WorkflowMonitoringTest.php`

**Interfaces:** Consumes `Monitor::breadcrumb`, breadcrumb categories contract.

- [ ] **Step 1: Failing tests:**
  - `test_needs_attention_carries_last_run_steps` — run the 5th attempt (seed retry count) with fake Mat Bao 503 → needs-attention event breadcrumbs include `invoice.workflow/claim`, `invoice.workflow/payload` with `lines`, `matbao` `POST /api/invoice/create-invoice` status 503, `log/invoice status changed`; and, after a previous `DraftInvoiceWorkflow::run()` of attempt 4 in the same test with `begin_unit()` between, none from attempt 4 (assert breadcrumb count of `claim` = 1).
  - `test_status_change_breadcrumb_before_unexpected_error` — payload builder throws → event breadcrumb `invoice status changed` `from=pending`, `to=sending`.
  - `test_retry_breadcrumb` — first attempt 503; after the run, in the same request, `Monitor::capture_message('probe','info')` (no order context, owner unchanged) → probe event carries breadcrumb `retry` with `attempt=1` and `delay` = `DraftInvoiceWorkflow` first retry delay.
  - `test_breadcrumbs_carry_no_body_or_token` — raw envelope contains no `Bearer`, no request JSON, no lookup code.
- [ ] **Step 2: Run** `--filter WorkflowMonitoringTest` → FAIL.
- [ ] **Step 3: Implement** the four breadcrumb calls; `matbao` data from status, `api_code`, and the `MatbaoError` kind when one is thrown (path without query, same as the span description).
- [ ] **Step 4: Run** `--filter 'WorkflowMonitoringTest|DraftInvoiceWorkflowTest|DraftInvoiceRetryTest|MatbaoLookupTest|MatbaoDownloadInvoiceTest'` → PASS.
- [ ] **Step 5: Commit** `feat(monitoring): add draft workflow and Mat Bao request breadcrumbs`.

---

## Task 4: Admin route failures — implements 4

**Covers:** 4.1, 4.2, 4.3
**Difficulty:** Normal
**Blocked by:** Task 1

**Files:**
- Create: `src/Monitoring/AdminFailure.php`
- Modify: `src/Admin/InvoiceController.php` (catches at `check_status`, `refuse_unless_draft_is_lost`, template-change resend), `src/Admin/SettingsController.php` (`test_matbao`, `list_templates`, `save_template`, `test_lark`)
- Test: new `tests/integration/Monitoring/AdminFailureEventTest.php`

**Interfaces:** Consumes `Monitor::capture_exception` (level, fingerprint), `Monitor::with_order_context`. Produces `AdminFailure::report`.

- [ ] **Step 1: Failing tests** (REST requests through `rest_do_request` as administrator, `FakeHttp` for Mat Bao/Lark, `SentrySink`):
  - Fixture: invoices in `needs_attention` with a template (never `draft_created`, which goes through `MatbaoStatusSync`).
  - `test_status_check_http_failure` — 503 → one event `level=warning`, tags `component=admin`, `route=invoices.check_status`, `error_kind=http`.
  - `test_same_failure_same_fingerprint` — two invoices → equal fingerprints `['admin-matbao','invoices.check_status','http']`.
  - `test_buyer_address_redacted` — Mat Bao error message echoes the order's billing address → absent from raw envelope.
  - `test_lark_test_failure` — Lark rejects → `route=settings.test_lark`, `error_kind=lark`, envelope has no webhook host/path/secret.
  - `test_each_route_key` — data provider over the 7 routes → tag `route` equals the key.
  - `test_response_identical_on_and_off` — same request with monitoring off and on → identical status and body.
  - `test_off_sends_nothing` — monitoring off, test connection rejected → `request_count() === 0`.
- [ ] **Step 2: Run** `--filter AdminFailureEventTest` → FAIL.
- [ ] **Step 3: Implement** `AdminFailure::report` and one call per catch, before the existing `return`; `invoices.*` pass `$invoice->order_id`.
- [ ] **Step 4: Run** `--filter 'AdminFailureEventTest|InvoiceAdminActionsRestTest|SettingsConnectionRestTest|SettingsLarkSwitchTest|SettingsFailureModesRestTest'` → PASS.
- [ ] **Step 5: Commit** `feat(monitoring): report Mat Bao and Lark failures of admin routes`.

---

## Task 5: Plugin hook guard — implements 5

**Covers:** 5.1, 5.2, 5.3, 5.4, 5.5
**Difficulty:** Hard
**Blocked by:** Task 1

**Files:**
- Create: `src/Monitoring/HookGuard.php`
- Modify: `src/Monitoring/OrderRedaction.php`, `src/Checkout/ClassicCheckout.php`, `src/Checkout/BlocksCheckout.php`, `src/Admin/ProductUnitField.php`, `src/Admin/OrderListInvoiceFilter.php`, `src/Privacy/BuyerPersonalData.php`, `src/Buyer/OrderRestPrivacy.php`
- Test: new `tests/integration/Monitoring/HookFailureEventTest.php`; existing `ClassicCheckoutBuyerTest`, `BlocksCheckoutBuyerTest`, `ProductUnitFieldTest`, `OrderListInvoiceFilterTest`, `BuyerPersonalDataPrivacyTest`, `OrderRestBuyerPrivacyTest` stay green

**Interfaces:** Consumes `Monitor::with_known_values`, `Monitor::capture_exception`. Produces `HookGuard::run`, `OrderRedaction::values_for_order`.

- [ ] **Step 1: Failing tests:**
  - `test_blocks_save_unexpected_exception_reported_and_rethrown` — call `BlocksCheckout::save_to_order()` with a valid POST request and a `WC_Order` subclass whose `update_meta_data()` throws `RuntimeException` (`BuyerRequestStore::save` only calls that), no production seam → event tag `hook=woocommerce_store_api_checkout_update_order_from_request`, `component=hook`; the same exception instance reaches the caller.
  - `test_classic_invalid_tax_code_not_reported` — invalid MST → `\Exception` as before, sink empty.
  - `test_blocks_invalid_business_name_not_reported` — business buyer without company name → `RouteException` 400 as before, sink empty.
  - `test_checkout_exception_echoing_buyer_masked` — exception message contains posted email and company name → absent from envelope.
  - `test_eraser_failure_masks_email` — eraser throws with the requested email in the message → absent; tag `hook=wp_privacy_personal_data_erasers`.
  - `test_order_anonymized_failure_reported` — `on_woocommerce_order_anonymized` throws → tag `hook=woocommerce_privacy_remove_order_personal_data`, rethrown.
  - `test_success_sends_nothing` — normal checkout save → `request_count() === 0`.
  - `test_reporting_failure_rethrows_original` — backend `capture_exception` throws → caller still gets the callback's exception.
  - `test_off_loads_no_sdk` (`@runInSeparateProcess`) — monitoring off, guarded callback throws → no `Sentry\` class loaded, no request.
- [ ] **Step 2: Run** `--filter HookFailureEventTest` → FAIL.
- [ ] **Step 3: Implement** `HookGuard::run` (`try { return $callback(); } catch (\Throwable $e) { report inside with_known_values; throw $e; }`; reporting wrapped so it can never replace `$e`). Wrap each registered method's body; in `ClassicCheckout::save_to_order` and `BlocksCheckout::save_to_order` compute validation first and throw validation exceptions outside the guarded closure. Known values: `OrderRedaction::values_for_order($order)` + posted `business_name`, `tax_code`, `id_number`; eraser/exporter: the requested email; order REST filter: `values_for($order_id)`.
- [ ] **Step 4: Run** `--filter 'HookFailureEventTest|Checkout|ProductUnitField|OrderListInvoiceFilter|BuyerPersonalData|OrderRestBuyerPrivacy'` → PASS.
- [ ] **Step 5: Commit** `feat(monitoring): report unexpected failures of plugin hook callbacks`.

---

## Task 6: Lifecycle failures — implements 6

**Covers:** 6.1, 6.2, 6.3
**Difficulty:** Hard
**Blocked by:** Task 1

**Files:**
- Create: `src/Monitoring/SchemaGuard.php`, `src/Monitoring/UninstallReporter.php`, `src/Uninstall/UninstallEntry.php`
- Modify: `src/Invoice/Schema.php` (`missing_tables` only), `src/Plugin.php` (`activate`, boot calls `SchemaGuard::maybe_upgrade()`), `uninstall.php` (thin: require `UninstallEntry.php`, call `UninstallEntry::run(__DIR__)`)
- Test: new `tests/integration/Monitoring/LifecycleEventTest.php`; `tests/without-woocommerce/UninstallWithoutWooCommerceTest.php` (add no-SDK assertion); `PluginActivationTest`, `SchemaUpgradeTest` stay green

**Interfaces:** Consumes `Monitor::capture_exception`, `Monitor::warm_up`, `Monitor::flush`, `Monitor::is_active`. Produces `SchemaGuard::install`, `Schema::missing_tables`, `Plugin::activate`, `UninstallReporter::run`.

- [ ] **Step 1: Failing tests:**
  - `test_missing_table_after_upgrade` — monitoring on, `SchemaGuard::install('upgrade', fn(string $t) => ! str_ends_with($t, 'einvoice_matbao_attempt'))` → event `level=error`, tags `component=lifecycle`, `hook=upgrade`, context `schema.missing` = `['einvoice_matbao_attempt']`, fingerprint `['lifecycle','schema_missing']`.
  - `test_install_throws_on_activate` — `dbdelta_create_queries` filter throws → event `hook=activate`; `Plugin::activate()` rethrows the same exception.
  - `test_install_throws_on_upgrade` — same via `SchemaGuard::maybe_upgrade()` with a stale version option → `hook=upgrade`, rethrown.
  - `test_upgrade_off_runs_no_table_check` — monitoring off, `$exists` spy passed → spy never called, tables installed, no request.
  - `test_uninstall_failure_reported_after_dsn_deleted` — `UninstallReporter::run(static function (): void { Uninstaller::run(); throw new RuntimeException('x'); })` with monitoring on (the reporter calls `Monitor::warm_up()` itself before running the callback) → event `hook=uninstall`; exception rethrown; credentials option gone.
  - `test_backoff_option_removed_after_failed_send` — sink responds 503 in the case above → `get_option(Uninstaller::SENTRY_BACKOFF_OPTION)` is false.
  - `test_uninstall_off_loads_no_sdk` (`@runInSeparateProcess`) → no `Sentry\` class, no request.
  - `test_version_from_header_matches_constant` — `UninstallEntry::version_from_header(<plugin dir>/einvoice-matbao.php)` equals `EINVOICE_MATBAO_VERSION` (the define path itself cannot run in-process because the constants exist). The real uninstall smoke (`scripts/smoke-zip.sh`, no main plugin file loaded) proves the constants path end-to-end in Task 8.
  - `UninstallWithoutWooCommerceTest::test_uninstall_without_vendor_sends_nothing` — `UninstallEntry::run(<temp dir without vendor/>)` → uninstall completes, no request.
- [ ] **Step 2: Run** `--filter LifecycleEventTest` and `einv composer test:without-woocommerce` → FAIL.
- [ ] **Step 3: Implement** contracts per design D6. `UninstallEntry::run($dir)`: if `$dir/vendor/autoload.php` exists → define missing constants, `require_once` autoload, `Monitor::warm_up()`, `UninstallReporter::run([Uninstaller::class,'run'])`; else `Uninstaller::run()` as today. `UninstallEntry.php` does `require_once __DIR__ . '/Uninstaller.php'` behind `class_exists(Uninstaller::class, false)` so the no-vendor path works without autoload. `UninstallReporter::run` calls `Monitor::warm_up()` first, so the backend holds the DSN before the callback deletes it. `Schema::missing_tables` reuses `Uninstaller::TABLES` (one-line comment). `Schema::maybe_install()` unchanged. `UninstallReporter::run` catches, captures, flushes, `delete_option(SENTRY_BACKOFF_OPTION)`, rethrows.
- [ ] **Step 4: Run** `--filter 'LifecycleEventTest|PluginActivation|SchemaUpgrade'` and `einv composer test:without-woocommerce` → PASS.
- [ ] **Step 5: Commit** `feat(monitoring): report schema install and uninstall failures`.

---

## Task 7: Repeated PDF download failures — implements 7

**Covers:** 7.1, 7.2, 7.3
**Difficulty:** Normal
**Blocked by:** Task 1

**Files:**
- Create: `src/Monitoring/PdfFailureCounter.php`
- Modify: `src/Customer/InvoicePdfDownload.php` (see `InvoicePdfDownload constructor` contract)
- Test: `tests/integration/CustomerInvoicePdfDownloadTest.php`, new `tests/integration/Monitoring/PdfFailureCounterTest.php`

**Interfaces:** Consumes `Monitor::is_active`, `Monitor::capture_exception`/`capture_message` via backend. Produces `PdfFailureCounter`, PDF failure event contract.

- [ ] **Step 1: Failing tests** (`PdfFailureCounterTest` with injected clock; download tests through the existing `ResponseFinished` flow):
  - `test_third_failure_sends_one_warning` — 3× `download_http` within 2 h → one event, tags `component=customer_pdf`, `order_id=901399`, `error_kind=download_http`, fingerprint `['pdf-download','download_http']`.
  - `test_fourth_failure_sends_nothing_more`.
  - `test_reasons_counted_apart` — 2× `download_http` + 1× `recheck_failed` → none.
  - `test_window_expiry_restarts` — 3rd at +25 h → none; stored count is 1.
  - `test_corrupt_counter_restarts` — transient holds a string → treated as fresh, no exception.
  - `test_off_stores_nothing` — monitoring off → no `_transient_einvoice_matbao_pdf_fail_%` option.
  - `CustomerInvoicePdfDownloadTest::test_no_client_counted` — no credentials, 3 downloads → event `error_kind=no_client`.
  - `CustomerInvoicePdfDownloadTest::test_refusals_not_counted` — data provider: other customer, logged out, bad nonce, invoice not issued, re-read record changed `matbao_invoice_id` → 3 attempts each, sink empty, no counter transient.
  - `CustomerInvoicePdfDownloadTest::test_lookup_code_never_sent` — 3 failures on an invoice with lookup code `LC-123456` → raw envelopes do not contain it.
- [ ] **Step 2: Run** `--filter 'PdfFailureCounterTest|CustomerInvoicePdfDownloadTest'` → FAIL.
- [ ] **Step 3: Implement** counter per contract; `InvoicePdfDownload` passes `recheck_<outcome>`, `no_client`, `download_<kind>` and `null` for every other refusal; only non-null reasons are recorded. Existing log lines unchanged.
- [ ] **Step 4: Run** the same filter → PASS.
- [ ] **Step 5: Commit** `feat(monitoring): raise an issue for repeated customer PDF download failures`.

---

## Task 8: Docs, smoke, e2e and spec Purpose — implements 8

**Covers:** 8.1, 8.2, 8.3, 8.4, 8.5
**Difficulty:** Normal
**Blocked by:** Task 2, Task 3, Task 4, Task 5, Task 6, Task 7

**Files:**
- Modify: `openspec/specs/error-monitoring/spec.md` (Purpose only), `docs/huong-dan-su-dung.md` (section "Giám sát lỗi (Sentry)"), `docs/phat-trien.md` (monitoring architecture), `scripts/smoke-zip.sh`, `tests/e2e/army/monitoring.army.ts`

- [ ] **Step 1:** Replace `TBD` in Purpose with: "Giám sát lỗi của plugin qua giao thức Sentry (server tự host như Rustrak), mặc định tắt: cấu hình DSN, gửi issue, log, breadcrumb, trace và cron check-in, che dữ liệu cá nhân, tách khỏi Sentry của site và không bao giờ làm hỏng hay làm chậm luồng hóa đơn."
- [ ] **Step 2:** Docs: list what is reported now (admin route errors, checkout/admin hook errors, schema/uninstall errors, PDF failures 3 lần/24 giờ, breadcrumb), flush after response on PHP-FPM/LiteSpeed, multisite uninstall note; `phat-trien.md`: helpers, breadcrumb owner rule, `PHP_INT_MAX` shutdown caveat.
- [ ] **Step 3:** `smoke-zip.sh`: before `Monitor::send_test_event()` add `Monitor::breadcrumb( "smoke", "smoke crumb" );` and assert the sink content contains `"breadcrumbs"` and `smoke crumb`. Keep the monitoring constants until after `wp plugin uninstall` (move the two `wp config delete` lines after it) and assert `debug.log` has no `einvoice-matbao: monitoring failed` line, proving `UninstallEntry` resolved the backend without the main plugin file.
- [ ] **Step 4:** e2e test `"reports a failed status check to the sink"`: enable monitoring with `SINK_DSN`, create an invoice that is not `draft_created` (script create-invoice to fail until `needs_attention`), script fake `invoice-detail-batch` to return 503, open it, tap "Kiểm tra trạng thái", expect the error notice, then `fake("requests?endpoint=sentry-envelope")` contains `"route":"invoices.check_status"`. Record its cache first per skill `e2e-army-testing` and commit the cache.
- [ ] **Step 5: Run** `einv composer check` → all green; then replay `tests/e2e/army/monitoring.army.ts` in strict replay mode → pass.
- [ ] **Step 6: Commit** `docs(monitoring): document extended coverage; extend smoke and e2e`.

---

## Scenario → test

- Status check fails on Mat Bao → `AdminFailureEventTest::test_status_check_http_failure`; e2e `reports a failed status check to the sink`
- Same failure twice groups together → `AdminFailureEventTest::test_same_failure_same_fingerprint`
- Admin route error echoes the buyer → `AdminFailureEventTest::test_buyer_address_redacted`
- Lark test fails → `AdminFailureEventTest::test_lark_test_failure`
- Admin route while monitoring is off → `AdminFailureEventTest::test_off_sends_nothing`
- Unexpected exception while saving the checkout request → `HookFailureEventTest::test_blocks_save_unexpected_exception_reported_and_rethrown`
- Hook succeeds → `HookFailureEventTest::test_success_sends_nothing`
- Invalid buyer data at checkout → `HookFailureEventTest::test_classic_invalid_tax_code_not_reported`
- Invalid buyer data in Blocks checkout → `HookFailureEventTest::test_blocks_invalid_business_name_not_reported`
- Exception echoes the buyer at checkout → `HookFailureEventTest::test_checkout_exception_echoing_buyer_masked`
- Eraser fails → `HookFailureEventTest::test_eraser_failure_masks_email`
- Table missing after upgrade → `LifecycleEventTest::test_missing_table_after_upgrade`
- Install throws during activation → `LifecycleEventTest::test_install_throws_on_activate`
- Install throws during upgrade → `LifecycleEventTest::test_install_throws_on_upgrade`
- Upgrade while monitoring is off → `LifecycleEventTest::test_upgrade_off_runs_no_table_check`
- Uninstall fails after deleting the DSN → `LifecycleEventTest::test_uninstall_failure_reported_after_dsn_deleted`
- Uninstall without vendor → `UninstallWithoutWooCommerceTest::test_uninstall_without_vendor_sends_nothing`
- Uninstall with monitoring off → `LifecycleEventTest::test_uninstall_off_loads_no_sdk`
- Send fails during a failed uninstall → `LifecycleEventTest::test_backoff_option_removed_after_failed_send`
- Third failure raises an issue → `PdfFailureCounterTest::test_third_failure_sends_one_warning`
- Fourth failure in the window → `PdfFailureCounterTest::test_fourth_failure_sends_nothing_more`
- Different reasons counted apart → `PdfFailureCounterTest::test_reasons_counted_apart`
- Window expired → `PdfFailureCounterTest::test_window_expiry_restarts`
- Missing client counted → `CustomerInvoicePdfDownloadTest::test_no_client_counted`
- Counter not stored while off → `PdfFailureCounterTest::test_off_stores_nothing`
- Unauthorized attempts not counted → `CustomerInvoicePdfDownloadTest::test_refusals_not_counted` (dataset `other customer`)
- Lookup code never sent → `CustomerInvoicePdfDownloadTest::test_lookup_code_never_sent`
- Needs-attention event shows the steps → `WorkflowMonitoringTest::test_needs_attention_carries_last_run_steps`
- Status change becomes a breadcrumb → `WorkflowMonitoringTest::test_status_change_breadcrumb_before_unexpected_error`
- Retry scheduled → `WorkflowMonitoringTest::test_retry_breadcrumb`
- Buyer value in a breadcrumb → `BreadcrumbTest::test_buyer_value_masked_in_breadcrumb`
- Pattern in breadcrumb message → `BreadcrumbTest::test_patterns_masked_in_breadcrumb`
- Breadcrumb limit → `BreadcrumbTest::test_breadcrumb_limit_50`
- Two orders in one batch → `BreadcrumbTest::test_other_order_breadcrumbs_cleared`
- Action failure keeps its breadcrumbs → `BreadcrumbTest::test_action_failure_keeps_own_breadcrumbs_and_next_action_starts_clean`
- Fresh install → existing `MonitorTest` / `WorkflowMonitoringTest` coverage (unchanged)
- Enabled without DSN → existing `MonitoringConfigTest` (unchanged)
- Hook failure while off → `HookFailureEventTest::test_off_loads_no_sdk`
- Breadcrumbs while off → `MonitorTest::test_disabled_sends_nothing_and_loads_no_sdk` (extended)
- Unexpected error while sending → existing `WorkflowMonitoringTest::test_unexpected_error_reported`
- Action Scheduler action throws → existing `ExceptionContextTest` (unchanged)
- Action Scheduler exception echoes the buyer → existing `ExceptionContextTest` (unchanged)
- Action without an order → existing `ExceptionContextTest` (unchanged)
- Needs attention once per alert → existing `WorkflowMonitoringTest::test_needs_attention_once_per_alert`
- Readable title → existing `NeedsAttentionEventTest` (unchanged)
- Same error code on two orders → existing `WorkflowMonitoringTest::test_same_code_two_orders_same_fingerprint`
- Status change logged → existing `WorkflowMonitoringTest::test_status_changes_logged`
- Extra tag dropped → existing `ScrubberTest`/`MonitorTest` (unchanged)
- New filter tags kept → existing `EventContextTest` (unchanged)
- Hook and route tags kept → `BreadcrumbTest::test_hook_and_route_tags_kept`
- Filter wins over a new tag → existing `EventContextTest` (unchanged)
- No server name → existing `MonitorTest` (unchanged)
- Monitoring internal error → existing `MonitorTest` (unchanged)
- Pending logs on PHP-FPM → `ShutdownFlushTest::test_pending_logs_finish_then_flush`
- SAPI without finish request → `ShutdownFlushTest::test_no_finish_function_flushes_synchronously`
- Nothing pending → `ShutdownFlushTest::test_nothing_pending_does_not_finish`
- Guard reporting fails → `HookFailureEventTest::test_reporting_failure_rethrows_original`
