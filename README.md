# Hóa đơn điện tử Mắt Bão cho WooCommerce

Plugin WordPress tự tạo **hóa đơn GTGT nháp** trên hệ thống hóa đơn điện tử Mắt Bão khi đơn WooCommerce chuyển sang **Hoàn thành**. Kế toán chỉ cần kiểm tra, ký và phát hành trên Mắt Bão.

Plugin dành riêng cho cửa hàng tại Việt Nam: tiền VND, thuế suất GTGT Việt Nam, giao diện tiếng Việt.

## Tính năng

- **Tạo nháp tự động** khi đơn hoàn thành, từ số tiền và thuế đã lưu trên đơn, theo bảng ánh xạ thuế (10%, 8%, 5%, 0%, KCT, KKKNT, Khác).
- **Không tạo trùng:** mỗi đơn một hóa đơn gốc, mã tham chiếu cố định, tra cứu Mắt Bão trước mỗi lần gửi lại.
- **Tự thử lại** khi Mắt Bão lỗi tạm thời (1 phút, 5 phút, 15 phút, 1 giờ, 6 giờ).
- **Cập nhật nháp khi đơn đổi:** mặc định chỉ cảnh báo. Bật công tắc (mặc định tắt) hoặc bấm "Cập nhật nháp" để ghi đè nháp bằng dữ liệu hiện tại của đơn. Chỉ áp dụng khi Mắt Bão còn là nháp, chỉnh sửa tay trên nháp sẽ mất; đơn hoàn tiền và hóa đơn đã phát hành chỉ cảnh báo.
- **Yêu cầu xuất hóa đơn ở checkout** cho cá nhân (CCCD) hoặc doanh nghiệp (MST), hỗ trợ Classic và Checkout Blocks. Khách không yêu cầu được xuất cho người mua vãng lai.
- **Quản lý hóa đơn trong wp-admin:** tổng quan, danh sách, bộ lọc, lịch sử gửi, kiểm tra trạng thái, gửi lại; liên kết hai chiều giữa đơn và hóa đơn.
- **Đồng bộ trạng thái Mắt Bão:** mỗi giờ theo dõi nháp trong 30 ngày gần nhất, cảnh báo khi hóa đơn lỗi ký, không đủ điều kiện cấp mã hoặc nháp bị xóa trên Mắt Bão.
- **Cảnh báo** qua thông báo wp-admin và Lark.
- **Giám sát lỗi (tùy chọn, mặc định tắt):** gửi lỗi, hiệu năng, log và cron monitor tới máy chủ Sentry của bạn, với dữ liệu người mua được che trước khi gửi.
- **Bảo vệ dữ liệu:** credential và CCCD mã hóa, CCCD luôn được che, hỗ trợ xuất/xóa dữ liệu cá nhân của WordPress.

Plugin **không** ký, phát hành, sửa hay hủy hóa đơn trên Mắt Bão.

## Yêu cầu

PHP 8.2+, WordPress 6.6+, WooCommerce 9.8+, tiền tệ cửa hàng là VND, WP-Cron hoạt động, tài khoản API hóa đơn điện tử Mắt Bão.

## Cài đặt nhanh

1. Tải `einvoice-matbao-X.Y.Z.zip` ở trang [Releases](https://github.com/lttech-vn/wordpress-plugin-einvoice-matbao/releases).
2. wp-admin → **Plugin → Cài mới → Tải plugin lên**, chọn file zip rồi kích hoạt (WooCommerce phải đang hoạt động).
3. Thêm khóa mã hóa vào `wp-config.php`:

   ```php
   define( 'EINVOICE_MATBAO_ENCRYPTION_KEY', '<chuỗi ngẫu nhiên, tối thiểu 32 ký tự>' );
   ```

4. Mở menu **Hóa đơn Mắt Bão** (mục chính của wp-admin): nhập kết nối Mắt Bão, kiểm tra kết nối, chọn mẫu hóa đơn mặc định.
5. Cấu hình thuế WooCommerce để mỗi dòng đơn có đúng một thuế suất, và điền bảng **Ánh xạ thuế Mắt Bão** ở tab Xuất hóa đơn: **[Thiết lập thuế GTGT](docs/thiet-lap-thue.md)**.
6. Chạy thử với môi trường **Demo**, rồi chuyển sang **Production**.

Chi tiết từng bước, quy trình hằng ngày và xử lý lỗi: **[Hướng dẫn sử dụng](docs/huong-dan-su-dung.md)**.

## Nhân viên sửa thông tin xuất hóa đơn

Tài khoản được sửa đơn (Quản trị viên, Shop Manager) tạo, sửa hoặc bỏ yêu cầu xuất hóa đơn ngay trên màn hình đơn:

1. Ở cột **Billing**, bấm biểu tượng bút chì (Sửa).
2. Dưới địa chỉ billing: tick **Yêu cầu xuất hóa đơn**, chọn **Cá nhân** hoặc **Doanh nghiệp**, nhập **Tên doanh nghiệp**, **Mã số thuế** hoặc **Số CCCD**. Bỏ tick để bỏ yêu cầu.
3. Bấm **Cập nhật** (Update) của đơn. Đơn có ghi chú nội bộ nêu ai đã đổi gì.

- CCCD đã lưu chỉ hiện dạng che (`********1234`); để trống ô **Số CCCD** là giữ nguyên.
- Dữ liệu sai không được lưu: sau khi lưu, đầu trang hiện thông báo "Chưa lưu thông tin xuất hóa đơn:" kèm lỗi, yêu cầu cũ giữ nguyên.
- Sửa trước khi đơn hoàn thành thì hóa đơn nháp dùng thông tin mới; sửa sau khi đã có nháp thì xử lý như mọi thay đổi người mua (cảnh báo, hoặc ghi đè nháp nếu bật công tắc).

## Tài liệu

| Tài liệu | Dành cho |
|---|---|
| [Hướng dẫn sử dụng](docs/huong-dan-su-dung.md) | Chủ cửa hàng, quản trị viên, kế toán |
| [Thiết lập thuế GTGT](docs/thiet-lap-thue.md) | Quản trị viên, kế toán: lớp thuế, bảng ánh xạ thuế, thuế suất cho từng loại sản phẩm |
| [Tài liệu phát triển](docs/phat-trien.md) | Developer: môi trường dev, kiến trúc, kiểm thử, CI, phát hành |
| [Browser E2E](tests/e2e/README.md) | Developer: bộ test trình duyệt và kiểm tra API demo |
| [Thuật ngữ](GLOSSARY.md), [Khảo sát](docs/discovery.md), [ADR](docs/adr/) | Bối cảnh nghiệp vụ và quyết định thiết kế |
| [Kết quả API demo](docs/research/e2e-demo-results.md) | Hành vi đã kiểm chứng trên API demo Mắt Bão |

## Giấy phép

[GPL-2.0-or-later](LICENSE). Phát triển bởi LTTech.
