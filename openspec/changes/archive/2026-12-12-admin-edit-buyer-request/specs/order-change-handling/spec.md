## MODIFIED Requirements

### Requirement: Admin buyer edit before draft updates the snapshot
Hệ thống SHALL chụp lại snapshot người mua (xem buyer-snapshot-privacy) khi người dùng có quyền sửa đơn hàng (`edit_shop_orders`, gồm Shop Manager và Administrator) sửa người mua (billing hoặc yêu cầu xuất hóa đơn) trước khi có nháp và chưa attempt nào có thể đã tới Mắt Bão; sửa bởi người không có quyền đó (khách hàng, tiến trình không có người dùng), hoặc sau khi attempt có thể đã tới Mắt Bão, SHALL giữ snapshot cũ. Việc giữ snapshot chỉ áp dụng cho đường chưa có nháp; khi nháp đã tồn tại hoặc được nhận lại, thay đổi người mua được xử lý như mọi thay đổi sau nháp (xem "Post-draft order change only warns").
Evidence: src/Invoice/OrderChangeWatcher.php:222-256, tests/integration/PostDraftOrderChangeTest.php:264-282,302-340, tests/e2e/army/order-changes.army.ts:60-76

#### Scenario: Admin edits before send
- **WHEN** admin sửa người mua khi tác vụ chưa gửi
- **THEN** lần gửi dùng người mua mới và không có cảnh báo

#### Scenario: Shop manager edits before send
- **WHEN** Shop Manager sửa số điện thoại billing của đơn khi tác vụ chưa gửi
- **THEN** lần gửi dùng số điện thoại mới và không có cảnh báo

#### Scenario: Non-admin edit
- **WHEN** người dùng không có `edit_shop_orders` (ví dụ khách hàng) làm đổi người mua của đơn trước khi gửi
- **THEN** snapshot giữ nguyên

#### Scenario: Earlier attempt may have reached Mat Bao
- **WHEN** admin sửa người mua sau khi một attempt có thể đã tới Mắt Bão, rồi nháp được nhận lại
- **THEN** nháp được nhận lại với snapshot cũ; công tắc tắt thì có cảnh báo `order_buyer_changed` và snapshot giữ nguyên, công tắc bật thì có đúng một tác vụ cập nhật nháp (tác vụ này chụp lại snapshot từ người mua hiện tại, xem draft-invoice-update) và không có cảnh báo
