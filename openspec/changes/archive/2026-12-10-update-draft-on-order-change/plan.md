# Cập nhật nháp khi đơn đổi — Implementation Plan

> Executed via `/opsx-apply`, which chooses the executor.
> Spec reference: this change's `specs/` and `design.md`.

**Goal:** Cho phép ghi đè hóa đơn nháp từ đơn hiện tại (nút thủ công và công tắc tự động mặc định tắt), chỉ khi Mắt Bão xác nhận hóa đơn còn là nháp.

**Architecture:** Một dịch vụ `DraftUpdater` dùng chung cho hai đường vào. Payload ghi đè dùng lại `DraftPayloadBuilder` với `KTraMTChieuTrung=2`, không `MaTraCuu`. Tự động chạy qua Action Scheduler từ `OrderChangeWatcher`, thủ công qua route REST mới. Không đổi schema DB.

**Tech Stack:** PHP 8.2+, WordPress, WooCommerce (HPOS), Action Scheduler, HTMX fragment, PHPUnit (`composer test:integration`), phpcs, phpstan.

---

## Contracts

| Name | new / modified | Shape | public |
|---|---|---|---|
| `InvoiceErrorCode::ORDER_CHANGED_AFTER_ISSUE` | new | `'order_changed_after_issue'`, kind `ORDER`, `needs_attention()` true, `is_post_draft_warning()` true | public |
| `InvoiceErrorCode::DRAFT_UPDATE_FAILED` | new | `'draft_update_failed'`, kind `MATBAO`, `needs_attention()` true, `is_post_draft_warning()` true | public |
| `InvoiceErrorCode::is_post_draft_warning()` | modified | thêm hai case mới vào danh sách | no |
| `Settings::auto_update_draft()` / `save_auto_update_draft(bool)` | new | `bool` / `void`; khóa option `auto_update_draft`, `'1'` (bật) hoặc `''` (tắt, theo `delete_data_on_uninstall`), mặc định `false` | no |
| `DraftPayloadBuilder::build()` | modified | thêm tham số cuối `int $duplicate_mode = self::DUPLICATE_SKIP`; `DUPLICATE_SKIP = 1`, `DUPLICATE_OVERWRITE = 2` → `KTraMTChieuTrung` | no |
| `DraftUpdater` | new | `final class DraftUpdater { public function update( InvoiceRecord $invoice ): DraftUpdateResult; public static function run( int $order_id ): void; public const ACTION = 'einvoice_matbao_update_draft'; }` — chỉ điều phối | no |
| `DraftUpdateLookup` | new | `final class DraftUpdateLookup { public function find_single_draft( MatbaoClient $client, InvoiceRecord $invoice ): DraftLookupResult }` trả `FOUND`/`NOT_DRAFT`/`AMBIGUOUS`/`MISSING` | no |
| `DraftUpdateRecorder` | new | `final class DraftUpdateRecorder` với `start()`, `success()`, `failure()`, `issued()` ghi attempt, trạng thái, ghi chú đơn, hook; hằng `DRAFT_UPDATED_HOOK`, `OUTCOME_UPDATED`, `OUTCOME_UPDATE_FAILED` (thêm `start()` khi apply: mở attempt trước lookup để lookup lỗi/không phải nháp cũng có dòng `update_failed` trong lịch sử). Lệch hợp đồng nội bộ khác: (a) `DraftUpdater::send` lưu snapshot người mua TRƯỚC khi gọi Mắt Bão, có chủ đích; (b) `DraftUpdateRecorder::success` ghi cảnh báo `tax_total_mismatch` qua `record_warning` sau `update_status` khi payload có chênh lệch thuế; (c) `DraftUpdater::run()` thoát sớm khi công tắc tắt, nút thủ công `update()` thì không phụ thuộc công tắc; (d) lý do lỗi không lưu message tự do của Mắt Bão, chỉ câu cố định kèm mã | no |
| `DraftLookupResult` | new | `enum DraftLookupResult: string { FOUND, NOT_DRAFT, AMBIGUOUS, MISSING }` (kiểu trả về của `DraftUpdateLookup`) | no |
| `DraftUpdateResult` | new | `enum DraftUpdateResult: string { UPDATED, ISSUED, FAILED, BUSY, WRONG_STATUS, REFUNDED }` | no |
| `InvoiceRepository::claim_update( int ): bool`, `release_update( int ): void`, `record_warning( int, InvoiceErrorCode, string ): void` | new | khóa `INSERT IGNORE` vào `{$wpdb->options}` (`rows_affected === 1`; xóa khóa > 5 phút và đóng attempt mở thành `abandoned`); `record_warning` là một `UPDATE` ghi `error_code`, `error_kind`, `status_reason`, `alert_cycle = alert_cycle + 1`, giữ status | no |
| Hook `einvoice_matbao_draft_updated` | new | `do_action( 'einvoice_matbao_draft_updated', InvoiceRecord $invoice )`, một lần mỗi lần ghi đè thành công | public |
| Action Scheduler action `einvoice_matbao_update_draft` | new | args `array( int $order_id )`, group `einvoice-matbao`, unique | public |
| Attempt outcome | modified | thêm giá trị `updated`, `update_failed` (cột text tự do, không schema) | no |
| REST `POST /settings/draft-update` | new | param `auto_update_draft` (`'1'` bật, thiếu hoặc khác `'1'` là tắt) → HTML fragment | public |
| REST `POST /invoices/{id}/update-draft` | new | param `confirm=1` → HTML fragment; 409 khi không đủ điều kiện hoặc thua đua | public |

