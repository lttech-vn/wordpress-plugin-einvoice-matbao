# error-monitoring Specification

## Purpose

Giám sát lỗi của plugin qua giao thức Sentry (server tự host như Rustrak), mặc định tắt: cấu hình DSN, gửi issue, log, breadcrumb, trace và cron check-in, che dữ liệu cá nhân, tách khỏi Sentry của site và không bao giờ làm hỏng hay làm chậm luồng hóa đơn.

## Requirements

### Requirement: Monitoring is off by default
Hệ thống SHALL coi giám sát lỗi là tắt khi chưa có cấu hình. Khi giám sát tắt hoặc chưa có DSN hợp lệ, hệ thống MUST NOT nạp SDK Sentry và MUST NOT gửi bất kỳ request nào tới server giám sát, kể cả qua breadcrumb, guard hook, lỗi route admin, lifecycle và bộ đếm lỗi tải PDF. Hành vi `error_log` hiện có SHALL giữ nguyên.

#### Scenario: Fresh install
- **WHEN** plugin vừa cài, chưa lưu cấu hình giám sát, và một hóa đơn gặp lỗi không xác định
- **THEN** không có request nào tới server giám sát và `error_log` vẫn ghi tên class lỗi

#### Scenario: Enabled without DSN
- **WHEN** công tắc giám sát bật nhưng không có DSN từ UI lẫn hằng
- **THEN** không có request nào tới server giám sát

#### Scenario: Hook failure while off
- **WHEN** giám sát tắt và một callback checkout của plugin ném exception
- **THEN** không class nào của Sentry SDK được nạp và không có request nào tới server giám sát

#### Scenario: Breadcrumbs while off
- **WHEN** giám sát tắt và workflow tạo nháp chạy xong một đơn
- **THEN** không class nào của Sentry SDK được nạp và không có request nào tới server giám sát

### Requirement: Monitoring settings form
Hệ thống SHALL cho Administrator trong tab `notifications` lưu công tắc bật/tắt, DSN và `traces_sample_rate` (số từ 0 đến 1, mặc định 1.0) qua route `POST einvoice-matbao/v1/settings/monitoring` với cùng kiểm soát truy cập của các route plugin khác. DSN SHALL hợp lệ khi có scheme http(s), public key và project id dạng số; dữ liệu sai SHALL bị từ chối với notice tiếng Việt và không ghi gì. Ô DSN để trống SHALL giữ DSN đã lưu.

#### Scenario: Save valid settings
- **WHEN** Administrator bật giám sát, nhập DSN `https://<key>@sentry.example.com/3` và tỉ lệ 0.5 rồi lưu
- **THEN** notice thành công hiện và cấu hình hiệu lực là bật, project 3, tỉ lệ 0.5

### Requirement: Stored DSN never rendered
Form và mọi phản hồi của route giám sát MUST NOT chứa DSN hay public key; form SHALL chỉ hiện host và project id của DSN đang dùng, hoặc "Chưa có DSN".

#### Scenario: Form after save

- **WHEN** đã lưu DSN `https://<key>@sentry.example.com/3` và Administrator mở tab Thông báo
- **THEN** form giám sát lỗi hiện "sentry.example.com · project 3" và HTML không chứa `<key>`

#### Scenario: Invalid DSN
- **WHEN** Administrator lưu DSN `not-a-dsn`
- **THEN** notice lỗi hiện và cấu hình cũ giữ nguyên

#### Scenario: Sample rate out of range
- **WHEN** Administrator lưu tỉ lệ lấy mẫu 1.5
- **THEN** notice lỗi hiện và tỉ lệ cũ giữ nguyên

#### Scenario: Blank DSN keeps stored value
- **WHEN** đã có DSN lưu và Administrator lưu form với ô DSN trống
- **THEN** DSN cũ vẫn được dùng

### Requirement: DSN stored encrypted
Hệ thống SHALL lưu DSN nhập từ UI ở dạng mã hóa cùng cơ chế với credential khác (xem credential-encryption), SHALL từ chối lưu DSN khi thiếu khóa mã hóa, và SHALL xóa DSN khi gỡ cài đặt ở cả hai chế độ (xem plugin-lifecycle). Khi DSN đã lưu không giải mã được (thiếu hoặc đổi khóa, bản mã hỏng), hệ thống SHALL coi như không có DSN và form SHALL báo DSN đã lưu không đọc được, cần nhập lại.

#### Scenario: Stored ciphertext
- **WHEN** Administrator lưu một DSN
- **THEN** option credential của plugin không chứa DSN ở dạng rõ

#### Scenario: Missing key on save
- **WHEN** chưa cấu hình khóa mã hóa và Administrator lưu một DSN
- **THEN** notice lỗi hiện và không có DSN nào được lưu

#### Scenario: Undecryptable stored DSN
- **WHEN** khóa mã hóa đổi sau khi lưu DSN và giám sát đang bật
- **THEN** không có request nào tới server giám sát và form báo DSN đã lưu không đọc được

#### Scenario: Default uninstall removes DSN
- **WHEN** plugin bị xóa với công tắc xóa dữ liệu đang tắt
- **THEN** DSN đã lưu không còn trong database

### Requirement: wp-config constants override the UI
Hệ thống SHALL dùng hằng `EINVOICE_MATBAO_SENTRY_DSN` thay cho DSN trong UI khi hằng là một DSN hợp lệ; hằng được định nghĩa nhưng không hợp lệ SHALL bị bỏ qua (dùng DSN trong UI) và form SHALL cảnh báo hằng không hợp lệ. Hệ thống SHALL dùng hằng `EINVOICE_MATBAO_SENTRY_ENABLED` (boolean) thay cho công tắc UI khi hằng được định nghĩa. Trường bị hằng ghi đè SHALL hiện chỉ đọc kèm nhãn "Đặt trong wp-config" và route lưu SHALL bỏ qua giá trị gửi lên cho trường đó.

