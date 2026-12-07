# Lark Progress Notifications Implementation Plan

> Executed via `/opsx-apply`, which chooses the executor.
> Spec reference: this change's `specs/` (`lark-progress-notifications`, `failure-alerts`, `admin-settings`) and `design.md`.

**Goal:** Gửi tin Lark tiến độ khi hóa đơn có nháp trên Mắt Bão và khi trạng thái Mắt Bão chuyển sang 4 hoặc 9. Mỗi loại tin có một công tắc riêng, mặc định tắt.

**Architecture:** Workflow (`DraftInvoiceWorkflow::mark_created`) và đồng bộ (`MatbaoStatusSync::apply`) phát hai action hook public. Lớp mới `Alert\ProgressNotifications` nghe hai hook, lọc theo công tắc và `MatbaoStatus::is_milestone()`, rồi xếp action Action Scheduler `einvoice_matbao_send_progress`. Action gửi qua `LarkClient` và tự thử lại bằng cách xếp action mới với `attempt + 1`. Không có store; dedupe dựa vào guard sẵn có của workflow (design §3).

**Tech Stack:** PHP 8.2, WordPress, WooCommerce, Action Scheduler, PHPUnit (WP test suite), PHPCS WordPress, PHPStan level 8.

---

## Global Constraints

- PHP floor 8.2; không thêm dependency; không đổi schema DB.
- Chuỗi UI tiếng Việt qua text domain `einvoice-matbao`; code comments/identifier tiếng Anh.
- Tin Lark: chỉ số đơn, nhãn sự kiện, nhãn `MatbaoStatus::label()` (tin hoàn tất) và `get_edit_order_url()`. Không PII, số tiền, ghi chú CQT, webhook hay secret.
- Nội dung tin chính xác (design §8):
  - Nháp: `Đã tạo hóa đơn nháp – Đơn #%1$d – Chờ ký trên Mắt Bão – %2$s`
  - Hoàn tất: `Hóa đơn đã hoàn tất – Đơn #%1$d – %2$s – %3$s`
- Backoff: dùng lại `InvoiceAlerts::LARK_BACKOFF_SECONDS` (60, 300, 900). Lỗi tạm thời được nhận ra bằng `LarkError::$retryable`.
- Action thuộc group `DraftInvoiceWorkflow::GROUP` (`einvoice-matbao`), không dùng `unique`.
- Khóa cài đặt mới `lark_notify_draft` và `lark_notify_issued` trong option `einvoice_matbao_settings`, giá trị `'1'`/`'0'`; thiếu khóa thì coi là tắt.
- Lệnh test đơn lẻ: `einv vendor/bin/phpunit -c phpunit.xml.dist --filter <name>`.
- Verify (trong stack): `einv composer lint`, `einv composer analyse`, `einv composer test:integration`. Alias `einv` xem `docs/phat-trien.md`; chạy toàn bộ bằng `./scripts/check.sh`.

## Review Focus

1. Nháp tạo kèm `tax_total_mismatch`: hook draft phải phát **trước** `announce_tax_mismatch`, và bản đọc lại vẫn có status `draft_created`. Test `test_draft_with_tax_warning_still_notifies` (Task 3).
2. `record_matbao_status` trả `STALE` trong race: hook status không được phát. Test `test_concurrent_detection_fires_once` (Task 1).
3. Tắt công tắc giữa lúc xếp và lúc chạy action: không request và không retry. Test `test_switched_off_before_delivery_drops_message` (Task 3).
4. Nhánh tắt của `save_lark` khi webhook không giải mã được vẫn phải tắt được cả ba công tắc. Giữ test `test_lark_switch_can_be_turned_off_when_the_stored_webhook_is_unreadable` và thêm assert cho hai công tắc mới (Task 2).
5. Chuyển trạng thái sang 0 (đã xóa) qua `notFound`: hook status phát với `to = 0` nhưng không có tin tiến độ. Test `test_deleted_status_fires_hook_without_progress_message` (Task 3).

---

## Contracts

