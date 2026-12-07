# VND tax-inclusive line amounts Implementation Plan

> Executed via `/opsx-apply`, which chooses the executor.
> Spec reference: this change's `specs/` (`specs/draft-invoice-creation/spec.md`, `specs/failure-alerts/spec.md`) and `design.md`.

**Goal:** Đơn WooCommerce giá đã gồm thuế xuất được hóa đơn nháp đúng số khách trả, thuế tách theo từng dòng; lệch tổng thuế chỉ cảnh báo.

**Architecture:**
- `DraftPayloadBuilder` tính dòng từ Tổng dòng đã lưu (D1–D3) và trả `DraftPayload` kèm thông tin lệch thuế (D4).
- `DraftInvoiceWorkflow` ghi cảnh báo `tax_total_mismatch` cùng lúc chuyển `draft_created` (D5).
- `InvoiceErrorCode`/`InvoiceRecord` thêm mã cảnh báo mới. Alert, notice và Lark dùng cơ chế sẵn có.

**Tech Stack:** PHP 8.2, WordPress, WooCommerce, PHPUnit 9 (wp-phpunit), phpstan, phpcs. Chạy trong stack `docker compose` của repo.

## Global Constraints

- Chuỗi UI tiếng Việt qua text domain `einvoice-matbao`; code comments, identifier, commit tiếng Anh.
- PHP floor 8.2 (`composer analyse:floor-guard`).
- Không thêm dependency, không đổi DB schema, không đổi hook/REST public.
- Làm tròn half-up đến đồng, một lần ở dòng; tổng hóa đơn chỉ cộng các dòng.
- `DGia` giữ `round(…, 6)` của `self::number()`; không làm tròn 2 chữ số.
- Hướng dẫn `tax_total_mismatch` đúng nguyên văn: `Tiền thuế trên hóa đơn nháp khác tiền thuế WooCommerce ghi trên đơn; tổng thanh toán đã khớp đơn. Đối chiếu tiền thuế từng dòng của nháp trên Mắt Bão và sửa trên nháp nếu cần trước khi ký.`

## Review Focus

1. **Nhiễu float khi dựng Tổng dòng.** WooCommerce lưu `line_total` và thuế thô tới 6 chữ số, nên tổng có thể là 59999.9999999. Kỳ vọng: vẫn ra 60000, không chặn. Test: Task 2 `test_tax_inclusive_line_one_unit`, kèm một dòng 1.006 × 7 ở 8% (`test_tax_inclusive_float_noise_is_whole`).
2. **Giá gồm thuế + coupon.** WooCommerce trừ chiết khấu trên giá gồm thuế. Kỳ vọng: Tổng dòng = số sau giảm, tổng khớp đơn. Test: Task 2 `test_tax_inclusive_coupon_line`.
3. **Phí và vận chuyển ở shop giá gồm thuế.** Hai loại dòng này luôn tính thuế loại trừ. Kỳ vọng: cùng công thức, tổng khớp. Test: Task 2 `test_tax_inclusive_order_with_shipping_matches_total`.
4. **Nhóm 0%/KCT/KKKNT ở shop giá gồm thuế.** Kỳ vọng: `TThue=0`, `ThTien` = Tổng dòng. Test: Task 2 `test_tax_inclusive_zero_group_line`.
5. **Số tiền lớn.** Tổng dòng 2 tỷ, 3,5%: phép tính số nguyên không tràn và đúng half-up. Test: Task 2 `test_tsuat_amount_large_total` (unit trên hàm tính thuế).

---

## Contracts

