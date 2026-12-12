# Admin Edit Buyer Request Implementation Plan

> Executed via `/opsx-apply`, which chooses the executor.
> Spec reference: this change's `specs/` and `design.md`.

**Goal:** Nhân viên có quyền sửa đơn tạo, sửa, xóa yêu cầu xuất hóa đơn ngay trong cột Billing của màn hình đơn, và việc sửa người mua của họ được đưa vào hóa đơn.

**Architecture:** Logic thuần trong `Buyer\BuyerRequestEdit` (dựng request mới, so sánh, ghi chú) tái dùng `BuyerRules`/`BuyerRequestStore`/`Encryption`. Lớp `Admin\OrderBuyerRequestBox` lo render, lưu ở `woocommerce_process_shop_order_meta` (priority 45, sau core lưu billing) và thông báo lỗi qua transient. `OrderChangeWatcher` nới quyền chụp lại snapshot sang `edit_shop_orders`; phần còn lại của luồng hóa đơn giữ nguyên.

**Tech Stack:** PHP 8.2+, WordPress/WooCommerce (HPOS + post), PHPUnit integration (`composer test:integration` trong Docker), TypeScript build bằng `bun`, e2e Army.

## Global Constraints

- Code, comment, commit tiếng Anh; chuỗi UI tiếng Việt qua text domain `einvoice-matbao`.
- CCCD đầy đủ MUST NOT xuất hiện trong HTML, ghi chú, notice, transient, log; chỉ `BuyerRules::mask_id_number()`.
- Transient lỗi chỉ chứa khóa thông điệp (`list<string>` khóa của `BuyerRules::messages()`), không chứa giá trị.
- Không giải mã CCCD đã lưu trong admin: cá nhân chỉ được validate khi có CCCD mới; CCCD lưu hỏng do bước gửi bắt (`buyer_id_unreadable`).
- Không đổi DB schema, REST, checkout; không thêm dependency.
- Gate trước merge: `composer check` (phpcs, phpstan, tests) và `bun test assets/src`.

## Review Focus

1. Lưu đơn không đổi khối → không ghi meta, không ghi chú, không cảnh báo `order_buyer_changed` (mã hóa CCCD không tất định) → test `test_unchanged_save_writes_nothing` (Task 2) và `test_saving_without_changes_after_draft_raises_no_warning` (Task 3).
2. Lưu từ đường khác (bulk edit, REST, hook gọi tay) không có marker → yêu cầu giữ nguyên → `test_save_without_marker_keeps_request` (Task 3).
3. Đổi doanh nghiệp/vãng lai sang cá nhân mà ô CCCD trống → lỗi CCCD, không mất request cũ → `test_individual_without_any_id_is_invalid` (Task 2).
4. Hoàn thành và sửa yêu cầu trong cùng một lần lưu → gửi dùng yêu cầu mới → `test_completing_and_editing_in_one_save_sends_new_buyer` (Task 3).
5. Nhập CCCD có khoảng trắng/ký tự lạ → `sanitize_text_field` + trim rồi validate 12 số; không echo → `test_invalid_id_number_is_not_echoed` (Task 3).

---

## Contracts