| Name | new / modified | Shape | public |
|---|---|---|---|
| `einvoice_matbao_draft_created` action | new | `do_action( 'einvoice_matbao_draft_created', InvoiceRecord $invoice )`: `$invoice` đọc lại sau `mark_created`, status `draft_created` | yes |
| `einvoice_matbao_matbao_status_changed` action | new | `do_action( 'einvoice_matbao_matbao_status_changed', InvoiceRecord $invoice, ?int $from, int $to )` | yes |
| `DraftInvoiceWorkflow::DRAFT_CREATED_HOOK` | new | `public const DRAFT_CREATED_HOOK = 'einvoice_matbao_draft_created';` | yes |
| `MatbaoStatusSync::STATUS_CHANGED_HOOK` | new | `public const STATUS_CHANGED_HOOK = 'einvoice_matbao_matbao_status_changed';` | yes |
| `MatbaoStatus::is_milestone()` | new | `public function is_milestone(): bool`: true với `ISSUED` (4) và `FORM04_APPROVED` (9) | no |
| `Settings::lark_notify_draft()` / `lark_notify_issued()` | new | `public function lark_notify_draft(): bool`, `public function lark_notify_issued(): bool` | no |
| `Settings::save_lark_notify()` | new | `public function save_lark_notify( bool $draft, bool $issued ): void` | no |
| `POST einvoice-matbao/v1/settings/lark` params | modified | thêm `notify_draft` và `notify_issued` (`'1'` = bật, khác = tắt) | yes |
| `ProgressNotifications::SEND_ACTION` | new | `public const SEND_ACTION = 'einvoice_matbao_send_progress';` args `array( int $order_id, string $event, string $value, int $attempt )`, `$event` ∈ `'draft_created'`, `'matbao_status'` | no |
| `ProgressNotifications` API | new | `register(): void`, `on_draft_created( InvoiceRecord ): void`, `on_status_changed( InvoiceRecord, ?int, int ): void`, `send( int $order_id, string $event, string $value, int $attempt ): void` (tất cả static) | no |

---

## Task 1: Hook public từ workflow và đồng bộ — implements 1

**Covers:** 1.1, 1.2, 1.3
**Difficulty:** Normal
**Blocked by:** none

**Files:**
- Modify: `src/Invoice/MatbaoStatus.php` (thêm `is_milestone()`)
- Modify: `src/Invoice/DraftInvoiceWorkflow.php` (`DRAFT_CREATED_HOOK`, `mark_created` ~678)
- Modify: `src/Invoice/MatbaoStatusSync.php` (`STATUS_CHANGED_HOOK`, `apply` ~190-225, helper phát hook cạnh `notify()`)
- Test: `tests/integration/MatbaoStatusTest.php`, `tests/integration/DraftInvoiceWorkflowTest.php`, `tests/integration/MatbaoStatusSyncTest.php`

**Interfaces:**
- Produces: hai hook và `is_milestone()` theo Contracts.

- [ ] **Step 1:** Viết test `MatbaoStatusTest::test_milestones_are_issued_and_form04_approved`: với mọi case, `is_milestone()` true đúng với `[4, 9]`.
- [ ] **Step 2:** Chạy `einv vendor/bin/phpunit -c phpunit.xml.dist --filter test_milestones` → FAIL (method chưa có).
- [ ] **Step 3:** Cài `is_milestone()` bằng `in_array( $this->value, array( 4, 9 ), true )`. Chạy lại → PASS.
- [ ] **Step 4:** Viết test trong `DraftInvoiceWorkflowTest`:
  - `test_draft_created_hook_fires_once_with_stored_draft`: gắn listener ghi lại args; create thành công → phát 1 lần, `$invoice->status === 'draft_created'` và `matbao_invoice_id` khớp.
  - `test_draft_created_hook_fires_for_adopted_draft`: dùng lại setup lỗi trùng mã tham chiếu ở `DraftInvoiceRetryTest` → phát 1 lần.
  - `test_draft_created_hook_not_fired_when_create_fails`: create 400 → phát 0 lần.
  - `test_throwing_draft_created_listener_keeps_the_draft`: listener `throw new \RuntimeException()` → status `draft_created`, `error_code === ''`.
