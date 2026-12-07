## Why

Shop đang bán với chế độ "giá đã gồm thuế". WooCommerce lưu tiền hàng chưa làm tròn trên mỗi dòng (vd 60.000 ở 8% → 55555,555556), nên plugin chặn mọi đơn như vậy với `amount_not_whole_vnd`. Ví dụ là đơn thật #936037, khách đã thanh toán. Cần sửa ngay để hóa đơn nháp ra đúng số khách đã trả, và thuế tính theo quy tắc kế toán Việt Nam cho giá đã gồm thuế: tách thuế từ tổng thanh toán của từng dòng.

## What Changes

**Số tiền của dòng hóa đơn**
- From: `ThTien` = `line_total` WooCommerce lưu (phải nguyên đồng), `TThue` = thuế lưu trên dòng, `DGia` = `ThTien` / `SLuong`.
- To:
  - `TThue` = round(Tổng dòng × TS/(1+TS)), làm tròn một lần ở dòng.
  - `ThTien` = Tổng dòng − `TThue`.
  - `DGia` = `line_total` / `SLuong`, không làm tròn 2 chữ số (giữ độ chính xác 6 chữ số).
  - Tổng hóa đơn chỉ cộng các dòng, không làm tròn lại.
- Reason: dòng giá gồm thuế có tiền hàng lẻ; quy tắc kế toán tách thuế từ tổng thanh toán.
- Impact: non-breaking. Dòng giá chưa thuế cho cùng `ThTien`, `TThue`, `DGia` như trước.

**Đối chiếu với đơn**
- From: chặn khi tổng các dòng hoặc tổng thuế khác tổng đơn; chặn khi tiền hàng hoặc thuế của dòng không nguyên đồng.
- To:
  - Chỉ chặn (`totals_mismatch`) khi tổng thanh toán khác số khách đã trả.
  - Lệch tổng thuế so với `total_tax` của đơn thì vẫn tạo nháp và cảnh báo bằng mã mới `tax_total_mismatch`.
  - `amount_not_whole_vnd` chỉ còn áp cho tổng tiền thanh toán của dòng không nguyên đồng.
- Reason: không chặn đơn mà số tiền khách trả đã đúng; kế toán kiểm nháp trước khi ký.
- Impact: đơn lệch thuế trước đây bị chặn thì nay tạo được nháp kèm cảnh báo.

**Tài liệu**
- `docs/thiet-lap-thue.md` bỏ khuyến nghị "giá chưa gồm thuế" vì lỗi lẻ đồng, và mô tả cách tách thuế.

## Capabilities

### New Capabilities

Không có.

### Modified Capabilities

- `draft-invoice-creation`:
  - *Invoice lines from stored order amounts*: công thức `TThue`, `ThTien`, `DGia` từng dòng.
  - *Payload must match the order*: chỉ chặn khi lệch tổng thanh toán; lệch thuế thành cảnh báo `tax_total_mismatch`; thu hẹp điều kiện `amount_not_whole_vnd`.
  - *VAT rate mapping*: làm rõ "không tính lại thuế" là không tính theo cấu hình hiện tại; `TThue` tính từ Tổng dòng đã lưu.
- `failure-alerts`: *Resolution hint per error code* thêm hướng dẫn cho `tax_total_mismatch`.

## Impact

- **Code:**
  - `src/Invoice/DraftPayloadBuilder.php`: tính dòng và đối chiếu tổng.
  - `src/Invoice/InvoiceErrorCode.php`: mã cảnh báo mới, nhãn, hướng dẫn.
  - `src/Invoice/DraftInvoiceWorkflow.php`: ghi cảnh báo khi tạo nháp thành công.
- **Tests:** integration tests cho payload, các test hiện có dựa vào `amount_not_whole_vnd`/`totals_mismatch`, test mã lỗi; fixture lấy từ các ví dụ 8% trong `brainstorm.md`.
- **Docs:** `docs/thiet-lap-thue.md`.
- **API Mắt Bão:** không đổi payload shape. Demo đã nhận `DGia` lẻ và `DGia × SLuong ≠ ThTien` (`docs/research/demo-dgia-precision.md`).
- **Không:** dependency mới, đổi DB schema/migration, đổi public API/CLI.
- **Vận hành:** đơn đã bị chặn (#936037) chỉ cần bấm **Gửi lại** sau khi phát hành.
