## ADDED Requirements

### Requirement: Database spans without values
Khi một transaction đang mở, hệ thống SHALL tạo một span `db.sql.query` cho mỗi truy vấn mà kho hóa đơn của plugin thực hiện, description là template SQL gồm tên bảng thật và placeholder `%d`/`%s` ở vị trí giá trị, data chỉ gồm `db.system` và `db.operation`. Span DB MUST NOT chứa giá trị truy vấn. Hệ thống MUST NOT tạo span cho truy vấn của WordPress, WooCommerce hay plugin khác.

#### Scenario: Claim query traced as a template
- **WHEN** action tạo nháp của đơn 901399 claim hóa đơn ID 57 với tỉ lệ lấy mẫu 1.0
- **THEN** transaction có span `db.sql.query` với description `UPDATE wp_einvoice_matbao_invoice SET status = %s, updated_at = %s WHERE id = %d AND status = %s` và không span nào chứa `901399` hay `57`

#### Scenario: Repeated query has one shape
- **WHEN** recovery sweep đọc lịch sử attempt của 8 hóa đơn trong một lần chạy
- **THEN** 8 span DB tương ứng có cùng description `SELECT * FROM wp_einvoice_matbao_attempt WHERE invoice_id = %d ORDER BY id`

#### Scenario: WooCommerce query not traced
- **WHEN** action tạo nháp đọc đơn hàng qua `wc_get_order`
- **THEN** transaction không có span DB cho các truy vấn của WooCommerce

### Requirement: Database span values filtered
Trước khi gửi, description của span có op bắt đầu bằng `db` SHALL được chuẩn hóa: mọi literal số đứng riêng (token chỉ gồm chữ số, có thể có phần thập phân) SHALL thành `%d`; description chứa literal trong nháy đơn hoặc nháy kép SHALL bị thay toàn bộ bằng `[filtered]`. Tên bảng và tên cột có chữ số bên trong SHALL giữ nguyên.

#### Scenario: Prepared SQL never sent
- **WHEN** code plugin tạo một span `db.sql.query` có description `SELECT * FROM wp_x WHERE email = 'a@b.vn'`
- **THEN** span nhận được có description `[filtered]`

#### Scenario: Numeric value never sent
- **WHEN** code plugin tạo một span `db.sql.query` có description `SELECT * FROM wp2_x WHERE id = 901399 LIMIT 100`
- **THEN** span nhận được có description `SELECT * FROM wp2_x WHERE id = %d LIMIT %d`

### Requirement: Queue latency and retries
Khi giám sát bật, transaction của action Action Scheduler thuộc group `einvoice-matbao` SHALL mang data `queue.latency_ms`: số mili giây nguyên từ thời điểm action đến hạn tới lúc bắt đầu chạy, không âm. Transaction của action tạo nháp SHALL mang thêm data `queue.retry_count`: số lần thử đã thất bại của hóa đơn trong chu kỳ retry hiện tại, tính trước lần chạy này.

#### Scenario: Late retry
- **WHEN** hóa đơn của đơn 901399 đã thất bại 2 lần thử trong chu kỳ hiện tại, action tạo nháp kế tiếp đến hạn lúc 10:00:00 và bắt đầu chạy lúc 10:00:04
- **THEN** transaction `einvoice_matbao_create_draft` có `queue.latency_ms` từ 4000 tới dưới 5500 và `queue.retry_count` = 2

### Requirement: Queue latency metric
Khi giám sát bật, hệ thống SHALL gửi metric `einvoice.queue.latency` (distribution, đơn vị `millisecond`, attribute `hook`) với giá trị bằng `queue.latency_ms` cho mỗi lần chạy action Action Scheduler thuộc group `einvoice-matbao`, kể cả khi transaction không được lấy mẫu.

#### Scenario: Latency metric without sampling
- **WHEN** tỉ lệ lấy mẫu là 0 và action recovery sweep chạy trễ 1 giây
- **THEN** không có transaction nào được gửi nhưng server nhận metric `einvoice.queue.latency` với attribute `hook` = `einvoice_matbao_recover_stuck_invoices`