- [ ] **Step 5:** Chạy filter các test trên → FAIL.
- [ ] **Step 6:** Trong `mark_created`, ngay sau `update_status` và trước khối `announce_tax_mismatch`, gọi `private function announce_draft_created( InvoiceRecord $invoice, string $invoice_id ): void`. Hàm này `find()` lại bản ghi; chỉ khi status là `DRAFT_CREATED` và `matbao_invoice_id === $invoice_id` thì `do_action( self::DRAFT_CREATED_HOOK, $stored )`. Bọc try/catch `\Throwable` → `error_log` + `CaughtFailure::report( $failure, self::MONITORING_COMPONENT, 'draft_created listener failed', $invoice->order_id )`. Chạy lại → PASS.
- [ ] **Step 7:** Viết test trong `MatbaoStatusSyncTest`, dùng `draft()`, `answer()`, `issued_row()`:
  - `test_status_changed_hook_payload`: Nháp(1) → row status 3 → phát 1 lần với `(invoice, 1, 3)`.
  - `test_status_changed_hook_from_null`: `matbao_status` null → 4 → phát với `from === null`.
  - `test_same_status_does_not_fire_hook`: Nháp → 3, rồi `sync_one( reload )` vẫn trả 3 → tổng 1 lần.
  - `test_concurrent_detection_fires_once`: hai `sync_one` cùng bản đọc cũ → lần hai `STALE` → tổng 1 lần.
  - `test_throwing_status_listener_keeps_sync`: listener ném → outcome `SyncOutcome::UPDATED`, trạng thái được ghi.
- [ ] **Step 8:** Chạy → FAIL.
- [ ] **Step 9:** Trong `apply()`, sau khi xử lý `RecordResult::STALE`: nếu `null !== $snapshot->status && $snapshot->status !== $read->matbao_status` thì gọi `private function announce_status_change( int $invoice_id, ?int $from, int $to ): void` (find lại, null thì return, do_action trong try/catch giống `notify()`). Gọi hàm này trước `notify()` hiện có. Chạy lại → PASS.
- [ ] **Step 10:** `einv composer lint && einv composer analyse && einv composer test:integration` → toàn bộ PASS.
- [ ] **Step 11:** Commit `feat: fire draft created and Mat Bao status changed hooks`.

---

## Task 2: Công tắc tin tiến độ trong cài đặt — implements 2

**Covers:** 2.1, 2.2, 2.3
**Difficulty:** Normal
**Blocked by:** none

**Files:**
- Modify: `src/Settings.php` (cạnh `lark_enabled` ~115-135)
- Modify: `src/Admin/SettingsController.php` (`save_lark` ~415-452)
- Modify: `src/Admin/SettingsPage.php` (`render_lark_panel` ~295-330)
- Test: `tests/integration/SettingsLarkSwitchTest.php`, `tests/integration/SettingsCredentialsRestTest.php`, `tests/integration/SettingsPageTest.php`

**Interfaces:**
- Produces: `Settings::lark_notify_draft()`, `lark_notify_issued()`, `save_lark_notify()`; route params theo Contracts.

- [ ] **Step 1:** Viết test trong `SettingsLarkSwitchTest`:
  - `test_progress_switches_default_off_even_with_webhook`: cả hai getter false.
  - `test_saved_progress_switches_win`: lưu `(true, false)` → getter tương ứng.
  - `test_saving_progress_keeps_alert_switch`: `save_lark_enabled(true)` rồi `save_lark_notify(true, true)` → `lark_enabled(false)` vẫn true.
- [ ] **Step 2:** Chạy → FAIL. Cài 3 method bằng `string_value()`/`update()`; giá trị bật là đúng `'1'`. Chạy → PASS.
- [ ] **Step 3:** Viết test REST trong `SettingsCredentialsRestTest`:
  - `test_turn_on_draft_notifications_keeps_webhook`: đã lưu webhook + secret, POST `enabled=1, notify_draft=1, webhook_url=''` → 200, `lark_notify_draft()` true, webhook/secret không đổi.
  - `test_progress_switch_without_any_webhook_is_refused`: chưa có webhook, POST `notify_issued=1` → 422, cả ba công tắc false, `has_lark()` false.
  - `test_turning_off_progress_keeps_alert_and_webhook`: cả ba bật, POST `enabled=1, webhook_url=''` → 200, notice không chứa "Đã tắt cảnh báo Lark", `lark_enabled` true, cả hai progress false.
  - `test_all_switches_off_without_webhook_is_saved`: chưa có webhook, POST trống → 200 success, cả ba false.
  - Mở rộng `test_lark_switch_can_be_turned_off_when_the_stored_webhook_is_unreadable`: bật progress trước, sau đó assert hai getter progress false.