#### Scenario: DSN constant wins
- **WHEN** `EINVOICE_MATBAO_SENTRY_DSN` được đặt và UI có một DSN khác, giám sát đang bật
- **THEN** event được gửi tới project của DSN trong hằng

#### Scenario: DSN constant alone does not enable
- **WHEN** chỉ `EINVOICE_MATBAO_SENTRY_DSN` được đặt và công tắc UI đang tắt
- **THEN** không có request nào tới server giám sát

#### Scenario: Enabled constant false wins
- **WHEN** `EINVOICE_MATBAO_SENTRY_ENABLED` là false, công tắc UI bật và có DSN hợp lệ
- **THEN** không có request nào tới server giám sát và công tắc trong form hiện chỉ đọc kèm nhãn "Đặt trong wp-config"

#### Scenario: Overridden field ignored on save
- **WHEN** `EINVOICE_MATBAO_SENTRY_DSN` đang ghi đè và Administrator gửi form với một DSN khác
- **THEN** DSN lưu trong database không đổi và cấu hình hiệu lực vẫn dùng DSN của hằng

#### Scenario: Invalid DSN constant
- **WHEN** `EINVOICE_MATBAO_SENTRY_DSN` là `not-a-dsn` và UI có DSN hợp lệ, giám sát đang bật
- **THEN** event được gửi tới DSN trong UI và form cảnh báo hằng không hợp lệ

### Requirement: Test event
Hệ thống SHALL cho Administrator gửi một event thử qua route `POST einvoice-matbao/v1/settings/monitoring/test` khi giám sát đang bật với DSN hợp lệ, và SHALL báo thành công kèm event ID hoặc báo lỗi bằng tiếng Việt; thông báo MUST NOT chứa DSN.

#### Scenario: Server accepts
- **WHEN** server giám sát trả 200 cho event thử
- **THEN** notice thành công hiện kèm event ID

#### Scenario: Monitoring disabled
- **WHEN** giám sát đang tắt và Administrator bấm gửi thử
- **THEN** notice lỗi nêu cần bật giám sát và nhập DSN, không có request ra ngoài

### Requirement: Isolated from the site's Sentry
Hệ thống SHALL gửi dữ liệu qua client Sentry riêng của plugin và MUST NOT đổi Hub hay client Sentry toàn cục của site, MUST NOT cài error handler, exception handler hay shutdown handler toàn cục. Zip phát hành SHALL đổi namespace các thư viện vendor để plugin kích hoạt và gửi event được khi một plugin khác đã nạp phiên bản Sentry SDK, Guzzle PSR-7 hoặc Symfony OptionsResolver của riêng nó.

#### Scenario: Site already uses Sentry
- **WHEN** một plugin khác đã khởi tạo Sentry với DSN riêng và plugin này bật giám sát với DSN khác
- **THEN** lỗi của plugin này chỉ tới DSN của plugin, và lỗi của site vẫn chỉ tới DSN của site

#### Scenario: Unrelated PHP warning
- **WHEN** một plugin khác phát sinh PHP warning trong khi giám sát đang bật
- **THEN** không có event nào cho warning đó được gửi tới DSN của plugin

#### Scenario: Conflicting libraries in release zip
- **WHEN** zip phát hành được kích hoạt trên site có plugin khác đã nạp class `Sentry\SentrySdk` và `GuzzleHttp\Psr7\Request`
- **THEN** plugin kích hoạt không lỗi và gửi được event thử

### Requirement: Plugin errors reported as issues
Khi giám sát bật, hệ thống SHALL gửi một event lỗi kèm stacktrace cho mỗi exception bị bắt trong code plugin mà trước đây chỉ được `error_log` hoặc ghi thành lỗi `unexpected`, gắn tag `component` và `order_id` khi biết, và context `invoice` khi biết đơn và đơn có hóa đơn; lỗi ở route admin, callback hook, lifecycle và lỗi tải PDF lặp lại được báo theo các requirement riêng của chúng. Exception làm một action Action Scheduler của plugin thất bại SHALL mang context `action` (hook, action ID), và khi tham số đầu tiên của action là mã đơn thì SHALL mang tag `order_id` và được gửi trong ngữ cảnh lọc dữ liệu của đơn đó. Hệ thống SHALL gửi một event mức `warning` cho mỗi alert mới cần admin xử lý (cùng điều kiện tạo alert trong failure-alerts), với message `Hóa đơn cần xử lý: <nhãn lỗi> – Đơn #<order_id>`, tag `order_id`, `error_code`, `error_kind`, `invoice.status`, và gom các event này theo `error_code`.

#### Scenario: Unexpected error while sending
- **WHEN** gửi hóa đơn nháp ném một exception không lường trước
- **THEN** server giám sát nhận một event lỗi có stacktrace, tag `order_id` và context `invoice`, còn hóa đơn vẫn được ghi lỗi `unexpected` như trước

#### Scenario: Action Scheduler action throws
- **WHEN** action tạo nháp của đơn 901399 ném exception ra Action Scheduler
- **THEN** event lỗi có tag `order_id` = 901399 và context `action` với hook `einvoice_matbao_create_draft` và action ID

#### Scenario: Action Scheduler exception echoes the buyer
- **WHEN** action tạo nháp ném ra Action Scheduler một exception có message chứa tên và địa chỉ người mua của đơn
- **THEN** event có context `action` và không chứa các giá trị đó