| Name | new / modified | Shape | public |
|---|---|---|---|
| `Buyer\BuyerRequestEdit::apply` | new | `public static function apply( ?array $stored, BuyerEditInput $form, WC_Order $order, Encryption $encryption ): BuyerEditResult` — `$stored` là `BuyerRequestStore::load()` | no |
| `Buyer\BuyerEditInput` | new | `final class` readonly: `bool $requested, string $type, string $business_name, string $tax_code, string $new_id_number` | no |
| `Buyer\BuyerEditResult` | new | `final class` readonly: `string $outcome` (`'unchanged'\|'saved'\|'cleared'\|'invalid'`), `?array $request` (dạng `BuyerRequestStore` Request, chỉ khi `saved`), `list<string> $error_keys` (khóa **thông điệp** của `BuyerRules::messages()`, ví dụ `id_encryption` thay vì `id_number` khi thiếu khóa; chỉ khi `invalid`), `string $note` (ghi chú, rỗng khi `unchanged`/`invalid`) | no |
| `Admin\OrderBuyerRequestBox` | new | `register(): void`; `render( WC_Order $order ): void`; `save( int $order_id ): void`; `print_notice(): void`; consts `MARKER = 'einv_admin_request_form'`, `NONCE_FIELD = 'einv_admin_request_nonce'`, `NONCE_ACTION = 'einv_admin_buyer_request'`, `ERRORS_TRANSIENT = 'einv_buyer_request_errors_%d_%d'` (user, order), TTL 300 s | no |
| POST fields của khối | new | `einv_admin_request_form=1`, `einv_admin_request_nonce`, `einv_request_invoice` (`'1'` khi tick), `einv_buyer_type` (`individual\|business`), `einv_business_name`, `einv_tax_code`, `einv_id_number` (CCCD mới, rỗng = giữ) | no |
| Quyền chụp lại snapshot trong `OrderChangeWatcher::recapture_buyer` | modified | `current_user_can( 'edit_shop_orders' )` thay `manage_options` | no |
| `assets/dist/admin-order.js` + script `build:admin-order` | new | IIFE; `package.json` `build` gọi thêm `bun run build:admin-order` | no |

---

## Task 1: Staff permission for buyer recapture — implements 1

**Covers:** 1.1, 1.2
**Difficulty:** Easy
**Blocked by:** none

**Files:**
- Modify: `src/Invoice/OrderChangeWatcher.php`
- Test: `tests/integration/PostDraftOrderChangeTest.php`

- [ ] **Step 1:** Đổi `test_only_an_administrator_edit_captures_the_snapshot_again` thành `test_a_shop_manager_edit_captures_the_snapshot_again`: cùng setup, `login_as( 'shop_manager' )`, sửa phone `0900000002`; assert `'0900000002' === $this->sent_invoices()[0]['NMua_SDThoai']` và `$this->attention->codes === array()`. Thêm `test_an_edit_without_order_permission_keeps_the_snapshot`: `login_as( 'customer' )`, assert `'0900000001'`. (`login_as` kế thừa từ `SettingsRestTestCase`.)
- [ ] **Step 2:** Run `composer test:integration -- --filter PostDraftOrderChangeTest` → test shop manager FAIL.
- [ ] **Step 3:** Trong `recapture_buyer` thay `current_user_can( 'manage_options' )` bằng `current_user_can( 'edit_shop_orders' )`; sửa docblock nhắc Administrator ở cả đầu class (~dòng 28) và `recapture_buyer` (~dòng 222) thành "a user who can edit orders".
- [ ] **Step 4:** Run lại filter → PASS toàn bộ class.
- [ ] **Step 5:** Commit `feat: let order editors recapture the buyer snapshot`.

## Task 2: Buyer request edit logic — implements 2

**Covers:** 2.1, 2.2, 2.3, 2.4
**Difficulty:** Normal
**Blocked by:** none

**Files:**
- Create: `src/Buyer/BuyerRequestEdit.php`, `src/Buyer/BuyerEditInput.php`, `src/Buyer/BuyerEditResult.php`
- Test: `tests/integration/BuyerRequestEditTest.php` (extends `InvoiceWorkflowTestCase` để có khóa mã hóa và `create_order`)

**Interfaces:**
- Produces: `BuyerRequestEdit::apply`, `BuyerEditInput`, `BuyerEditResult` (xem Contracts).

