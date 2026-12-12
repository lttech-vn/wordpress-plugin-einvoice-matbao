# admin-buyer-request-edit Specification

## Purpose

TBD

## Requirements

### Requirement: Buyer request block in the billing column
Hệ thống SHALL hiển thị khối "Yêu cầu xuất hóa đơn" ngay dưới địa chỉ billing trên màn hình sửa và tạo đơn của WooCommerce (HPOS và lưu trữ cũ) cho người dùng có quyền `edit_shop_orders`: chế độ xem tóm tắt yêu cầu đã lưu, chế độ sửa billing có form yêu cầu điền sẵn theo yêu cầu đã lưu.

#### Scenario: Business request summary
- **WHEN** Shop Manager mở đơn có yêu cầu doanh nghiệp "Công ty ABC", MST "0312345678"
- **THEN** cột billing hiện "Doanh nghiệp", "Công ty ABC" và "0312345678", và form sửa điền sẵn hai giá trị đó với loại Doanh nghiệp được chọn

#### Scenario: Walk-in order
- **WHEN** nhân viên mở đơn không có yêu cầu xuất hóa đơn
- **THEN** khối hiện "Không yêu cầu xuất hóa đơn" và ô "Yêu cầu xuất hóa đơn" chưa được tick

#### Scenario: New order screen
- **WHEN** nhân viên mở màn hình tạo đơn mới
- **THEN** khối có mặt trong cột billing với ô "Yêu cầu xuất hóa đơn" chưa được tick

### Requirement: Citizen ID never shown in full
Hệ thống MUST NOT đưa CCCD đầy đủ vào HTML của màn hình đơn, ghi chú đơn hay thông báo admin; khối SHALL chỉ hiện bản mask 4 số cuối của CCCD đã lưu, và ô CCCD SHALL luôn rỗng khi hiển thị.

#### Scenario: Individual request
- **WHEN** nhân viên mở đơn cá nhân có CCCD "001234561234"
- **THEN** HTML trang chứa "********1234", không chứa "001234561234", và ô CCCD có giá trị rỗng

#### Scenario: Invalid ID notice
- **WHEN** nhân viên nhập CCCD "123" rồi lưu
- **THEN** thông báo sau khi lưu nêu lỗi CCCD, không chứa "123", và ô CCCD lại rỗng

### Requirement: Staff saves the buyer request with the order
Hệ thống SHALL, khi người có quyền `edit_shop_orders` lưu đơn từ màn hình sửa đơn có khối này, kiểm tra yêu cầu xuất hóa đơn cùng billing đã lưu của đơn theo luật của checkout (xem buyer-invoice-request) và lưu vào `_einvoice_buyer_request` cùng dạng với checkout, CCCD chỉ ở dạng mã hóa kèm mask. Hệ thống MUST NOT đổi yêu cầu khi lần lưu không đến từ form của khối (thiếu dấu hiệu form hoặc nonce sai).

#### Scenario: Create request for a phone order
- **WHEN** nhân viên tạo đơn mới với billing hợp lệ, tick yêu cầu, chọn Doanh nghiệp, nhập tên doanh nghiệp và MST "0312345678" rồi lưu
- **THEN** đơn có yêu cầu doanh nghiệp với MST "0312345678" và không có địa chỉ riêng

#### Scenario: Switch to individual
- **WHEN** nhân viên đổi đơn doanh nghiệp sang Cá nhân, nhập CCCD "001234561234" và lưu
- **THEN** yêu cầu là cá nhân, có mask "********1234", bản mã hóa khác CCCD gốc, và không còn tên doanh nghiệp hay MST

#### Scenario: Save from another path
- **WHEN** đơn có yêu cầu được lưu qua đường không có form của khối (bulk edit, REST hoặc code gọi `woocommerce_process_shop_order_meta`)
- **THEN** yêu cầu giữ nguyên

#### Scenario: Wrong nonce
- **WHEN** form được gửi với nonce của khối không hợp lệ
- **THEN** yêu cầu giữ nguyên

#### Scenario: No order permission
- **WHEN** người dùng không có `edit_shop_orders` kích hoạt việc lưu với dấu hiệu form và nonce hợp lệ
- **THEN** yêu cầu giữ nguyên và khối không được hiển thị cho người đó