#### Scenario: Action without an order
- **WHEN** action recovery sweep ném exception ra Action Scheduler
- **THEN** event có context `action` và không có tag `order_id`

#### Scenario: Needs attention once per alert
- **WHEN** hết retry và cả hai hook needs-attention lẫn retries-exhausted phát cho cùng đơn và lỗi
- **THEN** server giám sát nhận đúng một event `warning` cho alert đó

#### Scenario: Readable title
- **WHEN** đơn 901399 dừng với `line_tax_rate_count`
- **THEN** event có message `Hóa đơn cần xử lý: Sản phẩm có quá nhiều dòng thuế – Đơn #901399`

#### Scenario: Same error code on two orders
- **WHEN** hai đơn khác nhau cùng dừng với `matbao_http`
- **THEN** hai event có cùng fingerprint dựa trên `error_code`

### Requirement: Performance tracing
Khi giám sát bật, hệ thống SHALL tạo một transaction cho mỗi lần chạy action Action Scheduler thuộc group `einvoice-matbao` và cho mỗi request tới route `einvoice-matbao/v1`, lấy mẫu theo `traces_sample_rate`, và SHALL tạo một span con cho mỗi HTTP request tới Mắt Bão và Lark ghi method, đường dẫn (Mắt Bão) hoặc nhãn `lark-webhook` (Lark), HTTP status và thời gian. Span MUST NOT chứa request body, response body, header hay URL webhook Lark. Action của plugin khác MUST NOT tạo transaction.

#### Scenario: Draft run traced
- **WHEN** action tạo nháp chạy, đăng nhập Mắt Bão rồi gọi create-invoice, với tỉ lệ lấy mẫu 1.0
- **THEN** server nhận một transaction tên `einvoice_matbao_create_draft` có span cho `/api/auth/login` và `/api/invoice/create-invoice`

#### Scenario: Sampling off
- **WHEN** tỉ lệ lấy mẫu là 0 và action tạo nháp chạy
- **THEN** không có transaction nào được gửi, nhưng lỗi vẫn được gửi thành issue

#### Scenario: Other plugin's action
- **WHEN** Action Scheduler chạy một action của WooCommerce
- **THEN** không có transaction nào được tạo

### Requirement: Structured logs
Khi giám sát bật, hệ thống SHALL gửi một log mức `info` cho mỗi lần hóa đơn đổi trạng thái (invoice ID, trạng thái cũ, trạng thái mới, mã lỗi nếu có) và một log mức `error` tại mỗi chỗ đang `error_log`, gắn vào trace hiện tại khi có. Mỗi log SHALL đồng thời được ghi thành breadcrumb (xem Breadcrumb sources).

#### Scenario: Status change logged
- **WHEN** một hóa đơn chuyển từ `pending` sang `sending` rồi `draft_created`
- **THEN** server nhận hai log `invoice status changed` với `from`/`to` tương ứng

### Requirement: Recovery sweep cron monitor
Khi giám sát bật, hệ thống SHALL gửi check-in cho mỗi lần chạy recovery sweep tới monitor có slug `einvoice-matbao-recovery-<host>-<hash>`, trong đó `<host>` là host của site chuẩn hóa thành chữ thường, chữ số và dấu gạch, cắt còn tối đa 16 ký tự, và `<hash>` là 8 ký tự hex đầu của sha1 của host gốc viết thường, kèm cấu hình lịch 15 phút để server tự tạo monitor, gồm `in_progress` lúc bắt đầu và `ok` hoặc `error` kèm thời gian chạy lúc kết thúc.

#### Scenario: Sweep runs
- **WHEN** recovery sweep chạy xong không lỗi trên site `shop.example.vn`
- **THEN** server nhận check-in `ok` cho monitor `einvoice-matbao-recovery-shop-example-vn-<hash>` với `<hash>` là 8 ký tự hex đầu của sha1("shop.example.vn")

#### Scenario: Two sites share a project
- **WHEN** hai site `a.b.example` và `a-b.example` dùng chung một DSN
- **THEN** hai site check-in vào hai monitor có slug khác nhau

#### Scenario: Long host
- **WHEN** host của site dài 80 ký tự
- **THEN** slug monitor dài không quá 50 ký tự và vẫn kết thúc bằng hash của host

### Requirement: Sensitive data never sent
Hệ thống MUST NOT gửi tới server giám sát dữ liệu cá nhân người mua (tên, mã số thuế, email, địa chỉ, số CCCD, tên công ty), credential hay token Mắt Bão, URL hoặc secret webhook Lark, DSN, hay giá trị tham số hàm trong stacktrace. Mọi chuỗi trong event, span, log (kể cả attribute), breadcrumb và check-in SHALL đi qua bộ lọc trước khi gửi.

#### Scenario: Buyer name and address in exception message
- **WHEN** gửi hóa đơn của một đơn ném exception có message chứa tên người mua, tên công ty và địa chỉ của đơn đó
- **THEN** event nhận được không chứa các giá trị đó

#### Scenario: Buyer data in log attribute
- **WHEN** một log được gửi kèm attribute có giá trị là email người mua
- **THEN** log nhận được có attribute đó bị che

### Requirement: Known buyer values redacted
Trong khi xử lý một đơn, hệ thống SHALL ghi nhận các giá trị người mua đã biết của đơn đó (tên, tên công ty, mã số thuế, email, điện thoại, địa chỉ thanh toán và giao hàng, số CCCD) và SHALL thay mọi lần xuất hiện của chúng (không phân biệt hoa thường, giá trị từ 3 ký tự) bằng `[filtered]` trong dữ liệu gửi đi.

