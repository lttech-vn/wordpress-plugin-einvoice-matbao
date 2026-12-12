## Why

Thông tin xuất hóa đơn ngoài billing (loại người mua, tên doanh nghiệp, MST, CCCD) chỉ được ghi khi khách tự checkout. Nhân viên không có cách nào tạo yêu cầu cho đơn đặt hộ khách hoặc sửa MST, CCCD bị nhập sai. Ngoài ra, chỉ Administrator sửa người mua mới làm snapshot được chụp lại, trong khi người xử lý đơn thường là Shop Manager. Hệ quả là hóa đơn ra sai người mua hoặc thành vãng lai, kế toán phải sửa tay trên Mắt Bão.

## What Changes

- Thêm khối "Yêu cầu xuất hóa đơn" trong cột Billing của màn hình sửa và tạo đơn (HPOS và lưu trữ cũ). Chế độ xem hiện tóm tắt, chế độ sửa cho tick/bỏ tick yêu cầu, chọn loại, nhập tên doanh nghiệp, MST và CCCD mới.
- Khi đơn được lưu, plugin validate yêu cầu cùng billing mới theo luật checkout. Hợp lệ thì lưu vào `_einvoice_buyer_request` cùng dạng với checkout. Không hợp lệ thì giữ yêu cầu cũ và báo lỗi theo tên trường; các thay đổi khác của đơn vẫn được lưu.
- CCCD không bao giờ hiện đầy đủ. Ô CCCD để trống thì giữ số đã lưu.
- Mỗi thay đổi yêu cầu ghi một ghi chú nội bộ trên đơn, chỉ nêu tên trường và CCCD dạng mask.

**Ai được chụp lại snapshot khi sửa người mua trước nháp**
- From: chỉ Administrator (`manage_options`).
- To: người dùng có quyền sửa đơn hàng của WooCommerce (`edit_shop_orders`), gồm Shop Manager và Administrator.
- Reason: nhân viên trực tiếp xử lý đơn cần sửa được người mua.
- Impact: non-breaking; người dùng không có quyền sửa đơn (khách, tiến trình nền) vẫn giữ snapshot cũ.

## Capabilities

### New Capabilities
- `admin-buyer-request-edit`: nhân viên tạo, sửa, xóa yêu cầu xuất hóa đơn của đơn trên màn hình sửa đơn, kèm validate, bảo vệ CCCD và ghi chú đơn.

### Modified Capabilities
- `order-change-handling`: requirement "Admin buyer edit before draft updates the snapshot" đổi điều kiện người sửa từ Administrator sang người có quyền sửa đơn hàng.

## Impact

- Code: lớp admin mới trong `src/Admin/` (render và lưu), đăng ký trong `src/Plugin.php`; `src/Invoice/OrderChangeWatcher.php` (điều kiện quyền); tái dùng `BuyerRules`, `BuyerRequestStore`, `BillingAddress`, `Encryption`.
- Tests: integration test mới cho màn hình đơn; sửa `tests/integration/PostDraftOrderChangeTest.php` (test shop manager); e2e army cho luồng nhân viên.
- Không đổi DB schema, REST API, settings hay checkout. Không thêm dependency.
