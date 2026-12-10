# draft-invoice-update Specification

## Purpose

Ghi đè hóa đơn nháp trên Mắt Bão bằng thông tin hiện tại của đơn hàng, chỉ khi hóa đơn còn là nháp (nút thủ công và tác vụ nền).

## Requirements

### Requirement: Draft overwritten only while it is still a draft
Hệ thống SHALL chỉ ghi đè hóa đơn nháp khi hóa đơn ở status `draft_created` và tra cứu theo `MTChieu` và mẫu đã lưu ngay trước khi gửi trả đúng một hóa đơn có cùng `MTChieu` ở trạng thái Nháp. Nếu Mắt Bão trả hóa đơn không còn là Nháp, nhiều hơn một hóa đơn hoặc `MTChieu` khác, hệ thống MUST NOT gọi create-invoice, SHALL ghi lỗi `order_changed_after_issue`, giữ status `draft_created` và phát hook `einvoice_matbao_invoice_needs_attention` một lần cho mỗi lần thử.

#### Scenario: Still a draft
- **WHEN** lần cập nhật chạy và Mắt Bão trả đúng một hóa đơn Nháp khớp `MTChieu`
- **THEN** hệ thống gửi create-invoice để ghi đè nháp đó

#### Scenario: Already issued
- **WHEN** lần cập nhật chạy và hóa đơn trên Mắt Bão đã ở trạng thái "Đã cấp mã/tiếp nhận"
- **THEN** không có request create-invoice, hóa đơn có `error_code` = `order_changed_after_issue`, status vẫn `draft_created` và hook needs-attention phát một lần

#### Scenario: Ambiguous lookup
- **WHEN** Mắt Bão trả hai hóa đơn cùng `MTChieu`
- **THEN** không có request create-invoice và hóa đơn có `error_code` = `order_changed_after_issue`

#### Scenario: Invoice not found
- **WHEN** Mắt Bão xác nhận không có hóa đơn với `MTChieu` đó
- **THEN** không có request create-invoice, không ghi `order_changed_after_issue`, hóa đơn có `error_code` = `draft_update_failed` với lý do nêu Mắt Bão không tìm thấy nháp và hướng dẫn dùng "Kiểm tra trạng thái"

#### Scenario: Not a created draft
- **WHEN** lần cập nhật được yêu cầu cho hóa đơn có status khác `draft_created`
- **THEN** không có request nào tới Mắt Bão

### Requirement: Overwrite payload
Hệ thống SHALL dựng payload ghi đè từ đơn hiện tại bằng cùng bộ dựng payload của việc tạo nháp, với `KTraMTChieuTrung=2`, đúng `MTChieu` của bản ghi, mẫu số/ký hiệu và ngày lập (`NLap`) đã lưu của nháp, người mua từ snapshot luôn được chụp lại từ đơn hiện tại ngay trước khi dựng payload (kể cả khi snapshot trước đó được giữ vì một attempt có thể đã tới Mắt Bão, vì nháp đã tồn tại nên không còn rủi ro nhận nháp mang người mua cũ), và SHALL NOT gửi `MaTraCuu`.

#### Scenario: Header of the overwrite
- **WHEN** hệ thống gửi một lần ghi đè
- **THEN** payload có `KTraMTChieuTrung=2`, `MTChieu` của bản ghi, `KHMSHDon`/`KHHDon`/`NLap` đã lưu của nháp và không có `MaTraCuu`

#### Scenario: Default template changed since
- **WHEN** mẫu mặc định trong cài đặt đã đổi sau khi nháp được tạo
- **THEN** lần ghi đè vẫn dùng mẫu đã lưu của nháp

#### Scenario: Buyer and lines refreshed
- **WHEN** người mua và dòng hàng của đơn đã đổi sau nháp
- **THEN** payload mang người mua và dòng hàng hiện tại của đơn, và snapshot người mua được chụp lại

#### Scenario: Invalid buyer
- **WHEN** người mua hiện tại của đơn không còn hợp lệ
- **THEN** không có request create-invoice, hóa đơn có `error_code` = `draft_update_failed` với lý do nêu tên các trường người mua không hợp lệ nhưng không nêu giá trị, snapshot cũ còn nguyên và status vẫn `draft_created`