#### Scenario: Address echoed by Mat Bao error
- **WHEN** Mắt Bão trả lỗi có message lặp lại địa chỉ người mua của đơn đang gửi
- **THEN** event và log nhận được thay địa chỉ đó bằng `[filtered]`

### Requirement: Pattern masking
Hệ thống SHALL thay bằng `[filtered]` các mẫu sau trong mọi chuỗi gửi đi: email; URL (với host Mắt Bão chỉ giữ scheme và host, URL khác bỏ hẳn); dãy đúng 12 chữ số; mã số thuế 10 chữ số hoặc 10 chữ số + `-` + 3 chữ số; chuỗi `Bearer <token>`; chuỗi liền từ 32 ký tự trở lên chỉ gồm chữ, số và `+=_-` và có ít nhất một chữ số.

#### Scenario: Token and tax code masked
- **WHEN** một exception có message `login failed for 0312345678-001 with Bearer abc.def`
- **THEN** event nhận được có message `login failed for [filtered] with [filtered]`

#### Scenario: Long identifier without digits kept
- **WHEN** tên transaction là `einvoice_matbao_recover_stuck_invoices` (38 ký tự, không có chữ số)
- **THEN** server nhận đúng tên đó, còn token 36 ký tự có chữ số như `aB3aB3…` vẫn thành `[filtered]`

#### Scenario: Buyer data in exception message
- **WHEN** một exception ngoài ngữ cảnh đơn có message chứa email, MST và số CCCD
- **THEN** event nhận được không chứa các giá trị đó

#### Scenario: Lark webhook failure
- **WHEN** gửi Lark thất bại khi giám sát bật
- **THEN** event và span không chứa URL hay secret webhook

#### Scenario: Stack frame arguments
- **WHEN** exception được ném trong hàm nhận buyer snapshot làm tham số
- **THEN** các frame của event không có giá trị tham số

### Requirement: Tag allowlist
Event gửi tới server giám sát SHALL chỉ mang tag thuộc danh sách cho phép (`site`, `order_id`, `invoice.id`, `invoice.status`, `error_code`, `error_kind`, `matbao.env`, `component`, `product_id`, `matbao.api_code`, `hook`, `route`), với `site` là host của site, và MUST NOT mang thông tin request, user hay server name.

#### Scenario: Extra tag dropped
- **WHEN** code plugin gắn một tag ngoài danh sách cho phép
- **THEN** event nhận được không có tag đó nhưng có tag `site`

#### Scenario: New filter tags kept
- **WHEN** event needs-attention mang tag `product_id` = 55 và `matbao.api_code` = 306
- **THEN** event nhận được giữ cả hai tag với giá trị đó

#### Scenario: Hook and route tags kept
- **WHEN** event mang tag `hook` = `woocommerce_checkout_create_order` và `route` = `invoices.check_status`
- **THEN** event nhận được giữ cả hai tag với giá trị đó

#### Scenario: Filter wins over a new tag
- **WHEN** event mang tag `product_id` có giá trị 10 chữ số
- **THEN** tag vẫn có mặt nhưng giá trị là `[filtered]`

#### Scenario: No server name
- **WHEN** giám sát gửi một event lỗi
- **THEN** event không có `server_name`, `request` hay `user`

### Requirement: Monitoring never breaks invoicing
Lỗi của lớp giám sát (server chậm, server trả lỗi, DSN sai, thiếu extension, lỗi nội bộ) MUST NOT làm đổi kết quả hay ném lỗi ra luồng hóa đơn, checkout, route admin, hook của plugin, activation hay gỡ cài đặt. Mỗi lần gửi SHALL có timeout không quá 3 giây. Dữ liệu còn chờ gửi lúc kết thúc request SHALL được gửi sau khi response đã đóng khi PHP hỗ trợ `fastcgi_finish_request` hoặc `litespeed_finish_request`; khi không hỗ trợ, hệ thống SHALL gửi đồng bộ như trước. Hệ thống MUST NOT đóng response sớm khi không có dữ liệu chờ gửi.

#### Scenario: Monitoring internal error
- **WHEN** bộ lọc dữ liệu ném exception khi xử lý một event
- **THEN** event bị bỏ, luồng hóa đơn tiếp tục bình thường và `error_log` chỉ ghi tên class lỗi

#### Scenario: Pending logs on PHP-FPM
- **WHEN** một request REST của plugin kết thúc với log còn chờ gửi trên PHP-FPM
- **THEN** response được đóng trước khi gửi log tới server giám sát

#### Scenario: SAPI without finish request
- **WHEN** request kết thúc với log còn chờ gửi và PHP không có `fastcgi_finish_request` lẫn `litespeed_finish_request`
- **THEN** log được gửi đồng bộ như trước

#### Scenario: Nothing pending
- **WHEN** request kết thúc khi giám sát bật nhưng không có dữ liệu chờ gửi
- **THEN** hệ thống không gọi `fastcgi_finish_request` hay `litespeed_finish_request`

#### Scenario: Guard reporting fails
- **WHEN** một callback checkout ném exception và việc gửi event cho nó thất bại vì lỗi nội bộ
- **THEN** checkout nhận đúng exception của callback, không phải lỗi của lớp giám sát

### Requirement: Send backoff
Khi một lần gửi thất bại (lỗi kết nối, timeout hoặc HTTP ngoài 2xx), hệ thống SHALL ngừng gửi trong phần còn lại của request đó và trong các request bắt đầu trong 60 giây sau. Với HTTP 429 có `Retry-After` là số giây nguyên dương, thời gian ngừng SHALL theo `Retry-After` và tối đa 600 giây; `Retry-After` thiếu hoặc không hợp lệ SHALL dùng 60 giây. Dữ liệu phát sinh trong thời gian ngừng SHALL bị bỏ.

