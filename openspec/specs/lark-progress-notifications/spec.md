# lark-progress-notifications Specification

## Purpose

Tin Lark tiến độ hóa đơn (đã tạo nháp, đã cấp mã/phê duyệt): hai công tắc riêng, nội dung và privacy của tin, gửi bất đồng bộ có thử lại, và hai hook public.

## Requirements

### Requirement: Progress notification switches
Form Lark của tab Thông báo SHALL có thêm hai công tắc "Báo khi tạo nháp" và "Báo khi hóa đơn được cấp mã/phê duyệt", lưu qua route `POST einvoice-matbao/v1/settings/lark` cùng webhook, secret và công tắc alert. Khi chưa từng được lưu, mỗi công tắc SHALL có giá trị hiệu lực là tắt, kể cả khi site đã có webhook. Tắt hai công tắc này SHALL giữ nguyên webhook và secret đã lưu.

#### Scenario: Existing site after upgrade
- **WHEN** site đã có webhook Lark và cảnh báo Lark đang bật trước khi nâng cấp
- **THEN** form Lark hiện hai công tắc mới ở trạng thái tắt, và không có tin tiến độ nào được gửi

#### Scenario: Turn on draft notifications
- **WHEN** đã có webhook lưu, Administrator tick "Báo khi tạo nháp" rồi lưu form Lark với ô webhook trống
- **THEN** công tắc "Báo khi tạo nháp" có giá trị hiệu lực là bật, và webhook cùng secret không đổi

#### Scenario: Enable progress without webhook
- **WHEN** chưa có webhook lưu, Administrator chỉ tick "Báo khi hóa đơn được cấp mã/phê duyệt" rồi lưu với ô webhook trống
- **THEN** notice lỗi tiếng Việt hiện và cả ba công tắc không đổi

#### Scenario: Turn off progress keeps alert and webhook
- **WHEN** đã có webhook lưu, cả ba công tắc đang bật, Administrator bỏ tick hai công tắc tiến độ rồi lưu với ô webhook trống
- **THEN** hai công tắc tiến độ tắt, cảnh báo Lark vẫn bật, webhook và secret không đổi, và notice thành công không nói rằng cảnh báo Lark đã tắt

#### Scenario: All switches off without webhook
- **WHEN** chưa có webhook lưu và Administrator lưu form Lark với cả ba công tắc tắt và ô webhook trống
- **THEN** cả ba công tắc được lưu là tắt và notice thành công hiện

### Requirement: Draft created notification
Khi công tắc "Báo khi tạo nháp" bật, mỗi lần hóa đơn của một đơn được ghi thành công `draft_created` với một mã hóa đơn Mắt Bão, hệ thống SHALL gửi đúng một tin Lark "Đã tạo hóa đơn nháp". Điều này áp dụng cho nháp tạo mới, nháp nhận lại qua tra cứu theo mã tham chiếu, và nháp tạo lại sau khi nháp cũ bị xóa trên Mắt Bão. Cảnh báo `tax_total_mismatch` của nháp MUST NOT chặn tin này.

#### Scenario: New draft
- **WHEN** công tắc bật, đơn #9001 hoàn tất và create-invoice thành công
- **THEN** sau khi tác vụ nền chạy, có đúng một request tới webhook với text chứa "Đã tạo hóa đơn nháp", "#9001" và liên kết admin tới đơn

#### Scenario: Adopted draft
- **WHEN** công tắc bật, create-invoice trả lỗi trùng mã tham chiếu và tra cứu nhận lại nháp đã có
- **THEN** có đúng một tin "Đã tạo hóa đơn nháp" cho đơn đó

#### Scenario: Recreated draft
- **WHEN** công tắc bật, nháp của đơn bị xóa trên Mắt Bão và admin xác nhận tạo lại thành công
- **THEN** có thêm một tin "Đã tạo hóa đơn nháp" cho nháp mới

#### Scenario: Draft with tax warning
- **WHEN** công tắc bật và nháp được tạo kèm cảnh báo `tax_total_mismatch`
- **THEN** tin "Đã tạo hóa đơn nháp" vẫn được gửi, và alert `tax_total_mismatch` vẫn được tạo như trước

#### Scenario: Create fails
- **WHEN** công tắc bật và create-invoice thất bại
- **THEN** không có tin "Đã tạo hóa đơn nháp"