| Name | new / modified | Shape | public |
|---|---|---|---|
| `InvoiceErrorCode::TAX_TOTAL_MISMATCH` | new | enum case `'tax_total_mismatch'`; `kind()` → `InvoiceErrorKind::DATA`; `needs_attention()` → true; `is_auto_retryable()` → false | no |
| `InvoiceErrorCode::is_draft_data_warning()` | new | `public function is_draft_data_warning(): bool`, true only for `TAX_TOTAL_MISMATCH` | no |
| `InvoiceRecord::needs_admin()` | modified | `draft_created` row also needs admin when `error()?->is_draft_data_warning()` | no |
| `TaxTotalMismatch` | new | `final class TaxTotalMismatch { public function __construct( public readonly int $invoice_tax, public readonly int $order_tax ) {} public function reason(): string }` in `src/Invoice/TaxTotalMismatch.php`; `reason()` = `Tiền thuế trên hóa đơn (%1$s) khác tiền thuế WooCommerce ghi trên đơn (%2$s); tổng thanh toán đã khớp đơn.` with amounts via `wc_format_localized_decimal` | no |
| `DraftPayload` | new | `final class DraftPayload { public function __construct( public readonly array $fields, public readonly ?TaxTotalMismatch $tax_mismatch ) {} }` in `src/Invoice/DraftPayload.php`; `$fields` = previous `build()` array | no |
| `DraftPayloadBuilder::build()` | modified | `public function build( WC_Order $order, string $reference, array $buyer, array $template, \DateTimeImmutable $issued_on ): DraftPayload` (was `array`) | no |
| `DraftPayloadBuilder::line_tax()` | new | `public static function line_tax( int $gross, int\|float $percent ): int` — `round_half_up(gross × percent / (100 + percent))` in integer math, percent scaled ×1000 | no |
| `DraftPayloadBuilder::LINE_GROSS_TOLERANCE` | new | `private const LINE_GROSS_TOLERANCE = 0.0001;` — tolerance of the reconstructed line gross (`line_total` + raw taxes, each stored to 6 decimals) | no |
| `DraftPayloadBuilder::whole_vnd()` | modified | `private static function whole_vnd( string\|int\|float $amount, LineFailure $line, float $tolerance = self::AMOUNT_TOLERANCE ): int` | no |
| `DraftInvoiceWorkflow::settle_by_lookup()` | modified | adds trailing `?TaxTotalMismatch $tax_mismatch = null`, passed to `mark_created()` | no |
| `DraftInvoiceWorkflow::mark_created()` | modified | `private function mark_created( InvoiceRecord $invoice, string $invoice_id, string $issued_on, array $template, ?TaxTotalMismatch $tax_mismatch = null ): void` | no |

---

## Task 1: Mã cảnh báo `tax_total_mismatch` — implements 1

**Covers:** 1.1, 1.2, 1.3
**Difficulty:** Easy
**Blocked by:** none

**Files:**
- Modify: `src/Invoice/InvoiceErrorCode.php`, `src/Invoice/InvoiceRecord.php`
- Test: `tests/integration/InvoiceErrorCodeTest.php`, `tests/integration/InvoiceAlertTest.php`

**Interfaces:**
- Produces: `InvoiceErrorCode::TAX_TOTAL_MISMATCH`, `is_draft_data_warning()`, `needs_admin()` (Contracts).

- [ ] **Step 1: Write the failing tests.**
  - `InvoiceErrorCodeTest::codes()` thêm `'tax_total_mismatch' => array( 'tax_total_mismatch', 'data', 'failed', false )`; `test_the_table_lists_every_code` đổi `assertCount( 39, … )` → `40`.
  - `test_tax_total_mismatch_hint_verbatim()`: `hint()` bằng câu trong Global Constraints, `label()` = `Tiền thuế hóa đơn lệch tiền thuế đơn hàng`.
  - `test_tax_total_mismatch_is_a_draft_data_warning()`: `is_draft_data_warning()` true chỉ cho mã này, false cho `TOTALS_MISMATCH` và `ORDER_AMOUNTS_CHANGED`.
  - `InvoiceAlertTest::test_draft_with_tax_total_mismatch_shows_an_admin_notice()`: hàng `draft_created` với `error_code` `tax_total_mismatch` → `needs_admin()` true; sau khi phát `einvoice_matbao_invoice_needs_attention` thì notice chứa nhãn và hướng dẫn. Tạo đơn bằng `create_order()`, `configure_matbao()` + `fake_create_invoice_ok()` + `complete_and_run()` để có hàng hóa đơn thật (notice bỏ qua hàng không có đơn), rồi `update_status( $id, DRAFT_CREATED, $reason, array( 'error_code' => 'tax_total_mismatch', 'error_kind' => 'data' ) )`, rồi `do_action( 'einvoice_matbao_invoice_needs_attention', $record, InvoiceErrorCode::TAX_TOTAL_MISMATCH )`.
