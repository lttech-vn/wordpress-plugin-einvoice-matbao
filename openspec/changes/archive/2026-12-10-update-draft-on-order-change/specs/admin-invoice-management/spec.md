## ADDED Requirements

### Requirement: Manual draft update from invoice detail
Hệ thống SHALL hiển thị nút "Cập nhật nháp" trong chi tiết hóa đơn `draft_created` mà Mắt Bão chưa ghi nhận trạng thái khác Nháp, và SHALL chạy việc cập nhật (xem draft-invoice-update) cho Administrator sau khi xác nhận, bất kể công tắc tự động bật hay tắt. Hộp xác nhận SHALL nói rõ việc ghi đè toàn bộ nháp và làm mất mọi chỉnh sửa tay trên nháp đó.

#### Scenario: Button on a draft
- **WHEN** admin mở chi tiết hóa đơn `draft_created` có trạng thái Mắt Bão Nháp hoặc chưa biết
- **THEN** có nút "Cập nhật nháp" và hộp xác nhận nêu ghi đè và mất chỉnh sửa tay

#### Scenario: Button hidden once issued
- **WHEN** hóa đơn `draft_created` đã ghi nhận trạng thái Mắt Bão "Đã cấp mã/tiếp nhận"
- **THEN** không có nút "Cập nhật nháp"

#### Scenario: Button hidden for other Mat Bao statuses
- **WHEN** hóa đơn `draft_created` đã ghi nhận trạng thái Mắt Bão khác Nháp (ví dụ "Chưa gửi CQT" hoặc "Đã xóa trên Mắt Bão")
- **THEN** không có nút "Cập nhật nháp"

#### Scenario: Button hidden for refunded order
- **WHEN** đơn của hóa đơn `draft_created` đã hoàn tiền
- **THEN** không có nút "Cập nhật nháp" và route cập nhật từ chối yêu cầu

#### Scenario: Confirmed update
- **WHEN** admin xác nhận cập nhật và Mắt Bão chấp nhận
- **THEN** giao diện báo đã cập nhật đè nháp bằng thông tin hiện tại của đơn và lịch sử gửi có thêm dòng "Đã cập nhật nháp"

### Requirement: Manual draft update refusals
Hệ thống SHALL từ chối yêu cầu cập nhật nháp với 409 khi hóa đơn không phải `draft_created`, từ chối khi thiếu `confirm=1` hoặc người gọi không phải Administrator, và SHALL hiển thị lỗi rõ ràng khi hóa đơn không còn là nháp.

#### Scenario: Missing confirmation
- **WHEN** yêu cầu cập nhật không kèm `confirm=1`
- **THEN** yêu cầu bị từ chối và không có request nào tới Mắt Bão

#### Scenario: Not allowed for other statuses
- **WHEN** yêu cầu cập nhật cho hóa đơn `failed`, `pending` hoặc `stopped`
- **THEN** phản hồi 409 và không có request nào tới Mắt Bão

#### Scenario: Invoice already issued
- **WHEN** admin cập nhật và Mắt Bão cho biết hóa đơn không còn là nháp
- **THEN** giao diện hiện lỗi nêu cần xử lý tay trên Mắt Bão, hóa đơn có `error_code` = `order_changed_after_issue` và không có request create-invoice

#### Scenario: Not for non administrators
- **WHEN** người không phải Administrator gọi route cập nhật
- **THEN** yêu cầu bị từ chối và không có request nào tới Mắt Bão

### Requirement: Update outcomes in attempt history
Hệ thống SHALL hiển thị trong lịch sử gửi các kết quả `updated` ("Đã cập nhật nháp") và `update_failed` ("Cập nhật nháp thất bại").

#### Scenario: Updated outcome label
- **WHEN** hóa đơn có một lần gửi với kết quả `updated`
- **THEN** lịch sử hiện "Đã cập nhật nháp"

#### Scenario: Failed update outcome label
- **WHEN** hóa đơn có một lần gửi với kết quả `update_failed`
- **THEN** lịch sử hiện "Cập nhật nháp thất bại"