Thứ tự quan trọng trong `DraftUpdater::update()`: lấy `OrderState::encode()` trước khi dựng payload; khi tới bước quyết định (thành công, từ chối, không còn là nháp) thay `order_state` bằng giá trị đó qua `replace_order_state()` (CAS); chỉ truyền `matbao_invoice_id` cho `update_status` khi khác giá trị đã lưu (nếu không các cột trạng thái Mắt Bão bị reset).

---

## Task 1: Mã lỗi và công tắc — implements 1

**Covers:** 1.1, 1.2, 1.3
**Difficulty:** Normal
**Blocked by:** none

**Files:**
- Modify: `src/Invoice/InvoiceErrorCode.php`, `src/Settings.php`, `src/Admin/SettingsController.php`, `src/Admin/SettingsPage.php` (mẫu công tắc: `src/Uninstall/UninstallSettingsController.php`)
- Modify tests: `tests/integration/InvoiceErrorCodeTest.php`, `tests/integration/SettingsInvoicingRestTest.php`

- [ ] **Step 1:** Viết test thất bại trong `InvoiceErrorCodeTest` cho hai case mới (value, kind, label, hint không rỗng, `needs_attention()`, `is_post_draft_warning()`); chạy `composer test:integration -- --filter InvoiceErrorCodeTest`, thấy fail.
- [ ] **Step 2:** Thêm hai case vào `InvoiceErrorCode` (kind, label, hint tiếng Việt: `order_changed_after_issue` → "Hóa đơn không còn là nháp nên hệ thống không tự cập nhật. Kiểm tra và xử lý tay trên Mắt Bão (điều chỉnh hoặc thay thế)."; `draft_update_failed` → `Cập nhật nháp thất bại. Bấm "Kiểm tra trạng thái" rồi "Cập nhật nháp", hoặc sửa tay trên Mắt Bão.`); thêm vào `is_post_draft_warning()`. Chạy test, pass.
- [ ] **Step 3:** Viết test thất bại trong `SettingsInvoicingRestTest`: mặc định tắt; POST `/settings/draft-update` với `1` lưu bật, với `0` lưu tắt; người không phải admin bị từ chối và giá trị không đổi.
- [ ] **Step 4:** Thêm `auto_update_draft()` / `save_auto_update_draft()` vào `Settings` (theo mẫu `delete_data_on_uninstall`); route `save_draft_update` trong `SettingsController`; thẻ công tắc trong `render_invoicing_panel()` với cảnh báo "Bật công tắc này, nháp sẽ bị ghi đè và mất mọi chỉnh sửa tay trên Mắt Bão." Chạy test, pass.
- [ ] **Step 5:** `composer lint && composer analyse`; sửa lỗi; commit `feat: add draft update error codes and auto update setting`.

---

## Task 2: Payload ghi đè — implements 2

**Covers:** 2.1
**Difficulty:** Easy
**Blocked by:** none