### Requirement: Completed invoice notification
Khi công tắc "Báo khi hóa đơn được cấp mã/phê duyệt" bật, mỗi lần trạng thái Mắt Bão đã lưu của một hóa đơn chuyển từ giá trị khác (kể cả chưa có trạng thái) sang 4 "Đã cấp mã/tiếp nhận" hoặc 9 "[Mẫu 04/SS] CQT đã phê duyệt", hệ thống SHALL gửi đúng một tin Lark "Hóa đơn đã hoàn tất" kèm nhãn trạng thái. Điều này áp dụng bất kể lần chuyển được phát hiện bởi đồng bộ hằng giờ, nút "Kiểm tra trạng thái" hay lần tra cứu khi khách tải PDF. Chuyển sang mọi trạng thái khác MUST NOT gửi tin tiến độ.

#### Scenario: Issued by hourly sync
- **WHEN** công tắc bật, hóa đơn của đơn #9002 đang Nháp và lượt đồng bộ thấy `maTThaiHDon` = 4
- **THEN** có đúng một tin chứa "Hóa đơn đã hoàn tất", "#9002", "Đã cấp mã/tiếp nhận" và liên kết đơn

#### Scenario: Form 04 approved
- **WHEN** công tắc bật và đồng bộ thấy hóa đơn chuyển sang `maTThaiHDon` = 9
- **THEN** có đúng một tin chứa "[Mẫu 04/SS] CQT đã phê duyệt"

#### Scenario: First lookup already issued
- **WHEN** công tắc bật, hóa đơn `draft_created` chưa có trạng thái Mắt Bão và lần tra cứu đầu tiên thấy `maTThaiHDon` = 4
- **THEN** có đúng một tin "Hóa đơn đã hoàn tất" cho đơn đó

#### Scenario: Same status next time
- **WHEN** hóa đơn đã được ghi trạng thái 9, và lượt đồng bộ sau vẫn thấy 9
- **THEN** không có tin mới

#### Scenario: Detected by manual check
- **WHEN** công tắc bật và admin bấm "Kiểm tra trạng thái", Mắt Bão trả `maTThaiHDon` = 4
- **THEN** có đúng một tin "Hóa đơn đã hoàn tất" cho đơn đó

#### Scenario: Concurrent detection
- **WHEN** đồng bộ tự động và nút "Kiểm tra trạng thái" cùng thấy hóa đơn chuyển sang 4
- **THEN** chỉ có một tin

#### Scenario: Intermediate status
- **WHEN** công tắc bật và hóa đơn chuyển từ Nháp sang 3 "Chưa gửi CQT" hoặc 5 "CQT chưa phản hồi"
- **THEN** không có tin tiến độ

#### Scenario: Abnormal status
- **WHEN** công tắc bật và hóa đơn chuyển sang Lỗi ký
- **THEN** không có tin tiến độ, và alert `matbao_sign_failed` vẫn được tạo như trước

### Requirement: Progress message content and privacy
Tin tiến độ SHALL là tin Lark dạng text, chỉ chứa số đơn, nhãn sự kiện, nhãn trạng thái Mắt Bão (với tin hoàn tất) và liên kết admin tới đơn. Tin MUST NOT chứa dữ liệu cá nhân người mua, số tiền, ghi chú CQT, URL webhook, secret hay token.

#### Scenario: No personal data
- **WHEN** đơn có tên, email, địa chỉ, tên công ty người mua, và hóa đơn được cấp mã kèm ghi chú CQT
- **THEN** tin "Đã tạo hóa đơn nháp" và tin "Hóa đơn đã hoàn tất" không chứa các giá trị đó

### Requirement: Progress delivery is asynchronous
Hệ thống SHALL gửi tin tiến độ từ tác vụ nền thuộc nhóm action của plugin, không bao giờ gửi trực tiếp trong lúc tạo nháp hay đồng bộ trạng thái. Tác vụ gửi và lần thử lại đang chờ SHALL bị hủy khi plugin bị vô hiệu hóa hoặc gỡ cài đặt.

#### Scenario: Queue not yet run
- **WHEN** nháp vừa được tạo với công tắc bật
- **THEN** chưa có request nào tới Lark

#### Scenario: Deactivation with pending retry
- **WHEN** một tin tiến độ đang chờ thử lại và plugin bị vô hiệu hóa
- **THEN** không còn action gửi tin tiến độ nào được xếp lịch