#### Scenario: Next request during backoff
- **WHEN** một lần gửi trả 503 và 30 giây sau một action khác của plugin gặp lỗi
- **THEN** action sau không gửi request nào tới server giám sát

#### Scenario: After backoff
- **WHEN** một lần gửi trả 503 và 61 giây sau một action khác gặp lỗi
- **THEN** action sau gửi event bình thường

#### Scenario: Rate limited with Retry-After
- **WHEN** server trả 429 với `Retry-After: 120`
- **THEN** không có request nào được gửi trong 120 giây tiếp theo

#### Scenario: Retry-After too long
- **WHEN** server trả 429 với `Retry-After: 99999`
- **THEN** việc gửi được nối lại sau 600 giây

#### Scenario: Server down
- **WHEN** server giám sát không phản hồi và action tạo nháp chạy với một lỗi Mắt Bão
- **THEN** hóa đơn vẫn được ghi lỗi và lên lịch retry như khi giám sát tắt, và trong cùng request có tối đa một lần thử gửi

#### Scenario: Missing mbstring
- **WHEN** PHP không có `ext-mbstring` và giám sát được bật
- **THEN** giám sát coi như tắt và plugin hoạt động bình thường

### Requirement: Invoice context on needs-attention events
Khi giám sát bật, event needs-attention SHALL mang context `invoice` gồm mã đơn, ID hóa đơn, mã tham chiếu, trạng thái, mã lỗi, nhãn lỗi, hướng dẫn xử lý, lý do lưu trên hóa đơn và `admin_path`. `admin_path` SHALL là đường dẫn sửa đơn không có scheme, host và fragment, chỉ giữ các query parameter `page`, `action`, `id`, `post`. Mọi giá trị context SHALL đi qua bộ lọc dữ liệu nhạy cảm; khi bộ lọc che một giá trị (ví dụ ID dài 10 hoặc 12 chữ số), bộ lọc được ưu tiên.

#### Scenario: Invoice context present
- **WHEN** đơn 901399 dừng với `line_tax_rate_count`
- **THEN** event có context `invoice` với `order_id` 901399, hướng dẫn xử lý và `admin_path` bắt đầu bằng `/`

#### Scenario: Admin path without sensitive parameters
- **WHEN** URL sửa đơn của site có thêm `_wpnonce` và fragment
- **THEN** `admin_path` chỉ có path cùng `page`, `action`, `id` hoặc `post`, không có `_wpnonce` hay fragment

#### Scenario: Alert without failure detail
- **WHEN** recovery sweep không xếp được hàng đợi và hóa đơn dừng hẳn với `queue_failed`
- **THEN** event có context `invoice` và không có context `line` hay `matbao`

#### Scenario: Context building fails
- **WHEN** dựng context `invoice` ném exception
- **THEN** trạng thái, mã lỗi và lịch retry của hóa đơn giống như khi giám sát tắt

### Requirement: Line context on line data errors
Khi lỗi dữ liệu theo dòng phát sinh trong cùng request với event needs-attention, event SHALL mang context `line` với thông tin dòng mà lỗi mang theo (xem draft-invoice-creation) và tag `product_id` khi dòng có sản phẩm. Context `line` SHALL đi qua bộ lọc dữ liệu nhạy cảm.

#### Scenario: Tax rate count error on a product line
- **WHEN** dòng sản phẩm (product 55, SKU `AO-01`) mang hai thuế suất và hóa đơn dừng với `line_tax_rate_count`
- **THEN** event có context `line` với product 55, SKU `AO-01` và hai ID thuế suất, và tag `product_id` = 55

#### Scenario: Product name equals buyer name
- **WHEN** tên dòng hàng gây lỗi trùng tên người mua của đơn
- **THEN** context `line` của event có tên đó thay bằng `[filtered]`

### Requirement: Mat Bao context on Mat Bao errors
Khi lỗi Mắt Bão phát sinh trong cùng request với event needs-attention, event SHALL mang context `matbao` (loại lỗi, HTTP status, mã lỗi API, request đã tới Mắt Bão hay chưa, có tự retry hay không) và tag `matbao.api_code` khi Mắt Bão trả mã lỗi.

#### Scenario: Mat Bao rejection
- **WHEN** create-invoice nhận phần tử data có `errorCode` 306 và hóa đơn dừng với `matbao_api`
- **THEN** event có context `matbao` với loại `api`, mã 306, `target_sent` true và tag `matbao.api_code` = 306

### Requirement: Failure detail scoped to its order and code
Chi tiết của một lỗi (context `line` hoặc `matbao`) MUST NOT gắn vào event của đơn khác hoặc của mã lỗi khác.

#### Scenario: Detail does not leak to another order
- **WHEN** recovery sweep xử lý đơn A lỗi dữ liệu theo dòng rồi đơn B dừng với `matbao_http`
- **THEN** event của đơn B không có context `line` của đơn A

#### Scenario: Post-draft warning during a failure
- **WHEN** một cảnh báo `order_amounts_changed` phát trong lúc đang xử lý chi tiết lỗi `line_tax_rate_count`
- **THEN** event của cảnh báo đó không có context `line`

