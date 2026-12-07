# Verification Report

**Change**: `lark-success-notifications`
**Verified at**: `2026-12-07 15:40` (UTC)
**Iteration**: `1`
**Verifier**: parent session (validate, tasks, test suite, clean tree, kiểm tra lại evidence) + `superspec.verifier` (evidence độc lập cho check 3–5, read-only)

---

## 1. Structural Validation (`openspec validate <change>`)

- [x] The command passes for this change

**Result**:

```text
$ openspec validate lark-success-notifications --strict   (cwd: worktree)
Change 'lark-success-notifications' is valid
exit=0
```

---

## 2. Task Completion (`tasks.md`)

- [x] Every box is ticked, or each open box has a recorded reason

`grep -c "^- \[x\]"` = 13, `grep -c "^- \[ \]"` = 0.

| Open task | Reason | Blocks archive? |
|---|---|---|
| — | — | — |

---

## 3. Requirement Evidence

- [x] ADDED / MODIFIED: implementation evidence (file / line)
- [x] REMOVED: không có
- [x] RENAMED: không có

| Requirement | Operation | Status | Evidence (file:line) or reason |
|---|---|---|---|
| Progress notification switches | ADDED | Pass | `src/Settings.php:140,147,157`; `src/Admin/SettingsController.php:427-431,455`; `src/Admin/SettingsPage.php:314,321` |
| Draft created notification | ADDED | Pass | `src/Invoice/DraftInvoiceWorkflow.php:731-735` (gọi từ `mark_created`, trước `announce_tax_mismatch`); `src/Alert/ProgressNotifications.php:47,155` |
| Completed invoice notification | ADDED | Pass | `src/Invoice/MatbaoStatusSync.php:262-268` (sau STALE/FAILED); `src/Invoice/MatbaoStatus.php:58`; `src/Alert/ProgressNotifications.php:60,164` |
| Progress message content and privacy | ADDED | Pass | `src/Alert/ProgressNotifications.php:149-165` (chỉ số đơn, nhãn, `label()`, `get_edit_order_url()`) |
| Progress delivery is asynchronous | ADDED | Pass | `src/Alert/ProgressNotifications.php:92,183` (group `DraftInvoiceWorkflow::GROUP`); `src/Plugin.php:70-72` → `Uninstaller::cancel_scheduled_actions` |
| Progress failures never affect the invoice | ADDED | Pass | `src/Alert/ProgressNotifications.php:74` (guard `\Throwable`), `:90-98` (lỗi queue chỉ log), `:199` (`CaughtFailure::report`, component `progress_notifications`) |
| Progress retry for temporary failures | ADDED | Pass | `src/Alert/ProgressNotifications.php:109-120,176-190` (`InvoiceAlerts::LARK_BACKOFF_SECONDS`, `LarkError::$retryable`) |
| Switch state decides delivery | ADDED | Pass | `src/Alert/ProgressNotifications.php:48,61` (kiểm tra lúc enqueue), `:109-113,131` (kiểm tra lúc gửi) |
| Public status changed hook | ADDED | Pass | `src/Invoice/MatbaoStatusSync.php:53,262-268` |
| Public draft created hook | ADDED | Pass | `src/Invoice/DraftInvoiceWorkflow.php:73,731-735` |
| Lark alert switch (failure-alerts) | MODIFIED | Pass | `src/Admin/SettingsController.php:425-455`; `ProgressNotifications` không đọc `lark_enabled` |
| Settings grouped by tab (admin-settings) | MODIFIED | Pass | `src/Admin/SettingsPage.php:310-325` |

---

## 4. Scenario Coverage

- [x] Every scenario maps to a test
- [x] The project test command was run fresh in this step

**Test command**: `docker-compose exec -T -w /var/www/html/wp-content/plugins/einvoice-matbao wordpress composer check` (cwd: worktree, stack `einv-lark`; gồm PHPCS, PHPStan, floor guard, PHPUnit integration và without-woocommerce)
**Result**: exit 0. PHPCS sạch; PHPStan `[OK] No errors`; `Floor guard OK`; integration `OK (1320 tests, 12237 assertions)`; without-woocommerce `OK (8 tests, 21 assertions)`. Lần chạy riêng các test của change: `OK (56 tests, 549 assertions)`.

`PNT` = `tests/integration/ProgressNotificationTest.php`. Verifier đã đọc thân từng test và xác nhận có assert đúng THEN.

