# Spike: độ chính xác `DGia` trên API demo Mắt Bão

Ngày 2026-12-07, `https://demo-api-hddt.matbao.in:11443`, mẫu `1/C26TAT`. Chỉ tạo nháp: không ký, không phát hành, không POST nào được gửi lại. Mã tham chiếu `SPDI261207161003*`, ghi chú "SPIKE DGIA - CHI TAO NHAP".

## Câu hỏi

Có gửi `DGia` không làm tròn 2 chữ số thập phân được không, và Mắt Bão lưu bao nhiêu chữ số?

## Case

Cùng một dòng: giá đã gồm thuế 55.000, `SLuong` 3, `TSuat` 8. Net thô = 55000 / 1,08 = 50925,925926; `TThue` = round(4074,07) = 4074; `ThTien` = 55000 − 4074 = 50926. Chỉ `DGia` khác nhau. Đọc lại dòng qua `POST /api/invoice/invoice-detail`.

| Case | `DGia` gửi | `dGia` Mắt Bão lưu | `thTien` | `tThue` | `tgTTTBSo` |
|---|---|---|---|---|---|
| INT | 16975 | 16975 | 50926 | 4074 | 55000 |
| P2 | 16975.31 | 16975.31 | 50926 | 4074 | 55000 |
| P6 | 16975.308642 | 16975.30864 | 50926 | 4074 | 55000 |
| RAW | 16975.30864197531 | 16975.30864 | 50926 | 4074 | 55000 |

## Kết luận

- API nhận `DGia` với bất kỳ số chữ số thập phân nào, nhưng chỉ **lưu tối đa 5 chữ số thập phân**.
- Mắt Bão nhận dòng có `DGia × SLuong ≠ ThTien` và giữ nguyên `ThTien`, `TThue`, tổng mà plugin gửi, không tính lại (khớp với c3 trong `e2e-demo-results.md`).
- Plugin giữ `round(…, 6)` cho `DGia`: trên Mắt Bão kết quả giống hệt khi gửi số không làm tròn.
- Lần gửi đầu trả HTTP 400 vì payload thử thiếu `NMua_Ten`; không liên quan đến `DGia`.

## Chưa kiểm tra

- Mắt Bão cắt hay làm tròn ở chữ số thứ 5 (hai giá trị thử cho cùng kết quả).
- Số chữ số đơn giá hiển thị trên PDF.
- Hành vi sau khi ký, phát hành.