#### Scenario: Order cannot be invoiced
- **WHEN** đơn hiện tại không dựng được payload (ví dụ dòng thiếu cấu hình thuế)
- **THEN** không có request create-invoice, hóa đơn có `error_code` = `line_tax_not_configured` (hoặc mã lỗi dữ liệu tương ứng của dòng lỗi) và status vẫn `draft_created`

### Requirement: Refunded orders are not overwritten
Hệ thống MUST NOT ghi đè nháp của đơn đã hoàn tiền (một phần hoặc toàn bộ); lần cập nhật SHALL bị từ chối và cảnh báo `order_refunded_after_draft` của đơn giữ nguyên.

#### Scenario: Refunded order
- **WHEN** lần cập nhật được yêu cầu cho đơn có tổng hoàn tiền lớn hơn 0
- **THEN** không có request nào tới Mắt Bão và cảnh báo `order_refunded_after_draft` không bị xóa

### Requirement: Successful overwrite is recorded and announced
Sau khi Mắt Bão chấp nhận ghi đè, hệ thống SHALL giữ status `draft_created`, xóa lỗi và cảnh báo cũ của hóa đơn, lưu `maSoHDon` Mắt Bão trả về, ghi nhớ trạng thái đơn hiện tại, ghi một lần gửi với kết quả `updated` vào lịch sử, thêm một ghi chú đơn không chứa dữ liệu cá nhân nói rõ nháp đã được cập nhật đè bằng thông tin hiện tại của đơn, và phát hook `einvoice_matbao_draft_updated` đúng một lần với bản ghi hóa đơn.

#### Scenario: Overwrite succeeds
- **WHEN** Mắt Bão chấp nhận lần ghi đè
- **THEN** hóa đơn vẫn `draft_created`, không còn `error_code`, lịch sử có một lần gửi `updated`, đơn có một ghi chú "cập nhật đè" không chứa email hay tên người mua, và hook `einvoice_matbao_draft_updated` phát một lần

#### Scenario: Stored state moves
- **WHEN** ghi đè thành công và đơn đã đổi so với trạng thái đã nhớ
- **THEN** lần lưu đơn kế tiếp không đổi gì không còn cảnh báo thay đổi

#### Scenario: Second overwrite
- **WHEN** đơn đổi lần nữa sau một lần ghi đè thành công
- **THEN** một lần ghi đè mới được thực hiện với dữ liệu mới nhất của đơn

### Requirement: Failed overwrite keeps the draft
Khi Mắt Bão từ chối hoặc lỗi trong lúc ghi đè, hệ thống SHALL giữ status `draft_created` và `maSoHDon` cũ, ghi lỗi `draft_update_failed` với lý do không chứa dữ liệu cá nhân, đóng lần gửi với kết quả `update_failed`, bắt đầu chu kỳ alert mới cho mỗi lần thất bại để mỗi lần đều có alert, phát hook needs-attention một lần, và MUST NOT tự thử lại.

#### Scenario: Mat Bao rejects the overwrite
- **WHEN** create-invoice trả `success=false` cho lần ghi đè
- **THEN** hóa đơn có `error_code` = `draft_update_failed`, status vẫn `draft_created`, `maSoHDon` không đổi và lịch sử có một lần gửi `update_failed`

#### Scenario: Transport failure
- **WHEN** request ghi đè hết thời gian chờ
- **THEN** hóa đơn có `error_code` = `draft_update_failed`, không có lần thử lại tự động và admin vẫn bấm cập nhật lại được

### Requirement: Concurrent overwrites are serialised
Hệ thống SHALL đảm bảo hai yêu cầu cập nhật cùng lúc cho một hóa đơn chỉ gửi một request ghi đè; yêu cầu thua SHALL được báo là đã được xử lý ở nơi khác.

#### Scenario: Losing request is told
- **WHEN** yêu cầu cập nhật thủ công thua trong cuộc đua giữa hai yêu cầu
- **THEN** phản hồi 409 với thông báo hóa đơn vừa được xử lý ở nơi khác

#### Scenario: Update does not use retry budget
- **WHEN** hóa đơn có các lần gửi `updated` và `update_failed`
- **THEN** các lần đó không được tính vào số lần thử của chu kỳ retry

#### Scenario: Double click
- **WHEN** hai yêu cầu cập nhật cho cùng hóa đơn chạy đồng thời
- **THEN** chỉ có một request create-invoice tới Mắt Bão