### Requirement: Monitoring events for abnormal Mat Bao status
Khi giám sát bật, hệ thống SHALL gửi một event mức `warning` cho mỗi alert trạng thái Mắt Bão bất thường mới, giống event của alert cần xử lý khác: message `Hóa đơn cần xử lý: <nhãn lỗi> – Đơn #<order_id>`, tag `error_code` là `matbao_sign_failed`, `matbao_not_eligible` hoặc `matbao_draft_deleted`, và fingerprint theo `error_code`. Event MUST NOT chứa ghi chú CQT. Lỗi tra cứu trong đồng bộ trạng thái SHALL chỉ được ghi thành log có cấu trúc mức warning, không thành event lỗi.

#### Scenario: Sign error event
- **WHEN** hóa đơn của đơn 901399 chuyển sang Lỗi ký
- **THEN** server giám sát nhận đúng một event `warning` có tag `error_code` = `matbao_sign_failed` và tag `order_id` = 901399

#### Scenario: Lookup failure during sync
- **WHEN** một lượt đồng bộ gặp HTTP 503 từ Mắt Bão
- **THEN** server giám sát nhận một log mức warning và không nhận event lỗi nào

### Requirement: Admin route failures reported
Khi giám sát bật, mỗi lỗi Mắt Bão hoặc Lark mà một route admin của plugin bắt và trả thành thông báo lỗi SHALL tạo một event mức `warning` có stacktrace, tag `component` = `admin`, tag `route` là khóa cố định của thao tác (`invoices.check_status`, `invoices.resend_lost_draft`, `invoices.resend_template_change`, `settings.test_matbao`, `settings.list_templates`, `settings.save_template`, `settings.test_lark`), tag `error_kind` (loại lỗi Mắt Bão, hoặc `lark`) và tag `matbao.api_code` khi Mắt Bão trả mã lỗi, gom theo fingerprint gồm nguồn, `route` và loại lỗi. Khi route thao tác trên một đơn, giá trị người mua đã biết của đơn đó SHALL được che trong event. Response của route MUST giống hệt khi giám sát tắt.

#### Scenario: Status check fails on Mat Bao
- **WHEN** giám sát bật, Administrator bấm tra cứu trạng thái và Mắt Bão trả HTTP 503
- **THEN** server giám sát nhận một event `warning` có tag `component` = `admin`, `route` = `invoices.check_status`, `error_kind` = `http`, và Administrator thấy cùng thông báo lỗi như khi giám sát tắt

#### Scenario: Same failure twice groups together
- **WHEN** Administrator bấm tra cứu trạng thái hai lần trên hai hóa đơn khác nhau và cả hai lần Mắt Bão trả HTTP 503
- **THEN** hai event có cùng fingerprint

#### Scenario: Admin route error echoes the buyer
- **WHEN** Administrator bấm tra cứu trạng thái và lỗi Mắt Bão có message chứa địa chỉ người mua của đơn đó
- **THEN** event nhận được không chứa địa chỉ đó

#### Scenario: Lark test fails
- **WHEN** giám sát bật và gửi tin thử Lark bị Lark từ chối
- **THEN** server giám sát nhận một event `warning` có tag `route` = `settings.test_lark`, `error_kind` = `lark` và event không chứa URL hay secret webhook

#### Scenario: Admin route while monitoring is off
- **WHEN** giám sát tắt và Administrator bấm test kết nối Mắt Bão khi Mắt Bão từ chối đăng nhập
- **THEN** không có request nào tới server giám sát và thông báo lỗi giữ nguyên

### Requirement: Plugin hook failures reported
Khi giám sát bật, exception không lường trước ném ra từ một callback WordPress/WooCommerce mà plugin đăng ký cho checkout (Classic và Blocks), trường đơn vị sản phẩm, bộ lọc danh sách đơn, exporter/eraser dữ liệu cá nhân và bộ lọc response REST đơn hàng SHALL tạo một issue mức `error` có stacktrace, tag `component` = `hook` và tag `hook` là tên hook, rồi exception SHALL được ném lại nguyên vẹn để WordPress/WooCommerce xử lý như trước. Nếu exception đó sau này cũng được báo bởi đường khác (ví dụ action Action Scheduler thất bại), hai event được chấp nhận.

#### Scenario: Unexpected exception while saving the checkout request
- **WHEN** giám sát bật và lưu yêu cầu xuất hóa đơn vào đơn trong checkout Blocks ném một exception không lường trước
- **THEN** server giám sát nhận một issue có tag `hook` = `woocommerce_store_api_checkout_update_order_from_request` và checkout nhận đúng exception đó như khi giám sát tắt

#### Scenario: Hook succeeds
- **WHEN** giám sát bật và callback hook của plugin chạy không lỗi
- **THEN** không có request nào tới server giám sát do callback đó

### Requirement: Intentional checkout validation not reported
Lỗi dữ liệu người mua không hợp lệ mà checkout Classic hoặc Blocks cố ý báo cho người mua MUST NOT tạo event, và message của nó MUST NOT được gửi tới server giám sát.

#### Scenario: Invalid buyer data at checkout
- **WHEN** giám sát bật và người mua tick yêu cầu xuất hóa đơn với mã số thuế sai định dạng ở checkout Classic
- **THEN** checkout hiện lỗi như trước và không có event nào được gửi

#### Scenario: Invalid buyer data in Blocks checkout
- **WHEN** giám sát bật và checkout Blocks nhận yêu cầu xuất hóa đơn thiếu tên công ty cho người mua doanh nghiệp
- **THEN** Store API trả 400 với message như trước và không có event nào được gửi