### Requirement: Progress failures never affect the invoice
Lỗi xếp hàng, lỗi listener hay lỗi gửi tin tiến độ MUST NOT đổi status, mã lỗi hay trạng thái Mắt Bão của hóa đơn, MUST NOT gửi lại hóa đơn và MUST NOT tạo admin notice. Lần gửi thất bại cuối cùng (hết lần thử hoặc lỗi không thử lại được) SHALL được log và báo về giám sát lỗi như lỗi gửi alert, không kèm webhook hay dữ liệu cá nhân; gửi thành công MUST NOT tạo event giám sát.

#### Scenario: Lark rejects the message
- **WHEN** Lark trả HTTP 400 cho tin tiến độ
- **THEN** hóa đơn giữ nguyên, không có request create-invoice mới, không có admin notice mới, lỗi được log không kèm webhook, và có một event giám sát với component `progress_notifications`

#### Scenario: Queueing fails
- **WHEN** xếp tác vụ gửi tin tiến độ ném exception hoặc trả 0 cho một nháp không kèm cảnh báo thuế
- **THEN** nháp vẫn ở `draft_created` không có mã lỗi

### Requirement: Progress retry for temporary failures
Hệ thống SHALL thử lại tin tiến độ tối đa 3 lần, sau 60, 300 và 900 giây, khi gặp lỗi tạm thời (không có phản hồi, HTTP 5xx, 408, 429), và MUST NOT thử lại các lỗi 4xx khác.

#### Scenario: 503 then success
- **WHEN** Lark trả 503 một lần rồi 200
- **THEN** lần thử lại được xếp sau khoảng 1 phút và lần đó gửi thành công

#### Scenario: Persistent 502
- **WHEN** Lark luôn trả 502
- **THEN** có 4 request (1 lần đầu và 3 lần thử lại), sau đó không thử nữa

### Requirement: Switch state decides delivery
Sự kiện xảy ra khi công tắc tương ứng tắt MUST NOT được xếp tin và MUST NOT được gửi bù khi bật lại. Tác vụ đã xếp SHALL bỏ tin, không thử lại, khi lúc chạy công tắc đã tắt hoặc không còn webhook.

#### Scenario: Event while switched off
- **WHEN** công tắc "Báo khi tạo nháp" tắt, nháp được tạo, rồi Administrator bật công tắc
- **THEN** không có tin cho nháp đó

#### Scenario: Switched off before delivery
- **WHEN** tin đã được xếp, rồi Administrator tắt công tắc trước khi tác vụ chạy
- **THEN** tác vụ không gửi request tới Lark và không xếp lần thử lại

### Requirement: Public status changed hook
Hệ thống SHALL phát `einvoice_matbao_matbao_status_changed` với hóa đơn đã lưu, mã trạng thái cũ (hoặc null) và mã mới, mỗi lần đồng bộ ghi một trạng thái Mắt Bão khác trạng thái đã lưu, bất kể công tắc. Listener ném exception MUST NOT làm hỏng lượt đồng bộ.

#### Scenario: Status hook payload
- **WHEN** đồng bộ ghi hóa đơn từ Nháp sang 3 "Chưa gửi CQT"
- **THEN** `einvoice_matbao_matbao_status_changed` phát đúng một lần với mã cũ 1 và mã mới 3

### Requirement: Public draft created hook
Hệ thống SHALL phát action `einvoice_matbao_draft_created` với hóa đơn đọc lại từ DB, mỗi lần hóa đơn được ghi thành công `draft_created`, bất kể công tắc; khi ghi thất bại hoặc không đọc lại được, hook MUST NOT phát. Listener ném exception MUST NOT làm hỏng việc tạo nháp.

#### Scenario: Draft hook payload
- **WHEN** create-invoice thành công với `maSoHDon` mới
- **THEN** `einvoice_matbao_draft_created` phát đúng một lần với hóa đơn có status `draft_created` và mã hóa đơn Mắt Bão đó

#### Scenario: Throwing listener
- **WHEN** một listener của `einvoice_matbao_draft_created` ném exception khi nháp không kèm cảnh báo thuế
- **THEN** hóa đơn vẫn ở `draft_created` với mã hóa đơn Mắt Bão đã lưu và không có mã lỗi