- [ ] **Step 4:** Chạy → FAIL. Sửa `save_lark`: đọc `$notify_draft = '1' === raw_param('notify_draft')` và `$notify_issued` tương tự. Nhánh tắt sớm đổi điều kiện thành `! $enabled && ! $notify_draft && ! $notify_issued && …`; trong nhánh gọi `save_lark_enabled(false)` + `save_lark_notify(false, false)`. Đường lưu webhook gọi thêm `save_lark_notify( $notify_draft, $notify_issued )` cạnh `save_lark_enabled`. Notice giữ nguyên (design §7). Chạy toàn bộ `SettingsCredentialsRestTest` → PASS, kể cả test cũ.
- [ ] **Step 5:** Viết test trong `SettingsPageTest`:
  - Mở rộng `test_notifications_tab_contents`: có `name="notify_draft"`, `name="notify_issued"`, chuỗi "Báo khi tạo nháp", "Báo khi hóa đơn được cấp mã/phê duyệt".
  - `test_progress_switches_unchecked_by_default_and_checked_when_saved`: site có webhook → hai checkbox không `checked`; sau `save_lark_notify(true, true)` → cả hai `checked`.
- [ ] **Step 6:** Chạy → FAIL. Thêm hai `<label><input type="checkbox" name="notify_draft|notify_issued" value="1" checked(...)/>…</label>` ngay dưới công tắc "Bật cảnh báo Lark", dùng cùng class markup. Kèm help text `Gửi tin vào cùng group Lark khi hóa đơn nháp được tạo / khi hóa đơn được cấp mã hoặc CQT phê duyệt.`. Chạy → PASS.
- [ ] **Step 7:** `einv composer lint && einv composer analyse && einv composer test:integration` → PASS.
- [ ] **Step 8:** Commit `feat: add Lark progress notification switches`.

---

## Task 3: Gửi tin tiến độ qua Lark — implements 3

**Covers:** 3.1, 3.2, 3.3, 3.4, 3.5
**Difficulty:** Hard
**Blocked by:** Task 1, Task 2

**Files:**
- Create: `src/Alert/ProgressNotifications.php`
- Modify: `src/Plugin.php` (đăng ký, cạnh `Alert\InvoiceAlerts::register()`)
- Create: `tests/integration/Support/LarkFixture.php` (trait: `configure_lark(): void`, `run_actions( string $hook ): int`, `lark_route(): string`)
- Modify: `tests/integration/InvoiceAlertTest.php`, `tests/integration/Monitoring/SameHintEverywhereTest.php`, `tests/integration/Monitoring/WorkflowMonitoringTest.php` (thay helper private bằng trait)
- Test: Create `tests/integration/ProgressNotificationTest.php` (extends `InvoiceWorkflowTestCase`, `use MonitoringFixture, LarkFixture`; `set_up()` gọi `InvoiceAlerts::register()` và `ProgressNotifications::register()`)

**Interfaces:**
- Consumes: `DraftInvoiceWorkflow::DRAFT_CREATED_HOOK`, `MatbaoStatusSync::STATUS_CHANGED_HOOK`, `MatbaoStatus::is_milestone()`, `Settings::lark_notify_draft()`/`lark_notify_issued()`, `CredentialStore::lark()`, `LarkClient::send_text()`, `LarkError::$retryable`, `InvoiceAlerts::LARK_BACKOFF_SECONDS`, `CaughtFailure::report()`.
- Produces: `ProgressNotifications` API theo Contracts.