### Requirement: Request path tracing
Khi giám sát bật, hệ thống SHALL tạo một transaction op `function.wp_hook`, tên là tên hook, chỉ bao code của plugin trong các callback: lưu yêu cầu xuất hóa đơn ở checkout Classic và Blocks, kiểm tra thay đổi đơn sau khi lưu (`woocommerce_update_order`), hoàn thành đơn (`woocommerce_order_status_completed`) và bộ lọc danh sách đơn. Lấy mẫu SHALL theo tỉ lệ lấy mẫu request path và được quyết định trước khi nạp SDK; tỉ lệ 0 MUST NOT nạp SDK chỉ vì các callback này chạy.

#### Scenario: Checkout sampled
- **WHEN** tỉ lệ lấy mẫu request path là 1.0 và người mua đặt hàng ở checkout Classic trên PHP-FPM
- **THEN** server nhận một transaction tên `woocommerce_checkout_create_order` op `function.wp_hook`

#### Scenario: Request rate zero
- **WHEN** tỉ lệ lấy mẫu request path là 0, giám sát bật và người mua đặt hàng ở checkout Blocks
- **THEN** không có transaction `woocommerce_store_api_checkout_update_order_from_request` nào được gửi và không class nào của Sentry SDK được nạp do checkout

#### Scenario: Blocks checkout sampled
- **WHEN** tỉ lệ lấy mẫu request path là 1.0 và người mua đặt hàng ở checkout Blocks trên PHP-FPM
- **THEN** server nhận một transaction tên `woocommerce_store_api_checkout_update_order_from_request` op `function.wp_hook`

### Requirement: Request path nested in a plugin transaction
Khi một callback của `Request path tracing` chạy bên trong transaction đang mở của plugin (action Action Scheduler hoặc route REST), hệ thống SHALL tạo một span con tên là tên hook thay vì transaction mới và MUST NOT lấy mẫu lại: span được gửi khi và chỉ khi transaction ngoài được lấy mẫu.

#### Scenario: Nested in a REST request
- **WHEN** Administrator gửi lại hóa đơn qua route của plugin và việc đó lưu đơn, chạy `woocommerce_update_order`
- **THEN** transaction của route có span con `woocommerce_update_order` và không có transaction `woocommerce_update_order` riêng

#### Scenario: Independent of the action sample rate
- **WHEN** `traces_sample_rate` là 1.0, tỉ lệ lấy mẫu request path là 0 và đơn hàng được lưu trong admin
- **THEN** không có transaction `woocommerce_update_order` nào được gửi

#### Scenario: Nested in an unsampled REST request
- **WHEN** `traces_sample_rate` là 0, tỉ lệ lấy mẫu request path là 1.0 và Administrator gửi lại hóa đơn qua route của plugin làm chạy `woocommerce_update_order`
- **THEN** không có transaction nào được gửi

### Requirement: Request path data sent after the response
Transaction request path và metric phát sinh trong nó MUST NOT được gửi trước khi response đã đóng. Hệ thống SHALL giữ chúng tới cuối request (tối đa 10 transaction mỗi request) và chỉ gửi sau khi đóng được response bằng `fastcgi_finish_request` hoặc `litespeed_finish_request`. Khi SAPI không hỗ trợ cả hai, hệ thống SHALL bỏ chúng; event lỗi, log, check-in và metric phát sinh ngoài transaction request path SHALL vẫn được gửi như requirement `Monitoring never breaks invoicing` quy định.

#### Scenario: Checkout on PHP-FPM
- **WHEN** checkout được lấy mẫu trên PHP-FPM
- **THEN** response của checkout được đóng trước khi transaction được gửi tới server giám sát

#### Scenario: Checkout on mod_php
- **WHEN** checkout được lấy mẫu trên SAPI không có `fastcgi_finish_request` lẫn `litespeed_finish_request`
- **THEN** không có transaction nào được gửi và checkout không chờ request nào tới server giám sát