**Files:**
- Modify: `src/Invoice/DraftPayloadBuilder.php`
- Modify tests: `tests/integration/DraftInvoiceWorkflowTest.php`

- [ ] **Step 1:** Viết test thất bại: `build()` mặc định cho `KTraMTChieuTrung = 1`; với `DUPLICATE_OVERWRITE` cho `2`; cả hai không có khóa `MaTraCuu`. Chạy, fail.
- [ ] **Step 2:** Thêm hằng `DUPLICATE_SKIP`, `DUPLICATE_OVERWRITE` và tham số `$duplicate_mode` vào `build()`; thay `'KTraMTChieuTrung' => 1` bằng tham số. Chạy toàn bộ `DraftInvoiceWorkflowTest`, pass.
- [ ] **Step 3:** `composer lint && composer analyse`; commit `feat: allow overwrite mode in draft payload`.

---

## Task 3: Dịch vụ cập nhật nháp — implements 3

**Covers:** 3.1, 3.2, 3.3
**Difficulty:** Very Hard
**Blocked by:** Task 1, Task 2

**Files:**
- Create: `src/Invoice/DraftUpdater.php`, `src/Invoice/DraftUpdateLookup.php`, `src/Invoice/DraftUpdateRecorder.php`, `src/Invoice/DraftUpdateResult.php`, `tests/integration/DraftUpdaterTest.php`
- Modify: `src/Invoice/InvoiceRepository.php` (khóa cập nhật), `src/Matbao/MatbaoClient.php` chỉ nếu cần đọc `maSoHDon` trả về (đã có từ `create_invoice()`), `tests/integration/Support/InvoiceWorkflowTestCase.php` (helper fake lookup draft/issued, sử dụng `fake_lookup_rows`)

- [ ] **Step 1:** Viết `DraftUpdaterTest` phủ chuỗi scenario của `draft-invoice-update`, mỗi cái một test: still a draft, already issued, ambiguous lookup, invoice not found, not a created draft, header of the overwrite (bắt payload gửi đi, assert `KTraMTChieuTrung=2`, `MTChieu`, `KHMSHDon`/`KHHDon`/`NLap` đã lưu, không `MaTraCuu`), default template changed since, buyer and lines refreshed, invalid buyer, order cannot be invoiced, refunded order, overwrite succeeds, stored state moves, second overwrite, Mat Bao rejects, transport failure, update does not use retry budget, double click. Dùng `drafted_order()`-kiểu setup từ `PostDraftOrderChangeTest`. Chạy, tất cả fail vì lớp chưa có.
- [ ] **Step 2:** Tạo `DraftUpdateResult` enum. Thêm `claim_update()`/`release_update()` (`INSERT IGNORE` vào bảng options, kiểm `rows_affected`; khóa quá 5 phút được gỡ bằng một `DELETE ... WHERE option_name = %s AND option_value < cutoff` có điều kiện rồi `INSERT IGNORE` lại, attempt mở của hóa đơn đóng `abandoned`; `autoload` = `no`) và `record_warning()` vào `InvoiceRepository`; test trong `tests/integration/InvoiceRepositoryTest.php` (hai claim liên tiếp thì lần hai false, release rồi claim lại true, khóa cũ được lấy lại, `record_warning` tăng `alert_cycle` và giữ status).
- [ ] **Step 3:** Tạo `DraftUpdateLookup` (lookup theo `MTChieu` và mẫu đã lưu; đúng một nháp khớp → `FOUND`; không phải nháp → `NOT_DRAFT`; nhiều dòng hoặc `MTChieu` khác → `AMBIGUOUS`; không có → `MISSING`) với test riêng, tái dùng `MatbaoInvoice::is_draft()`.
- [ ] **Step 4:** Cài `DraftUpdater::update()` từng sub-bước, chạy test sau mỗi sub-bước: (a) điều kiện: status ≠ `draft_created` → `WRONG_STATUS`, tổng hoàn tiền > 0 → `REFUNDED`, thiếu credentials → `FAILED`; (b) `claim_update` (thua → `BUSY`); (c) lookup (`NOT_DRAFT`/`AMBIGUOUS` → `ISSUED`, `MISSING` → `FAILED` với lý do không tìm thấy); (d) `BuyerSnapshotter::validate()`/`capture()` (không hợp lệ → `FAILED`, lý do nêu tên trường qua `DraftInvoiceWorkflow::invalid_buyer_reason()`); (e) build payload với `DUPLICATE_OVERWRITE`, mẫu đã lưu, `NLap` từ `issued_on` (null → hôm nay theo Asia/Ho_Chi_Minh), `InvoiceDataError` → `record_warning` với mã lỗi dữ liệu; (f) `create_invoice()`.
- [ ] **Step 5:** Cài `DraftUpdateRecorder` và nối vào `update()`. Thành công: `start_attempt`/`finish_attempt('updated')`, `update_status(DRAFT_CREATED, ...)` chỉ kèm `matbao_invoice_id` khi khác giá trị đã lưu, `replace_order_state`, ghi chú đơn không dữ liệu cá nhân, `do_action( 'einvoice_matbao_draft_updated', $invoice )` trong try/catch. Thất bại: `finish_attempt('update_failed')`, `record_warning(DRAFT_UPDATE_FAILED)`, `replace_order_state`, `do_action` needs-attention một lần. `ISSUED`: `record_warning(ORDER_CHANGED_AFTER_ISSUE)` và cùng thao tác trên. `release_update()` trong `finally`; bọc `Monitor::with_order_context`. Thêm test "không mất trạng thái Mắt Bão khi `maSoHDon` không đổi" và "order_state không bị nuốt thay đổi xen giữa". Chạy `DraftUpdaterTest` toàn bộ, pass.
- [ ] **Step 6:** `composer test:integration` toàn bộ, `composer lint && composer analyse`; commit `feat: add DraftUpdater service`.

