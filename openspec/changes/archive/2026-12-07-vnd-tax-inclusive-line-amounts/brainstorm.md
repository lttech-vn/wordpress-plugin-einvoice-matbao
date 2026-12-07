## Design Summary

**Bối cảnh.** Shop đang bán với chế độ WooCommerce "giá đã gồm thuế". Đơn thật #936037 (khách trả 60.000, thuế 8%) bị chặn với `amount_not_whole_vnd`: dòng "Địa chỉ IP VN Datacenter V4" có tiền hàng 55555,555556. WooCommerce cố ý lưu tiền hàng chưa làm tròn (`line_total` = Tổng dòng / (1+TS)) cho dòng giá gồm thuế. Nó làm tròn thuế dòng và chỉ làm tròn tiền hàng khi tính tổng đơn, nên tổng đơn vẫn nguyên đồng (55.556 + 4.444 = 60.000). Plugin đọc thẳng `line_total` làm `ThTien`, nên chặn mọi dòng giá gồm thuế có tiền hàng lẻ.

**Mục tiêu.** Hóa đơn nháp ra đúng số tiền khách đã thanh toán, thuế tính theo quy tắc kế toán Việt Nam cho giá đã gồm thuế: tính thuế từ tổng tiền thanh toán của dòng, rồi lấy tổng trừ thuế ra tiền hàng.

**Quy tắc đã chốt với user (session 2026-12-07):**

```
CẤP DÒNG (làm tròn đến đồng một lần duy nhất, ở dòng)
  Thuế thô = Tổng_dòng × TS/(1+TS)
  Net thô  = Tổng_dòng − Thuế thô            (= line_total WooCommerce lưu cho dòng giá gồm thuế)
  TThue    = round(Thuế thô)                 làm tròn thường: 74,48 → 74; 74,56 → 75
  ThTien   = Tổng_dòng − TThue               ⇒ ThTien + TThue = Tổng_dòng
  DGia     = line_total / SLuong             (= Net thô với dòng gồm thuế) KHÔNG làm tròn 2 chữ số (giữ độ chính xác 6 chữ số như hiện tại)
  ThTien gửi riêng, không suy ra từ DGia × SLuong

CẤP HÓA ĐƠN (chỉ cộng các dòng, KHÔNG làm tròn lại)
  TgThTien = Σ ThTien;  TgTThue = Σ TThue;  TgTTTBSo = TgThTien + TgTThue

ĐỐI CHIẾU
  TgTTTBSo ≠ order_total (số khách đã trả)   → CHẶN (failed, totals_mismatch, kèm 2 con số)
  TgTThue  ≠ total_tax của đơn               → vẫn tạo nháp + CẢNH BÁO (tax_total_mismatch, kèm 2 con số)
```

**Ví dụ kiểm tra (fixture cho test):**

