# Verification Report

**Change**: `admin-edit-buyer-request`
**Verified at**: `2026-12-12 17:10`
**Iteration**: `1`
**Verifier**: parent session (fresh `composer check`, cross-checks) + `superspec.verifier` (independent static evidence, read-only)

---

## 1. Structural Validation (`openspec validate admin-edit-buyer-request`)

- [x] The command passes for this change

**Result**:

```text
$ openspec validate admin-edit-buyer-request   (cwd: worktree, exit 0)
Change 'admin-edit-buyer-request' is valid
```

---

## 2. Task Completion (`tasks.md`)

- [x] Every box is ticked, or each open box has a recorded reason

`openspec instructions apply` progress: `{"total":16,"complete":16,"remaining":0}`.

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
| Buyer request block in the billing column | ADDED | Pass | `src/Admin/OrderBuyerRequestBox.php:55-59` (hooks), `:84-100` render + kiểm `edit_shop_orders` (`:47`), `:125-145` summary (`div.address`), `:148-190` form (`div.edit_address`); `src/Plugin.php:61-62` |
| Citizen ID never shown in full | ADDED | Pass | `OrderBuyerRequestBox.php:211-225` ô CCCD `value=""`, chỉ in `id_mask`; notice chỉ in `BuyerRules::messages()` `:275-300`; `src/Buyer/BuyerRules.php:77` mask |
| Staff saves the buyer request with the order | ADDED | Pass | `OrderBuyerRequestBox.php:57` priority 45; `:229-258` marker + nonce + capability rồi `BuyerRequestEdit::apply`; `:266-270` lưu + ghi chú |
| Blank citizen ID keeps the stored one | ADDED | Pass | `src/Buyer/BuyerRequestEdit.php:37-43` (unchanged trước validate; cá nhân ô trống chưa có CCCD → `id_number`), `:97-110` không giải mã |
| Unchanged request is not rewritten | ADDED | Pass | `BuyerRequestEdit.php:37-40`, `:78-88` `is_unchanged` |
| Invalid request keeps the stored one | ADDED | Pass | `BuyerRequestEdit.php:45-49`; `OrderBuyerRequestBox.php` nhánh INVALID chỉ `set_transient` khóa thông điệp, TTL 300 |
| Unticking removes the request | ADDED | Pass | `BuyerRequestEdit.php:31-34` (`cleared`); `OrderBuyerRequestBox.php` CLEARED → `BuyerRequestStore::clear()` |
| Individual option needs the encryption key | ADDED | Pass | `BuyerRules.php:114-116` (`id_encryption`); `OrderBuyerRequestBox.php` form: radio Cá nhân `disabled` trừ khi đã lưu là cá nhân, ô CCCD `disabled` khi không có khóa |
| Order note for each request change | ADDED | Pass | `BuyerRequestEdit.php:145-184` note (tên trường + mask, không giá trị); `OrderBuyerRequestBox.php:269` ghi chú nội bộ ghi người sửa |
| Staff edit flows into the invoice | ADDED | Pass | `src/Invoice/OrderChangeWatcher.php:234` (`edit_shop_orders`); digest `OrderState` sẵn có gồm meta request |
| Admin buyer edit before draft updates the snapshot | MODIFIED | Pass | `OrderChangeWatcher.php:234` thay `manage_options` bằng `edit_shop_orders`; docblock `:27-30`, `:222-225` |

---

## 4. Scenario Coverage

- [x] Every scenario maps to a test
- [x] The project test command was run fresh in this step

**Test command**: `docker-compose exec -T -w /var/www/html/wp-content/plugins/einvoice-matbao wordpress composer check` (cwd: worktree, stack `einv-admin-edit-buyer`; chạy lại trong lần verify này, HEAD `e74dde0`)
**Result**: exit 0. phpcs: không lỗi. phpstan: `[OK] No errors`. PHPUnit integration: `OK (1617 tests, 15442 assertions)`. PHPUnit without-woocommerce: `OK (9 tests, 24 assertions)`.
**Bổ sung**: `bun test assets/src` (cwd worktree, exit 0): 19 pass, 0 fail, 3 file.
**E2E**: `tests/e2e/army/order-buyer-request.army.ts` (4 test) tồn tại; **không chạy lại trong lần verify này** (cần stack và model riêng). Bằng chứng từ lúc apply: record 4/4, replay riêng 4 pass (3 replayed), replay sau `checkout-invoice` 9 pass (6 replayed).