Quy tắc `apply` (thứ tự):
1. `! $form->requested` → `$stored === null` ? `unchanged` : `cleared` với note "Đã bỏ yêu cầu xuất hóa đơn.".
2. **Chuẩn hóa theo loại rồi so sánh trước validate:** form doanh nghiệp bỏ qua `new_id_number`; form cá nhân bỏ qua `business_name`/`tax_code` (trình duyệt vẫn gửi ô bị ẩn). `$stored !== null`, cùng `type`, cùng `trim(business_name)`/`trim(tax_code)` (chỉ xét với doanh nghiệp) và không có CCCD mới (chỉ xét với cá nhân) → `unchanged` ngay (không giải mã, không validate).
3. CCCD: tới đây mà `type === individual` thì request đã lưu không phải cá nhân (cá nhân + ô trống đã là `unchanged` ở bước 2) hoặc có CCCD mới; ô trống → `invalid` `['id_number']`; có số → dùng số mới cho validate. Không bao giờ giải mã CCCD đã lưu.
4. Dựng `BuyerInput` như `BuyerSnapshotter::validate` (họ tên, địa chỉ `BillingAddress::from_order` với fallback `$stored['address']` giống `BuyerSnapshotter::address()`, phone, email từ đơn) qua private helper `build_input()`, rồi `BuyerRules::validate( $input, $encryption->is_available() )`; có lỗi → `invalid` với khóa thông điệp: map ngược từ message về khóa trong `BuyerRules::messages()` (`array_search`), để thiếu khóa ra `id_encryption`.
5. Còn lại → `saved`: request = `BuyerRequestStore::from_input()`; giữ `address` cũ khi billing không có địa chỉ. Note (private helper `note()`): "Đã cập nhật thông tin xuất hóa đơn ({Loại cũ} → {Loại mới}): đổi {danh sách}." với nhãn `Cá nhân`/`Doanh nghiệp`/`Không yêu cầu`, tên trường `Tên doanh nghiệp`, `Mã số thuế`, `CCCD (<mask mới>)`; loại luôn được nêu (kể cả khi không đổi), phần "đổi …" bỏ khi danh sách rỗng.

- [ ] **Step 1:** Viết test (mỗi test một nhánh, dùng đơn có billing hợp lệ: tên, `Số 1 Đường Thử`, phone `0901234567`, email):
  - `test_creates_business_request`: stored null, form business "Công ty ABC"/"0312345678" → `saved`, `request['tax_code']==='0312345678'`, `request['address']===''`.
  - `test_switches_business_to_individual`: CCCD `001234561234` → `saved`, `id_mask==='********1234'`, `decrypt(id_encrypted)==='001234561234'`, `business_name===''`, `tax_code===''`.
  - `test_blank_id_keeps_stored_ciphertext`: stored cá nhân, form cá nhân ô trống → `unchanged` (kể cả khi `id_encrypted='garbage'`); rồi cùng loại + CCCD `009999995678` → `saved`, mask `********5678`.
  - `test_individual_without_any_id_is_invalid`: → `invalid`, `error_keys===['id_number']`.
  - `test_individual_without_key_is_refused` (khóa chưa cấu hình) → `invalid` `['id_encryption']`; `test_business_without_key_is_saved` → `saved`.
  - `test_malformed_tax_code_is_invalid`: "12" → `invalid` `['tax_code']`.
  - `test_business_without_billing_email_is_invalid` → `invalid` chứa `email`.
  - `test_unticking_clears` → `cleared`, note chứa "bỏ yêu cầu"; `test_unticking_without_request_is_unchanged`.
  - `test_unchanged_save_writes_nothing`: stored business, form giống hệt → `unchanged`, `note===''`.
  - `test_unchanged_individual_without_key_is_unchanged`: khóa chưa cấu hình, stored cá nhân, form cá nhân ô trống → `unchanged`.
  - `test_unchanged_request_with_broken_billing_is_unchanged`: stored business, xóa email billing, form giống hệt → `unchanged`.
  - `test_ticked_without_type_is_invalid` → `invalid` `['type']`.
  - `test_hidden_fields_of_other_type_are_ignored`: stored business, form business giống hệt kèm `new_id_number='12'` → `unchanged`.
  - `test_note_names_fields_without_values`: đổi MST → note chứa "Mã số thuế", không chứa MST cũ/mới; đổi CCCD → note chứa `********5678`, không chứa `009999995678`.
- [ ] **Step 2:** Run `composer test:integration -- --filter BuyerRequestEditTest` → FAIL (class không tồn tại).
- [ ] **Step 3:** Implement ba class theo Contracts và quy tắc trên.
- [ ] **Step 4:** Run filter → PASS; `composer analyse` sạch cho file mới.
- [ ] **Step 5:** Commit `feat: add buyer request edit rules for staff`.

## Task 3: Order screen block, save and notice — implements 3