---

## Task 4: Tự động cập nhật khi đơn đổi — implements 4

**Covers:** 4.1, 4.2
**Difficulty:** Hard
**Blocked by:** Task 1, Task 3

**Files:**
- Modify: `src/Invoice/OrderChangeWatcher.php`, `src/Invoice/DraftInvoiceWorkflow.php` (đăng ký handler)
- Modify tests: `tests/integration/PostDraftOrderChangeTest.php`

- [ ] **Step 1:** Cập nhật/viết test cho scenario của `order-change-handling`: amounts edited (công tắc tắt), auto update switched on (đổi tiền và đổi người mua), several saves, refund with auto update on, insignificant save with auto update on, warning note when switch is off, queue fails, customer edits buyer before draft (tắt và bật), earlier attempt may have reached Mat Bao (tắt và bật), second change. Chạy, thấy các test công tắc bật fail.
- [ ] **Step 2:** Trong `OrderChangeWatcher::warn()`: khi `Settings::auto_update_draft()` và khác biệt có `amounts`/`buyer` mà không `refunded`, gọi `as_enqueue_async_action( DraftUpdater::ACTION, array( $order_id ), DraftInvoiceWorkflow::GROUP, true )`; thành công (hoặc đã có action chờ) thì `return` không cảnh báo và không đổi `order_state`; trả `0` mà không `as_has_scheduled_action` → rơi xuống nhánh cảnh báo cũ. `check_after_draft()` đi qua cùng `warn()` nên không cần đổi riêng. Chạy test, pass.
- [ ] **Step 3:** Thêm helper chạy action `einvoice_matbao_update_draft` vào `InvoiceWorkflowTestCase`. Đăng ký `add_action( DraftUpdater::ACTION, array( DraftUpdater::class, 'run' ) )` trong `DraftInvoiceWorkflow::register()`. Viết test chạy action (`run_queued_draft_actions`-kiểu cho action mới) khẳng định một request create-invoice với dữ liệu mới nhất và ghi chú đơn.
- [ ] **Step 4:** `composer test:integration`, `composer lint && composer analyse`; commit `feat: queue draft update when order changes after draft`.

---

## Task 5: Nút cập nhật trong chi tiết hóa đơn — implements 5

**Covers:** 5.1, 5.2, 5.3
**Difficulty:** Normal
**Blocked by:** Task 3

**Files:**
- Modify: `src/Admin/InvoiceController.php`, `src/Admin/InvoicePage.php`
- Modify tests: `tests/integration/InvoiceAdminActionsRestTest.php`, `tests/integration/InvoiceAdminListRestTest.php` hoặc test render chi tiết hiện có