Ánh xạ: 36 scenario (32 trong `admin-buyer-request-edit`, 4 trong `order-change-handling`) đều có dòng trong `plan.md` `## Scenario → test`. Đã kiểm bằng script: mọi tên test `test_*` được tham chiếu đều tồn tại dưới dạng `function` trong `tests/integration/` (missing=0).

| Scenario | Test |
|---|---|
| Business request summary / Walk-in order / New order screen | `OrderBuyerRequestBoxTest::test_renders_business_summary_and_prefilled_form`, `test_renders_walk_in`, `test_renders_for_new_order` |
| Individual request / Invalid ID notice | `OrderBuyerRequestBoxTest::test_individual_id_is_only_masked`, `test_invalid_id_number_is_not_echoed`; e2e (c) |
| Create request for a phone order / Switch to individual | `OrderBuyerRequestBoxTest::test_staff_creates_business_request`, `test_switch_to_individual_stores_masked_id`; `BuyerRequestEditTest::test_creates_business_request`, `test_switches_business_to_individual`; e2e (a) |
| Save from another path / Wrong nonce / No order permission | `OrderBuyerRequestBoxTest::test_save_without_marker_keeps_request`, `test_wrong_nonce_keeps_request`, `test_user_without_order_permission_cannot_save`, `test_renders_nothing_for_customer` |
| Ticked without type | `BuyerRequestEditTest::test_ticked_without_type_is_invalid`, `OrderBuyerRequestBoxTest::test_ticked_without_type_shows_type_notice` |
| Keep stored ID / Replace ID / Individual without any ID | `BuyerRequestEditTest::test_blank_id_keeps_stored_ciphertext`, `test_individual_without_any_id_is_invalid` |
| Save billing only / Unchanged individual request without key / Billing broken but request unchanged | `OrderBuyerRequestBoxTest::test_saving_without_changes_after_draft_raises_no_warning`, `test_unchanged_individual_without_key_resubmits_cleanly`, `test_broken_billing_with_unchanged_request_shows_no_notice`; `BuyerRequestEditTest::test_unchanged_save_writes_nothing`, `test_unchanged_individual_without_key_is_unchanged`, `test_unchanged_request_with_broken_billing_is_unchanged` |
| Malformed tax code / Missing billing email for business / Notice shown once | `OrderBuyerRequestBoxTest::test_invalid_tax_code_keeps_request_and_shows_notice_once`, `test_business_without_billing_email_shows_email_notice`; `BuyerRequestEditTest::test_business_without_billing_email_is_invalid`; e2e (b) |
| Back to walk-in / Walk-in stays walk-in | `OrderBuyerRequestBoxTest::test_unticking_removes_request_and_notes`, `test_walk_in_save_without_tick_writes_nothing` |
| No key / Stored individual without key / Business without key | `BuyerRequestEditTest::test_individual_without_key_is_refused`, `test_business_without_key_is_saved`; `OrderBuyerRequestBoxTest::test_individual_disabled_without_key`, `test_stored_individual_without_key_keeps_choice`, `test_no_key_notice_names_the_encryption_message` |
| Tax code changed / ID replaced / Request removed | `OrderBuyerRequestBoxTest::test_tax_code_change_adds_private_note_without_values`, `test_unticking_removes_request_and_notes`; `BuyerRequestEditTest::test_note_names_fields_without_values` |
| Before the draft / Completing and editing in one save / After the draft (on, off) | `OrderBuyerRequestBoxTest::test_before_draft_shop_manager_edit_is_sent`, `test_completing_and_editing_in_one_save_sends_new_buyer`, `test_after_draft_with_auto_update_on_queues_one_update`, `test_after_draft_with_auto_update_off_warns`; e2e (a) |
| Admin edits before send / Shop manager edits before send / Non-admin edit / Earlier attempt may have reached Mat Bao | `PostDraftOrderChangeTest::test_admin_editing_the_buyer_before_the_draft_succeeds_makes_the_next_attempt_use_it`, `test_a_shop_manager_edit_captures_the_snapshot_again`, `test_an_edit_without_order_permission_keeps_the_snapshot`, `test_buyer_edit_after_a_create_that_may_have_reached_mat_bao_keeps_the_snapshot_then_warns_on_adopt` |

---

## 5. Design and Contract Coherence (warning only)

- [x] Decisions in design.md match the code (1 lệch nhỏ, xem warning)
- [x] Contracts in plan.md, with the Contract deviations recorded in apply.md, match the code

