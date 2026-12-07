## MODIFIED Requirements

### Requirement: Lark alert switch
Hệ thống SHALL có công tắc "Bật cảnh báo Lark" trong form Lark của tab Thông báo, lưu qua route `POST einvoice-matbao/v1/settings/lark` cùng webhook, secret và hai công tắc tin tiến độ (xem lark-progress-notifications). Công tắc này SHALL chỉ điều khiển tin alert lỗi; tin tiến độ MUST NOT phụ thuộc công tắc này. Khi công tắc chưa từng được lưu, giá trị hiệu lực SHALL là bật nếu đã có webhook lưu và tắt nếu chưa có; khi đã lưu, giá trị đã lưu SHALL được dùng. Lưu khi có bất kỳ công tắc Lark nào bật mà chưa có webhook (đã lưu hoặc đang nhập) SHALL bị từ chối với notice tiếng Việt và không ghi gì. Tắt công tắc SHALL giữ nguyên webhook và secret đã lưu.
Evidence: src/Admin/SettingsController.php:415-452

#### Scenario: Existing site keeps alerts
- **WHEN** site đã lưu webhook Lark trước khi có công tắc và chưa lưu công tắc
- **THEN** form Lark hiện công tắc bật và cảnh báo vẫn được gửi tới Lark

#### Scenario: New site default
- **WHEN** site chưa có webhook Lark và chưa lưu công tắc
- **THEN** form Lark hiện công tắc tắt

#### Scenario: Switch off keeps webhook
- **WHEN** Administrator tắt công tắc và lưu form Lark với ô webhook trống
- **THEN** webhook và secret đã lưu vẫn còn và công tắc hiệu lực là tắt

#### Scenario: Enable without webhook
- **WHEN** chưa có webhook lưu và Administrator bật công tắc rồi lưu với ô webhook trống
- **THEN** notice lỗi tiếng Việt hiện và công tắc không đổi

#### Scenario: Alerts off, progress on
- **WHEN** đã có webhook lưu, Administrator bỏ tick "Bật cảnh báo Lark", tick "Báo khi tạo nháp" rồi lưu, và sau đó một nháp được tạo trong khi một đơn khác bị lỗi cần xử lý
- **THEN** tin "Đã tạo hóa đơn nháp" được gửi, còn alert của đơn lỗi ghi trạng thái Lark `disabled` và không gửi tới Lark