#### Scenario: At most ten held transactions
- **WHEN** một request trên PHP-FPM lưu 12 đơn hàng với tỉ lệ lấy mẫu request path 1.0
- **THEN** server nhận đúng 10 transaction `woocommerce_update_order` từ request đó

#### Scenario: Held while another transaction closes
- **WHEN** trong cùng request, một transaction request path được giữ rồi một action Action Scheduler của plugin chạy xong trước khi response đóng
- **THEN** transaction của action được gửi nhưng transaction request path chỉ được gửi sau khi response đóng

#### Scenario: Held transaction keeps its own timing
- **WHEN** một callback checkout được lấy mẫu chạy 50 ms và request còn chạy thêm 2 giây trước khi kết thúc
- **THEN** transaction nhận được có thời lượng dưới 1 giây và trace ID trong header envelope trùng trace ID của transaction

#### Scenario: Error still reported on mod_php
- **WHEN** trên SAPI không có finish-request, callback checkout được lấy mẫu ném exception không lường trước
- **THEN** server nhận issue của exception đó, còn transaction request path bị bỏ

### Requirement: Invoice outcome metrics
Khi giám sát bật, hệ thống SHALL gửi qua client riêng của plugin, không lấy mẫu, counter `einvoice.invoice.created` (giá trị 1) mỗi khi hóa đơn chuyển sang `draft_created` và counter `einvoice.invoice.failed` (giá trị 1, attribute `error_code`) mỗi khi một lỗi hóa đơn được ghi. Metric SHALL mang trace ID của transaction đang mở khi có. Khi giám sát tắt, ghi metric MUST NOT nạp SDK.

#### Scenario: Draft created counted
- **WHEN** action tạo nháp của đơn 901399 tạo nháp thành công với tỉ lệ lấy mẫu 0
- **THEN** server nhận metric `einvoice.invoice.created` giá trị 1

#### Scenario: Failure counted by error code
- **WHEN** create-invoice trả HTTP 400 và hóa đơn được ghi lỗi `matbao_http`
- **THEN** server nhận metric `einvoice.invoice.failed` với attribute `error_code` = `matbao_http`

#### Scenario: Metrics while off
- **WHEN** giám sát tắt và action tạo nháp chạy xong một đơn
- **THEN** không class nào của Sentry SDK được nạp và không có request nào tới server giám sát

### Requirement: Mat Bao latency metric
Khi giám sát bật, hệ thống SHALL gửi, không lấy mẫu, một distribution `einvoice.matbao.request.duration` (đơn vị `millisecond`) cho mỗi HTTP request tới Mắt Bão, với attribute `endpoint` là path không có query và `status_class` là lớp HTTP status (`2xx`, `3xx`, `4xx`, `5xx`) hoặc `transport` khi request không hoàn tất. Metric SHALL mang trace ID của transaction đang mở khi có.

#### Scenario: Create-invoice latency
- **WHEN** action tạo nháp gọi create-invoice thành công với tỉ lệ lấy mẫu 0
- **THEN** server nhận metric `einvoice.matbao.request.duration` với `endpoint` = `/api/invoice/create-invoice` và `status_class` = `2xx`

#### Scenario: Transport failure latency
- **WHEN** request tới Mắt Bão hết thời gian chờ
- **THEN** server nhận metric `einvoice.matbao.request.duration` với `status_class` = `transport`

#### Scenario: Metric in the action trace
- **WHEN** action tạo nháp được lấy mẫu và gọi create-invoice
- **THEN** metric `einvoice.matbao.request.duration` mang trace ID của transaction `einvoice_matbao_create_draft`

### Requirement: Metric attribute allowlist
Metric SHALL mang `sentry.environment`, `sentry.release`, `site` và chỉ thêm các attribute `error_code`, `endpoint`, `status_class` và `hook`, mỗi attribute chỉ nhận giá trị trong tập đóng của nó (xem `Metric attribute values`). Metric MUST NOT mang thông tin user, server name, mã đơn hay ID hóa đơn.