- [ ] **Step 2:** `einv composer test:integration -- --filter 'InvoiceErrorCodeTest|InvoiceAlertTest'`. Expected: FAIL (unknown case).
- [ ] **Step 3:** Thêm case, nhãn, hint, `kind()` vào nhánh `DATA`, `is_draft_data_warning()`; `InvoiceRecord::needs_admin()` OR thêm predicate mới.
- [ ] **Step 4:** Chạy lại filter. Expected: PASS, kể cả `test_the_table_lists_every_code` và `test_every_code_has_a_hint`.
- [ ] **Step 5:** Commit `feat(invoice): add tax_total_mismatch warning code`.

---

## Task 2: Tính số tiền dòng và đối chiếu tổng — implements 2

**Covers:** 2.1, 2.2, 2.3, 2.4, 2.5
**Difficulty:** Hard
**Blocked by:** none

**Files:**
- Create: `src/Invoice/DraftPayload.php`, `src/Invoice/TaxTotalMismatch.php`, `tests/integration/TaxInclusiveLineAmountsTest.php`
- Modify: `src/Invoice/DraftPayloadBuilder.php`, `src/Invoice/DraftInvoiceWorkflow.php` (chỉ `:438` gọi `build()` và `create_invoice( $payload->fields )`), `tests/integration/BlockedDraftInvoiceTest.php`

**Interfaces:**
- Produces: `DraftPayload`, `TaxTotalMismatch`, `build(): DraftPayload`, `line_tax()` (Contracts). Task 3 đọc `$payload->tax_mismatch`.

**Test setup:**
- `TaxInclusiveLineAmountsTest extends InvoiceWorkflowTestCase`. Với các case giá gồm thuế, gọi `update_option( 'woocommerce_prices_include_tax', 'yes' )` trước khi tạo sản phẩm hoặc đơn. `WC_Abstract_Order::__construct` đọc `wc_prices_include_tax()`, nên đơn mới mang cờ này; assert `$order->get_prices_include_tax()` true trong test coupon.
- Dùng `create_order()` (gọi `calculate_totals()` như WooCommerce) và thuế suất 8% của `CLASS_EIGHT`.
- Đọc payload bằng `sent_invoices()` sau `complete_and_run()`.

- [ ] **Step 1: Write failing line tests** trong `TaxInclusiveLineAmountsTest`. Số lấy từ spec:
  - `test_tax_inclusive_line_one_unit`: 60000×1 → `TThue` 4444, `ThTien` 55556, `ThTienChuaCK` 55556, `DGia` 55555.555556, `TgTien` 60000, `TSuat` 8, `TgTTTBSo` 60000, status `draft_created`.
  - `test_tax_inclusive_line_several_units`: giá 55000/3 không chia hết. Dùng sản phẩm giá `55000`, SL 1, rồi `set_quantity(3)`, `set_subtotal`/`set_total` 50925.925926 và `set_taxes` (`total` và `subtotal`) 4074.074074, mô phỏng WooCommerce; `calculate_totals( false )`. Kỳ vọng `TThue` 4074, `ThTien` 50926, `DGia` 16975.308642.
  - `test_tax_inclusive_tax_rounded_down`: 89900, SL 4, dựng như trên. Kỳ vọng `TThue` 6659, `ThTien` 83241, `DGia` 20810.185185.
  - `test_tax_exclusive_line_unchanged`: giá chưa thuế, `line_total` 50000, SL 3, thuế 4000. Kỳ vọng `TThue` 4000, `ThTien` 50000, `DGia` 16666.666667, `TgTien` 54000.
  - `test_invoice_totals_only_add_the_lines`: thuế 5% (`CLASS_FIVE`), ba dòng tổng 1290000, 318500, 875000. Kỳ vọng `TThue` 61429/15167/41667, `TgTThue` 118263, `TgThTien` 2365237, `TgTTTBSo` 2483500.
  - Review Focus: `test_tax_inclusive_float_noise_is_whole` (1006×7, 8%), `test_tax_inclusive_coupon_line`, `test_tax_inclusive_order_with_shipping_matches_total`, `test_tax_inclusive_zero_group_line` (`CLASS_ZERO` → `TThue` 0, `ThTien` = Tổng).
  - `test_tsuat_amount_large_total`: `line_tax( 2000000000, 3.5 )` = round_half_up(2e9 × 3.5 / 103.5) = 67632850; `line_tax( 1006, 8 )` = 75; `line_tax( 1005, 8 )` = 74.