- [ ] **Step 0:** Refactor: trích `configure_lark()`/`run_alert_actions()` từ ba test hiện có vào trait `LarkFixture` (`run_actions( InvoiceAlerts::SEND_ACTION )`). Chạy `einv composer test:integration` → PASS không đổi số test. Commit `test: share Lark fixture across integration tests`.
- [ ] **Step 1:** Viết test nhóm nháp:
  - `test_new_draft_sends_one_message`: bật `notify_draft`; đơn hoàn tất, create OK; trước khi chạy action chưa có request Lark (Queue not yet run); chạy action → đúng 1 request, text chứa `Đã tạo hóa đơn nháp`, `#<id>` và `$order->get_edit_order_url()`.
  - `test_adopted_draft_sends_one_message`.
  - `test_recreated_draft_sends_another_message`: nháp đầu tạo xong (1 tin), đánh dấu xóa qua `MatbaoStatusSync` (`notFound`), gọi `DraftInvoiceWorkflow::restart( $order_id, … )` như `InvoiceController` dòng ~219 rồi chạy action tạo nháp với create trả mã mới → tổng 2 tin.
  - `test_draft_with_tax_warning_still_notifies`: dùng fixture của `TaxTotalMismatchWarningTest` → tin tiến độ 1 và alert `tax_total_mismatch` vẫn tồn tại trong `AlertStore`.
  - `test_failed_create_sends_no_progress_message`.
- [ ] **Step 2:** Viết test nhóm hoàn tất:
  - `test_issued_by_sync_sends_one_message` (chứa `Hóa đơn đã hoàn tất`, `Đã cấp mã/tiếp nhận`).
  - `test_form04_approved_sends_message` (chứa `[Mẫu 04/SS] CQT đã phê duyệt`).
  - `test_first_lookup_already_issued_sends_message` (`matbao_status` null → 4).
  - `test_same_status_next_time_sends_nothing`: ghi 9, `sync_one( reload )` vẫn trả 9 → 1 tin.
  - `test_manual_check_sends_message`: qua `MatbaoStatusSync::sync_one`.
  - `test_concurrent_detection_sends_one_message`.
  - `test_intermediate_status_sends_nothing` (3 và 5).
  - `test_abnormal_status_sends_no_progress_but_alerts` (2 → không có tin tiến độ; `AlertStore` có `matbao_sign_failed`).
  - `test_deleted_status_fires_hook_without_progress_message`.
- [ ] **Step 3:** Viết test nội dung, độ cô lập và công tắc:
  - `test_messages_contain_no_personal_data`: đơn có tên, email, địa chỉ, công ty, và row có `ghiChuCQT` → không xuất hiện trong body cả hai tin; không có webhook token hay số tiền.
  - `test_lark_400_leaves_invoice_and_reports_monitoring`: không có request create mới, không có admin notice (render `AdminAlertNotice` rỗng); `SentrySink` có event component `progress_notifications`; log không chứa webhook.
  - `test_queue_failure_keeps_draft`: filter `pre_as_enqueue_async_action` ném `RuntimeException` (cách của `InvoiceAlertTest::test_queue_exception_marks_the_alert_queue_failed`, chỉ ném khi hook là `SEND_ACTION`) → draft `draft_created`, `error_code === ''`.
  - `test_503_then_success_retries_after_one_minute`.
  - `test_persistent_502_stops_after_three_retries` → 4 request.
  - `test_event_while_switched_off_is_never_sent`.
  - `test_switched_off_before_delivery_drops_message`.
  - `test_deactivation_cancels_pending_progress`: sau 503, `Plugin::deactivate()` → `as_next_scheduled_action( SEND_ACTION )` false.
  - `test_alerts_off_progress_on` (scenario failure-alerts): `lark_enabled=false`, `notify_draft=true`; một đơn tạo nháp, một đơn lỗi → tin nháp được gửi, alert ghi `disabled`.
  - `test_successful_send_creates_no_monitoring_event`.