#### Scenario: Extra attribute dropped
- **WHEN** code plugin ghi metric kèm attribute `order_id` = 901399
- **THEN** metric nhận được không có attribute `order_id`

#### Scenario: No user or server data
- **WHEN** giám sát gửi một metric
- **THEN** metric không có attribute `user.id`, `user.email`, `user.name` hay `server.address`

### Requirement: Metric attribute values
Giá trị hợp lệ của attribute metric: `error_code` là một mã lỗi hóa đơn của plugin; `endpoint` là một trong `/api/auth/login`, `/api/invoice/templates`, `/api/invoice/create-invoice`, `/api/invoice/invoice-detail-batch`, `/api/invoice/download-invoice`; `status_class` là `2xx`, `3xx`, `4xx`, `5xx` hoặc `transport`; `hook` là một action Action Scheduler của plugin. Giá trị khác SHALL thành `other`.

#### Scenario: Unknown error code
- **WHEN** metric `einvoice.invoice.failed` được ghi với `error_code` là email người mua
- **THEN** metric nhận được có `error_code` = `other`

#### Scenario: Unknown endpoint
- **WHEN** metric latency Mắt Bão được ghi cho path `/api/invoice/0312345678-001`
- **THEN** metric nhận được có `endpoint` = `other`

### Requirement: Status sync cron monitor
Khi giám sát bật, mỗi lần chạy action định kỳ `einvoice_matbao_status_sync` SHALL gửi check-in `in_progress` lúc bắt đầu và `ok` (chạy xong) hoặc `error` (ném exception) kèm thời gian chạy lúc kết thúc, tới monitor `einvoice-matbao-status-sync-<host>-<hash>` kèm lịch 1 giờ. `<host>` và `<hash>` như slug recovery sweep, riêng `<host>` tối đa 12 ký tự. Action chạy lại của đồng bộ trạng thái MUST NOT gửi check-in. Slug recovery sweep SHALL giữ nguyên.

#### Scenario: Sync runs
- **WHEN** action `einvoice_matbao_status_sync` chạy xong không lỗi trên site `shop.example.vn`
- **THEN** server nhận check-in `in_progress` rồi `ok` kèm thời gian chạy cho monitor `einvoice-matbao-status-sync-shop-example-<hash>` với `<hash>` là 8 ký tự hex đầu của sha1("shop.example.vn"), và check-in đầu mang cấu hình lịch 1 giờ

#### Scenario: Sync fails
- **WHEN** action `einvoice_matbao_status_sync` ném exception ra Action Scheduler
- **THEN** server nhận check-in `error` cho monitor status sync

#### Scenario: Lookup errors still ok
- **WHEN** một lượt đồng bộ gặp HTTP 503 từ Mắt Bão và action chạy xong không ném exception
- **THEN** server nhận check-in `ok` cho monitor status sync

#### Scenario: Sync retry action has no check-in
- **WHEN** action chạy lại của đồng bộ trạng thái (khác action định kỳ) chạy
- **THEN** không có check-in nào cho monitor status sync

#### Scenario: Status sync slug length
- **WHEN** host của site dài 80 ký tự
- **THEN** slug monitor status sync dài không quá 50 ký tự và vẫn kết thúc bằng hash của host

### Requirement: Send budget at shutdown
Tổng thời gian gửi dữ liệu còn chờ lúc kết thúc request (log, metric, transaction đã giữ lại) MUST NOT vượt 3 giây, với mọi loại request. Các lần gửi khác giữ timeout tối đa 3 giây mỗi lần. Hệ thống SHALL gửi theo thứ tự: log, rồi metric, rồi transaction đã giữ lại; khi hết budget, phần còn lại SHALL bị bỏ mà không mở trạng thái tạm ngừng gửi (xem `Send backoff`). Event lỗi và check-in SHALL vẫn được gửi ngay khi phát sinh.

#### Scenario: Slow server at shutdown
- **WHEN** request kết thúc với log, metric và hai transaction request path đang chờ, và mỗi lần gửi tới server mất 2 giây
- **THEN** tổng thời gian gửi lúc kết thúc request không quá 3 giây và các transaction không được gửi