**Covers:** 3.1, 3.2, 3.3, 3.4, 3.5
**Difficulty:** Hard
**Blocked by:** Task 1, Task 2

**Files:**
- Create: `src/Admin/OrderBuyerRequestBox.php`
- Modify: `src/Plugin.php` (đăng ký trong nhánh admin cạnh `OrderInvoiceMetaBox::register()`)
- Test: `tests/integration/OrderBuyerRequestBoxTest.php` (extends `InvoiceWorkflowTestCase`)

**Interfaces:**
- Consumes: `BuyerRequestEdit::apply`, `BuyerEditInput`, `BuyerEditResult`.
- Produces: `OrderBuyerRequestBox` (Contracts), các hằng và POST fields.

Chi tiết:
- `register()`: `woocommerce_admin_order_data_after_billing_address` → `render`; `woocommerce_process_shop_order_meta` priority 45 → `save`; `admin_notices` → `print_notice`.
- `render`: bỏ qua khi thiếu `edit_shop_orders`. `<div class="address einv-buyer-request-summary">` tóm tắt ("Không yêu cầu xuất hóa đơn" / "Doanh nghiệp" + tên + MST / "Cá nhân" + "CCCD: <mask>"); `<div class="edit_address einv-buyer-request-form">` có marker hidden, `wp_nonce_field( NONCE_ACTION, NONCE_FIELD )`, checkbox, radio (khi không có khóa: cá nhân `disabled` + ghi chú "Hiện cửa hàng chưa nhận được xuất hóa đơn cho cá nhân." **trừ khi** request đã lưu là cá nhân — khi đó radio vẫn bật và `checked`, chỉ ô CCCD mới bị `disabled`, để lần lưu không đổi vẫn gửi đúng type), **không** dùng thuộc tính `required`/`pattern`/`minlength` (form ẩn sẽ chặn lưu đơn), ô tên doanh nghiệp/MST điền sẵn, ô CCCD `value=""` `autocomplete="off"` kèm "CCCD đã lưu: <mask>. Để trống để giữ nguyên.".
- `save`: dừng nếu thiếu marker, `wp_verify_nonce` sai, hoặc thiếu `edit_shop_orders`; `wc_get_order( $order_id )` mới; đọc POST bằng `sanitize_text_field( wp_unslash() )`; gọi `apply`; `saved` → `BuyerRequestStore::save` + `$order->save()` + `add_order_note( $note, false, true )`; `cleared` → `clear` + save + note; `invalid` → `set_transient( sprintf( ERRORS_TRANSIENT, get_current_user_id(), $order_id ), $keys, 300 )`. Bọc trong `HookGuard::run( 'woocommerce_process_shop_order_meta', …, fn() => [giá trị POST không rỗng + OrderRedaction::values_for_order] )`.
- `print_notice`: chỉ khi `get_current_screen()->id === OrderUtil::get_order_admin_screen()`; order id từ `absint( $_GET['id'] )` (HPOS) hoặc `absint( $_GET['post'] )` (phpcs ignore `NonceVerification.Recommended`); đọc transient, `delete_transient`, in `<div class="notice notice-error">` "Chưa lưu thông tin xuất hóa đơn:" + list thông điệp `BuyerRules::messages()[key]`.

Test setup: `set_up` gọi `OrderBuyerRequestBox::register()` (nhánh `is_admin()` của `Plugin` không chạy trong PHPUnit), `OrderChangeWatcher::reset()`; `login_as` **trước** `wp_create_nonce`; `tear_down` dọn `$_POST`/`$_GET`. Hook core priority 40 không chạy trong test: giả lập bằng cách set billing/status rồi `$order->save()` trước `do_action( 'woocommerce_process_shop_order_meta', $id, $order )`. Helper `post_from_render( WC_Order $order, array $overrides ): array` parse các input `einv_*` không `disabled` từ HTML `render()` (checked radio/checkbox, value text) để gửi đúng như trình duyệt.