- [ ] **Step 1:** Viết test thất bại cho các scenario của `admin-invoice-management` đã thêm: button on a draft, hidden once issued, hidden for other Mat Bao statuses, hidden for refunded order, confirmed update, missing confirmation, not allowed for other statuses, invoice already issued, not for non administrators, updated/failed outcome label.
- [ ] **Step 2:** Thêm route `/invoices/(?P<id>\d+)/update-draft` và `update_draft()` trong `InvoiceController`: 404 khi không có, 409 khi không `draft_created`, từ chối khi thiếu `confirm=1`, gọi `DraftUpdater::update()`, ánh xạ `DraftUpdateResult` sang `Fragment`: `UPDATED` → success; `BUSY`, `WRONG_STATUS`, `REFUNDED` → 409; `ISSUED` → 409 nêu cần xử lý tay trên Mắt Bão; `FAILED` → 422 kèm lý do.
- [ ] **Step 3:** `InvoicePage::render_detail()` thêm nút "Cập nhật nháp" (`hx-post`, `hx-confirm` nêu ghi đè và mất chỉnh sửa tay, `hx-vals` `confirm=1`) khi `draft_created`, Mắt Bão chưa ghi nhận trạng thái khác Nháp, đơn chưa hoàn tiền; thêm `updated` ("Đã cập nhật nháp") và `update_failed` ("Cập nhật nháp thất bại") vào `outcome_label()`. Chạy test, pass.
- [ ] **Step 4:** `composer test:integration`, `composer lint && composer analyse`; commit `feat: add manual draft update button`.

---

## Task 6: Tài liệu và e2e — implements 6

**Covers:** 6.1, 6.2
**Difficulty:** Normal
**Blocked by:** Task 4, Task 5

**Files:**
- Modify: `docs/phat-trien.md`, `docs/discovery.md`, `README.md`, `tests/e2e/army/order-changes.army.ts`

- [ ] **Step 1:** Cập nhật `docs/discovery.md` dòng 21 và 73, `docs/phat-trien.md` (mục thay đổi sau nháp), `README.md` bằng tiếng Việt: công tắc, nút, giới hạn (chỉ nháp, mất chỉnh sửa tay, hoàn tiền vẫn cảnh báo), mã lỗi mới, hook mới.
- [ ] **Step 2:** Thêm kịch bản e2e vào `order-changes.army.ts`: công tắc tắt đổi người mua → chỉ cảnh báo; bật công tắc → đổi người mua → nháp được cập nhật, có ghi chú; nút "Cập nhật nháp" trong chi tiết hóa đơn. Theo skill `e2e-army-testing`; chạy theo hướng dẫn trong `tests/e2e/README.md` nếu môi trường cho phép, nếu không ghi rõ giới hạn.
- [ ] **Step 3:** `composer check`; commit `docs: document draft update on order change`.

---

## Scenario → test

**draft-invoice-update**
- Still a draft → `DraftUpdaterTest::test_overwrites_when_matbao_returns_single_draft`
- Already issued → `DraftUpdaterTest::test_issued_invoice_is_not_overwritten`
- Ambiguous lookup → `DraftUpdaterTest::test_ambiguous_lookup_is_not_overwritten`
- Invoice not found → `DraftUpdaterTest::test_missing_invoice_records_update_failed`
- Not a created draft → `DraftUpdaterTest::test_other_status_calls_nothing`
- Header of the overwrite → `DraftUpdaterTest::test_payload_header_uses_overwrite_mode`
- Default template changed since → `DraftUpdaterTest::test_stored_template_is_used`
- Buyer and lines refreshed → `DraftUpdaterTest::test_buyer_and_lines_come_from_current_order`
- Invalid buyer → `DraftUpdaterTest::test_invalid_buyer_keeps_draft_and_records_failure`
- Order cannot be invoiced → `DraftUpdaterTest::test_data_error_keeps_draft`
- Refunded order → `DraftUpdaterTest::test_refunded_order_is_not_overwritten`
- Overwrite succeeds → `DraftUpdaterTest::test_success_records_attempt_note_and_hook`
- Stored state moves → `DraftUpdaterTest::test_order_state_moves_after_success`
- Second overwrite → `DraftUpdaterTest::test_second_change_overwrites_again`
- Mat Bao rejects the overwrite → `DraftUpdaterTest::test_rejection_records_draft_update_failed`
- Transport failure → `DraftUpdaterTest::test_timeout_records_draft_update_failed_without_retry`
- Losing request is told → `InvoiceAdminActionsRestTest::test_update_draft_busy_returns_409`
- Update does not use retry budget → `DraftUpdaterTest::test_update_attempts_not_counted_in_retry_cycle`
- Double click → `DraftUpdaterTest::test_concurrent_updates_send_one_request`

