## Design Summary

Mở rộng performance monitoring của plugin cho Rustrak theo issue #69 (C1–C5, D2, E1, E2, F). Admin cần thấy thời gian từng bước trong workflow hóa đơn, phát hiện N+1, độ trễ hàng đợi, số liệu hóa đơn tạo/thất bại và việc đồng bộ trạng thái có chạy đúng lịch hay không. Không đo request của WordPress/WooCommerce hay plugin khác.

**Server mục tiêu: Rustrak v0.38.1 trở lên.** Rustrak có Performance (transaction, span, tab Queries theo shape), N+1 phát hiện từ span DB, Metrics (counter, gauge, distribution, metric monitor) và Crons. Rustrak không có Queues và drop profiling. Image trước v0.38 (ví dụ bản ngày 27/11) chưa có Metrics và N+1.

**Kết quả spike E1** (đã chạy trên Rustrak v0.38.1 local, SDK `sentry/sentry` 4.36.0):

- Envelope `trace_metric` (counter và distribution có unit `millisecond`, kèm attribute) được nhận, hiện trong Metrics và giữ trace ID của transaction. Không cần fallback sang log attributes.
- `\Sentry\trace_metrics()` đi qua hub toàn cục nên không dùng được: plugin bắt buộc dùng hub riêng (requirement `Isolated from the site's Sentry`). Metric phải được dựng và gửi qua hub của plugin.
- SDK không chạy `before_send*` cho envelope metric, giống log. Plugin phải tự lọc nội dung trước khi buffer.
- 8 span `db.sql.query` cùng description template (`… WHERE invoice_id = %d`) tạo issue "N+1 Query" với culprit là tên transaction.
- Data trong trace context của transaction (`queue.latency_ms`, `queue.retry_count`) được lưu và hiện trong trace. Tuy vậy Performance chỉ lọc theo name/op/status/environment/release, nên muốn so sánh hay đặt monitor thì phải gửi thêm thành metric.

**Mục tiêu**

- **C1** Span nội bộ trong transaction Action Scheduler: claim, dựng payload, ghi repository, gửi Lark.
- **C2** Span DB cho `InvoiceRepository`, description là template SQL không có giá trị, để Rustrak gom shape và phát hiện N+1.
- **C3** Độ trễ hàng đợi (lịch chạy → bắt đầu chạy) và số lần retry ghi trên transaction Action Scheduler và gửi thành metric.
- **C4** Mini-transaction cho hook trên request path, chỉ bao phần code của plugin: lưu yêu cầu xuất hóa đơn vào đơn ở checkout (Classic `woocommerce_checkout_create_order`, Blocks Store API), `woocommerce_update_order` (OrderChangeWatcher), `woocommerce_order_status_completed` và bộ lọc danh sách đơn.
- **C5** Sample rate riêng cho request path, gồm setting và hằng ghi đè, mặc định thấp, tách khỏi `traces_sample_rate` của Action Scheduler/REST.
- **D2** Một budget tổng cho toàn bộ việc gửi ở `shutdown`, thay vì tối đa 3 giây cho mỗi lần gửi.
- **E1** Metric: số hóa đơn tạo/thất bại theo `error_code`, latency Mắt Bão theo endpoint, độ trễ hàng đợi.
- **E2** Cron monitor cho action `einvoice_matbao_status_sync` (recurring hourly), giống recovery sweep.
- **F** Allowlist mới cho attribute metric và data span, test PII cho span và metric, cập nhật spec `error-monitoring`, docs tiếng Việt, smoke sink, e2e trên Rustrak thật.

**Non-goals:** transaction cho toàn request WP; span cho query mà WordPress/WooCommerce chạy thay plugin (`wc_get_order`, meta); profiling; JS/Web Vitals; module Queues.

**Anti-goals** (thất bại dù chạy được):