- [ ] **Step 1:** Viết test render (thêm assert HTML khối không chứa ` required`): `test_renders_business_summary_and_prefilled_form` (shop_manager, chuỗi "Doanh nghiệp", "Công ty ABC", "0312345678", `value="0312345678"`), `test_renders_walk_in`, `test_renders_for_new_order` (đơn trống, checkbox không `checked`), `test_individual_id_is_only_masked` (HTML chứa `********1234`, không chứa `001234561234`, ô `einv_id_number` có `value=""`), `test_individual_disabled_without_key` (đơn doanh nghiệp: radio cá nhân `disabled` + ghi chú), `test_stored_individual_without_key_keeps_choice` (radio cá nhân `checked` không `disabled`, ô CCCD `disabled`, có mask), `test_renders_nothing_for_customer`.
- [ ] **Step 2:** Viết test save (đặt `$_POST` với marker + nonce, gọi `do_action( 'woocommerce_process_shop_order_meta', $id, $order )`):
  - `test_staff_creates_business_request`, `test_switch_to_individual_stores_masked_id`.
  - `test_unchanged_individual_without_key_resubmits_cleanly`: đơn cá nhân đã lưu, xóa khóa, POST = `post_from_render()` không sửa → không có transient lỗi, meta giữ nguyên.
  - `test_no_key_notice_names_the_encryption_message`: không khóa, đơn doanh nghiệp đổi sang cá nhân + CCCD hợp lệ → notice chứa `BuyerRules::messages()['id_encryption']`.
  - `test_ticked_without_type_shows_type_notice`, `test_business_without_billing_email_shows_email_notice`, `test_broken_billing_with_unchanged_request_shows_no_notice`.
  - `test_save_without_marker_keeps_request`, `test_wrong_nonce_keeps_request`, `test_user_without_order_permission_cannot_save` (`customer`, marker + nonce hợp lệ → meta không đổi).
  - `test_walk_in_save_without_tick_writes_nothing`.
  - `test_invalid_tax_code_keeps_request_and_shows_notice_once`: MST "12" + phone billing đổi (set trực tiếp trên đơn trước hook) → MST cũ còn, phone mới còn, `print_notice` lần 1 chứa thông điệp MST và không chứa "12" trong nội dung danh sách, lần 2 rỗng; transient không chứa "12".
  - `test_invalid_id_number_is_not_echoed`: CCCD `123` → notice có thông điệp CCCD, notice/HTML render lại không chứa `123` trong giá trị ô, ô CCCD `value=""`.
  - `test_unticking_removes_request_and_notes`.
  - `test_tax_code_change_adds_private_note_without_values`.
  - `test_before_draft_shop_manager_edit_is_sent`: đơn business completed, chưa gửi; shop_manager đổi MST "0319999999"; `OrderChangeWatcher::flush(); run_queued_draft_actions()` → `sent_invoices()[0]['NMua_MST']==='0319999999'`.
  - `test_completing_and_editing_in_one_save_sends_new_buyer`: đơn chưa có request; trong một lần: set status completed + hook với form business → gửi có `NMua_MST`.
  - `test_after_draft_with_auto_update_on_queues_one_update`: `save_auto_update_draft( true )`, đổi MST → `count( queued_update_action_ids() ) === 1`, không cảnh báo.
  - `test_after_draft_with_auto_update_off_warns`: đơn `draft_created`, đổi MST → `attention->codes === ['order_buyer_changed']`, số request create không tăng.
  - `test_saving_without_changes_after_draft_raises_no_warning`.
- [ ] **Step 3:** Run `composer test:integration -- --filter OrderBuyerRequestBoxTest` → FAIL.
- [ ] **Step 4:** Implement `OrderBuyerRequestBox` và đăng ký trong `Plugin.php`.
- [ ] **Step 5:** Run filter → PASS; `composer check` sạch.
- [ ] **Step 6:** Commit `feat: edit the invoice request from the order screen`.

## Task 4: Admin order script — implements 4

**Covers:** 4.1, 4.2, 4.3
**Difficulty:** Easy
**Blocked by:** Task 3

**Files:**
- Create: `assets/src/admin-order-rules.ts`, `assets/src/admin-order-rules.test.ts`, `assets/src/admin-order.ts`
- Modify: `package.json`, `src/Admin/OrderBuyerRequestBox.php` (enqueue)
- Test: `assets/src/admin-order-rules.test.ts`, `tests/integration/OrderBuyerRequestBoxTest.php`

