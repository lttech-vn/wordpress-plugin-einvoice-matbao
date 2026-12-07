## MODIFIED Requirements

### Requirement: Invoice lines from stored order amounts
Hệ thống SHALL dựng mỗi dòng hàng từ số tiền và thuế WooCommerce đã lưu trên dòng (không tính lại theo cấu hình thuế hiện tại), theo giá sau giảm giá và không có dòng chiết khấu; phí và vận chuyển là dòng riêng số lượng 1.
Evidence: src/Invoice/DraftPayloadBuilder.php:142-148,162-220 (line_tax, line), tests/integration/DraftInvoiceWorkflowTest.php:24-87,162,190,213, tests/integration/TaxInclusiveLineAmountsTest.php, tests/integration/TaxInclusiveInvoiceAcceptanceTest.php (bỏ `MHHDVu` khi SKU rỗng và `SLuong=1` cho phí/vận chuyển: chỉ code, DraftPayloadBuilder.php:173,206)

Số tiền của mỗi dòng SHALL tính như sau, cho mọi dòng dù giá nhập đã gồm thuế hay chưa:
- Tổng dòng = tiền hàng lưu trên dòng (`line_total`) + tổng thuế chưa làm tròn lưu trên dòng; Tổng dòng MUST là số nguyên đồng (xem Payload must match the order).
- `TThue` = Tổng dòng × TS / (100 + TS) làm tròn đến đồng một lần, nửa đồng làm tròn lên, với TS là phần trăm thuế suất của dòng theo bảng ánh xạ (0 cho nhóm 0%, KCT, KKKNT).
- `ThTien` = `ThTienChuaCK` = Tổng dòng − `TThue`; `TgTien` = Tổng dòng.
- `DGia` = `line_total` / `SLuong`, không làm tròn đến 2 chữ số thập phân (giữ tối đa 6 chữ số thập phân, gửi số nguyên khi chia hết); `DGia × SLuong` MAY khác `ThTien`.

#### Scenario: Coupon
- **WHEN** đơn 3 × 200000 (giá chưa gồm thuế) áp coupon giảm 10% với thuế 10%
- **THEN** dòng có `DGia=180000`, `ThTien=ThTienChuaCK=540000`, `TLCKhau=0`, `STCKhau=0`, `TThue=54000`, và `TgTTTBSo=594000`

#### Scenario: Line fields
- **WHEN** dòng sản phẩm có SKU
- **THEN** dòng có `TChat=1`, `STT` tuần tự, `MHHDVu` = SKU (bỏ khi SKU rỗng), `THHDVu` = tên, `SLuong`, `DGia` = `line_total`/`SLuong` và `TgTien` = ThTien + TThue

#### Scenario: Fee and shipping
- **WHEN** đơn có sản phẩm, phí 20000 và vận chuyển 30000
- **THEN** payload có 3 dòng theo thứ tự đó và tổng khớp tổng đơn

#### Scenario: Tax-inclusive line, one unit
- **WHEN** dòng giá đã gồm thuế 8% có tổng 60000, số lượng 1 (WooCommerce lưu `line_total` 55555.555556, thuế 4444.444444)
- **THEN** dòng có `TThue=4444`, `ThTien=55556`, `DGia=55555.555556`, `TgTien=60000`, `TSuat=8` và hóa đơn không bị chặn

#### Scenario: Tax-inclusive line, several units
- **WHEN** dòng giá đã gồm thuế 8% có tổng 55000, số lượng 3
- **THEN** dòng có `TThue=4074`, `ThTien=50926`, `DGia=16975.308642`, `TgTien=55000`

#### Scenario: Tax-inclusive tax rounded down
- **WHEN** dòng giá đã gồm thuế 8% có tổng 89900, số lượng 4
- **THEN** dòng có `TThue=6659`, `ThTien=83241`, `DGia=20810.185185`

#### Scenario: Tax-exclusive line unchanged
- **WHEN** dòng giá chưa gồm thuế 8% có tiền hàng 50000, số lượng 3 và thuế 4000
- **THEN** dòng có `TThue=4000`, `ThTien=50000`, `DGia=16666.666667`, `TgTien=54000`

#### Scenario: Invoice totals only add the lines
- **WHEN** đơn giá đã gồm thuế 5% có ba dòng tổng 1290000, 318500 và 875000
- **THEN** các dòng có `TThue` 61429, 15167, 41667; `TgTThue=118263`, `TgThTien=2365237`, `TgTTTBSo=2483500` (không làm tròn lại thuế trên tổng)

### Requirement: Payload must match the order
Hệ thống SHALL chặn gửi với lỗi dữ liệu khi đơn không dùng VND, có Tổng dòng (tiền hàng cộng thuế chưa làm tròn của dòng) không phải số nguyên đồng, không có dòng nào, hoặc tổng thanh toán của hóa đơn (`TgTTTBSo`) khác tổng đơn khách đã trả. Tiền hàng hoặc thuế lẻ của riêng một dòng MUST NOT tự nó gây chặn khi Tổng dòng nguyên đồng. Tổng thuế hóa đơn khác tổng thuế của đơn MUST NOT chặn gửi (xem Tax total mismatch warns after draft).
Evidence: src/Invoice/DraftPayloadBuilder.php:66-132,360-367 (build, whole_vnd), tests/integration/BlockedDraftInvoiceTest.php:126-160, tests/integration/TaxInclusiveLineAmountsTest.php (test_fractional_line_gross_blocks, test_tax_total_mismatch_does_not_block_and_is_reported)