- [ ] **Step 4:** Chạy `--filter ProgressNotificationTest` → FAIL (class chưa có).
- [ ] **Step 5:** Tạo `ProgressNotifications` (mỗi hàm một trách nhiệm):
  - `register()` gắn hai hook và `SEND_ACTION` (4 args).
  - `on_draft_created`: kiểm tra `lark_notify_draft()` → `enqueue( order_id, 'draft_created', '', 0 )`.
  - `on_status_changed`: kiểm tra `MatbaoStatus::tryFrom($to)?->is_milestone()` và `lark_notify_issued()` → `enqueue( …, 'matbao_status', (string) $to, 0 )`.
  - `private static function enqueue( int $order_id, string $event, string $value, int $attempt ): void` dùng `as_enqueue_async_action( SEND_ACTION, $args, DraftInvoiceWorkflow::GROUP )` trong `try/catch ( \Throwable )`; ném hoặc 0 → `error_log` (không PII).
- [ ] **Step 6:** Cài `send()` qua `Monitor::with_order_context`, toàn bộ thân bọc `try/catch ( \Throwable )` nên `send()` không bao giờ ném; tách private helper `switch_on( string $event ): bool`, `message( int $order_id, string $event, string $value ): ?string`, `schedule_retry( int $order_id, string $event, string $value, int $attempt ): bool`, `report_failure( \Throwable $failure, int $order_id ): void`:
  - Kiểm tra lại công tắc theo `$event` và `CredentialStore::lark()`; tắt hoặc null → return.
  - `message()` soạn text theo Global Constraints; trả null khi `$event` lạ, `MatbaoStatus::tryFrom` null hoặc `! is_milestone()` → return. Liên kết là `get_edit_order_url()` khi `wc_get_order` trả `WC_Order`, nếu không thì chuỗi rỗng (như `InvoiceAlerts::message`).
  - `LarkClient::send_text`.
  - `catch LarkError` retryable và `$attempt < count(LARK_BACKOFF_SECONDS)` → `as_schedule_single_action( time() + LARK_BACKOFF_SECONDS[$attempt], SEND_ACTION, [..., $attempt + 1], GROUP )`. Kết quả 0 thì coi như thất bại cuối.
  - Thất bại cuối → `error_log( 'einvoice-matbao: Lark progress message failed (' . get_class() . ').' )` + `CaughtFailure::report( $failure, 'progress_notifications', 'Lark progress message failed', $order_id )`.
- [ ] **Step 7:** Thêm `Alert\ProgressNotifications::register();` vào `Plugin.php` sau `InvoiceAlerts::register()`. Chạy `--filter ProgressNotificationTest` → PASS.
- [ ] **Step 8:** `einv composer lint && einv composer analyse && einv composer test` → PASS.
- [ ] **Step 9:** Commit `feat: send Lark progress notifications for drafts and completed invoices`.

---

## Task 4: Tài liệu — implements 4

**Covers:** 4.1, 4.2
**Difficulty:** Easy
**Blocked by:** Task 3

**Files:**
- Modify: `docs/huong-dan-su-dung.md` (mục "Cảnh báo Lark" ~119-123)
- Modify: `docs/phat-trien.md` (mục "Cảnh báo (admin notice và Lark)" ~182-194)

- [ ] **Step 1:** Trong `huong-dan-su-dung.md`, thêm đoạn mô tả hai công tắc. Hai công tắc mặc định tắt, kể cả site đã có webhook, và dùng chung webhook. Tin nháp gửi khi có nháp, kể cả nháp tạo lại. Tin hoàn tất gửi khi trạng thái là "Đã cấp mã/tiếp nhận" hoặc "[Mẫu 04/SS] CQT đã phê duyệt". Nội dung tin giống mức privacy của tin cảnh báo, và không gửi bù.
- [ ] **Step 2:** Trong `phat-trien.md`, thêm mục con "Tin tiến độ (`Alert\ProgressNotifications`)". Mục này mô tả hai hook (tham số theo Contracts; phát bất kể công tắc; payload là `InvoiceRecord` đầy đủ, có dữ liệu người mua, nên listener phải tự bảo vệ). Nêu rõ action `einvoice_matbao_send_progress` (args, retry, không store, rủi ro trùng một tin) và tin tiến độ không có admin notice.
- [ ] **Step 3:** Commit `docs: describe Lark progress notifications and hooks`.

---

## Scenario → test