- Span, metric hay attribute mang giá trị SQL, PII người mua, credential, URL Lark hoặc DSN.
- Checkout hay order save phải chờ gửi dữ liệu hiệu năng.
- Đo cả hook của plugin khác chạy lồng trong code của plugin.
- Nạp SDK khi giám sát tắt.
- Thêm request đồng bộ ra ngoài trên request path khi giám sát bật.

**Ràng buộc giữ nguyên** (spec `error-monitoring` hiện có): `Monitoring is off by default`, `Isolated from the site's Sentry`, `Sensitive data never sent`, `Known buyer values redacted`, `Pattern masking`, `Tag allowlist`, `Send backoff`, `Recovery sweep cron monitor`.

**Requirement hiện có bị thay đổi**

- `Performance tracing`: thêm span nội bộ, span DB, data hàng đợi/retry trên transaction Action Scheduler, và mini-transaction request path theo sample rate riêng.
- `Monitoring settings form`: thêm trường sample rate cho request path.
- `wp-config constants override the UI`: thêm hằng ghi đè sample rate request path.
- `Monitoring never breaks invoicing`: thay timeout 3 giây cho mỗi lần gửi bằng budget tổng ở `shutdown`. Dữ liệu hiệu năng của request path bị bỏ khi SAPI không đóng được response sớm.
- `Sensitive data never sent`: phạm vi lọc thêm metric.
- Thêm requirement mới cho metrics, cron monitor của status sync và allowlist của metric attribute.

## Alternatives Considered

### Alternative A: Gắn span tường minh trong code plugin (chọn)
- **Approach**: bọc từng bước bằng `Monitor::span()`. Mỗi method của `InvoiceRepository` là một span DB, description là template SQL trước `prepare`. Metric gửi qua hub riêng của plugin.
- **Pros**: chỉ đo code của plugin. Description không chứa giá trị theo thiết kế, không phụ thuộc thuật toán làm mờ.
- **Cons**: query WooCommerce chạy thay plugin không có span riêng, chỉ nằm trong thời gian của bước bọc ngoài.
- **Why chosen**: đạt acceptance criteria (span DB, N+1) mà không mở thêm bề mặt PII.

### Alternative B: Bắt mọi query qua filter `query` của `$wpdb`
- **Approach**: khi plugin đang chạy, ghi mỗi SQL thành span.
- **Pros**: thấy cả query WooCommerce chạy cho plugin.
- **Cons**: SQL đã có giá trị thật (tên, email, địa chỉ trong meta). Plugin phải tự làm mờ SQL, sai một mẫu là lộ PII. Đo cả hook của plugin khác chạy lồng bên trong.
- **Why not chosen**: trái ràng buộc không có SQL có giá trị và chỉ đo code của plugin.

### Alternative C: Chỉ metric, không span
- **Approach**: dùng counter/distribution, bỏ span nội bộ và span DB.
- **Pros**: đơn giản nhất.
- **Cons**: không có waterfall, Rustrak không phát hiện được N+1.
- **Why not chosen**: không đạt acceptance criteria của C1/C2.

## Agreed Approach

Alternative A, cùng các mặc định dưới đây do user đồng ý. Mọi thao tác đều đi qua facade `Monitor` (lazy backend, guard nuốt lỗi), nên khi giám sát tắt không có chi phí SDK.

## Key Decisions

