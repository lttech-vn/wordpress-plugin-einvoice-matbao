## Context

- Màn hình sửa đơn của WooCommerce (HPOS `Internal/Admin/Orders/Edit.php` và màn hình post cũ `WC_Admin_Meta_Boxes`) đều chạy `woocommerce_process_shop_order_meta` sau khi đã kiểm tra nonce và quyền. `WC_Meta_Box_Order_Data::save` lưu billing ở priority 40 và gọi `$order->save()`; trạng thái `completed` cũng được đặt ở bước này.
- Cột Billing có hook `woocommerce_admin_order_data_after_billing_address` (nằm trong `.order_data_column`). Script `meta-boxes-order.js` của core, khi bấm "Sửa", ẩn mọi `div.address` và hiện mọi `div.edit_address` trong cùng cột.
- Luồng hiện có đã xử lý thay đổi người mua: `OrderState` có meta `_einvoice_buyer_request` trong digest `buyer`; `OrderChangeWatcher` gom thay đổi và xử lý ở `shutdown`, chụp lại snapshot trước nháp (hiện yêu cầu `manage_options`), hoặc cảnh báo/xếp cập nhật sau nháp.
- `BuyerRequestStore::from_input` mã hóa CCCD bằng `Encryption` (mã hóa không tất định: cùng CCCD cho ra bản mã khác nhau).

## Goals / Non-Goals

**Goals:**
- Tái dùng `BuyerRules`, `BuyerRequestStore`, `BillingAddress`, `Encryption`; không có nhánh dữ liệu riêng cho admin.
- Lưu yêu cầu chỉ khi hợp lệ với billing đã lưu; không bao giờ làm hỏng phần lưu đơn của core.
- Không tạo "thay đổi người mua" giả khi nhân viên lưu đơn mà không sửa yêu cầu.

**Non-Goals:**
- Không đổi checkout, REST, settings, DB schema.
- Không giữ lại giá trị đã nhập sai sau khi lưu thất bại (xem Risks).

## Decisions

1. **Một lớp admin mới `Admin\OrderBuyerRequestBox`** (render, lưu, thông báo), đăng ký trong nhánh `is_admin()` của `Plugin::register()`. Phần thuần logic (so sánh request cũ/mới, dựng request từ form, tạo nội dung ghi chú) tách thành `Buyer\BuyerRequestEdit` để test không cần HTTP. Lý do: tách trách nhiệm view/IO khỏi quy tắc nghiệp vụ; lớp admin chỉ đọc `$_POST`, gọi edit, hiển thị.

2. **Lưu ở `woocommerce_process_shop_order_meta` priority 45**, sau `WC_Meta_Box_Order_Data::save` (40), đọc đơn bằng `wc_get_order()` mới để có billing vừa lưu. So với priority < 40 (đọc billing từ `$_POST`): priority 45 dùng đúng billing đã lưu (kể cả khi core chuẩn hóa hoặc nạp billing từ khách hàng) nên validate khớp với cái sẽ vào snapshot. Hệ quả: nếu cùng lần lưu đơn chuyển sang `completed`, snapshot ban đầu được chụp với request cũ; `OrderChangeWatcher` ở `shutdown` thấy digest buyer đổi và chụp lại (đường "Admin buyer edit before draft" đã có).

3. **Marker form**: khối render một hidden input `einv_admin_request_form=1` và nonce riêng (`einv_admin_buyer_request`). Handler bỏ qua khi thiếu marker hoặc nonce sai, để các đường lưu khác (bulk edit, REST, plugin khác gọi hook) không bao giờ xóa yêu cầu vì checkbox vắng mặt.

4. **So sánh trước, validate sau**: trước mọi validate, so form với request đã lưu theo tick, `type`, `trim(business_name)`, `trim(tax_code)`; ô CCCD có giá trị luôn tính là đổi (không giải mã để so). Không khác → `unchanged`: không validate, không ghi meta, không ghi chú (kể cả khi thiếu khóa hoặc billing mới không còn hợp lệ; trường hợp đó do bước kiểm tra lại trước khi chụp snapshot xử lý). Ô CCCD trống khi lưu → giữ nguyên `id_encrypted`/`id_mask` cũ (không mã hóa lại). Lý do: mã hóa không tất định, ghi lại sẽ đổi digest và sinh cảnh báo `order_buyer_changed` giả.