#### Scenario: Budget exhausted is not a failure
- **WHEN** budget lúc kết thúc request hết trước khi gửi xong và 10 giây sau một action khác của plugin gặp lỗi
- **THEN** action sau gửi event bình thường

## MODIFIED Requirements

### Requirement: Monitoring settings form
Hệ thống SHALL cho Administrator trong tab `notifications` lưu công tắc bật/tắt, DSN, `traces_sample_rate` (số từ 0 đến 1, mặc định 1.0, áp dụng cho action Action Scheduler và route REST của plugin) và tỉ lệ lấy mẫu request path `request_sample_rate` (số từ 0 đến 1, mặc định 0.1, áp dụng cho các callback trong `Request path tracing`) qua route `POST einvoice-matbao/v1/settings/monitoring` với cùng kiểm soát truy cập của các route plugin khác. DSN SHALL hợp lệ khi có scheme http(s), public key và project id dạng số; dữ liệu sai SHALL bị từ chối với notice tiếng Việt và không ghi gì. Ô DSN để trống SHALL giữ DSN đã lưu.

#### Scenario: Save valid settings
- **WHEN** Administrator bật giám sát, nhập DSN `https://<key>@sentry.example.com/3` và tỉ lệ 0.5 rồi lưu
- **THEN** notice thành công hiện và cấu hình hiệu lực là bật, project 3, tỉ lệ 0.5

#### Scenario: Default request sample rate
- **WHEN** Administrator lưu form giám sát lần đầu mà không đổi tỉ lệ lấy mẫu request path
- **THEN** cấu hình hiệu lực có tỉ lệ lấy mẫu request path 0.1

#### Scenario: Request sample rate out of range
- **WHEN** Administrator lưu tỉ lệ lấy mẫu request path -0.1
- **THEN** notice lỗi hiện và tỉ lệ cũ giữ nguyên

### Requirement: wp-config constants override the UI
Hệ thống SHALL dùng hằng `EINVOICE_MATBAO_SENTRY_DSN` thay cho DSN trong UI khi hằng là một DSN hợp lệ; hằng được định nghĩa nhưng không hợp lệ SHALL bị bỏ qua (dùng DSN trong UI) và form SHALL cảnh báo hằng không hợp lệ. Hệ thống SHALL dùng hằng `EINVOICE_MATBAO_SENTRY_ENABLED` (boolean) thay cho công tắc UI khi hằng được định nghĩa. Hệ thống SHALL dùng hằng `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE` thay cho tỉ lệ lấy mẫu request path trong UI khi hằng là số từ 0 đến 1; hằng được định nghĩa nhưng không hợp lệ SHALL bị bỏ qua và form SHALL cảnh báo hằng không hợp lệ. Trường bị hằng ghi đè SHALL hiện chỉ đọc kèm nhãn "Đặt trong wp-config" và route lưu SHALL bỏ qua giá trị gửi lên cho trường đó.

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

#### Scenario: Request sample rate constant wins
- **WHEN** `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE` là 0 và UI lưu tỉ lệ request path 1.0
- **THEN** không có transaction request path nào được gửi và trường tỉ lệ request path trong form hiện chỉ đọc kèm nhãn "Đặt trong wp-config"

#### Scenario: Invalid request sample rate constant
- **WHEN** `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE` là `"cao"` và UI lưu tỉ lệ request path 0.2
- **THEN** cấu hình hiệu lực có tỉ lệ request path 0.2 và form cảnh báo hằng không hợp lệ

