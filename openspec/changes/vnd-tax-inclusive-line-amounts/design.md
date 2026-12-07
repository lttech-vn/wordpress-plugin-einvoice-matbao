## Context

`DraftPayloadBuilder::line()` hiện lấy `ThTien = whole_vnd(line_total)` và `TThue = whole_vnd(Σ line_tax_data.total)`, nên mọi số lẻ đều bị chặn (`amount_not_whole_vnd`). `build()` cộng các dòng rồi chặn `totals_mismatch` khi `TgTThue ≠ total_tax` hoặc `TgTTTBSo ≠ order_total`.

WooCommerce lưu dữ liệu dòng như sau (đã đọc source trunk, `class-wc-cart-totals.php::calculate_item_totals`, `WC_Order_Item_Product::set_taxes`):

| Dữ liệu | Dòng giá gồm thuế | Dòng giá chưa thuế |
|---|---|---|
| `line_tax_data.total` | thuế thô `calc_inclusive_tax` (lẻ) | thuế thô `calc_exclusive_tax` (lẻ, hoặc đã làm tròn với shipping) |
| `line_total` (`get_total()`) | Tổng − thuế thô (lẻ, "unrounded so we can re-calculate later") | net đã nhập (nguyên) |
| `line_tax` (`get_total_tax()`) | Σ `wc_round_tax_total(thuế thô)` khi không làm tròn ở subtotal | như bên trái |
| Tổng đơn | round(items) + thuế đã làm tròn | như bên trái |

Vậy `line_total + Σ thuế thô` dựng lại đúng tổng tiền thanh toán của dòng cho cả hai chế độ, chỉ lệch nhiễu float nhỏ. Shop không có cờ "giá gồm thuế" ở cấp dòng đơn hàng, nên công thức phải dùng chung cho mọi dòng.

Kiểm chứng toán học (script `Decimal`, half-up): với dòng giá chưa thuế, `round(Tổng × TS/(100+TS))` trả lại đúng `round(net × TS/100)` cho mọi net 0–199.999 ở các mức (riêng 5, 8, 10%: 0–299.999) 1, 2, 3, 3,5, 5, 7, 8, 10%. Công thức chung không làm đổi hóa đơn của shop giá chưa thuế.

Cơ chế cảnh báo hiện có: các mã `order_*` sau nháp giữ status `draft_created`, ghi `error_code`, tăng `alert_cycle`, thêm order note và phát `einvoice_matbao_invoice_needs_attention` (`OrderChangeWatcher::warn`). `InvoiceRecord::needs_admin()` chỉ coi nháp là cần admin khi mã là `is_post_draft_warning()` hoặc `is_matbao_status_warning()`.

## Goals / Non-Goals

**Goals:**
- Dòng giá gồm thuế ra `TThue`, `ThTien`, `DGia` theo quy tắc trong `brainstorm.md`. Tổng hóa đơn bằng số khách đã trả.
- Dòng giá chưa thuế cho payload giống hệt hiện tại.
- Lệch tổng thuế: tạo nháp và cảnh báo một lần. Lệch tổng thanh toán: chặn như hiện tại.

**Non-Goals:**
- Tính lại thuế từ cấu hình thuế hiện tại của WooCommerce.
- Làm tròn `DGia` 2 chữ số.
- Sửa nháp đã có trên Mắt Bão.
- Đổi DB schema.

## Decisions

### D1. Tổng dòng = `line_total + Σ thuế thô`, phải nguyên đồng
- Tổng dòng làm tròn trong `LINE_GROSS_TOLERANCE` (0,0001), rộng hơn `AMOUNT_TOLERANCE`, vì `line_total` và thuế thô đều lưu tới 6 chữ số nên tổng của chúng có thể lệch ~1e-6. Lệch ≥ tolerance thì chặn `amount_not_whole_vnd`, nêu tổng dòng. Trường hợp này xảy ra với shop `price_num_decimals > 0`, hoặc giá chưa thuế kèm "làm tròn thuế ở subtotal".
- Thay vì: dùng `line_total + line_tax`. Không chọn vì `line_tax` đã làm tròn, nên với dòng gồm thuế ra 55555,56 + 4444 = 59999,56, không nguyên.
- Dòng phí/vận chuyển có Tổng dòng 0 vẫn bị bỏ như hiện tại. Kiểm âm (`line_amount_invalid`) áp cho Tổng dòng.

### D2. `TThue` tính từ Tổng dòng và phần trăm thuế suất, bằng số nguyên
- `TS` = phần trăm của nhóm sau `TaxRateMap::tsuat_for`: 10, 8, 5, phần trăm nhóm Khác; nhóm 0%, KCT, KKKNT dùng 0.
- `TThue = round_half_up(Tổng × p / (100·S + p))`, trong đó `p` là phần trăm nhân `S` = 1000 (hỗ trợ 3 chữ số thập phân như 3,5%). Tính bằng phép chia nguyên `intdiv(2·Tổng·p + d, 2·d)` với `d = 100·S + p`, tránh sai số float ở ranh ,5. Giá trị trung gian tối đa khoảng 10¹² × 10⁵, vẫn trong `PHP_INT_MAX`.
- Thay vì: `round(Σ thuế thô)`. Không chọn vì phụ thuộc thuế thô mà plugin khác có thể filter, và kế thừa `WC_TAX_ROUNDING_MODE` (có thể half-down). Quy tắc kế toán là tính từ tổng thanh toán, và spec phải kiểm được độc lập.
- Nhóm 0%, KCT, KKKNT vẫn dùng `round(Σ thuế thô)` làm tham số `$tax` của `tsuat_for` để giữ scenario *Zero group with tax amount*.

