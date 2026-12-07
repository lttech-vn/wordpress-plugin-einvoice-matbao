# Kiểm chứng: nháp giá đã gồm thuế (change `vnd-tax-inclusive-line-amounts`)

Ngày 2026-12-07. Chỉ tạo nháp: không ký, không phát hành, không POST nào được gửi lại.

## 1. Checkout thật trên stack local (Mắt Bão giả)

- WooCommerce 11.2.1, *Prices entered with tax* = yes, thuế 8% (lớp `vat-8`, ánh xạ nhóm 8%).
- Đơn #24 đặt qua trang Checkout (Blocks) gồm *Dịch vụ gồm thuế 55k* × 3 và *Địa chỉ IP gồm thuế* (60.000) × 1. Khách trả 225.000.
- Admin chuyển đơn sang *Completed* trong wp-admin; tác vụ nền gửi create-invoice tới Mắt Bão giả.

| Dòng | Tổng dòng | `DGia` | `ThTien` | `TSuat` | `TThue` | `TgTien` |
|---|---|---|---|---|---|---|
| 55.000 × 3 | 165.000 | 50925.925926 | 152.778 | 8 | 12.222 | 165.000 |
| 60.000 × 1 | 60.000 | 55555.555556 | 55.556 | 8 | 4.444 | 60.000 |
| **Hóa đơn** | | | **208.334** | | **16.666** | **225.000** |

- `TgTTTBChu` = "Hai trăm hai mươi lăm nghìn đồng".
- Hóa đơn `draft_created`, không có mã cảnh báo; hộp *Hóa đơn Mắt Bão* trên đơn hiện "Đã tạo nháp".
- Tổng thuế 16.666 khớp tổng thuế WooCommerce lưu trên đơn.

## 2. API demo Mắt Bão

- `https://demo-api-hddt.matbao.in:11443`, mẫu `1/C26TAT`, mã tham chiếu `SPVT261207181522`, ghi chú "VND TAX-INCLUSIVE VERIFY - CHI TAO NHAP".
- Đơn #26: một dòng 55.000 × 3 gồm thuế 8% (tổng 165.000) đặt qua checkout. Payload do chính `DraftPayloadBuilder::build()` trong WordPress dựng, gửi bằng `tests/e2e/demo-api/matbao_demo.py` từ máy host.
- Lý do không gửi từ plugin: container Docker (Kiri) không ra được Internet (timeout tới mọi host), nên lần gửi từ plugin dừng ở `matbao_transport`.

| Trường | Plugin gửi | Mắt Bão lưu (`invoice-detail`) |
|---|---|---|
| `DGia` | 50925.925926 | 50925.92593 |
| `SLuong` | 3 | 3 |
| `ThTien` | 152778 | 152778 |
| `TSuat` | 8 | 8 |
| `TThue` | 12222 | 12222 |
| `TgThTien` / `TgTThue` / `TgTTTBSo` | 152778 / 12222 / 165000 | 152778 / 12222 / 165000 |

## Kết luận

- Mắt Bão nhận nháp giá gồm thuế, giữ nguyên `ThTien`, `TThue` và tổng plugin gửi, không tính lại từ `DGia × SLuong`.
- `DGia` lưu tối đa 5 chữ số thập phân (50925.92593), khớp `demo-dgia-precision.md`.

## Chưa kiểm chứng

- Gửi trực tiếp từ plugin tới demo (bị chặn bởi mạng container trên máy kiểm thử).
- PDF hiển thị, ký và phát hành.