- [ ] **Step 2:** `einv composer test:integration -- --filter TaxInclusiveLineAmountsTest`. Expected: FAIL (`amount_not_whole_vnd` / undefined `line_tax`).
- [ ] **Step 3: Implement trong `DraftPayloadBuilder`:**
  - `line()`: `$gross = self::whole_vnd( (float) $item->get_total() + array_sum( floatval line taxes ), $failure )`. Dùng `whole_vnd( …, self::LINE_GROSS_TOLERANCE )`, vì WooCommerce lưu hai số tới 6 chữ số nên tổng có thể lệch ~1e-6 (deviation có chủ đích so với D1, đã ghi trong design). Kiểm âm trên `$gross`. Bỏ dòng phí/vận chuyển khi `$gross === 0`.
  - `$stored_tax = (int) round( Σ thuế thô )` chỉ dùng làm tham số `$tax` cho `tax_rate()` / `tsuat_for` (giữ kiểm nhóm 0).
  - `$tax = in_array( $tsuat, array( 0, -1, -2 ), true ) ? 0 : self::line_tax( $gross, $tsuat )`. Nhóm Khác dùng phần trăm `TSuat`.
  - `ThTien = ThTienChuaCK = $gross - $tax`, `TgTien = $gross`, `DGia = self::number( (float) $item->get_total() / $quantity )`.
  - `line_tax()`: `$p = (int) round( $percent * 1000 ); $d = 100000 + $p; return intdiv( 2 * $gross * $p + $d, 2 * $d );`
  - Comment docblock của class: cập nhật câu "nothing is recalculated" theo D1–D3.
- [ ] **Step 4:** Chạy filter. Expected: PASS.
- [ ] **Step 5: Write failing totals tests** (cùng file):
  - `test_fractional_line_gross_blocks`: giá chưa thuế, sản phẩm 33333 thuế 10% (standard): WooCommerce tự lưu thuế thô 3333.3. Kỳ vọng `failed`, `amount_not_whole_vnd`, lý do chứa "số nguyên" và `wc_format_localized_decimal( '36666.3' )`.
  - `test_tax_total_mismatch_does_not_block_and_is_reported`: đơn 60000 gồm thuế, rồi `$order->set_cart_tax( '4445' ); $order->save();`. Gọi `( new DraftPayloadBuilder() )->build(...)`. Kỳ vọng `->tax_mismatch->invoice_tax === 4444`, `->tax_mismatch->order_tax === 4445`, `fields['TgTThue'] === 4444`.
  - `test_matching_tax_has_no_mismatch`: `tax_mismatch` null.
  - Thêm vào `BlockedDraftInvoiceTest::test_line_totals_that_differ_from_the_order_total_block_the_draft` assertion lý do chứa "110000" và "120000" (thông điệp hiện có đã nêu cả hai số; giữ nguyên thông điệp).
- [ ] **Step 6:** Chạy filter. Expected: FAIL.
- [ ] **Step 7: Implement:**
  - Tạo `DraftPayload` và `TaxTotalMismatch` (Contracts).
  - `build()` chỉ chặn `TOTALS_MISMATCH` khi `$gross ≠ order total`. Khi `$tax ≠ round(total_tax)`, trả `new TaxTotalMismatch( $tax, (int) round( (float) $order->get_total_tax() ) )`.
  - Workflow `send_claimed`: `$payload = $this->builder->build(...)`, gửi `$payload->fields`. Hành vi chưa đổi.
  - `DraftPayload::$fields` có docblock `@var array<string, mixed>`.
- [ ] **Step 8:** `einv composer test:integration -- --filter 'TaxInclusiveLineAmountsTest|DraftInvoiceWorkflowTest|DraftPayloadLineFailureTest|BlockedDraftInvoiceTest|DraftInvoiceUnitOfMeasureTest'`. Expected: PASS. `test_fractional_money_is_refused_whatever_the_price_decimals_setting` và `test_rounding_at_subtotal_with_fractional_line_tax_never_sends_a_wrong_invoice` vẫn chặn vì Tổng dòng lẻ. Nếu một test cũ đổi kết quả, dừng và báo (contract deviation), không sửa assertion để cho qua.
- [ ] **Step 9:** `einv composer test:integration` (toàn bộ, vì `build()` đổi kiểu trả về), rồi `einv composer analyse && einv composer lint`. Expected: PASS, no errors.
- [ ] **Step 10:** Commit `fix(invoice): split tax from the line gross for tax-inclusive prices`.

---