**Interfaces:**
- Produces: `export function visibleRows( requested: boolean, type: string ): { fields: boolean; business: boolean; individual: boolean }` trong `admin-order-rules.ts` (thuần, không đụng DOM, theo pattern `checkout-rules.ts`); `admin-order.ts` chỉ import và gắn listener DOM.

- [ ] **Step 1:** Test bun: `visibleRows(false,'business')` → tất cả `false`; `(true,'')` → `{fields:true,business:false,individual:false}`; `(true,'individual')` → chỉ `individual` true.
- [ ] **Step 2:** `bun test assets/src/admin-order-rules.test.ts` → FAIL.
- [ ] **Step 3:** Implement `visibleRows` trong `admin-order-rules.ts`; `admin-order.ts` gắn listener delegated từ `document` (`change` trên `einv_request_invoice`/`einv_buyer_type`) ẩn/hiện `[data-einv-only]` trong `.einv-buyer-request-form`; thêm `"build:admin-order": "bun build assets/src/admin-order.ts --outfile assets/dist/admin-order.js --minify --target browser --format iife"` và gọi trong `build`.
- [ ] **Step 4:** Enqueue trong `OrderBuyerRequestBox` qua `admin_enqueue_scripts` chỉ khi screen id là `OrderUtil::get_order_admin_screen()`; thêm test PHP `test_script_enqueued_only_on_order_screen`.
- [ ] **Step 5:** `bun test assets/src` và `bun run build` PASS; `composer test:integration -- --filter OrderBuyerRequestBoxTest` PASS.
- [ ] **Step 6:** Commit `feat: toggle invoice request fields on the order screen`.

## Task 5: End-to-end staff flow — implements 5

**Covers:** 5.1, 5.2
**Difficulty:** Normal
**Blocked by:** Task 3, Task 4

**Files:**
- Create: `tests/e2e/army/order-buyer-request.army.ts` (+ cache ghi theo skill `e2e-army-testing`)
- Modify: `README.md` (mục hướng dẫn nhân viên)

- [ ] **Step 1:** Viết e2e dùng `signInAs(ctx, 'shop_manager')`, `PAGES`, seam `/order` (đơn chưa completed), `fake("invoices")` từ `support.ts`: (a) mở đơn vãng lai chưa hoàn thành, bấm Sửa billing, tick yêu cầu, chọn Doanh nghiệp, nhập "Công ty E2E"/"0312345678", lưu; sửa MST thành "0319999999", lưu; chuyển Hoàn thành → invoice gửi có `NMua_MST` "0319999999"; (b) nhập MST "12" → thấy notice "Chưa lưu thông tin xuất hóa đơn"; (c) đơn cá nhân chỉ hiện `********` + 4 số; (d) lưu một đơn vãng lai sau khi bấm Sửa billing không bị trình duyệt chặn và các ô billing core vẫn hiện.
- [ ] **Step 2:** Record cache và chạy replay theo skill `e2e-army-testing` → PASS.
- [ ] **Step 3:** Cập nhật `README.md`: nhân viên sửa thông tin xuất hóa đơn trong cột Billing, CCCD để trống là giữ nguyên.
- [ ] **Step 4:** Commit `test: cover staff invoice request editing end to end`.

---

## Scenario → test

