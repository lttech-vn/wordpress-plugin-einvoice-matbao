## ADDED Requirements

### Requirement: Resolution hints for draft update codes
Hệ thống SHALL định nghĩa hướng dẫn xử lý không rỗng, không chứa dữ liệu, cho `order_changed_after_issue` (không tự cập nhật; xử lý tay trên Mắt Bão) và `draft_update_failed` (bấm "Kiểm tra trạng thái" rồi "Cập nhật nháp", hoặc sửa tay), dùng chung ở mọi nơi hiển thị lỗi như các mã khác. Hai mã SHALL có alert và giữ status `draft_created`.

#### Scenario: Hints exist
- **WHEN** liệt kê mọi mã lỗi hóa đơn
- **THEN** `order_changed_after_issue` và `draft_update_failed` có hướng dẫn không rỗng

#### Scenario: Issued hint
- **WHEN** hóa đơn mang `order_changed_after_issue`
- **THEN** hướng dẫn nói rõ hệ thống không tự cập nhật và cần xử lý tay trên Mắt Bão

#### Scenario: Alert once
- **WHEN** hóa đơn lần đầu mang `draft_update_failed`
- **THEN** có đúng một alert cho lần đó và status vẫn `draft_created`

#### Scenario: Alert again after another failed update
- **WHEN** admin bấm "Cập nhật nháp" và lần đó lại thất bại
- **THEN** có thêm đúng một alert cho lần thất bại mới