## Task 3: Ghi cảnh báo lệch thuế khi tạo hoặc nhận nháp — implements 3

**Covers:** 3.1, 3.2, 3.3
**Difficulty:** Normal
**Blocked by:** Task 1, Task 2

**Files:**
- Modify: `src/Invoice/DraftInvoiceWorkflow.php`
- Test: `tests/integration/TaxTotalMismatchWarningTest.php` (create)

**Interfaces:**
- Consumes: `DraftPayload::$tax_mismatch`, `TaxTotalMismatch::reason()`, `InvoiceErrorCode::TAX_TOTAL_MISMATCH`.
- Produces: `mark_created(..., ?TaxTotalMismatch $tax_mismatch = null)`.

**Test setup:**
- Đơn 60000 gồm thuế 8%, sau đó `set_cart_tax( '4445' )`.
- Đếm hook bằng listener `einvoice_matbao_invoice_needs_attention`, như `PostDraftOrderChangeTest` (`$this->attention->codes`).
- `set_up`/`tear_down` gọi `OrderChangeWatcher::reset()` và `register()` như `PostDraftOrderChangeTest.php:35-36`, để `flush()` thấy thay đổi.

- [ ] **Step 1: Write failing tests:**
  - `test_tax_differs_total_matches_creates_draft_with_warning`: 1 request create. Kỳ vọng status `draft_created`, `error_code` `tax_total_mismatch`, `status_reason` chứa "4444" và "4445". Hook đúng một lần với mã này. Có order note mới không chứa email hay tên người mua.
  - `test_tax_matches_has_no_warning`: `error_code` rỗng, hook không phát.
  - `test_create_fails_keeps_the_send_error`: `fake` HTTP 4xx. Kỳ vọng `error_code` `matbao_http`, không phải `tax_total_mismatch`.
  - `test_adopted_draft_gets_the_warning`: `fake_create_invoice_timeout()` lần đầu, sau đó `fake_lookup_found()` rồi chạy lại action. Kỳ vọng `draft_created` + `tax_total_mismatch`.
  - `test_later_order_change_replaces_the_warning`: sau khi có cảnh báo, sửa tổng đơn (như `PostDraftOrderChangeTest::test_editing_amounts_after_the_draft_alerts_once_and_changes_nothing`) và `OrderChangeWatcher::flush()`. Kỳ vọng `error_code` `order_amounts_changed`, status `draft_created`, hook phát đúng thứ tự `array( 'tax_total_mismatch', 'order_amounts_changed' )`, order note thuế còn.
  - `test_order_change_during_create_replaces_the_warning`: sửa tổng đơn bên trong callback fake create (mẫu `PostDraftOrderChangeTest.php:224`). Kỳ vọng như trên.
- [ ] **Step 2:** `einv composer test:integration -- --filter TaxTotalMismatchWarningTest`. Expected: FAIL.
- [ ] **Step 3: Implement:**
  - `send_claimed` truyền `$payload->tax_mismatch` vào `mark_created` ở nhánh tạo mới và qua `settle_by_lookup` (thêm tham số `?TaxTotalMismatch`).
  - `mark_created`: khi có lệch, `update_status` kèm `error_code`, `error_kind` của mã và `status_reason = $tax_mismatch->reason()`. Không tăng `alert_cycle`: mã mới trong cycle hiện tại đã cho key dedupe riêng (`InvoiceAlerts.php:57`); gửi lại đi qua `restart()` (tăng cycle); `order_*` ghi đè qua `replace_order_state` (tăng cycle).
  - Thêm order note `Tiền thuế trên hóa đơn nháp khác tiền thuế WooCommerce ghi trên đơn; hệ thống vẫn tạo nháp, kế toán kiểm tra trước khi ký.`
  - Phát hook một lần với `InvoiceRecord` đọc lại sau `update_status` (bọc try/catch như `OrderChangeWatcher::notify`), trước `check_after_draft`.
- [ ] **Step 4:** Chạy filter + `PostDraftOrderChangeTest|DraftInvoiceRetryTest|InvoiceAlertTest`. Expected: PASS.
- [ ] **Step 5:** `einv composer analyse && einv composer lint`. Expected: no errors. Commit `feat(invoice): warn when the invoice tax differs from the order tax`.

---

## Task 4: Tài liệu thiết lập thuế — implements 4

**Covers:** 4.1
**Difficulty:** Easy
**Blocked by:** Task 2