### Requirement: Buyer values redacted in hook failures
Khi callback hook xử lý một đơn (kể cả đơn đang tạo trong checkout), giá trị người mua đã biết của đơn đó và các trường xuất hóa đơn người mua vừa gửi lên (tên công ty, mã số thuế, số CCCD) SHALL được che trong event. Khi exporter hoặc eraser dữ liệu cá nhân thất bại, địa chỉ email được yêu cầu SHALL được che trong event.

#### Scenario: Exception echoes the buyer at checkout
- **WHEN** callback checkout ném exception có message chứa email và tên công ty người mua vừa nhập
- **THEN** event nhận được không chứa các giá trị đó

#### Scenario: Eraser fails
- **WHEN** eraser dữ liệu cá nhân của plugin ném exception có message chứa email được yêu cầu xóa
- **THEN** event nhận được không chứa email đó

### Requirement: Schema installation failures reported
Khi giám sát bật, hệ thống SHALL tạo một issue mức `error` với tag `component` = `lifecycle` và tag `hook` = `activate` (activation) hoặc `upgrade` (nâng cấp lúc tải plugin) khi cài hoặc nâng cấp bảng ném exception, hoặc khi sau đó một bảng của plugin vẫn không tồn tại; trường hợp thiếu bảng SHALL gom theo fingerprint `lifecycle`, `schema_missing` và context nêu tên bảng thiếu. Kết quả activation và nâng cấp (kể cả exception được ném ra) SHALL giống khi giám sát tắt.

#### Scenario: Table missing after upgrade
- **WHEN** giám sát bật, phiên bản schema thay đổi và sau khi cài bảng, bảng attempt vẫn không tồn tại
- **THEN** server giám sát nhận một issue `error` có tag `component` = `lifecycle`, `hook` = `upgrade` và context nêu bảng attempt

#### Scenario: Install throws during activation
- **WHEN** giám sát bật và cài bảng ném exception khi kích hoạt plugin
- **THEN** server giám sát nhận một issue có tag `hook` = `activate` và exception vẫn được ném ra như khi giám sát tắt

#### Scenario: Install throws during upgrade
- **WHEN** giám sát bật, phiên bản schema thay đổi và cài bảng ném exception lúc tải plugin
- **THEN** server giám sát nhận một issue có tag `hook` = `upgrade` và exception vẫn được ném ra như khi giám sát tắt

#### Scenario: Upgrade while monitoring is off
- **WHEN** giám sát tắt và phiên bản schema thay đổi
- **THEN** bảng được cài như trước, không có truy vấn kiểm tra bảng và không có request nào tới server giám sát

### Requirement: Uninstall failures reported
Khi giám sát bật và thư mục `vendor/` có mặt, gỡ cài đặt ném exception SHALL tạo một issue mức `error` với tag `component` = `lifecycle`, `hook` = `uninstall`, rồi exception SHALL được ném lại. Cấu hình giám sát SHALL được đọc trước khi gỡ cài đặt xóa DSN. Khi thiếu `vendor/` hoặc giám sát tắt, gỡ cài đặt SHALL chạy như hiện nay, MUST NOT nạp SDK và MUST NOT gửi gì. Sau gỡ cài đặt, hệ thống MUST NOT để lại option trạng thái tạm ngừng gửi.

#### Scenario: Uninstall fails after deleting the DSN
- **WHEN** giám sát bật và gỡ cài đặt ném exception sau bước xóa credential
- **THEN** server giám sát vẫn nhận một issue có tag `hook` = `uninstall`, và exception vẫn được ném ra như khi giám sát tắt

#### Scenario: Uninstall without vendor
- **WHEN** plugin bị xóa trên site không có thư mục `vendor/`
- **THEN** gỡ cài đặt chạy như hiện nay và không có request nào tới server giám sát

#### Scenario: Uninstall with monitoring off
- **WHEN** plugin bị xóa khi giám sát tắt
- **THEN** không class nào của Sentry SDK được nạp và không có request nào tới server giám sát

#### Scenario: Send fails during a failed uninstall
- **WHEN** gỡ cài đặt ném exception và server giám sát trả 503 cho event đó
- **THEN** option trạng thái tạm ngừng gửi không còn trong database sau gỡ cài đặt

### Requirement: Repeated customer PDF download failures reported
Khi giám sát bật, hệ thống SHALL đếm theo cặp đơn và lý do các lần tải PDF hóa đơn của khách thất bại vì tra cứu lại không xác nhận được hóa đơn (lý do `recheck_<kết quả>`), vì không dựng được client Mắt Bão (`no_client`) hoặc vì Mắt Bão lỗi khi tải (`download_<loại lỗi>`), trong cửa sổ 24 giờ tính từ lần thất bại đầu. Khi số lần đạt 3, hệ thống SHALL gửi đúng một event mức `warning` với tag `component` = `customer_pdf`, `order_id`, `error_kind` là lý do, gom theo fingerprint gồm `pdf-download` và lý do. Khi giám sát tắt, hệ thống MUST NOT lưu bộ đếm.

#### Scenario: Third failure raises an issue
- **WHEN** khách tải PDF của đơn 901399 thất bại 3 lần trong 2 giờ vì Mắt Bão trả HTTP 503
- **THEN** server giám sát nhận đúng một event `warning` có tag `order_id` = 901399 và `error_kind` = `download_http`, và mỗi lần khách vẫn thấy thông báo lỗi chung

#### Scenario: Fourth failure in the window
- **WHEN** lần tải thứ 4 của cùng đơn thất bại cùng lý do trong cùng cửa sổ 24 giờ
- **THEN** không có event mới nào được gửi

#### Scenario: Different reasons counted apart
- **WHEN** đơn 901399 thất bại 2 lần vì Mắt Bão lỗi khi tải và 1 lần vì tra cứu lại không xác nhận
- **THEN** không có event nào được gửi