| Scenario | Test |
|---|---|
| Existing site after upgrade | `SettingsLarkSwitchTest::test_progress_switches_default_off_even_with_webhook`, `SettingsPageTest::test_progress_switches_unchecked_by_default_and_checked_when_saved` |
| Turn on draft notifications | `SettingsCredentialsRestTest::test_turn_on_draft_notifications_keeps_webhook` |
| Enable progress without webhook | `SettingsCredentialsRestTest::test_progress_switch_without_any_webhook_is_refused` |
| Turn off progress keeps alert and webhook | `SettingsCredentialsRestTest::test_turning_off_progress_keeps_alert_and_webhook` |
| All switches off without webhook | `SettingsCredentialsRestTest::test_all_switches_off_without_webhook_is_saved` |
| New draft | `PNT::test_new_draft_sends_one_message` |
| Adopted draft | `PNT::test_adopted_draft_sends_one_message` |
| Recreated draft | `PNT::test_recreated_draft_sends_another_message` |
| Draft with tax warning | `PNT::test_draft_with_tax_warning_still_notifies` |
| Create fails | `PNT::test_failed_create_sends_no_progress_message` |
| Issued by hourly sync | `PNT::test_issued_by_sync_sends_one_message` |
| Form 04 approved | `PNT::test_form04_approved_sends_message` |
| First lookup already issued | `PNT::test_first_lookup_already_issued_sends_message` |
| Same status next time | `PNT::test_same_status_next_time_sends_nothing` |
| Detected by manual check | `PNT::test_manual_check_sends_message` |
| Concurrent detection | `PNT::test_concurrent_detection_on_the_same_stale_read_sends_one_message`, `MatbaoStatusSyncTest::test_concurrent_detection_fires_once` |
| Intermediate status | `PNT::test_intermediate_status_sends_nothing` |
| Abnormal status | `PNT::test_abnormal_status_sends_no_progress_but_alerts` |
| No personal data | `PNT::test_messages_contain_no_personal_data` |
| Queue not yet run | `PNT::test_new_draft_sends_one_message` (assert trước khi chạy queue) |
| Deactivation with pending retry | `PNT::test_deactivation_cancels_pending_progress` |
| Lark rejects the message | `PNT::test_lark_400_leaves_invoice_and_reports_monitoring` |
| Queueing fails | `PNT::test_queue_failure_keeps_draft`, `PNT::test_queue_returning_zero_keeps_draft` |
| 503 then success | `PNT::test_503_then_success_retries_after_one_minute` |
| Persistent 502 | `PNT::test_persistent_502_stops_after_three_retries` |
| Event while switched off | `PNT::test_event_while_switched_off_is_never_sent` |
| Switched off before delivery | `PNT::test_switched_off_before_delivery_drops_message` |
| Status hook payload | `MatbaoStatusSyncTest::test_status_changed_hook_payload` |
| Draft hook payload | `DraftInvoiceWorkflowTest::test_draft_created_hook_fires_once_with_stored_draft` |
| Throwing listener | `DraftInvoiceWorkflowTest::test_throwing_draft_created_listener_keeps_the_draft` |
| Existing site keeps alerts / New site default / Switch off keeps webhook / Enable without webhook (failure-alerts) | test hồi quy có sẵn: `SettingsLarkSwitchTest`, `SettingsCredentialsRestTest::test_lark_switch_*`, `SettingsPageTest::test_lark_switch_is_checked_for_a_site_with_a_saved_webhook_and_unchecked_for_a_new_site`, `InvoiceAlertTest` |
| Alerts off, progress on (failure-alerts) | `PNT::test_alerts_off_progress_on` |
| Notifications tab contents | `SettingsPageTest::test_notifications_tab_contents` |
| Saving one notification card / Invoicing / Monitoring / Advanced tab contents / Template list stays with credentials | test hồi quy có sẵn trong `SettingsPageTest`, `SettingsTabsRestTest` (không đổi, pass trong lần chạy mới) |

---

## 5. Design and Contract Coherence (warning only)

- [x] Decisions in design.md match the code (§1–§8, gồm chuỗi tin nhắn chính xác từng ký tự, không `unique`, group, kiểm tra công tắc ở cả hai đầu, re-find trước khi phát hook)
- [x] Contracts in plan.md, with the Contract deviations recorded in apply.md, match the code