#### Scenario: Non-VND
- **WHEN** đơn dùng USD
- **THEN** không có request create-invoice và status `failed`

#### Scenario: Fractional amounts
- **WHEN** một dòng giá chưa gồm thuế có tiền hàng 33333 và thuế chưa làm tròn 3333.3 (Tổng dòng 36666.3)
- **THEN** status `failed`, mã `amount_not_whole_vnd` và lý do chứa "số nguyên"

#### Scenario: No new block for previously accepted lines
- **WHEN** một dòng có tiền hàng và thuế lưu trên dòng đều là số nguyên đồng
- **THEN** dòng không bị chặn với `amount_not_whole_vnd` và có cùng `TThue`, `ThTien` như trước (xem Tax-exclusive line unchanged; dòng giá đã gồm thuế có tiền hàng lẻ: xem Tax-inclusive line, one unit)

#### Scenario: Totals mismatch
- **WHEN** tổng thanh toán của các dòng khác tổng đơn
- **THEN** không gửi, status `failed`, mã `totals_mismatch` và lý do nêu cả hai con số

### Requirement: VAT rate mapping
Hệ thống SHALL lấy `TSuat` của mỗi dòng chỉ từ ID thuế suất WooCommerce đã lưu trên dòng đó và bảng ánh xạ thuế admin khai báo (xem admin-settings). Hệ thống MUST NOT suy thuế từ trạng thái thuế, tên thuế, lớp thuế hay phần trăm, và MUST NOT tính lại thuế theo cấu hình thuế hiện tại; `TThue` của dòng SHALL tính từ Tổng dòng đã lưu theo Invoice lines from stored order amounts.

**Ánh xạ:** nhóm 10%, 8%, 5%, 0%, KCT, KKKNT SHALL cho `TSuat` lần lượt 10, 8, 5, 0, -1, -2. Nhóm Khác SHALL cho `TSuat` bằng phần trăm của thuế suất đã lưu trên đơn.

**Chặn gửi:** hệ thống SHALL chặn gửi với lỗi dữ liệu, kiểm tra theo đúng thứ tự sau và dừng ở lỗi đầu tiên:
1. dòng không có thuế suất nào đã lưu → `line_tax_not_configured`, kể cả dòng có trạng thái thuế *Không*;
2. dòng có từ hai thuế suất → `line_tax_rate_count`;
3. thuế suất của dòng không thuộc nhóm nào trong bảng → `tax_rate_mismatch`;
4. thuế suất không khớp yêu cầu của nhóm → `tax_rate_mismatch`:
   - nhóm 10%, 8%, 5%: phần trăm lưu trên đơn phải bằng giá trị của nhóm;
   - nhóm 0%, KCT, KKKNT: tiền thuế đã lưu trên dòng, làm tròn đến đồng, phải bằng 0;
   - nhóm Khác: phần trăm lưu trên đơn phải lớn hơn 0 và khác 5, 8, 10;
   - nhóm cần phần trăm (10, 8, 5, Khác) mà đơn không lưu phần trăm của thuế suất đó.

#### Scenario: Mixed rates
- **WHEN** bảng ánh xạ có thuế suất 10%, 8%, 5%, 0% vào đúng nhóm, thuế suất 0% tên KCT vào nhóm KCT, thuế suất 0% tên KKKNT vào nhóm KKKNT, thuế suất 3,5% vào nhóm Khác, và đơn có một sản phẩm mỗi loại, giá 100000
- **THEN** `TSuat` lần lượt 10, 8, 5, 0, -1, -2, 3.5 và `TgTThue` bằng tổng thuế các dòng

#### Scenario: Several rates in one group
- **WHEN** hai thuế suất 10% ở lớp Standard và ở một lớp bổ sung cùng thuộc nhóm 10%, và đơn có một sản phẩm mỗi lớp
- **THEN** cả hai dòng có `TSuat=10`

#### Scenario: Empty mapping
- **WHEN** bảng ánh xạ chưa có thuế suất nào và đơn có sản phẩm thuế 10%
- **THEN** không gửi create-invoice, status `failed`, mã lỗi `tax_rate_mismatch` và lý do nêu thuế suất chưa được ánh xạ

#### Scenario: Mapping read when sending
- **WHEN** đơn hoàn thành khi thuế suất 10% chưa được ánh xạ, sau đó admin thêm thuế suất đó vào nhóm 10% trước khi hóa đơn được gửi
- **THEN** dòng có `TSuat=10`

#### Scenario: Not taxable line is not configured
- **WHEN** đơn có sản phẩm với trạng thái thuế *Không* (dòng không lưu thuế suất nào)
- **THEN** không gửi create-invoice, status `failed`, mã lỗi `line_tax_not_configured`, lý do `Dòng "<tên>" chưa có thuế GTGT.` và không có attempt

