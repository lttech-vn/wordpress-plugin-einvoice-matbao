## Design Summary

Mở rộng độ phủ giám sát lỗi (Sentry protocol, server Rustrak) theo issue #68 để admin thấy được các đường lỗi đang bị nuốt và hiểu "trước đó đã xảy ra gì", không đổi hành vi người dùng thấy.

**Mục tiêu**

- **A1** Lỗi Mắt Bão/Lark ở route admin (tra cứu trạng thái, gửi lại, test kết nối, danh sách/lưu mẫu, test Lark) thành event; UI trả `Fragment::error` như cũ.
- **A2** Exception không lường trước trong hook checkout của plugin (Classic, Blocks, `src/Buyer/`) thành issue rồi rethrow; exception validation cố ý (`\Exception` của Classic, `RouteException` của Blocks) không phải lỗi và không capture.
- **A3** Hook admin/Woo khác (`ProductUnitField`, `OrderListInvoiceFilter`, `BuyerPersonalData`, `OrderRestPrivacy`) được guard: capture rồi rethrow.
- **A4** Activation lỗi, migration schema để thiếu bảng, uninstall lỗi thành issue.
- **A5** Lỗi tải PDF của khách lặp lại cho cùng đơn và cùng lý do thành issue; lần lẻ vẫn chỉ là log.
- **B1** Breadcrumb cho các bước workflow tạo nháp: claim, build payload, gọi Mắt Bão + kết quả, retry lần N, chuyển trạng thái.
- **B2** `Monitor::log()` tự thành breadcrumb.
- **B3** `Monitor::breadcrumb()` trong facade, method tương ứng trong `Backend`, scrub qua bộ lọc sẵn có.
- **D1** Flush gửi sau khi đã đóng response khi SAPI hỗ trợ.
- **D3** Test hồi quy: giám sát tắt → không nạp SDK, không request ra ngoài, kể cả với các hook mới.
- **F1–F4** Mở rộng tag allowlist (`hook`, `route`), test PII cho breadcrumb, cập nhật spec `error-monitoring` (điền Purpose), docs tiếng Việt, smoke sink và e2e.

**Non-goals**: performance (span nội bộ, DB span, queue latency, metrics — thuộc `monitoring-performance`, issue #69); lỗi JS; profiling; release health; user feedback; bắt lỗi của WordPress/theme/plugin khác.

**Anti-goals** (thất bại dù chạy được): breadcrumb hay event mang PII người mua/credential/URL Lark/DSN; breadcrumb của đơn này xuất hiện trong issue của đơn khác; giám sát làm checkout/admin chậm hay đổi kết quả; nạp SDK khi giám sát tắt.

**Ràng buộc giữ nguyên** (spec `error-monitoring` hiện có): `Monitoring is off by default`, `Isolated from the site's Sentry`, `Sensitive data never sent`, `Known buyer values redacted`, `Pattern masking`, `Tag allowlist`, `Monitoring never breaks invoicing`, `Send backoff`, `Failure detail scoped to its order and code`.

**Requirement hiện có bị thay đổi**

- `Plugin errors reported as issues`: mở rộng phạm vi từ "exception trước đây chỉ `error_log`/`unexpected`" sang cả lỗi Mắt Bão/Lark ở route admin, exception hook checkout/admin, lifecycle.
- `Tag allowlist`: thêm tag `hook`, `route`.
- `Monitoring never breaks invoicing`: thêm yêu cầu flush không giữ response khi SAPI hỗ trợ.
- `Structured logs`: log cũng thành breadcrumb.
- `customer-invoice-view` / `PDF served without storing it` vẫn đúng (lần lỗi lẻ chỉ log cảnh báo); A5 bổ sung việc nâng thành issue bên `error-monitoring`, không ghi mã tra cứu, PDF hay body Mắt Bão.
- `plugin-lifecycle` (activation, uninstall) không đổi hành vi; chỉ thêm báo cáo lỗi bên `error-monitoring`.

## Alternatives Considered

### Alternative A: Flush sau khi đóng response bằng finish-request ở cuối `shutdown` (chọn)
- **Approach**: ở cuối chuỗi `shutdown`, chỉ khi có dữ liệu chờ gửi và SAPI có `fastcgi_finish_request`/`litespeed_finish_request` thì đóng response rồi flush; SAPI khác flush đồng bộ như hiện nay.
- **Pros**: rẻ, không lưu gì xuống DB, đạt acceptance criteria; không cài shutdown handler toàn cục.
- **Cons**: hook `shutdown` của plugin khác chạy sau (cùng priority cuối) không còn gửi được output tới client.
- **Why chosen**: đủ đạt mục tiêu với chi phí và rủi ro PII thấp nhất.

### Alternative B: Hàng đợi bền vững gửi qua Action Scheduler
- **Approach**: ghi envelope vào DB, một action nền gửi đi.
- **Pros**: không bao giờ giữ response, chịu được server chậm.
- **Cons**: lưu dữ liệu giám sát (có thể còn PII chưa lọc hết) trên đĩa; cần bảng/option mới, migration, dọn dẹp khi uninstall.
- **Why not chosen**: tăng bề mặt PII và chi phí vòng đời không tương xứng.

### Alternative C: Giữ flush đồng bộ, hạ timeout
- **Approach**: giảm timeout gửi xuống ~1 giây.
- **Pros**: không đổi gì về lifecycle request.
- **Cons**: vẫn giữ response tới 1 giây mỗi lần server chậm; không đạt acceptance criteria.
- **Why not chosen**: không giải quyết vấn đề.

## Agreed Approach

Alternative A cho D1, cùng các mặc định dưới đây do user đồng ý. Toàn bộ capture đi qua facade `Monitor` sẵn có (lazy backend, guard nuốt lỗi), nên khi giám sát tắt không có chi phí SDK.

## Key Decisions

- **A1**: lỗi Mắt Bão/Lark ở route admin tạo event mức `warning`, tag `component=admin` và `route`, fingerprint ổn định theo nguồn (Mắt Bão hoặc Lark), route và loại lỗi; message admin thấy không đổi.
- **A2/A3**: exception không lường trước trong hook của plugin tạo issue mức `error` có tag `hook` rồi rethrow nguyên vẹn; exception validation cố ý ở checkout không capture.
- **A4**: activation lỗi hoặc thiếu bảng sau migration tạo issue mức `error`; uninstall lỗi tạo issue khi còn `vendor/`, và cấu hình giám sát được đọc trước khi uninstall xóa DSN. Không có `vendor/` thì bỏ qua giám sát.
- **A5**: cùng một đơn, cùng một lý do lỗi, đạt **3 lần trong 24 giờ** thì gửi **một** issue mức `warning`, gom theo lý do lỗi; bộ đếm chỉ chạy khi giám sát bật.
- **Breadcrumb isolation**: breadcrumb được xóa khi bắt đầu xử lý một đơn hoặc một action mới, và được lọc PII ngay khi thêm (theo giá trị người mua của đơn đang xử lý), để issue của đơn B không mang breadcrumb của đơn A.
- **F1**: thêm `hook`, `route` vào tag allowlist; tag lạ vẫn bị loại.
- Lỗi của chính lớp giám sát trong mọi đường mới vẫn bị nuốt và chỉ `error_log` tên class.

## Open Questions

- Danh sách bước breadcrumb chính xác và dữ liệu của từng bước (chốt ở design, chỉ dữ liệu không nhạy cảm: order ID, invoice ID, trạng thái, mã lỗi, HTTP status, số lần retry).
- Cách xác định "migration thất bại" và vị trí đọc cấu hình trước uninstall (chốt ở design).