**Files:**
- Modify: `docs/thiet-lap-thue.md`

- [ ] **Step 1: Sửa tài liệu:**
  - Hàng *Giá nhập đã gồm thuế* trong Bước 1: cả hai lựa chọn đều được hỗ trợ; bỏ lý do "dễ sinh lỗi Số tiền không nguyên đồng".
  - Thêm mục "Cách plugin tách thuế từng dòng": Tổng dòng, `TThue` = round(Tổng × TS/(100+TS)), `ThTien` = Tổng − `TThue`, `DGia` = tiền hàng chưa làm tròn / SL. Kèm ví dụ 55000×3 ở 8% (4074 / 50926 / 16975,308642).
  - Nêu khi nào còn chặn `amount_not_whole_vnd` (Tổng dòng lẻ) và `totals_mismatch`, và cảnh báo `tax_total_mismatch` (vẫn tạo nháp, kiểm trước khi ký).
- [ ] **Step 2:** Đọc lại bảng quy tắc đầu file cho khớp spec. Commit `docs: explain tax-inclusive line amounts`.

---

## Task 5: Kiểm chứng end-to-end — implements 5

**Covers:** 5.1, 5.2, 5.3
**Difficulty:** Normal
**Blocked by:** Task 3, Task 4

**Files:**
- Create: `docs/research/demo-tax-inclusive-draft.md`
- Modify: `docs/research/demo-dgia-precision.md` (commit file spike sẵn có)

- [ ] **Step 1:** `docker compose up -d --build --wait && docker compose exec -T wordpress einv-setup`, rồi `einv composer check`. Expected: lint, analyse, floor guard và mọi test PASS.
- [ ] **Step 2: Kiểm qua UI thật.**
  - Trên stack local (`tests/e2e/fake-matbao`), bật *Prices entered with tax* = yes, tạo thuế 8% và ánh xạ nhóm 8%.
  - Đặt 2 đơn qua checkout storefront: 1 × 60000 và 3 × 55000/3. Nếu không đặt được giá lẻ, dùng sản phẩm 55000 SL 3: kỳ vọng Tổng dòng 165000, `TThue` 12222, `ThTien` 152778, `DGia` 50925.925926.
  - Chuyển `completed` trong wp-admin.
  - Kiểm request tới fake Mắt Bão (endpoint `requests?endpoint=create-invoice` như `tests/e2e/army/failures.army.ts`): `TThue`, `ThTien`, `DGia`, `TgTTTBSo` đúng spec; hộp *Hóa đơn Mắt Bão* trên đơn hiện nháp.
- [ ] **Step 3: Gửi lên Mắt Bão Demo.**
  - Gửi một nháp 55000×3 gồm thuế 8% lên `https://demo-api-hddt.matbao.in:11443` mẫu `1/C26TAT` (chỉ tạo nháp; credential từ env), theo cách `tests/e2e/demo-api/` làm.
  - Đọc lại bằng `invoice-detail`, xác nhận `thTien` 50926, `tThue` 4074, `tgTTTBSo` 55000.
  - Ghi kết quả vào `docs/research/demo-tax-inclusive-draft.md`.
- [ ] **Step 4:** Commit `docs(research): verify tax-inclusive draft on the Mat Bao demo`.

---

## Scenario → test