**order-change-handling**
- Amounts edited after draft → `PostDraftOrderChangeTest` (hiện có, công tắc tắt)
- Auto update switched on → `PostDraftOrderChangeTest::test_switch_on_queues_update_instead_of_warning`
- Several saves with auto update → `PostDraftOrderChangeTest::test_switch_on_several_saves_queue_one_action`
- Refund with auto update on → `PostDraftOrderChangeTest::test_switch_on_refund_still_warns`
- Insignificant save with auto update on → `PostDraftOrderChangeTest::test_switch_on_insignificant_save_queues_nothing`
- Failed auto update is not retried by saving again → `PostDraftOrderChangeTest::test_switch_on_failed_update_is_not_requeued_without_new_change`
- Warning note when switch is off → `PostDraftOrderChangeTest::test_switch_off_note_says_no_auto_update`
- Queue fails with auto update on → `PostDraftOrderChangeTest::test_switch_on_queue_failure_falls_back_to_warning`
- Refund after draft, Buyer edit after draft, Same change saved twice, Second change, Note without buyer data → `PostDraftOrderChangeTest` (hiện có, công tắc tắt)
- Refund while create in flight → `PostDraftOrderChangeTest` (hiện có)
- Customer edits buyer before draft (tắt) → `PostDraftOrderChangeTest` (hiện có)
- Customer edits buyer before draft with auto update on → `PostDraftOrderChangeTest::test_switch_on_buyer_edit_during_create_queues_update`
- Admin edits before send, Non-admin edit → `PostDraftOrderChangeTest` (hiện có)
- Earlier attempt may have reached Mat Bao → `PostDraftOrderChangeTest` (hiện có, công tắc tắt) và `::test_switch_on_earlier_attempt_queues_update`

**admin-invoice-management**
- Button on a draft → `InvoiceAdminActionsRestTest::test_detail_shows_update_button_for_draft`
- Button hidden once issued → `InvoiceAdminActionsRestTest::test_detail_hides_update_button_when_issued`
- Button hidden for other Mat Bao statuses → `InvoiceAdminActionsRestTest::test_detail_hides_update_button_for_other_matbao_status`
- Button hidden for refunded order → `InvoiceAdminActionsRestTest::test_detail_hides_update_button_for_refunded_order`
- Confirmed update → `InvoiceAdminActionsRestTest::test_update_draft_success_message`
- Missing confirmation → `InvoiceAdminActionsRestTest::test_update_draft_requires_confirm`
- Not allowed for other statuses → `InvoiceAdminActionsRestTest::test_update_draft_rejects_other_statuses`
- Invoice already issued → `InvoiceAdminActionsRestTest::test_update_draft_issued_shows_manual_error`
- Not for non administrators → `InvoiceAdminActionsRestTest::test_update_draft_requires_admin`
- Updated outcome label, Failed update outcome label → `InvoiceAdminActionsRestTest::test_history_labels_update_outcomes`

**admin-settings**
- Default off → `SettingsInvoicingRestTest::test_auto_update_draft_is_off_by_default`
- Switch on → `SettingsInvoicingRestTest::test_draft_update_switch_is_saved_on_and_off`
- Switch off again → `SettingsInvoicingRestTest::test_draft_update_switch_is_saved_on_and_off`
- Not for non administrators → `SettingsInvoicingRestTest::test_non_admin_cannot_change_the_draft_update_switch`

**failure-alerts**
- Hints exist → `InvoiceErrorCodeTest::test_every_code_has_a_hint`
- Issued hint → `InvoiceErrorCodeTest::test_draft_update_code_texts_verbatim`
- Alert once → `InvoiceAlertTest::test_draft_update_failed_alerts_once`
- Alert again after another failed update → `InvoiceAlertTest::test_second_failed_update_alerts_again`
