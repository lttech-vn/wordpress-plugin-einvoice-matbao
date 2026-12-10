## ADDED Requirements

### Requirement: Auto update draft switch
Hệ thống SHALL cho Administrator bật hoặc tắt "Tự động cập nhật nháp khi đơn đổi" trong cài đặt hóa đơn, mặc định tắt, kèm cảnh báo rằng bật công tắc làm nháp bị ghi đè và mất mọi chỉnh sửa tay trên Mắt Bão; giá trị lưu SHALL được dùng bởi OrderChangeWatcher (xem order-change-handling), và nút "Cập nhật nháp" thủ công SHALL không phụ thuộc công tắc.

#### Scenario: Default off
- **WHEN** plugin mới được cài hoặc nâng cấp
- **THEN** công tắc tắt và đơn đổi sau nháp chỉ cảnh báo

#### Scenario: Switch on
- **WHEN** admin bật công tắc và lưu
- **THEN** hiện thông báo đã lưu, giá trị lưu là bật và lần tải lại cài đặt vẫn thấy bật

#### Scenario: Switch off again
- **WHEN** admin tắt công tắc đã bật và lưu
- **THEN** đơn đổi sau nháp quay lại chỉ cảnh báo

#### Scenario: Not for non administrators
- **WHEN** người không phải Administrator gọi route lưu công tắc
- **THEN** yêu cầu bị từ chối và giá trị không đổi