**draft-invoice-creation**
- Coupon → `DraftInvoiceWorkflowTest::test_coupon_lines_are_sent_at_the_discounted_price_without_discount_lines`
- Line fields → `DraftInvoiceWorkflowTest::test_completed_order_creates_one_draft_for_the_walk_in_buyer`
- Fee and shipping → `DraftInvoiceWorkflowTest::test_fees_and_shipping_are_separate_lines_and_totals_match_the_order_total`
- Tax-inclusive line, one unit → `TaxInclusiveLineAmountsTest::test_tax_inclusive_line_one_unit`
- Tax-inclusive line, several units → `TaxInclusiveLineAmountsTest::test_tax_inclusive_line_several_units`
- Tax-inclusive tax rounded down → `TaxInclusiveLineAmountsTest::test_tax_inclusive_tax_rounded_down`
- Tax-exclusive line unchanged → `TaxInclusiveLineAmountsTest::test_tax_exclusive_line_unchanged`
- Invoice totals only add the lines → `TaxInclusiveLineAmountsTest::test_invoice_totals_only_add_the_lines`
- Non-VND → `BlockedDraftInvoiceTest::test_non_vnd_currency_blocks_the_draft`
- Fractional amounts → `TaxInclusiveLineAmountsTest::test_fractional_line_gross_blocks`, `DraftInvoiceWorkflowTest::test_fractional_money_is_refused_whatever_the_price_decimals_setting`
- No new block for previously accepted lines → `TaxInclusiveLineAmountsTest::test_tax_exclusive_line_unchanged`, `DraftInvoiceWorkflowTest::test_whole_money_with_price_decimals_enabled_is_sent_as_integers`
- Totals mismatch (Payload must match) → `BlockedDraftInvoiceTest::test_line_totals_that_differ_from_the_order_total_block_the_draft`
- Mixed rates → `DraftInvoiceWorkflowTest::test_mapped_rates_send_their_tsuat`
- Several rates in one group → `DraftInvoiceWorkflowTest::test_several_rates_in_one_group`
- Empty mapping → `DraftInvoiceWorkflowTest::test_empty_mapping_blocks_every_taxed_line`
- Mapping read when sending → `DraftInvoiceWorkflowTest::test_mapping_read_when_sending`
- Not taxable line is not configured → `BlockedDraftInvoiceTest::test_not_taxable_product_is_blocked_as_not_configured`
- Taxable line without a stored rate → `BlockedDraftInvoiceTest::test_fee_without_a_stored_rate_is_blocked`, `test_shipping_without_a_stored_rate_is_blocked`
- Several rates on one line → `BlockedDraftInvoiceTest::test_line_with_several_tax_rates_blocks_the_draft`
- Percent differs from its group → `BlockedDraftInvoiceTest::test_percent_differing_from_its_group_is_blocked`
- Zero group with tax amount → `BlockedDraftInvoiceTest::test_zero_group_with_tax_amount_is_blocked`
- Unsupported rate → `DraftInvoiceWorkflowTest::test_unusual_tax_rate_is_not_sent_and_marks_the_invoice_failed`
- Other group with a standard percent → `BlockedDraftInvoiceTest::test_other_group_with_a_standard_percent_is_blocked`
- Percent not stored on the order → `BlockedDraftInvoiceTest::test_percent_not_stored_is_blocked`
- Deleted rate keeps mapping old orders → `DraftInvoiceWorkflowTest::test_deleted_rate_keeps_mapping_old_orders`
- Taxes calculated while tax calculation is off → `DraftInvoiceWorkflowTest::test_shop_without_tax_calculation_is_failed_instead_of_guessing_a_rate`
- Stored taxes kept after tax calculation is turned off → `DraftInvoiceWorkflowTest::test_stored_taxes_are_kept_after_tax_calculation_is_turned_off`
- Tax differs, total matches → `TaxTotalMismatchWarningTest::test_tax_differs_total_matches_creates_draft_with_warning` (+ `test_adopted_draft_gets_the_warning`)
- Tax matches → `TaxTotalMismatchWarningTest::test_tax_matches_has_no_warning`
- Create fails → `TaxTotalMismatchWarningTest::test_create_fails_keeps_the_send_error`
- Draft with warning shown to admin → `InvoiceAlertTest::test_draft_with_tax_total_mismatch_shows_an_admin_notice`
- Later order change replaces the warning → `TaxTotalMismatchWarningTest::test_later_order_change_replaces_the_warning`, `test_order_change_during_create_replaces_the_warning`

**failure-alerts**
- Every code has a hint → `InvoiceErrorCodeTest::test_every_code_has_a_hint`
- Data error hint → `InvoiceErrorCodeTest::test_data_error_hint`
- Tax not configured hint, Mismatch hint → `InvoiceErrorCodeTest::test_tax_hints_match_the_design`
- Tax total mismatch hint → `InvoiceErrorCodeTest::test_tax_total_mismatch_hint_verbatim`
- Legacy tax code hint → `InvoiceErrorCodeTest::test_legacy_tax_codes_point_to_the_mapping_table`
- Config error hint → `InvoiceErrorCodeTest::test_config_error_hint`
- Uncertain send hint → `InvoiceErrorCodeTest::test_uncertain_send_hint`
- Same hint everywhere → `tests/integration/Monitoring/SameHintEverywhereTest.php` (unchanged; `tax_total_mismatch` uses the same `hint()`)