#### Scenario: Ticked without type
- **WHEN** nhân viên tick yêu cầu nhưng không chọn loại rồi lưu
- **THEN** yêu cầu không đổi và thông báo có lỗi "Vui lòng chọn xuất hóa đơn cho cá nhân hoặc doanh nghiệp."

### Requirement: Blank citizen ID keeps the stored one
Hệ thống SHALL giữ nguyên CCCD đã lưu (bản mã hóa và mask) khi nhân viên lưu yêu cầu cá nhân với ô CCCD trống, và SHALL thay bằng CCCD mới khi ô có giá trị hợp lệ. Yêu cầu cá nhân với ô CCCD trống mà yêu cầu đã lưu không phải cá nhân SHALL bị từ chối với lỗi CCCD. Hệ thống MUST NOT giải mã CCCD đã lưu khi lưu từ màn hình đơn; CCCD lưu không đọc được do bước gửi hóa đơn xử lý (xem buyer-snapshot-privacy).

#### Scenario: Keep stored ID
- **WHEN** nhân viên lưu đơn cá nhân có CCCD lưu, ô CCCD trống
- **THEN** bản mã hóa và mask của CCCD không đổi

#### Scenario: Replace ID
- **WHEN** nhân viên nhập CCCD mới "009999995678" cho đơn cá nhân rồi lưu
- **THEN** mask đổi thành "********5678"

#### Scenario: Individual without any ID
- **WHEN** nhân viên chọn Cá nhân cho đơn chưa có CCCD và để trống ô CCCD
- **THEN** yêu cầu không đổi và có lỗi CCCD

### Requirement: Unchanged request is not rewritten
Hệ thống MUST NOT validate, ghi lại yêu cầu hay thêm ghi chú khi nhân viên lưu đơn mà trạng thái tick, loại, tên doanh nghiệp và MST trùng yêu cầu đã lưu và ô CCCD trống, để việc lưu đơn không tạo ra thay đổi người mua; ô CCCD có giá trị luôn được coi là thay đổi. Billing không còn hợp lệ với yêu cầu không đổi được xử lý bởi bước kiểm tra lại trước khi chụp snapshot (xem buyer-snapshot-privacy).

#### Scenario: Save billing only
- **WHEN** nhân viên chỉ sửa ghi chú khách hàng của đơn đã có hóa đơn nháp rồi lưu, khối giữ nguyên giá trị
- **THEN** meta `_einvoice_buyer_request` không đổi, không có ghi chú về thông tin xuất hóa đơn và không có cảnh báo `order_buyer_changed`

#### Scenario: Unchanged individual request without key
- **WHEN** khóa mã hóa chưa cấu hình và nhân viên lưu đơn cá nhân đã có CCCD lưu mà không sửa khối
- **THEN** không có lỗi, yêu cầu và bản mask không đổi

#### Scenario: Billing broken but request unchanged
- **WHEN** nhân viên xóa email billing của đơn doanh nghiệp và không sửa khối rồi lưu
- **THEN** email mới được lưu, yêu cầu không đổi và khối không hiện thông báo lỗi

### Requirement: Invalid request keeps the stored one
Hệ thống SHALL giữ nguyên yêu cầu đã lưu khi yêu cầu nhân viên gửi không hợp lệ (kể cả do billing đã lưu không đạt luật), vẫn lưu các thay đổi khác của đơn, và SHALL hiển thị một thông báo lỗi trên màn hình đơn sau khi lưu, liệt kê lỗi theo trường mà không chứa giá trị đã nhập.

#### Scenario: Malformed tax code
- **WHEN** nhân viên đổi MST thành "12" và đổi số điện thoại billing rồi lưu
- **THEN** MST đã lưu giữ nguyên, số điện thoại billing mới được lưu, và lần tải trang kế tiếp hiện lỗi MST không chứa "12"

#### Scenario: Missing billing email for business
- **WHEN** nhân viên tạo yêu cầu doanh nghiệp cho đơn không có email billing
- **THEN** không có yêu cầu nào được lưu và thông báo có lỗi email

#### Scenario: Notice shown once
- **WHEN** nhân viên tải lại màn hình đơn lần thứ hai sau lần lưu lỗi
- **THEN** thông báo lỗi không còn hiện

### Requirement: Unticking removes the request
Hệ thống SHALL xóa yêu cầu xuất hóa đơn khi nhân viên bỏ tick "Yêu cầu xuất hóa đơn" rồi lưu, để đơn trở thành người mua vãng lai.