### Requirement: Performance tracing
Khi giám sát bật, hệ thống SHALL tạo một transaction cho mỗi lần chạy action Action Scheduler thuộc group `einvoice-matbao` và cho mỗi request tới route `einvoice-matbao/v1`, lấy mẫu theo `traces_sample_rate`. Trong transaction, hệ thống SHALL tạo span con cho mỗi HTTP request tới Mắt Bão và Lark ghi method, đường dẫn (Mắt Bão) hoặc nhãn `lark-webhook` (Lark), HTTP status và thời gian; span `function` cho các bước của workflow tạo nháp `invoice.claim` và `invoice.build_payload`; span `function` `lark.send` bao mỗi lần gửi tin Lark; và span DB theo `Database spans without values`. Description của span nội bộ SHALL là hằng chuỗi, không chứa ID hay dữ liệu đơn. Span MUST NOT chứa request body, response body, header hay URL webhook Lark. Action trong Action Scheduler thuộc plugin khác MUST NOT tạo transaction.

#### Scenario: Draft run traced
- **WHEN** action tạo nháp chạy, đăng nhập Mắt Bão rồi gọi create-invoice, với tỉ lệ lấy mẫu 1.0
- **THEN** server nhận một transaction tên `einvoice_matbao_create_draft` có span cho `/api/auth/login` và `/api/invoice/create-invoice`, span `invoice.claim`, span `invoice.build_payload` và ít nhất một span `db.sql.query`

#### Scenario: Lark send traced
- **WHEN** action tạo nháp được lấy mẫu tạo nháp thành công và gửi tin Lark tiến độ
- **THEN** transaction có span `lark.send` chứa span `POST lark-webhook`

#### Scenario: Sampling off
- **WHEN** tỉ lệ lấy mẫu là 0 và action tạo nháp chạy
- **THEN** không có transaction nào được gửi, nhưng lỗi vẫn được gửi thành issue

#### Scenario: Other plugin's action
- **WHEN** Action Scheduler chạy một action của WooCommerce
- **THEN** không có transaction nào được tạo

### Requirement: Sensitive data never sent
Hệ thống MUST NOT gửi tới server giám sát dữ liệu cá nhân người mua (tên, mã số thuế, email, địa chỉ, số CCCD, tên công ty), credential hay token Mắt Bão, URL hoặc secret webhook Lark, DSN, giá trị tham số hàm trong stacktrace, hay giá trị trong truy vấn database. Mọi chuỗi trong event, span, log (kể cả attribute), breadcrumb, metric (kể cả attribute) và check-in SHALL đi qua bộ lọc trước khi gửi.

#### Scenario: Buyer name and address in exception message
- **WHEN** gửi hóa đơn của một đơn ném exception có message chứa tên người mua, tên công ty và địa chỉ của đơn đó
- **THEN** event nhận được không chứa các giá trị đó

#### Scenario: Buyer data in log attribute
- **WHEN** một log được gửi kèm attribute có giá trị là email người mua
- **THEN** log nhận được có attribute đó bị che

#### Scenario: Buyer data in a metric
- **WHEN** một metric được ghi trong context của đơn với attribute `error_code` có giá trị là email người mua của đơn đó
- **THEN** metric nhận được không chứa email đó

### Requirement: Monitoring never breaks invoicing
Lỗi của lớp giám sát (server chậm, server trả lỗi, DSN sai, thiếu extension, lỗi nội bộ) MUST NOT làm đổi kết quả hay ném lỗi ra luồng hóa đơn, checkout, route admin, hook của plugin, activation hay gỡ cài đặt. Mỗi lần gửi SHALL có timeout không quá 3 giây, và các lần gửi lúc kết thúc request SHALL tuân `Send budget at shutdown`. Dữ liệu còn chờ gửi lúc kết thúc request SHALL được gửi sau khi response đã đóng khi PHP hỗ trợ `fastcgi_finish_request` hoặc `litespeed_finish_request`; khi không hỗ trợ, hệ thống SHALL gửi đồng bộ như trước, trừ dữ liệu request path bị bỏ theo `Request path data sent after the response`. Hệ thống MUST NOT đóng response sớm khi không có dữ liệu chờ gửi.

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

#### Scenario: Span instrumentation fails
- **WHEN** việc tạo span DB ném lỗi nội bộ trong lúc claim hóa đơn
- **THEN** claim vẫn chạy đúng một lần và kết quả claim giống như khi giám sát tắt