#### Scenario: Taxable line without a stored rate
- **WHEN** dòng phí hoặc vận chuyển có tiền nhưng không lưu thuế suất nào
- **THEN** hóa đơn dừng với `line_tax_not_configured`

#### Scenario: Several rates on one line
- **WHEN** dòng có thuế ở hai thuế suất đều đã ánh xạ
- **THEN** hóa đơn dừng với `line_tax_rate_count`

#### Scenario: Percent differs from its group
- **WHEN** thuế suất trong nhóm 8% bị sửa thành 10% trong WooCommerce và đơn mới lưu 10% cho dòng
- **THEN** hóa đơn dừng với `tax_rate_mismatch`

#### Scenario: Zero group with tax amount
- **WHEN** dòng mang thuế suất thuộc nhóm KCT (hoặc 0%, KKKNT) nhưng có tiền thuế khác 0
- **THEN** hóa đơn dừng với `tax_rate_mismatch`

#### Scenario: Unsupported rate
- **WHEN** một dòng có thuế suất 7% chưa thuộc nhóm nào trong bảng
- **THEN** không gửi create-invoice, status `failed`, mã lỗi `tax_rate_mismatch`, lý do nêu tên thuế suất và không có attempt

#### Scenario: Other group with a standard percent
- **WHEN** thuế suất 8% được đặt vào nhóm Khác và đơn có dòng mang thuế suất đó
- **THEN** hóa đơn dừng với `tax_rate_mismatch`

#### Scenario: Percent not stored on the order
- **WHEN** dòng mang thuế suất thuộc nhóm 10% nhưng đơn không lưu phần trăm của thuế suất đó
- **THEN** hóa đơn dừng với `tax_rate_mismatch` và lý do hướng dẫn bấm "Tính lại"

#### Scenario: Deleted rate keeps mapping old orders
- **WHEN** thuế suất thuộc nhóm KCT bị xóa khỏi WooCommerce và một đơn cũ đã lưu thuế suất đó với tiền thuế 0 được gửi
- **THEN** dòng có `TSuat=-1`

#### Scenario: Taxes calculated while tax calculation is off
- **WHEN** WooCommerce tắt tính thuế và đơn được tính tổng lúc đó, nên dòng sản phẩm có tiền không lưu thuế suất nào
- **THEN** hóa đơn dừng với `line_tax_not_configured`

#### Scenario: Stored taxes kept after tax calculation is turned off
- **WHEN** đơn đã lưu thuế suất 10% (thuộc nhóm 10%) trên dòng, sau đó WooCommerce tắt tính thuế trước khi hóa đơn được gửi
- **THEN** payload vẫn có `TSuat=10` và `TThue` tính từ Tổng dòng đã lưu (bằng tiền thuế đã làm tròn lưu trên dòng)

## ADDED Requirements

### Requirement: Tax total mismatch warns after draft
Khi tổng thanh toán khớp tổng đơn nhưng `TgTThue` khác tổng thuế của đơn, hệ thống SHALL vẫn gửi create-invoice; khi nháp được tạo hoặc nhận lại, hệ thống SHALL giữ `draft_created`, ghi cảnh báo `tax_total_mismatch` nêu hai số tiền thuế, thêm ghi chú đơn không chứa dữ liệu cá nhân và phát `einvoice_matbao_invoice_needs_attention` đúng một lần.
Evidence: src/Invoice/DraftInvoiceWorkflow.php:678-737, tests/integration/TaxTotalMismatchWarningTest.php

#### Scenario: Tax differs, total matches
- **WHEN** đơn có tổng 60000 và các dòng cho `TgTThue=4444` nhưng WooCommerce lưu tổng thuế đơn 4445
- **THEN** có request create-invoice; sau khi thành công status `draft_created`, `error_code` = `tax_total_mismatch`, lý do chứa "4444" và "4445", và hook phát đúng một lần

#### Scenario: Tax matches
- **WHEN** `TgTThue` bằng tổng thuế của đơn và tổng thanh toán khớp
- **THEN** status `draft_created` không có mã lỗi và không có hook needs-attention

#### Scenario: Create fails
- **WHEN** tổng thuế lệch nhưng create-invoice thất bại
- **THEN** hóa đơn mang lỗi của lần gửi đó, không mang `tax_total_mismatch`

#### Scenario: Draft with warning shown to admin
- **WHEN** hóa đơn ở `draft_created` với `tax_total_mismatch` và admin mở wp-admin
- **THEN** hóa đơn được coi là cần admin xử lý và notice liệt kê đơn kèm nhãn và hướng dẫn của `tax_total_mismatch`

#### Scenario: Later order change replaces the warning
- **WHEN** hóa đơn mang `tax_total_mismatch` và tổng tiền đơn bị sửa sau đó, hoặc trong lúc create-invoice đang chạy
- **THEN** `error_code` cuối cùng là `order_amounts_changed`, status vẫn `draft_created`, hook phát cho từng cảnh báo và ghi chú đơn của cảnh báo thuế vẫn còn