#### Scenario: Window expired
- **WHEN** lần thất bại thứ 3 xảy ra sau 25 giờ kể từ lần đầu
- **THEN** không có event nào được gửi và bộ đếm bắt đầu lại từ 1

#### Scenario: Missing client counted
- **WHEN** không có thông tin kết nối Mắt Bão dùng được và khách tải PDF của đơn 901399 thất bại 3 lần
- **THEN** server giám sát nhận một event có `error_kind` = `no_client`

#### Scenario: Counter not stored while off
- **WHEN** giám sát tắt và khách tải PDF thất bại vì Mắt Bão lỗi
- **THEN** không có transient đếm lỗi tải PDF nào được tạo

### Requirement: PDF failure counting excludes access and state refusals
Lần tải PDF bị từ chối vì chưa đăng nhập, nonce sai, không phải chủ đơn, hóa đơn không ở trạng thái đã phát hành, hoặc bản ghi đọc lại sau tra cứu đã đổi mã hóa đơn, không còn đã phát hành hay thiếu mã tra cứu MUST NOT được đếm. Event lỗi tải PDF MUST NOT chứa PDF, base64, mã tra cứu hay body phản hồi Mắt Bão.

#### Scenario: Unauthorized attempts not counted
- **WHEN** một khách khác mở link tải PDF của đơn 901399 ba lần
- **THEN** không có event nào được gửi

#### Scenario: Lookup code never sent
- **WHEN** event lỗi tải PDF lặp lại được gửi cho một hóa đơn có mã tra cứu
- **THEN** event không chứa mã tra cứu đó

### Requirement: Breadcrumb sources
Khi giám sát bật, hệ thống SHALL ghi breadcrumb cho mỗi log có cấu trúc (category `log`, cùng message và attribute) và cho các bước của một lần chạy workflow tạo nháp (category `invoice.workflow`): thắng claim, dựng xong payload (số dòng), mỗi request Mắt Bão (path không có query, HTTP status, mã lỗi API, loại lỗi) và lên lịch retry (lần thứ N, độ trễ). Event gửi sau đó trong cùng lần xử lý SHALL mang các breadcrumb này. Khi giám sát tắt, ghi breadcrumb MUST NOT nạp SDK.

#### Scenario: Needs-attention event shows the steps
- **WHEN** lần thử cuối của đơn 901399 nhận HTTP 503 từ Mắt Bão và hóa đơn chuyển `needs_attention`
- **THEN** event needs-attention mang breadcrumb claim, payload, request Mắt Bão có status 503 và chuyển trạng thái của lần chạy đó, và không có breadcrumb của lần thử trước

#### Scenario: Status change becomes a breadcrumb
- **WHEN** hóa đơn chuyển từ `pending` sang `sending` rồi một exception không lường trước xảy ra
- **THEN** event lỗi mang breadcrumb `invoice status changed` với `from` = `pending` và `to` = `sending`

#### Scenario: Retry scheduled
- **WHEN** lần thử đầu của đơn 901399 nhận HTTP 503 và một exception không lường trước xảy ra sau khi lên lịch retry trong cùng lần chạy
- **THEN** event lỗi mang breadcrumb retry với lần thứ 1 và độ trễ

### Requirement: Breadcrumb content filtered
Breadcrumb MUST NOT chứa request body, response body, header, token, mã tra cứu hay URL webhook Lark, và SHALL đi qua bộ lọc dữ liệu nhạy cảm cả lúc được ghi (với giá trị người mua của đơn đang xử lý) lẫn lúc event được gửi. Mỗi event SHALL mang tối đa 50 breadcrumb gần nhất.

#### Scenario: Buyer value in a breadcrumb
- **WHEN** một breadcrumb được ghi trong context của đơn với data chứa địa chỉ người mua của đơn đó
- **THEN** event nhận được có địa chỉ đó thay bằng `[filtered]` trong breadcrumb

#### Scenario: Pattern in breadcrumb message
- **WHEN** một breadcrumb có message chứa email và `Bearer abc.def`
- **THEN** breadcrumb trong event nhận được có cả hai thay bằng `[filtered]`

#### Scenario: Breadcrumb limit
- **WHEN** 60 breadcrumb được ghi trước một event
- **THEN** event mang đúng 50 breadcrumb gần nhất

### Requirement: Breadcrumbs scoped to their order
Breadcrumb ghi trong lúc xử lý một đơn MUST NOT xuất hiện trong event của đơn khác. Hệ thống SHALL xóa breadcrumb đã ghi khi bắt đầu xử lý một đơn khác đơn trước đó và khi bắt đầu một action Action Scheduler của plugin, nên breadcrumb không nối qua các action retry. Event của đơn đang xử lý, kể cả event của action thất bại được gửi sau khi exception rời khỏi xử lý đơn, SHALL vẫn mang breadcrumb của đơn đó. Event không thuộc đơn nào (ví dụ lỗi recovery sweep) có thể mang breadcrumb đã lọc của đơn xử lý ngay trước trong cùng action.

#### Scenario: Two orders in one batch
- **WHEN** Action Scheduler chạy action tạo nháp của đơn A rồi đơn B trong cùng một request và đơn B dừng với `matbao_http`
- **THEN** event của đơn B không có breadcrumb nào ghi trong lúc xử lý đơn A

#### Scenario: Action failure keeps its breadcrumbs
- **WHEN** action tạo nháp của đơn 901399 ném exception ra Action Scheduler sau khi đã thắng claim
- **THEN** event lỗi của action có breadcrumb claim của đơn 901399