#### Scenario: Back to walk-in
- **WHEN** nhân viên bỏ tick trên đơn có yêu cầu doanh nghiệp rồi lưu
- **THEN** đơn không còn `_einvoice_buyer_request`

#### Scenario: Walk-in stays walk-in
- **WHEN** nhân viên lưu đơn vãng lai mà không tick yêu cầu
- **THEN** đơn vẫn không có yêu cầu và không có ghi chú về thông tin xuất hóa đơn

### Requirement: Individual option needs the encryption key
Hệ thống SHALL, khi chưa cấu hình khóa mã hóa, vô hiệu lựa chọn "Cá nhân" kèm ghi chú cho đơn chưa có yêu cầu cá nhân, còn với đơn đã có yêu cầu cá nhân thì giữ lựa chọn đó, hiện bản mask và chỉ vô hiệu ô CCCD mới; server SHALL từ chối yêu cầu cá nhân có CCCD mới trong trường hợp này, còn yêu cầu doanh nghiệp vẫn lưu được.

#### Scenario: No key
- **WHEN** khóa mã hóa chưa cấu hình và nhân viên gửi yêu cầu cá nhân với CCCD hợp lệ
- **THEN** yêu cầu không đổi và có lỗi CCCD về khóa mã hóa

#### Scenario: Stored individual without key
- **WHEN** khóa mã hóa chưa cấu hình và nhân viên mở đơn đã có yêu cầu cá nhân
- **THEN** lựa chọn "Cá nhân" vẫn được chọn và bật, ô CCCD mới bị vô hiệu và bản mask được hiển thị

#### Scenario: Business without key
- **WHEN** khóa mã hóa chưa cấu hình và nhân viên gửi yêu cầu doanh nghiệp hợp lệ
- **THEN** yêu cầu doanh nghiệp được lưu

### Requirement: Order note for each request change
Hệ thống SHALL thêm một ghi chú nội bộ (không gửi khách, ghi người sửa) cho mỗi lần yêu cầu xuất hóa đơn thay đổi từ màn hình đơn, nêu loại người mua trước/sau và tên các trường đã đổi; CCCD chỉ xuất hiện dạng mask, MST và tên doanh nghiệp không xuất hiện.

#### Scenario: Tax code changed
- **WHEN** nhân viên sửa MST của đơn doanh nghiệp rồi lưu
- **THEN** đơn có một ghi chú nội bộ nêu "Mã số thuế" đã đổi, không chứa MST cũ hay mới

#### Scenario: ID replaced
- **WHEN** nhân viên thay CCCD của đơn cá nhân thành "009999995678"
- **THEN** ghi chú chứa "********5678" và không chứa "009999995678"

#### Scenario: Request removed
- **WHEN** nhân viên bỏ tick yêu cầu rồi lưu
- **THEN** đơn có một ghi chú nội bộ cho biết đã bỏ yêu cầu xuất hóa đơn

### Requirement: Staff edit flows into the invoice
Hệ thống SHALL coi thay đổi yêu cầu xuất hóa đơn từ màn hình đơn là thay đổi người mua của đơn (xem order-change-handling): trước nháp thì snapshot được chụp lại, sau nháp thì xếp cập nhật nháp hoặc cảnh báo theo công tắc "Tự động cập nhật nháp".

#### Scenario: Before the draft
- **WHEN** Shop Manager sửa MST của đơn completed có hóa đơn đang chờ gửi
- **THEN** lần gửi dùng MST mới

#### Scenario: Completing and editing in one save
- **WHEN** nhân viên tạo yêu cầu doanh nghiệp và chuyển đơn sang Hoàn thành trong cùng một lần lưu
- **THEN** lần gửi dùng người mua doanh nghiệp vừa nhập

#### Scenario: After the draft with auto update on
- **WHEN** công tắc tự cập nhật bật và nhân viên sửa MST của đơn `draft_created`
- **THEN** có đúng một tác vụ cập nhật nháp được xếp và không có cảnh báo

#### Scenario: After the draft with auto update off
- **WHEN** công tắc tự cập nhật tắt và nhân viên sửa MST của đơn `draft_created`
- **THEN** hóa đơn có cảnh báo `order_buyer_changed` và không có request tới Mắt Bão trong lần lưu