**lark-progress-notifications**
- Existing site after upgrade → `SettingsLarkSwitchTest::test_progress_switches_default_off_even_with_webhook` + `SettingsPageTest::test_progress_switches_unchecked_by_default_and_checked_when_saved`
- Turn on draft notifications → `SettingsCredentialsRestTest::test_turn_on_draft_notifications_keeps_webhook`
- Enable progress without webhook → `SettingsCredentialsRestTest::test_progress_switch_without_any_webhook_is_refused`
- Turn off progress keeps alert and webhook → `SettingsCredentialsRestTest::test_turning_off_progress_keeps_alert_and_webhook`
- All switches off without webhook → `SettingsCredentialsRestTest::test_all_switches_off_without_webhook_is_saved`
- New draft → `ProgressNotificationTest::test_new_draft_sends_one_message`
- Adopted draft → `ProgressNotificationTest::test_adopted_draft_sends_one_message`
- Recreated draft → `ProgressNotificationTest::test_recreated_draft_sends_another_message`
- Draft with tax warning → `ProgressNotificationTest::test_draft_with_tax_warning_still_notifies`
- Create fails → `ProgressNotificationTest::test_failed_create_sends_no_progress_message`
- Issued by hourly sync → `ProgressNotificationTest::test_issued_by_sync_sends_one_message`
- Form 04 approved → `ProgressNotificationTest::test_form04_approved_sends_message`
- First lookup already issued → `ProgressNotificationTest::test_first_lookup_already_issued_sends_message`
- Same status next time → `ProgressNotificationTest::test_same_status_next_time_sends_nothing`
- Detected by manual check → `ProgressNotificationTest::test_manual_check_sends_message`
- Concurrent detection → `ProgressNotificationTest::test_concurrent_detection_sends_one_message` + `MatbaoStatusSyncTest::test_concurrent_detection_fires_once`
- Intermediate status → `ProgressNotificationTest::test_intermediate_status_sends_nothing`
- Abnormal status → `ProgressNotificationTest::test_abnormal_status_sends_no_progress_but_alerts`
- No personal data → `ProgressNotificationTest::test_messages_contain_no_personal_data`
- Queue not yet run → `ProgressNotificationTest::test_new_draft_sends_one_message` (assert trước khi chạy action)
- Deactivation with pending retry → `ProgressNotificationTest::test_deactivation_cancels_pending_progress`
- Lark rejects the message → `ProgressNotificationTest::test_lark_400_leaves_invoice_and_reports_monitoring`
- Queueing fails → `ProgressNotificationTest::test_queue_failure_keeps_draft`
- 503 then success → `ProgressNotificationTest::test_503_then_success_retries_after_one_minute`
- Persistent 502 → `ProgressNotificationTest::test_persistent_502_stops_after_three_retries`
- Event while switched off → `ProgressNotificationTest::test_event_while_switched_off_is_never_sent`
- Switched off before delivery → `ProgressNotificationTest::test_switched_off_before_delivery_drops_message`
- Status hook payload → `MatbaoStatusSyncTest::test_status_changed_hook_payload`
- Draft hook payload → `DraftInvoiceWorkflowTest::test_draft_created_hook_fires_once_with_stored_draft`
- Throwing listener → `DraftInvoiceWorkflowTest::test_throwing_draft_created_listener_keeps_the_draft`

**failure-alerts**
- Existing site keeps alerts / New site default / Switch off keeps webhook / Enable without webhook → các test hiện có trong `SettingsLarkSwitchTest`, `SettingsCredentialsRestTest` (`test_lark_switch_*`) và `SettingsPageTest::test_lark_switch_is_checked_for_a_site_with_a_saved_webhook_and_unchecked_for_a_new_site`, chạy hồi quy ở Task 2
- Alerts off, progress on → `ProgressNotificationTest::test_alerts_off_progress_on`

**admin-settings**
- Notifications tab contents → `SettingsPageTest::test_notifications_tab_contents` (mở rộng)
- Saving one notification card → `SettingsPageTest::test_saving_lark_leaves_the_monitoring_card` (hồi quy)
- Invoicing tab contents / Monitoring tab contents / Advanced tab contents / Template list stays with credentials → test hiện có trong `SettingsPageTest` và `SettingsTabsRestTest`, không đổi, chạy hồi quy