| Trường hợp | DGia | TThue | ThTien | Tổng |
|---|---|---|---|---|
| Gồm thuế 8%: 60.000, SL 1 (đơn #936037) | 55555,555556 | 4.444 | 55.556 | 60.000 ✓ |
| Gồm thuế 8%: 50.000, SL 3 | 15432,098765 | 3.704 | 46.296 | 50.000 ✓ |
| Gồm thuế 8%: 55.000, SL 3 (test chính) | 16975,308642 | 4.074 | 50.926 | 55.000 ✓ |
| Chưa thuế 8%: net 50.000, SL 3 | 16666,666667 | 4.000 | 50.000 | 54.000 ✓ |

Ví dụ 55.000 × 3 là test chính: thuế làm tròn xuống, đơn giá lẻ, và `DGia × SLuong ≠ ThTien`.

**Bằng chứng phía Mắt Bão** (`docs/research/demo-dgia-precision.md`, `docs/research/e2e-demo-results.md` mục c3, d1):
- API nhận `DGia` lẻ, lưu tối đa 5 chữ số thập phân.
- API không đối chiếu chéo `DGia × SLuong` với `ThTien`. Nó giữ nguyên `ThTien`, `TThue` và tổng plugin gửi.

**Requirement hiện có bị thay đổi** (`openspec/specs/draft-invoice-creation/spec.md`):
- *Invoice lines from stored order amounts*: dòng không còn lấy nguyên `line_total` làm `ThTien`. `ThTien`/`TThue` tính theo quy tắc cấp dòng ở trên. Scenario *Line fields* (`DGia` = ThTien/SLuong) đổi thành `DGia` = Net thô/SLuong.
- *Payload must match the order*:
  - Dòng giá gồm thuế không còn bị chặn vì tiền hàng lẻ. Scenario *Fractional amounts* thu hẹp còn trường hợp tổng tiền thanh toán của dòng không nguyên đồng.
  - Lệch tổng thuế chuyển từ chặn sang cảnh báo. Chỉ lệch tổng thanh toán mới chặn.

**Requirement hiện có bị ảnh hưởng thêm:**
- `failure-alerts` *Resolution hint per error code*: cần gợi ý cho mã cảnh báo mới `tax_total_mismatch`.
- `order-change-handling` (mã cảnh báo `order_*` giữ nháp ở `draft_created`): đây là cơ chế cảnh báo mà mã mới tái sử dụng.

**Không đổi:** quy tắc ánh xạ thuế suất (*VAT rate mapping*), bỏ dòng 0 đồng (*Zero-value lines*), header payload, chống trùng.

**Tài liệu:** `docs/thiet-lap-thue.md` đang khuyên "giá chưa gồm thuế" với lý do giá gồm thuế sinh lỗi *Số tiền không nguyên đồng*. Phải cập nhật: giá gồm thuế đã được hỗ trợ, kèm cách plugin tách thuế.

**Mục tiêu / Không phải mục tiêu / Phản mục tiêu:**
- Mục tiêu: đơn giá gồm thuế (một hay nhiều dòng, nhiều thuế suất) xuất nháp có tổng đúng bằng số khách trả và thuế từng dòng đúng quy tắc. Đơn #936037 chỉ cần bấm **Gửi lại** sau khi phát hành bản sửa.
- Không phải mục tiêu: đổi cách WooCommerce tính đơn; làm tròn `DGia` 2 chữ số; hiển thị chiết khấu; ký/phát hành.
- Phản mục tiêu: plugin tự "dồn" chênh lệch vào một dòng hay vào thuế để cho khớp. Hóa đơn khớp tổng nhưng sai tiền thuế hoặc tiền hàng là thất bại, kể cả khi API nhận.

## Alternatives Considered

### Alternative A: Thuế tính từ tiền hàng (`TThue = round(ThTien × TS)`)
- **Approach**: lấy `ThTien = round(line_total)` rồi kiểm tra/tính `TThue = round(ThTien × TS)`.
- **Pros**: `TThue` khớp phép nhân trên mặt hóa đơn.
- **Cons**: với giá gồm thuế, khoảng 7,4% mức giá ở 8% không tách được thành hai số nguyên thỏa cả hai điều kiện. Ví dụ 1.006: ThTien 931 → thuế 74 → tổng 1.005; ThTien 932 → thuế 75 → tổng 1.007.
- **Why not chosen**: không đúng quy tắc kế toán cho giá đã gồm thuế mà user xác nhận (thuế tính từ tổng thanh toán), và để lại đơn không bao giờ xuất được.

### Alternative B: Làm tròn `DGia` 2 chữ số, hoặc chia đơn giá từ `ThTien`
- **Approach**: `DGia = round(ThTien / SLuong, 2)`.
- **Pros**: đơn giá "gọn" trên hóa đơn.
- **Cons**: đơn giá không phản ánh giá chưa thuế thật của một đơn vị. User yêu cầu chia từ tổng trừ thuế **chưa làm tròn**. Spike cho thấy Mắt Bão nhận đơn giá lẻ nên không cần làm tròn.
- **Why not chosen**: user bác bỏ cả hai biến thể trong session ("không được lấy ThTien để chia số lượng"; "không cần làm tròn DGia").

### Alternative C: Chặn mọi lệch, kể cả lệch tổng thuế
- **Approach**: giữ hành vi hiện tại, chặn khi `TgTThue ≠ total_tax` hoặc `TgTTTBSo ≠ order_total`.
- **Pros**: không bao giờ tạo nháp có thuế khác đơn WooCommerce.
- **Cons**: chặn cả đơn mà số khách trả đã đúng, chỉ vì WooCommerce tổng hợp thuế theo cách khác (ví dụ làm tròn ở subtotal). Kế toán vẫn kiểm nháp trước khi ký nên có thể xử lý ở bước đó.
- **Why not chosen**: user chốt chỉ chặn khi lệch số tiền khách đã thanh toán; lệch thuế chỉ cảnh báo.

## Agreed Approach

Tách thuế **theo từng dòng từ tổng tiền thanh toán của dòng**, làm tròn một lần ở dòng, rồi cộng lên hóa đơn mà không làm tròn lại. Đối chiếu cuối: chặn khi lệch tổng thanh toán, cảnh báo khi lệch tổng thuế. Cách này thắng A và B vì đúng quy tắc kế toán user xác nhận và luôn tách được (`ThTien + TThue = Tổng_dòng` theo định nghĩa). Nó thắng C vì không chặn đơn mà số tiền khách trả đã đúng, mà vẫn để kế toán thấy chỗ lệch trước khi ký.

## Key Decisions

1. **Phạm vi làm tròn:** từng dòng, một lần, làm tròn thường (half-up; ở 5%, 8%, 10% thuế thô không bao giờ lẻ đúng ,5).
2. **`ThTien` = Tổng dòng − `TThue`:** không lấy `round(line_total)` hay `line_total` trực tiếp.
3. **`DGia` = Net thô / `SLuong`:** chia từ tiền hàng chưa làm tròn, không làm tròn 2 chữ số, giữ `round(…, 6)` hiện có. Mắt Bão lưu tối đa 5 chữ số thập phân (giới hạn phía Mắt Bão, chấp nhận).
4. **Tổng hóa đơn:** chỉ cộng các dòng; bỏ hẳn ý kiểm tra "Σ thuế = round(Σ tiền hàng × TS)".
5. **Dòng giá chưa thuế dùng cùng công thức `TThue`/`ThTien`:** với `line_total` nguyên và `TThue = round(line_total × TS)`, công thức tách từ tổng trả lại đúng `TThue` và `ThTien` cũ (đã kiểm toàn bộ net 0–299.999 ở 5%, 8%, 10%). `DGia` luôn lấy `line_total` WooCommerce lưu ÷ `SLuong`: với dòng giá gồm thuế đó là Net thô; với dòng giá chưa thuế đó là net nguyên, nên `DGia` không đổi (tính lại Tổng ÷ (1+TS) sẽ ra số lẻ sai, ví dụ 782.818 ÷ 1,05 = 745.540,95 thay vì 745.541).
6. **Chặn** (`totals_mismatch`, status `failed`) chỉ khi `TgTTTBSo ≠ order_total`, kèm hai con số.
7. **Cảnh báo** `tax_total_mismatch` khi `TgTThue ≠ total_tax`: vẫn tạo nháp, status `draft_created`, admin notice và Lark (nếu bật) một lần mỗi đơn. Gợi ý cho kế toán: tiền thuế trên hóa đơn (X) khác tiền thuế WooCommerce ghi trên đơn (Y), kiểm tra nháp trên Mắt Bão trước khi ký.
8. **Không tự điều chỉnh số** để khớp tổng.
9. **Cập nhật `docs/thiet-lap-thue.md`:** bỏ khuyến nghị "giá chưa gồm thuế" vì lý do lỗi lẻ đồng; mô tả quy tắc tách thuế.
10. **Đơn đã bị chặn trước đây** (như #936037): không cần migration; bấm **Gửi lại** dùng quy tắc mới.

## Open Questions

Không còn câu hỏi nghiệp vụ. Phần cách làm để lại cho `design.md`:
- Lấy "Tổng dòng" từ dữ liệu WooCommerce đã lưu thế nào (`line_total` + thuế thô của dòng; thuế dòng lưu dạng thô hay đã làm tròn tùy tùy chọn "làm tròn ở subtotal"). Còn chặn `amount_not_whole_vnd` khi Tổng dòng không nguyên đồng (ví dụ `price_num_decimals` > 0).
- Thứ tự giữa `tax_total_mismatch` và các mã cảnh báo `order_*` khi đơn sau đó bị sửa.
- Fixture cho test lấy từ số liệu thật của #936037. Lệnh `wp eval` đã đưa user trong session trước; chưa có kết quả, nên giả định `total=55555.555556`, `tax=4444`, `order_total=60000` vẫn chưa được kiểm chứng.
