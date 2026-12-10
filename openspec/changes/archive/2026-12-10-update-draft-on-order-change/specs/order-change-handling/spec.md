## MODIFIED Requirements

### Requirement: Post-draft order change only warns
Hệ thống SHALL xử lý đơn đã có hóa đơn nháp bị đổi dòng hàng, tổng tiền, thuế, phí, giảm giá, người mua hoặc bị hoàn tiền theo công tắc "Tự động cập nhật nháp" (xem admin-settings), ở mọi nơi phát hiện thay đổi sau nháp (lúc đơn được lưu và ngay sau khi nháp được tạo hoặc nhận lại): khi công tắc tắt, hoặc thay đổi gồm hoàn tiền, hệ thống SHALL chỉ cảnh báo (ghi mã cảnh báo loại `order`, giữ status `draft_created`) và MUST NOT cập nhật, hủy hay tạo lại nháp; khi công tắc bật và thay đổi không gồm hoàn tiền, hệ thống SHALL xếp đúng một tác vụ nền cập nhật nháp (xem draft-invoice-update) thay vì cảnh báo, và MUST NOT gọi Mắt Bão trong request lưu đơn.
Evidence: src/Invoice/OrderChangeWatcher.php:120-121,153-178, tests/integration/PostDraftOrderChangeTest.php:106-129, tests/e2e/army/order-changes.army.ts:16-31, docs/phat-trien.md:156-158

#### Scenario: Amounts edited after draft
- **WHEN** công tắc tắt và admin đổi tổng tiền đơn sau khi hóa đơn đã `draft_created`
- **THEN** hóa đơn có `error_code` = `order_amounts_changed`, status vẫn `draft_created`, mã hóa đơn Mắt Bão không đổi và không có request cập nhật, hủy hay tạo nào

#### Scenario: Auto update switched on
- **WHEN** công tắc bật và admin đổi tổng tiền hoặc người mua của đơn sau khi hóa đơn đã `draft_created`
- **THEN** có đúng một tác vụ nền cập nhật nháp được xếp, không có cảnh báo `order_*_changed`, và không có request tới Mắt Bão trong request lưu đơn

#### Scenario: Several saves with auto update
- **WHEN** công tắc bật và đơn được lưu nhiều lần trước khi tác vụ chạy
- **THEN** chỉ có một tác vụ cập nhật được xếp và tác vụ dựng payload từ dữ liệu đơn lúc chạy

#### Scenario: Refund with auto update on
- **WHEN** công tắc bật và đơn có nháp bị hoàn tiền
- **THEN** có cảnh báo `order_refunded_after_draft`, không có tác vụ cập nhật và không có request tới Mắt Bão

#### Scenario: Insignificant save with auto update on
- **WHEN** công tắc bật và đơn được lưu mà số tiền, người mua và số tiền hoàn không đổi (đổi thứ tự dòng hoặc thêm khoảng trắng trong tên)
- **THEN** không có tác vụ cập nhật nào được xếp

#### Scenario: Failed auto update is not retried by saving again
- **WHEN** công tắc bật, một lần tự cập nhật đã kết thúc thất bại hoặc bị từ chối vì hóa đơn không còn là nháp, rồi đơn được lưu lại mà không đổi thêm gì
- **THEN** không có tác vụ cập nhật mới và không có alert mới; một thay đổi mới của đơn thì xếp tác vụ mới

#### Scenario: Warning note when switch is off
- **WHEN** công tắc tắt và cảnh báo thay đổi sau nháp được ghi
- **THEN** ghi chú đơn nói hệ thống "không tự cập nhật hay hủy hóa đơn"

#### Scenario: Queue fails with auto update on
- **WHEN** công tắc bật và Action Scheduler không xếp được tác vụ
- **THEN** hệ thống ghi cảnh báo thay đổi tương ứng như khi công tắc tắt để không mất thông tin

### Requirement: Warning code priority
Khi một thay đổi sau nháp được cảnh báo (công tắc tắt, hoặc thay đổi gồm hoàn tiền), hệ thống SHALL chọn đúng một mã cảnh báo cho mỗi thay đổi theo thứ tự ưu tiên: hoàn tiền (`order_refunded_after_draft`), rồi số tiền (`order_amounts_changed`), rồi người mua (`order_buyer_changed`).
Evidence: src/Invoice/OrderChangeWatcher.php:154-163, tests/integration/PostDraftOrderChangeTest.php:160-201

#### Scenario: Refund after draft
- **WHEN** đơn có nháp bị hoàn tiền một phần hoặc toàn bộ
- **THEN** có đúng một cảnh báo `order_refunded_after_draft` và status vẫn `draft_created`