| Contracts entry | Kết quả | Đối chiếu |
|---|---|---|
| `Buyer\BuyerRequestEdit::apply` | Matched | `src/Buyer/BuyerRequestEdit.php` signature `( ?array, BuyerEditInput, WC_Order, Encryption ): BuyerEditResult` |
| `Buyer\BuyerEditInput` | Matched | `src/Buyer/BuyerEditInput.php` 5 readonly field đúng tên và kiểu |
| `Buyer\BuyerEditResult` | Matched | `src/Buyer/BuyerEditResult.php` outcome const, `?array request`, `error_keys` (khóa thông điệp), `note` |
| `Admin\OrderBuyerRequestBox` | Matched | `src/Admin/OrderBuyerRequestBox.php` `register/render/save/print_notice`, `MARKER`, `NONCE_FIELD`, `NONCE_ACTION`, `ERRORS_TRANSIENT` `einv_buyer_request_errors_%d_%d`, TTL 300 |
| POST fields của khối | Matched | `einv_admin_request_form`, `einv_admin_request_nonce`, `einv_request_invoice`, `einv_buyer_type`, `einv_business_name`, `einv_tax_code`, `einv_id_number` |
| Quyền chụp lại snapshot trong `recapture_buyer` | Matched | `src/Invoice/OrderChangeWatcher.php:234` |
| `assets/dist/admin-order.js` + `build:admin-order` | Matched | `package.json:7,11`; `bun run build` tạo được `admin-order.js` (chạy lúc apply; `assets/dist` bị gitignore) |
| apply.md deviations: `data-einv-fields`, `role="group"`+`aria-label`, `div.clear`, `BuyerRules::MAX_TAX_CODE = 14` | Matched | `OrderBuyerRequestBox.php` form markup; `src/Buyer/BuyerRules.php:33` |

**Drift warnings** (non-blocking):

- W1: design.md mục 10 ghi `add_order_note( $text, false, true )`; code dùng `add_order_note( $result->note, 0, true )` (`src/Admin/OrderBuyerRequestBox.php:269`) vì phpstan đòi kiểu int cho tham số `is_customer_note`. Hành vi tương đương: ghi chú nội bộ, không gửi khách; có test `added_by`.

---

## 6. Clean Tree and Commit Range

- [x] Working tree is clean (`git status --porcelain` rỗng trước khi viết receipt này)

**Commit range**: `ea7b424..2ee5595` (19 commit, `git rev-list --count` = 19), cộng commit receipt `e74dde0` (apply.md).

---

## Issues

**CRITICAL**: không có.

**WARNING**
- W1 (design drift): `src/Admin/OrderBuyerRequestBox.php:269` dùng `0` thay vì `false`. Khuyến nghị: sửa design.md mục 10 thành `add_order_note( $note, 0, true )` kèm lý do phpstan khi finalize; không cần đổi code.
- W2 (chưa kiểm chứng trong lần chạy này): e2e `order-buyer-request.army.ts` không replay lại trong verify. Khuyến nghị: chạy `bun run e2e:replay` toàn bộ suite trong `tests/e2e` trước khi merge (CI trên `main` cũng chạy replay) để xác nhận cache mới không lệch ID khi đứng sau mọi suite.

**SUGGESTION**
- S1: `src/Checkout/BlocksCheckout.php:100` còn literal `14`, đã park. Khuyến nghị: follow-up đổi sang `BuyerRules::MAX_TAX_CODE`.
- S2: Main spec `openspec/specs/order-change-handling/spec.md` vẫn ghi "Administrator". `/opsx-archive` sẽ sync delta; ghi lại để không quên.
- S3: Các minor đã hoãn trong ledger: kiểu `@param` của `note()`, assert `data-einv-only`, act goal nhiều bước, lệnh unset env trong `tests/e2e/README.md` hỏng khi giá trị có dấu cách. Khuyến nghị: gom vào một issue follow-up.

---

## Overall Decision

- [ ] PASS: proceed with `/opsx-continue` to finalize
- [x] PASS_WITH_WARNINGS: proceed, noting: test chạy lại đều xanh và không có CRITICAL; còn một design drift nhỏ (W1) và e2e chưa replay lại trong lần verify (W2)
- [ ] FAIL: fix the cause, then re-apply (iteration N+1)

**Next step**:

Chạy `/opsx-continue` với worktree làm working directory để tạo artifact finalize, rồi `/opsx-archive`.