- **Rustrak:** tối thiểu v0.38.1. Repo thêm service `rustrak` vào `compose.yaml` dưới profile riêng, ghim `rustrak/rustrak-server:v0.38.1`, mặc định không chạy. Service dùng cho kiểm tra E2E Metrics/N+1/Crons, kèm cách tạo project và lấy DSN. Smoke zip vẫn dùng Sentry giả như hiện nay.
- **E1:** dùng metric thật (spike thành công), không fallback log. Metric gồm `einvoice.invoice.created` và `einvoice.invoice.failed` (counter, attribute `error_code`), `einvoice.matbao.request.duration` (distribution ms, attribute endpoint là path không có query), `einvoice.queue.latency` (distribution ms, attribute hook). Metric gửi đủ, không lấy mẫu.
- **C2:** description span DB là template SQL trước `prepare`, có tên bảng và placeholder, không có giá trị.
- **C3:** độ trễ hàng đợi và số lần retry ghi vào data của transaction Action Scheduler và gửi kèm metric `einvoice.queue.latency`.
- **C4/C5:** sample rate request path mặc định `0.1`, setting trong form giám sát, hằng `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE` ghi đè. Rate = 0 thì không mở transaction request path nào. `traces_sample_rate` vẫn chỉ áp dụng cho Action Scheduler và REST.
- **Request path không chờ gửi:** transaction và metric của request path không gửi ngay khi đóng mà chờ tới `shutdown`, gửi sau khi đã đóng response. Trên SAPI không có `fastcgi_finish_request` hay `litespeed_finish_request`, dữ liệu hiệu năng của request path bị bỏ; lỗi vẫn gửi như hiện nay.
- **D2:** budget tổng 3 giây cho toàn bộ việc gửi ở `shutdown`. Hết budget thì bỏ phần còn lại.
- **E2:** cron monitor `einvoice-matbao-status-sync-<host>-<hash>`, cùng quy tắc slug với recovery sweep, lịch 1 giờ.

**Quyết định do agent chốt sau builder check** (user có thể sửa ở gate):

- **Metric không bị bỏ ở luồng nền:** metric phát sinh trong Action Scheduler, REST và route admin gửi ở `shutdown` như log, kể cả trên SAPI không đóng được response, vì không có khách chờ. Các metric E1 đều phát sinh trong workflow Action Scheduler hoặc route admin, nên trên host không có finish-request E1 không bị đếm thiếu. Chỉ transaction và metric của request path (checkout, order save, danh sách đơn) bị bỏ trên SAPI đó.
- **Thứ tự trong budget D2:** event lỗi và check-in gửi trước, rồi log, metric, cuối cùng transaction. Hết budget thì bỏ phần còn lại theo thứ tự ngược. Budget áp dụng cho phần gửi lúc kết thúc mọi loại request, kể cả request chạy batch Action Scheduler; các lần gửi giữa request giữ timeout 3 giây mỗi lần và cơ chế tạm ngừng gửi hiện có.
- **Transaction lồng nhau:** hook C4 chạy bên trong transaction đã mở của plugin (REST, Action Scheduler) chỉ thành span con, không mở transaction mới và không lấy mẫu lại. Mini-transaction bọc bên trong `HookGuard`, không đổi hành vi ném lại exception. Hook C4 chưa có guard thì không thêm guard trong change này.
- **Cardinality:** attribute metric chỉ nhận giá trị từ tập đóng (`error_code` là enum `InvoiceErrorCode`, endpoint là danh sách path Mắt Bão cố định của client, hook là tên action của plugin). Giá trị ngoài tập thành `other`.
- **Slug status sync:** dùng chung giới hạn 50 ký tự và hash của recovery sweep, phần host cắt ngắn hơn cho vừa. Lịch lấy cứng theo `SYNC_INTERVAL_SECONDS` (1 giờ). Margin và max runtime chốt trong design.
- **N+1 do chính plugin:** nếu Rustrak báo N+1 thật trong code plugin (ví dụ recovery sweep), đó là phát hiện mong muốn, không sửa code workflow trong change này.
- **Kiểm thử:** CI kiểm tra hình dạng payload (span, metric, check-in) bằng sink giả như hiện nay. Service `rustrak` (profile riêng) dùng cho kiểm chứng E2E chạy tay, kèm script tạo project, lấy DSN và assert qua API Rustrak (metric, issue N+1, check-in).

## Open Questions

Không còn câu hỏi mở cần user quyết. Chi tiết kỹ thuật (seam trong `Backend`, cách tính độ trễ hàng đợi, ngưỡng thời gian chính xác của từng bước) thuộc `design.md`.