| Contract (plan.md) | Kết quả | Đối chiếu |
|---|---|---|
| `einvoice_matbao_draft_created` action | Matched | `DraftInvoiceWorkflow.php:735` (1 arg); listener đăng ký `10, 1` |
| `einvoice_matbao_matbao_status_changed` action | Matched | `MatbaoStatusSync.php:268` (3 arg); listener đăng ký `10, 3` |
| `DraftInvoiceWorkflow::DRAFT_CREATED_HOOK` | Matched | `DraftInvoiceWorkflow.php:73` |
| `MatbaoStatusSync::STATUS_CHANGED_HOOK` | Matched | `MatbaoStatusSync.php:53` |
| `MatbaoStatus::is_milestone()` | Matched | `MatbaoStatus.php:58` |
| `Settings::lark_notify_draft()` / `lark_notify_issued()` | Matched | `Settings.php:140,147` |
| `Settings::save_lark_notify()` | Matched | `Settings.php:157` |
| `POST einvoice-matbao/v1/settings/lark` params | Matched | `SettingsController.php:427-428` |
| `ProgressNotifications::SEND_ACTION` | Matched | `ProgressNotifications.php:28,92` (4 arg) |
| `ProgressNotifications` API | Matched | `ProgressNotifications.php:36,47,60,74` |

| Contract deviation (apply.md) | Kết quả |
|---|---|
| `send()` + private `deliver()` | Matched: `ProgressNotifications.php:74,109`; shape public không đổi |
| `LarkFixture` | Matched: `tests/integration/Support/LarkFixture.php` |
| Test "Recreated draft" dùng `restart()` trực tiếp | Matched: `PNT` (đường `sync_one` notFound → `restart` → action nháp) |

**Drift warnings** (non-blocking):

- None

---

## 6. Clean Tree and Commit Range

- [x] Working tree is clean (`git status --porcelain` rỗng trước khi viết receipt này)

**Commit range**: `87a09e8..41a5d1c` (12 commit; thêm commit verify.md)

---

## Issues

**CRITICAL**: không có.

**WARNING**:
- Chưa kiểm chứng E2E với Lark thật hoặc qua UI wp-admin: mọi test dùng Lark giả ở biên HTTP, và bộ e2e trình duyệt không phủ Lark (`tests/e2e/README.md`). Khuyến nghị trước khi merge, trên stack dev (`http://localhost:8093/wp-admin`):
  1. Lưu webhook của một group thử.
  2. Tick "Báo khi tạo nháp" và "Báo khi hóa đơn được cấp mã/phê duyệt".
  3. Hoàn thành một đơn với Mắt Bão giả, rồi chạy action queue (`wp action-scheduler run`).
  4. Xác nhận tin "Đã tạo hóa đơn nháp" xuất hiện trong group.
  5. Seed trạng thái 4 qua fake `/__control/seed`, bấm "Kiểm tra trạng thái" và xác nhận tin "Hóa đơn đã hoàn tất".
- `apply.md` ghi feature branch là `main`: commit artifact `87a09e8` nằm trên `main` local chưa push. Khuyến nghị trước finalize: tạo feature branch (ví dụ `git branch feat/lark-success-notifications 87a09e8`), reset `main` local về `origin/main`, và ghi feature branch mới vào `apply.md`. Nếu không, finalize phải dùng escape hatch thủ công.

**SUGGESTION**:
- `SettingsCredentialsRestTest::test_progress_switch_without_any_webhook_is_refused` chưa assert nội dung notice tiếng Việt. Thêm `assertStringContainsString( 'data-einv-status="error"', … )` như test `test_lark_switch_on_without_any_webhook_is_refused_and_writes_nothing`.
- Scenario "Existing site after upgrade" được phủ qua getter và checkbox; có thể thêm một test PNT với `lark_enabled` bật, webhook có sẵn, khóa progress chưa lưu, rồi tạo nháp và assert 0 tin tiến độ.

---

## Overall Decision

- [ ] PASS: proceed with `/opsx-continue` to finalize
- [x] PASS_WITH_WARNINGS: proceed, noting: chưa kiểm chứng E2E với Lark thật hoặc UI; feature branch đang là `main` và cần xử lý trước finalize
- [ ] FAIL: fix the cause, then re-apply (iteration N+1)

**Next step**:

Làm bước kiểm tra Lark thật ở mục WARNING (khuyến nghị), xử lý feature branch, rồi chạy `/opsx-continue` trong worktree để tạo `finalize`, sau đó `/opsx-archive`.