- Business request summary → `OrderBuyerRequestBoxTest::test_renders_business_summary_and_prefilled_form`
- Walk-in order → `OrderBuyerRequestBoxTest::test_renders_walk_in`
- New order screen → `OrderBuyerRequestBoxTest::test_renders_for_new_order`
- Individual request (CCCD never shown) → `OrderBuyerRequestBoxTest::test_individual_id_is_only_masked`
- Create request for a phone order → `OrderBuyerRequestBoxTest::test_staff_creates_business_request`, `BuyerRequestEditTest::test_creates_business_request`, e2e (a)
- Switch to individual → `OrderBuyerRequestBoxTest::test_switch_to_individual_stores_masked_id`, `BuyerRequestEditTest::test_switches_business_to_individual`
- Save from another path → `OrderBuyerRequestBoxTest::test_save_without_marker_keeps_request`
- Wrong nonce → `OrderBuyerRequestBoxTest::test_wrong_nonce_keeps_request`
- No order permission → `OrderBuyerRequestBoxTest::test_user_without_order_permission_cannot_save`, `test_renders_nothing_for_customer`
- Ticked without type → `BuyerRequestEditTest::test_ticked_without_type_is_invalid`, `OrderBuyerRequestBoxTest::test_ticked_without_type_shows_type_notice`
- Invalid ID notice → `OrderBuyerRequestBoxTest::test_invalid_id_number_is_not_echoed`
- Unchanged individual request without key → `BuyerRequestEditTest::test_unchanged_individual_without_key_is_unchanged`, `OrderBuyerRequestBoxTest::test_unchanged_individual_without_key_resubmits_cleanly`
- Billing broken but request unchanged → `BuyerRequestEditTest::test_unchanged_request_with_broken_billing_is_unchanged`, `OrderBuyerRequestBoxTest::test_broken_billing_with_unchanged_request_shows_no_notice`
- Walk-in stays walk-in → `OrderBuyerRequestBoxTest::test_walk_in_save_without_tick_writes_nothing`
- After the draft with auto update on → `OrderBuyerRequestBoxTest::test_after_draft_with_auto_update_on_queues_one_update`
- Keep stored ID / Replace ID → `BuyerRequestEditTest::test_blank_id_keeps_stored_ciphertext`
- Individual without any ID → `BuyerRequestEditTest::test_individual_without_any_id_is_invalid`
- Save billing only → `OrderBuyerRequestBoxTest::test_saving_without_changes_after_draft_raises_no_warning`, `BuyerRequestEditTest::test_unchanged_save_writes_nothing`
- Malformed tax code → `OrderBuyerRequestBoxTest::test_invalid_tax_code_keeps_request_and_shows_notice_once`, e2e (b)
- Missing billing email for business → `BuyerRequestEditTest::test_business_without_billing_email_is_invalid`, `OrderBuyerRequestBoxTest::test_business_without_billing_email_shows_email_notice`
- Notice shown once → `OrderBuyerRequestBoxTest::test_invalid_tax_code_keeps_request_and_shows_notice_once`
- Back to walk-in → `OrderBuyerRequestBoxTest::test_unticking_removes_request_and_notes`
- Stored individual without key → `OrderBuyerRequestBoxTest::test_stored_individual_without_key_keeps_choice`
- No key → `BuyerRequestEditTest::test_individual_without_key_is_refused`, `OrderBuyerRequestBoxTest::test_individual_disabled_without_key`, `test_no_key_notice_names_the_encryption_message`
- Business without key → `BuyerRequestEditTest::test_business_without_key_is_saved`
- Tax code changed (note) → `OrderBuyerRequestBoxTest::test_tax_code_change_adds_private_note_without_values`
- ID replaced (note) → `BuyerRequestEditTest::test_note_names_fields_without_values`
- Request removed (note) → `OrderBuyerRequestBoxTest::test_unticking_removes_request_and_notes`
- Before the draft → `OrderBuyerRequestBoxTest::test_before_draft_shop_manager_edit_is_sent`
- Completing and editing in one save → `OrderBuyerRequestBoxTest::test_completing_and_editing_in_one_save_sends_new_buyer`
- After the draft with auto update off → `OrderBuyerRequestBoxTest::test_after_draft_with_auto_update_off_warns`
- Admin edits before send → existing `PostDraftOrderChangeTest::test_admin_editing_the_buyer_before_the_draft_succeeds_makes_the_next_attempt_use_it`
- Shop manager edits before send → `PostDraftOrderChangeTest::test_a_shop_manager_edit_captures_the_snapshot_again`
- Non-admin edit → `PostDraftOrderChangeTest::test_an_edit_without_order_permission_keeps_the_snapshot`
- Earlier attempt may have reached Mat Bao → existing `PostDraftOrderChangeTest::test_buyer_edit_after_a_create_that_may_have_reached_mat_bao_keeps_the_snapshot_then_warns_on_adopt`
