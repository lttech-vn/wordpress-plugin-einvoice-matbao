# Ghi đè nháp bằng create-invoice với `KTraMTChieuTrung=2`

Ngày chạy: 2026-12-10, trên API demo của Mắt Bão. Chỉ tạo và ghi đè một nháp có `MTChieu` thử nghiệm; không ký, không phát hành, không xóa. Kết quả đã bỏ token, base64, `maSoHDon`, `maTraCuu`.

## Câu hỏi

Khi đơn đổi sau lúc có nháp, có thể gửi lại `create-invoice` với dữ liệu mới để cập nhật nháp không, và `KTraMTChieuTrung` có phải đổi giá trị theo số lần cập nhật không.

## Kết quả

| Gửi | Cờ | Kết quả |
|---|---|---|
| Tạo lần đầu | `KTraMTChieuTrung=1` | 200, nháp mới (`maTThaiHDon` 1) |
| Gửi lại cùng `MTChieu`, có `MaTraCuu` | `KTraMTChieuTrung=2` | 200 nhưng phần tử trả 304 "Trùng mã tra cứu", không ghi đè |
| Như trên, thêm `KTraMaTraCuuTrung=2` | cả hai `=2` | vẫn 304 |
| Gửi lại cùng `MTChieu`, **bỏ `MaTraCuu`** | `KTraMTChieuTrung=2` | 200 thành công, ghi đè |
| 5 lần gửi liên tiếp tiếp theo, đổi người mua, số dòng, số tiền, MST | `KTraMTChieuTrung=2` | cả 5 lần 200 thành công |

Đối chiếu bằng PDF của nháp (`download-invoice`) sau mỗi lần ghi đè:

- Tên người mua đổi theo lần gửi cuối.
- Mã số thuế người mua đổi theo: có giá trị khi gửi `NMua_MST`, trống khi gửi rỗng.
- Dòng hàng bị **thay thế hoàn toàn**, không cộng dồn: từ 1 dòng sang 2 dòng rồi về 1 dòng, tổng tiền và bảng thuế suất tính lại đúng theo payload cuối.
- `maSoHDon` giữ nguyên qua mọi lần ghi đè; nháp vẫn ở trạng thái Nháp.

## Kết luận

- Cập nhật nháp bằng cách gửi lại `create-invoice` với **`KTraMTChieuTrung=2`** và **không gửi `MaTraCuu`**. Plugin hiện không gửi `MaTraCuu`.
- `KTraMTChieuTrung` là cờ chế độ, không phải bộ đếm: sáu lần ghi đè liên tiếp đều dùng `=2`. Giá trị `1` (mặc định hiện tại) cho kết quả trùng, giá trị `2` cho ghi đè.
- Phản hồi của lần ghi đè giống hệt phản hồi tạo mới (200, có `maSoHDon` cũ), nên plugin phải tự biết mình đang cập nhật và tự ghi nhận sự kiện đó.
- Ghi đè thay toàn bộ nội dung nháp, nên mọi chỉnh sửa tay của kế toán trên nháp đó sẽ mất.

## Chưa kiểm chứng

- Hành vi khi hóa đơn đã ký hoặc phát hành (tài liệu ghi là không import; demo không cho ký thử trong phạm vi này).
- Địa chỉ người mua có được ghi đè không (PDF chưa được trích địa chỉ trong lần chạy này).
- Có giới hạn số lần ghi đè hay không (đã thử sáu lần).
