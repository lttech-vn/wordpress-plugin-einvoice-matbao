## 1. Staff permission for buyer recapture

Blocked by: none

- [x] 1.1 Đổi điều kiện quyền trong `OrderChangeWatcher::recapture_buyer` từ `manage_options` sang `edit_shop_orders`, cập nhật docblock
- [x] 1.2 Sửa `tests/integration/PostDraftOrderChangeTest.php`: test Shop Manager sửa billing trước khi gửi làm lần gửi dùng giá trị mới; thêm test người dùng `customer` sửa thì snapshot giữ nguyên

## 2. Buyer request edit logic

Blocked by: none

- [x] 2.1 Tạo `src/Buyer/BuyerRequestEdit.php`: dựng request mới từ dữ liệu form + billing của đơn + request đã lưu (giữ CCCD khi ô trống, không giải mã CCCD đã lưu), trả kết quả `unchanged` / `saved` (kèm request) / `cleared` / `invalid` (kèm khóa lỗi)
- [x] 2.2 So sánh request cũ/mới theo loại, tên doanh nghiệp, MST và việc CCCD đổi; không đổi thì `unchanged`
- [x] 2.3 Tạo nội dung ghi chú đơn từ request cũ/mới: loại trước/sau, tên trường đổi, CCCD chỉ mask; ghi chú bỏ yêu cầu
- [x] 2.4 Integration test `tests/integration/BuyerRequestEditTest.php` cho các nhánh: tạo mới, đổi loại, giữ/thay CCCD, cá nhân không CCCD, thiếu khóa mã hóa, MST sai, email billing thiếu, bỏ tick, không đổi, nội dung ghi chú không chứa MST/CCCD đầy đủ

## 3. Order screen block, save and notice

Blocked by: 1, 2

- [ ] 3.1 Tạo `src/Admin/OrderBuyerRequestBox.php`: render summary (`div.address`) và form (`div.edit_address`) ở `woocommerce_admin_order_data_after_billing_address`, marker + nonce, CCCD chỉ mask, "Cá nhân" vô hiệu khi không có khóa (trừ khi yêu cầu đã lưu là cá nhân: giữ chọn, chỉ vô hiệu ô CCCD mới), không dùng `required`
- [ ] 3.2 Lưu ở `woocommerce_process_shop_order_meta` priority 45: kiểm marker, nonce, `edit_shop_orders`; nạp lại đơn, gọi `BuyerRequestEdit`, lưu/xóa meta + ghi chú nội bộ; chạy trong `HookGuard::run` với giá trị cần mask
- [ ] 3.3 Lỗi: lưu khóa thông điệp vào transient theo user + order; `admin_notices` trên màn hình đơn đó hiển thị một lần rồi xóa
- [ ] 3.4 Đăng ký trong nhánh admin của `src/Plugin.php`
- [ ] 3.5 Integration test `tests/integration/OrderBuyerRequestBoxTest.php`: render (summary, form, mask, CCCD rỗng, đơn mới, không khóa), lưu qua `woocommerce_process_shop_order_meta` với `$_POST` (marker/nonce thiếu hoặc sai, shop manager, không đổi, lỗi + notice một lần), luồng hóa đơn (trước nháp dùng MST mới, hoàn thành và sửa cùng lần lưu, sau nháp cảnh báo khi công tắc tắt)

## 4. Admin order script

Blocked by: 3

- [ ] 4.1 Tạo `assets/src/admin-order-rules.ts` (logic thuần) và `assets/src/admin-order.ts` (listener DOM): ẩn/hiện trường theo tick và loại người mua trong khối; thêm script `build:admin-order` vào `package.json` và vào `build`
- [ ] 4.2 Enqueue `assets/dist/admin-order.js` chỉ trên màn hình đơn (HPOS và post) từ `OrderBuyerRequestBox`
- [ ] 4.3 Unit test bun `assets/src/admin-order-rules.test.ts` cho logic hiển thị thuần

## 5. End-to-end staff flow

Blocked by: 3, 4

- [ ] 5.1 Thêm `tests/e2e/army/order-buyer-request.army.ts`: Shop Manager tạo yêu cầu doanh nghiệp cho đơn chưa hoàn thành, sửa MST, rồi hoàn thành và thấy MST mới trên payload hóa đơn giả lập; nhập MST sai thấy thông báo; CCCD chỉ hiện mask; lưu đơn vãng lai sau khi bấm Sửa billing không bị chặn
- [ ] 5.2 Cập nhật `README.md`/`docs/` phần hướng dẫn nhân viên sửa thông tin xuất hóa đơn
