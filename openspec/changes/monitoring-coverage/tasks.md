## 1. Monitor facade and backend: breadcrumbs, levels, known values, tags

Blocked by: none

- [x] 1.1 Add `hook` and `route` to `Scrubber::TAG_ALLOWLIST`; test both tags kept and an unknown tag still dropped (`ScrubberTest`, `MonitorTest`)
- [x] 1.2 Extend `Backend`/`SentryBackend` with `add_breadcrumb`, `clear_breadcrumbs`, `has_pending`, and `capture_exception` level + fingerprint; set `max_breadcrumbs` 50; scrub breadcrumbs on add and again in `scrub_event`
- [x] 1.3 Add `Monitor::capture_message()`, `Monitor::breadcrumb()`, `Monitor::with_known_values()` (with `with_order_context()` delegating to it), `Monitor::warm_up()`, and the `$level`/`$fingerprint` parameters of `Monitor::capture_exception()`
- [x] 1.4 Make `Monitor::log()` also add a `log` breadcrumb with the mapped level
- [x] 1.5 Track the breadcrumb owner in a `BreadcrumbOwner` helper: clear on entering a different order context (a null owner adopts without clearing) and expose `Monitor::begin_unit()` for `ActionSchedulerTracing::on_begin()`; never clear on exit
- [x] 1.6 Tests: breadcrumb PII (known value, patterns, limit 50), isolation (two orders in one batch, action failure keeps breadcrumbs), disabled monitoring loads no SDK with breadcrumbs, `SdkBoundaryTest` still green

## 2. Flush after the response is closed

Blocked by: 1

- [ ] 2.1 Register `Monitor::flush_at_shutdown()` at `PHP_INT_MAX` on `shutdown`: when `has_pending()`, call `fastcgi_finish_request` or `litespeed_finish_request` if present, then flush; otherwise flush synchronously
- [ ] 2.2 Make the finish-request call injectable for tests; test pending/FPM, no SAPI support, nothing pending

## 3. Workflow breadcrumbs

Blocked by: 1

- [ ] 3.1 Add `invoice.workflow` breadcrumbs in `DraftInvoiceWorkflow` for claim won, payload built (line count) and retry scheduled (attempt N, delay)
- [ ] 3.2 Add a `matbao` breadcrumb per request in `MatbaoClient::request` next to the span (path without query, HTTP status, API code, error kind)
- [ ] 3.3 Tests in `WorkflowMonitoringTest`: needs-attention event carries the steps of the last run, status change breadcrumb, retry breadcrumb, no body/token/lookup code in breadcrumbs

## 4. Admin route failures

Blocked by: 1

- [ ] 4.1 Add `Monitoring\AdminFailure::report()` (warning, tags `component=admin`, `route`, `error_kind`, `matbao.api_code`, fingerprint, optional order context)
- [ ] 4.2 Call it from the three `MatbaoError` catches in `Admin\InvoiceController` (with the invoice's order) and the four catches in `Admin\SettingsController` (`test_matbao`, `list_templates`, `save_template`, `test_lark`), keeping responses unchanged
- [ ] 4.3 Tests: event tags and fingerprint per route, buyer address redacted, Lark event without webhook, identical response with monitoring on and off, nothing sent while off

## 5. Plugin hook guard

Blocked by: 1

- [ ] 5.1 Add `Monitoring\HookGuard::run()` (capture `error` with `component=hook`, `hook`, inside known values, rethrow unchanged; monitoring failure never replaces the callback's exception)
- [ ] 5.2 Add `OrderRedaction::values_for_order(WC_Order)` and reuse it from `values_for()`
- [ ] 5.3 Guard Classic and Blocks checkout callbacks, keeping intentional validation exceptions outside the guarded part; pass posted buyer fields as known values
- [ ] 5.4 Guard `ProductUnitField`, `OrderListInvoiceFilter`, `BuyerPersonalData` (exporter/eraser with requested email as known value), `OrderRestPrivacy::filter_response`
- [ ] 5.5 Tests: unexpected exception reported and rethrown, validation not reported, buyer values and eraser email redacted, success sends nothing, disabled sends nothing and loads no SDK

## 6. Lifecycle failures

Blocked by: 1

- [ ] 6.1 Add `Invoice\Schema::missing_tables()` (with a table-exists seam) and `Monitoring\SchemaGuard` (`install`, `maybe_upgrade`); route activation through `Plugin::activate()` and have `Plugin::boot()` call `SchemaGuard::maybe_upgrade()` instead of `Schema::maybe_install()`
- [ ] 6.2 Add `Uninstall\UninstallEntry::run()` (required directly by a thin `uninstall.php`): with `vendor/`, define missing plugin constants from the header, load autoload and run `Uninstaller::run()` through `Monitoring\UninstallReporter` (warm up, capture, flush, delete the backoff option again, rethrow); without `vendor/`, run as today
- [ ] 6.3 Tests: missing table after upgrade, install throws on activate, uninstall throws after deleting credentials still reports, backoff option gone after a failed send, uninstall without vendor and with monitoring off (no SDK, nothing sent)

## 7. Repeated customer PDF download failures

Blocked by: 1

- [ ] 7.1 Add `Monitoring\PdfFailureCounter::record()` (transient per order and reason, 24 h window from the first failure, one warning event at count 3, only while active)
- [ ] 7.2 Pass a reason to `InvoicePdfDownload::fail()` for `recheck_<outcome>`, `no_client` and `download_<kind>` and count only those; keep the existing log lines
- [ ] 7.3 Tests: third failure raises one issue, fourth does not, reasons counted apart, window expiry, `no_client`, unauthorized not counted, lookup code never sent, no transient while off

## 8. Docs, smoke, e2e and spec Purpose

Blocked by: 2, 3, 4, 5, 6, 7

- [ ] 8.1 Fill `## Purpose` of `openspec/specs/error-monitoring/spec.md` (Purpose only)
- [ ] 8.2 Update `docs/huong-dan-su-dung.md` (what is now reported: admin, checkout hooks, lifecycle, repeated PDF failures, breadcrumbs, flush after response) and `docs/phat-trien.md` (HookGuard, AdminFailure, breadcrumb owner, shutdown flush caveat)
- [ ] 8.3 Extend `scripts/smoke-zip.sh` (with `docker/smoke/sentry-sink.php` as the sink) to assert a breadcrumb reaches the scoped build, and keep monitoring constants through `wp plugin uninstall` asserting no `monitoring failed` line in `debug.log`
- [ ] 8.4 Extend `tests/e2e/army/monitoring.army.ts`: an admin status check failing on the fake Mat Bao sends a warning envelope with `route` tag to the sink
- [ ] 8.5 Run `composer check` and the e2e monitoring suite