### D3. `ThTien = Tổng − TThue`; `DGia = number(line_total / SLuong)`
- `DGia` chia từ `line_total` WooCommerce lưu: là Net thô với dòng gồm thuế, là net nguyên với dòng chưa thuế. `self::number()` giữ `round(…, 6)` và in số nguyên khi chia hết.
- `ThTienChuaCK = ThTien`, `TgTien = Tổng`.

### D4. Đối chiếu ở `build()`: chỉ chặn tổng thanh toán
- `TgTTTBSo ≠ order_total` → `totals_mismatch` (giữ thông điệp có hai con số).
- Bỏ điều kiện thuế khỏi chặn. Builder không biết workflow, nên trả kết quả lệch thuế cho caller.
- Cụ thể, `build()` trả một value object `DraftPayload` (`array $fields`, `?TaxTotalMismatch $tax_mismatch` gồm tổng thuế hóa đơn và `total_tax` của đơn). Đây là contract nội bộ `src/Invoice`, không public.
- Thay vì: workflow tự so `payload['TgTThue']` với `$order->get_total_tax()`. Không chọn vì quy tắc "đơn khớp payload" tách làm hai nơi.

### D5. Cảnh báo `tax_total_mismatch` sau khi tạo/nhận nháp
- Thêm `InvoiceErrorCode::TAX_TOTAL_MISMATCH = 'tax_total_mismatch'`, kind `DATA` (lệch dữ liệu đơn).
- Thêm predicate `is_draft_data_warning()`. `InvoiceRecord::needs_admin()` coi mã này như các cảnh báo sau nháp.
- Nhãn: "Tiền thuế hóa đơn lệch tiền thuế đơn hàng". Hướng dẫn chốt nguyên văn trong delta spec `failure-alerts`.
- `send_claimed` giữ `DraftPayload` tới khi thành công.
  - `mark_created` nhận thêm `?TaxTotalMismatch`. Khi có lệch, nó ghi `draft_created` với `error_code`/`error_kind`/`status_reason` của cảnh báo trong cùng `update_status`, thêm order note không chứa dữ liệu cá nhân, rồi phát `einvoice_matbao_invoice_needs_attention` đúng một lần.
  - Lý do lưu nêu hai con số, ví dụ "Tiền thuế trên hóa đơn (X) khác tiền thuế WooCommerce ghi trên đơn (Y)".
- Nhánh nhận nháp qua lookup (`settle_by_lookup`) dùng cùng payload của lần chạy này để cảnh báo.
- Cảnh báo `order_*` từ `OrderChangeWatcher::check_after_draft` chạy sau và ghi đè `error_code`: thay đổi đơn sau nháp quan trọng hơn. Order note của `tax_total_mismatch` vẫn còn trên đơn.
- Status sync chỉ đặt/xóa mã `matbao_*` (`matbao_warning_codes()`), nên không xóa cảnh báo này.

### D6. Không đổi
`TaxRateMap`, `LineFailure`, header payload, `AmountInWords`, chống trùng `MTChieu`, retry.

## Risks / Trade-offs

- [Shop đặt `WC_TAX_ROUNDING_MODE` half-down, hoặc plugin filter thuế làm `line_tax` khác half-up ở ranh ,5] → `TThue` plugin khác `total_tax`, plugin cảnh báo `tax_total_mismatch`, tổng vẫn khớp. Ở 5%, 8%, 10% thuế thô của Tổng nguyên không bao giờ lẻ đúng ,5.
- [Shop giá chưa thuế có thuế thô lẻ (vd net 33333 × 10% = 3333,3)] → vẫn bị chặn `amount_not_whole_vnd` như hiện tại; tập dòng bị chặn mới là tập con của tập cũ (cũ chặn khi tiền hàng hoặc thuế thô lẻ). Ngoài phạm vi change này.
- [Tổng dòng dựng lại lệch nhiễu float] → làm tròn trong `LINE_GROSS_TOLERANCE`. Lớn hơn thì chặn, không đoán.
- [`DGia × SLuong ≠ ThTien`] → Mắt Bão demo nhận và không tính lại (`docs/research/demo-dgia-precision.md`). Chưa kiểm sau khi ký/phát hành.
- [Mắt Bão lưu `DGia` tối đa 5 chữ số thập phân] → chấp nhận. `ThTien`/`TThue` không phụ thuộc `DGia`.
- [Cảnh báo bị `order_*` ghi đè] → order note vẫn giữ. Kế toán xử lý nháp theo cảnh báo mới nhất.
- [Lookup nhận nháp cũ dựng bằng công thức cũ] → chỉ xảy ra với đơn mà lần gửi trước đã thành công; đơn bị chặn `amount_not_whole_vnd` chưa từng tới Mắt Bão.

## Migration Plan

- Không có migration dữ liệu.
- Mã enum mới chỉ thêm giá trị chuỗi vào cột `error_code` hiện có.
- Đơn đã `failed` với `amount_not_whole_vnd` (như #936037): admin bấm **Gửi lại** sau khi phát hành.
- Rollback: quay lại phiên bản cũ. Hàng có `tax_total_mismatch` sẽ hiện mã lạ trong UI cũ (`InvoiceErrorCode::tryFrom` trả null), không gây lỗi gửi.

## Open Questions

- Số liệu thật của #936037 (`wp eval` chưa chạy). Test dùng fixture tổng hợp 60.000/8% mô phỏng đúng cách WooCommerce lưu. Kiểm lại khi có dữ liệu thật.