5. **Validate**: dựng `BuyerInput` từ form + billing của đơn đã lưu. Admin không bao giờ giải mã CCCD đã lưu: cá nhân + ô trống với request cá nhân đã lưu là `unchanged` (mục 4); chuyển sang cá nhân mà ô trống là lỗi `id_number`; có CCCD mới thì validate số đó (thiếu khóa → `id_encryption`). CCCD lưu hỏng do bước gửi bắt (`buyer_id_unreadable`, xem buyer-snapshot-privacy). Lỗi được truyền dưới dạng khóa thông điệp của `BuyerRules::messages()` (không phải khóa trường) để thông báo thiếu khóa ra đúng câu. Trước khi so sánh, form được chuẩn hóa theo loại: trình duyệt gửi cả ô bị ẩn, nên doanh nghiệp bỏ qua ô CCCD, cá nhân bỏ qua tên doanh nghiệp/MST. Bỏ tick → `clear()` không cần validate.

6. **Lỗi hiển thị sau redirect**: lưu danh sách *khóa thông điệp* lỗi (không lưu giá trị) vào transient theo user + order (`einv_buyer_request_errors_{user}_{order}`, TTL 5 phút), đọc và xóa ở `admin_notices` trên màn hình đơn đó; thông điệp lấy từ `BuyerRules::messages()` với tiền tố "Chưa lưu thông tin xuất hóa đơn:". Lý do: core redirect sau khi lưu nên không có cách hiển thị đồng bộ; chỉ lưu khóa thông điệp để không đưa dữ liệu cá nhân vào options.

7. **Quyền**: dùng capability `edit_shop_orders` cho cả khối và điều kiện chụp lại snapshot trong `OrderChangeWatcher::recapture_buyer` (thay `manage_options`). Core đã kiểm quyền sửa đơn cụ thể trước khi chạy hook; kiểm thêm `edit_shop_orders` để rõ ràng và để watcher có một điều kiện thống nhất.

8. **CCCD trong HTML**: ô CCCD luôn `value=""`, `autocomplete="off"`; chỉ in `id_mask`. Ghi chú đơn dùng mask mới (`BuyerRules::mask_id_number`). Toàn bộ handler chạy trong `HookGuard::run` với danh sách giá trị cần mask (giá trị post + `OrderRedaction::values_for_order`), giống `ClassicCheckout`.

9. **Hiển thị**: summary trong `div.address`, form trong `div.edit_address` để core tự bật/tắt khi bấm "Sửa". Ẩn/hiện trường theo loại bằng script nhỏ `assets/src/admin-order.ts` (build IIFE như `checkout.ts`), chỉ enqueue trên màn hình đơn. Không có JS thì mọi trường vẫn hiện và server vẫn là nơi quyết định. `div.edit_address` chỉ bị ẩn bằng CSS nên form của khối được gửi ở mọi lần lưu đơn: khối không dùng `required`/`pattern` (sẽ chặn submit), và khi thiếu khóa mà request đã lưu là cá nhân thì radio Cá nhân vẫn bật và `checked` (chỉ ô CCCD mới bị `disabled`) để lần lưu không đổi gửi đúng loại.

10. **Ghi chú đơn**: ghi chú nội bộ (`add_order_note( $text, false, true )` để ghi tên người sửa) dạng "Đã cập nhật thông tin xuất hóa đơn (Doanh nghiệp → Cá nhân): đổi CCCD (********1234)." hoặc "Đã bỏ yêu cầu xuất hóa đơn." Chỉ nêu tên trường, không nêu MST/tên doanh nghiệp.

## Risks / Trade-offs

- [Lưu thất bại làm mất giá trị vừa nhập] → Chấp nhận: không lưu dữ liệu cá nhân tạm vào DB; thông báo nêu rõ trường cần nhập lại.
- [Snapshot chụp với request cũ khi cùng lần lưu chuyển `completed`] → Watcher chụp lại ở `shutdown` (priority 5, trước khi Action Scheduler gửi async request); có test tích hợp cho đường này.
- [Hóa đơn đang lỗi `buyer_invalid` sau khi sửa hợp lệ] → watcher chụp lại snapshot nhưng không tự gửi lại; admin bấm gửi lại như hiện nay (hành vi đã có trong spec).
- [Hai `div.edit_address` trong cột billing] → kiểm tra bằng e2e rằng nút Sửa của core vẫn hiện cả hai và nút "Nạp billing" không bị ảnh hưởng.
- [Mở quyền chụp lại snapshot cho Shop Manager] → Đây là quyết định nghiệp vụ đã chốt; vẫn giữ điều kiện chưa có nháp và chưa attempt nào có thể đã tới Mắt Bão.

## Migration Plan

Không cần migration: dùng lại meta `_einvoice_buyer_request` cùng dạng. Rollback bằng cách gỡ phiên bản; yêu cầu đã lưu từ admin vẫn đọc được bởi bản cũ.

## Open Questions

Không còn.