#### Scenario: Buyer edit after draft
- **WHEN** công tắc tắt và billing của đơn bị sửa sau khi có nháp
- **THEN** có cảnh báo `order_buyer_changed` và snapshot người mua không đổi

### Requirement: Warning notifies once per change without personal data
Mỗi khi cảnh báo thay đổi sau nháp được ghi (công tắc tắt, hoặc thay đổi gồm hoàn tiền), hệ thống SHALL thêm một ghi chú đơn không chứa dữ liệu cá nhân và phát hook `einvoice_matbao_invoice_needs_attention` đúng một lần cho mỗi thay đổi; lưu lại cùng thay đổi MUST NOT cảnh báo lại, còn thay đổi mới SHALL cảnh báo lại.
Evidence: src/Invoice/OrderChangeWatcher.php:169-177,226-231, tests/integration/PostDraftOrderChangeTest.php:106-157, tests/e2e/army/order-changes.army.ts:33-45

#### Scenario: Same change saved twice
- **WHEN** đơn được lưu lại nhiều lần mà không đổi thêm gì
- **THEN** hook chỉ phát một lần

#### Scenario: Second change
- **WHEN** công tắc tắt và đơn thay đổi lần nữa sau cảnh báo đầu
- **THEN** hook phát lần nữa với mã tương ứng

#### Scenario: Note without buyer data
- **WHEN** cảnh báo được ghi
- **THEN** ghi chú đơn nói hệ thống "không tự cập nhật hay hủy hóa đơn" và không chứa email hay tên người mua

### Requirement: Changes during creation are warned after the draft exists
Hệ thống SHALL so sánh đơn với trạng thái đã nhớ ngay sau khi nháp được tạo hoặc nhận lại, và xử lý thay đổi (nếu có, kể cả đơn đã đổi trong lúc gọi tạo hoặc kể từ attempt trước) như mọi thay đổi sau nháp: cảnh báo khi công tắc tắt hoặc thay đổi gồm hoàn tiền, xếp tác vụ cập nhật nháp khi công tắc bật.
Evidence: src/Invoice/OrderChangeWatcher.php:134-143, src/Invoice/DraftInvoiceWorkflow.php:664-678, tests/integration/PostDraftOrderChangeTest.php:223-262,391-430

#### Scenario: Refund while create in flight
- **WHEN** đơn bị hoàn tiền trong lúc request tạo nháp đang chạy
- **THEN** sau khi nháp có, cảnh báo `order_refunded_after_draft` được phát

#### Scenario: Customer edits buyer before draft
- **WHEN** công tắc tắt và khách sửa người mua trước khi nháp được tạo và nháp mang người mua cũ
- **THEN** nháp được tạo với người mua cũ và cảnh báo `order_buyer_changed` một lần

#### Scenario: Customer edits buyer before draft with auto update on
- **WHEN** công tắc bật và khách sửa người mua trước khi nháp được tạo và nháp mang người mua cũ
- **THEN** nháp được tạo với người mua cũ, không có cảnh báo `order_buyer_changed` và có đúng một tác vụ cập nhật nháp được xếp

### Requirement: Admin buyer edit before draft updates the snapshot
Hệ thống SHALL chụp lại snapshot người mua (xem buyer-snapshot-privacy) khi Administrator sửa người mua trước khi có nháp và chưa attempt nào có thể đã tới Mắt Bão; sửa bởi người khác, hoặc sau khi attempt có thể đã tới Mắt Bão, SHALL giữ snapshot cũ. Việc giữ snapshot chỉ áp dụng cho đường chưa có nháp; khi nháp đã tồn tại hoặc được nhận lại, thay đổi người mua được xử lý như mọi thay đổi sau nháp (xem "Post-draft order change only warns").
Evidence: src/Invoice/OrderChangeWatcher.php:190-207, tests/integration/PostDraftOrderChangeTest.php:264-282,302-340, tests/e2e/army/order-changes.army.ts:60-76

#### Scenario: Admin edits before send
- **WHEN** admin sửa người mua khi tác vụ chưa gửi
- **THEN** lần gửi dùng người mua mới và không có cảnh báo

#### Scenario: Non-admin edit
- **WHEN** người không phải Administrator sửa người mua trước khi gửi
- **THEN** snapshot giữ nguyên

#### Scenario: Earlier attempt may have reached Mat Bao
- **WHEN** admin sửa người mua sau khi một attempt có thể đã tới Mắt Bão, rồi nháp được nhận lại
- **THEN** nháp được nhận lại với snapshot cũ; công tắc tắt thì có cảnh báo `order_buyer_changed` và snapshot giữ nguyên, công tắc bật thì có đúng một tác vụ cập nhật nháp (tác vụ này chụp lại snapshot từ người mua hiện tại, xem draft-invoice-update) và không có cảnh báo
