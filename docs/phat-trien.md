# Tài liệu phát triển

Tài liệu cho **developer**: môi trường phát triển, kiến trúc, quy tắc nghiệp vụ ở mức code, kiểm thử, CI và phát hành.

- **Cần biết trước:** WordPress plugin, WooCommerce (HPOS, Action Scheduler, Checkout Blocks), Docker Compose.
- **Không bao gồm:** hướng dẫn cho người dùng cuối. Xem [Hướng dẫn sử dụng](huong-dan-su-dung.md).
- **Nguồn quyết định:** [`discovery.md`](discovery.md), [`GLOSSARY.md`](../GLOSSARY.md), [`adr/`](adr/), living specs trong [`openspec/specs/`](../openspec/specs/).

## Môi trường phát triển

Cần:

- Docker với Compose v2. PHP, Composer, WP-CLI, WordPress và WooCommerce đều chạy trong container.
- [bun](https://bun.sh) để build CSS/JS admin và checkout.

Phiên bản PHP trên máy host không quan trọng; **không chạy Composer hay PHPUnit trên host**.

```sh
cp .env.example .env          # đặt COMPOSE_PROJECT_NAME và EINV_HTTP_PORT riêng cho mỗi worktree
docker compose up -d --build --wait
docker compose exec -T wordpress einv-setup
```

`einv-setup` idempotent: chạy `composer install`, cài WordPress, cài WooCommerce theo phiên bản ghim, kích hoạt WooCommerce và plugin. Site ở `http://localhost:$EINV_HTTP_PORT/wp-admin` (user `admin`, mật khẩu `admin`; chỉ dùng local).

Dừng bằng `docker compose down` (thêm `-v` để xóa database và volume WordPress).

## Kiểm thử, lint và phân tích tĩnh

Một lệnh chạy toàn bộ (tự khởi động stack nếu cần):

```sh
./scripts/check.sh          # tổ hợp latest
./scripts/check.sh --min    # tổ hợp tối thiểu
```

Từng bước, trong stack đang chạy:

```sh
alias einv='docker compose exec -T -w /var/www/html/wp-content/plugins/einvoice-matbao wordpress'
einv composer lint                      # PHPCS, chuẩn WordPress (phpcs.xml.dist)
einv composer analyse                   # PHPStan level 8 với stub WordPress/WooCommerce
einv composer test:integration          # PHPUnit trên WordPress + WooCommerce thật
einv composer test:without-woocommerce  # PHPUnit khi WooCommerce không được nạp
```

Các bộ PHPUnit dùng database riêng `wordpress_test`, không đụng site dev.

## Asset admin và checkout

```sh
bun install --frozen-lockfile
bun run build      # assets/dist/admin.css (Tailwind) + assets/dist/htmx.min.js (vendored) + bundle checkout
bun run watch:css  # build lại CSS khi sửa
bun run test       # test quy tắc checkout phía trình duyệt
```

- Utility Tailwind được scope dưới `#einv-app`, không dùng preflight, nên style wp-admin không bị ảnh hưởng. `bun run check:css-scope` (chạy trong CI) báo lỗi nếu build sinh rule không có scope.
- Design token (`einv-*`) lấy từ Stripe `DESIGN.md` trong VoltAgent/awesome-design-md.
- htmx copy từ package npm đã ghim; không nạp gì từ CDN.
- `assets/dist/` bị gitignore, CI build lại; `scripts/build-zip.sh` chạy build cho gói phát hành.

## Kiến trúc tổng quan

```text
 Checkout (Classic / Blocks)          wp-admin (htmx + REST einvoice-matbao/v1)
          |                                         |
          v                                         v
  BuyerRules + BuyerRequestStore          SettingsController / InvoiceController
  (order meta, CCCD mã hóa)                        |
          |                                         |
  Đơn -> completed --> DraftInvoiceWorkflow::reserve (bảng invoice, UNIQUE(order_id))
                              |
                    Action Scheduler: einvoice_matbao_create_draft
                              |
                       DraftPayloadBuilder --> MatbaoClient --> API Mắt Bão
                              |
                 InvoiceRepository (invoice + attempt) --> InvoiceAlerts --> admin notice / Lark
```

### Cài đặt và credential

Plugin có một màn hình duy nhất, menu cấp cao nhất **Hóa đơn Mắt Bão** (`add_menu_page`, hook `toplevel_page_einvoice-matbao-settings`, chỉ Administrator), chia 5 tab: **Hóa đơn** (mặc định), **Kết nối Mắt Bão**, **Xuất hóa đơn**, **Thông báo** (thẻ Lark và thẻ Sentry), **Nâng cao**. Registry tab ở `AdminTabs`; key cũ `lark` và `monitoring` là alias của `notifications` (`AdminTabs::ALIASES`, cả trang lẫn route `tabs/{tab}`); công tắc Lark là khóa `lark_enabled` trong option settings, chưa lưu thì theo việc đã có webhook, tắt thì `InvoiceAlerts` ghi trạng thái `disabled`; chuyển tab bằng htmx qua route `GET tabs/{tab}` (trả tab bar + panel, `hx-push-url` cập nhật `&tab=`), mở trực tiếp URL có `tab` thì server render đúng tab, key lạ quay về tab Hóa đơn. Slug cũ `einvoice-matbao-invoices` là trang ẩn chuyển hướng 302 sang `&tab=invoices`. CSS admin của WordPress không nằm trong `@layer` nên thắng utility Tailwind; link tab dùng utility `!important` (`!text-…`, `focus-visible:!outline-…`) để giữ màu và vòng focus. Credential Mắt Bão và webhook Lark được mã hóa (libsodium secretbox) bằng khóa lấy từ hằng trong `wp-config.php`:

```php
define( 'EINVOICE_MATBAO_ENCRYPTION_KEY', '<chuỗi ngẫu nhiên, tối thiểu 32 ký tự>' );
```

- Thiếu hằng thì plugin từ chối lưu credential và hiện thông báo.
- Đổi hoặc xóa khóa làm credential đã lưu không đọc được; phải nhập lại sau khi xoay khóa.
- Secret không bao giờ được render lại trên UI. Access token Mắt Bão được cache mã hóa trong transient (tối đa một giờ; demo cấp token 24 giờ theo giờ Việt Nam, `MatbaoClient::cache_token` đọc `expiredDate` theo `Asia/Ho_Chi_Minh`).
- Trang giao tiếp với REST namespace `einvoice-matbao/v1` qua htmx. Mọi route trả HTML fragment, yêu cầu `manage_options` và nonce `wp_rest` trong header `X-WP-Nonce` (ADR [0003](adr/0003-htmx-tailwind-admin-over-rest.md)).
- `EINVOICE_MATBAO_BASE_URL` trong `wp-config.php` chuyển mọi request Mắt Bão sang base URL khác (sandbox, proxy, test double). Giá trị không phải URL http(s) bị bỏ qua.

### Tạo nháp khi đơn hoàn thành

Khi đơn chuyển sang `completed` (chỉ lúc plugin đang bật; đơn cũ không được quét), plugin:

1. Giữ chỗ một dòng trong `{prefix}einvoice_matbao_invoice` (`UNIQUE(order_id)`, `MTChieu` cố định = prefix + `WC` + order ID).
2. Xếp một action Action Scheduler `einvoice_matbao_create_draft` (group `einvoice-matbao`).
3. Action claim dòng (`pending -> sending`) và gọi `create-invoice` với `LoaiHDon=0` (nháp) và `KTraMTChieuTrung=1` (chế độ ghi đè `=2` chỉ dùng khi cập nhật nháp, xem [Thay đổi đơn sau khi có nháp](#thay-đổi-đơn-sau-khi-có-nháp)). Mỗi lần gọi được ghi vào `{prefix}einvoice_matbao_attempt`.

Trạng thái, `MTChieu`, mã hóa đơn Mắt Bão và lỗi hiện trong hộp **Hóa đơn Mắt Bão** ở màn hình đơn (HPOS và legacy). Lý do tách bảng invoice/attempt và order meta: ADR [0002](adr/0002-invoice-tables-and-order-meta-split.md).

Payload dùng số tiền và thuế đã lưu trên từng dòng đơn: giá sau giảm, fee và shipping là dòng riêng. `TSuat` lấy từ ID thuế suất WooCommerce đã lưu trên dòng, tra qua bảng ánh xạ `TaxRateMap` (nhóm 10/8/5/0/KCT/KKKNT/Khác → `TSuat` 10/8/5/0/-1/-2/phần trăm đã lưu); không suy từ tax status, tên hay lớp thuế. Dòng không có thuế suất nào, có từ hai thuế suất trở lên, hoặc thuế suất không khớp hàng (kể cả chưa có trong bảng) bị chặn trước khi gửi. Chi tiết quy tắc và cách sửa: [Thiết lập thuế GTGT](thiet-lap-thue.md). Tổng phải khớp tổng đơn; nếu không, không gửi gì và hóa đơn bị đánh dấu `failed`. Đơn 0 VND bị `skipped` kèm lý do.

Trước lần gọi create, action đọc lại đơn và cài đặt, rồi lấy danh sách mẫu của năm hóa đơn (`/api/invoice/templates`). Mẫu mặc định phải còn trong danh sách, là mẫu GTGT và còn số; nhờ vậy mẫu năm cũ bị chặn sau Tết Dương lịch. Danh sách được cache 5 phút (`TemplateCache`, một transient mỗi tài khoản và năm), bị xóa khi lưu mẫu mặc định hoặc credential, và khi mẫu không còn hoặc bị Mắt Bão từ chối.

### Danh sách hóa đơn và gửi lại

Administrator quản lý hóa đơn ở tab **Hóa đơn** của màn hình **Hóa đơn Mắt Bão**: lọc theo trạng thái (gồm nhóm lỗi/cần xử lý), tìm theo order ID hoặc đầu `MTChieu` (prefix match), xem chi tiết với lịch sử attempt (CCCD luôn bị che), kiểm tra nháp trên Mắt Bão và gửi lại. Gửi lại đi qua retry workflow, tra cứu theo `MTChieu` trước khi tạo, nên không bao giờ tạo trùng:

- Nháp biến mất khỏi Mắt Bão không bao giờ được tạo lại tự động; gửi lại cần xác nhận rõ ràng và tra cứu rỗng dưới mẫu đã lưu.
- Trạng thái dừng `template_changed` chỉ được giải phóng khi admin gõ lại `MTChieu` **và** tra cứu dưới mẫu cũ (đã lưu) trả rỗng. Tìm thấy gì đó hoặc tra cứu lỗi thì từ chối, không đổi gì. Chỉ request thắng lượt restart mới ghi attempt `admin_absent` và xóa mẫu đã lưu.
- Sau `buyer_invalid` / `buyer_snapshot_invalid` (không có snapshot dùng được), gửi lại kiểm tra lại người mua: vẫn sai thì từ chối kèm tên trường (không bao giờ kèm giá trị); hợp lệ thì chụp snapshot, trừ khi attempt trước có thể đã tới Mắt Bão, khi đó giữ snapshot cũ.
- Mỗi lần gửi lại bắt đầu một chu kỳ cảnh báo mới, nên gửi lại một hóa đơn `template_changed` rồi lại dừng sẽ gửi một cảnh báo mới (admin notice và Lark) mỗi lần. Không lặp nếu admin không thao tác.

Danh sách đơn WooCommerce có bộ lọc hóa đơn trên cả HPOS và legacy. Bộ lọc thêm `EXISTS` trên bảng invoice vào query đơn, nên kết hợp được với bộ lọc khác và không giới hạn số kết quả.

### Retry và phục hồi

- **Lỗi tạm thời** (không phản hồi, HTTP 5xx/408/429, body 2xx không đọc được, trùng `MTChieu` 305; các mã có `InvoiceErrorCode::is_auto_retryable()` là true) giữ dòng ở `pending` kèm mã lỗi và xếp lại cùng action sau 1 phút, 5 phút, 15 phút, 1 giờ và 6 giờ. Không cảnh báo khi đang chờ retry. Sau retry thứ năm, trạng thái thành `needs_attention` ("Lỗi cần xử lý") với mã lỗi cuối, và `einvoice_matbao_invoice_needs_attention( $invoice, $code )` cùng `einvoice_matbao_retries_exhausted( $order_id, $reference )` được fire một lần.
- **Lỗi khác** là lỗi cuối (xem bảng dưới) và cảnh báo ngay.
- **Tra cứu trước khi gửi lại:** trước mọi lần gửi có thể theo sau một lần create trước đó, plugin tra cứu theo `MTChieu` (`invoice-detail-batch`) dưới mẫu đã lưu trên dòng ở lần gọi trước, không phải mẫu mặc định hiện tại. Mẫu được lưu trước mỗi lần create.
  - Đúng một dòng cùng `mtChieu`, trạng thái Nháp (`maTThaiHDon` 1) và, khi Mắt Bão trả `tgTTTBSo`, cùng tổng đơn: nhận nháp đó (không create lần hai).
  - Tìm thấy khác (nhiều dòng, `mtChieu` khác, đã phát hành hoặc đã xóa, tổng khác): dừng với `matbao_lookup_mismatch` (`needs_attention`, cảnh báo).
  - Không tìm thấy: gửi lại cùng `MTChieu` với `KTraMTChieuTrung=1`. Nếu mẫu mặc định đã đổi trong lúc đó, dừng với `template_changed` thay vì tạo dưới mẫu khác.
  - Lỗi 305 kích hoạt tra cứu, không bao giờ sinh `MTChieu` mới.
  - Lần gửi đầu tiên không có attempt trước, hoặc sau lỗi xảy ra trước lần gọi create (login, kiểm tra mẫu), bỏ qua tra cứu.
- **Sweep định kỳ** (mỗi 15 phút) phục hồi dòng kẹt ở `sending` (runner chết sau khi claim; chỉ claim lại nếu `updated_at` không đổi) và dòng `pending` không có action trong hàng đợi sau 15 phút. Sweep không thêm attempt và không tiêu lượt retry; chỉ attempt đã gọi Mắt Bão và lỗi mới tính. Nếu sweep cũng không xếp được action, dòng thành `failed` với `queue_failed` và cảnh báo.
- `DraftInvoiceWorkflow::restart( $order_id, $from_status )` gửi lại một dòng trong chu kỳ retry mới (`retry_cycle_start`, schema v3); attempt trước vẫn quyết định việc tra cứu. Dùng khi đơn bị hủy rồi hoàn thành lại sau khi hóa đơn `stopped`, và khi admin bấm gửi lại.

### Phân loại lỗi và chặn nháp

Mọi lý do không tạo được nháp được lưu trên dòng invoice dưới dạng `error_code` ổn định (`InvoiceErrorCode`) và `error_kind` (`InvoiceErrorKind`), cạnh `status_reason` tiếng Việt. Trạng thái đơn không bao giờ bị đổi. Hộp hóa đơn trên đơn hiện loại lỗi, nhãn ngắn và lý do (thuộc tính `data-einv-error-code` / `data-einv-error-kind`).

| Kind | Status | Codes | Tự retry |
|---|---|---|---|
| `data` | `failed` | tiền tệ không phải VND, VND lẻ, dòng chưa cài thuế (`line_tax_not_configured`), dòng có quá nhiều thuế suất (`line_tax_rate_count`), thuế không khớp bảng ánh xạ (`tax_rate_mismatch`), lệch tổng, `MTChieu` > 20 ký tự, người mua không còn hợp lệ khi hoàn thành (`buyer_invalid`), snapshot người mua thiếu hoặc không dùng được (`buyer_snapshot_invalid`), không giải mã được CCCD (`buyer_id_unreadable`), ... | không |
| `config` | `not_configured` | thiếu credential, thiếu mẫu, mẫu không còn hoặc hết số, Mắt Bão từ chối mẫu (`errorCode` 308/327), mẫu mặc định đổi sau một lần create không rõ kết quả (`template_changed`), thiếu khóa mã hóa khi gửi snapshot có CCCD (`buyer_id_key_missing`) | không |
| `order` | `stopped` | đơn rời `completed`, hoàn tiền trước khi gửi | không |
| `matbao` | `pending` → `needs_attention` | request không hoàn tất, HTTP 5xx/408/429, body 2xx không đọc được (create-invoice hoặc templates), trùng `MTChieu` 305 | có; retry create-invoice tra cứu `MTChieu` trước |
| `matbao` | `failed` | HTTP khác (4xx), Mắt Bão `success` false với `errorCode` khác hoặc không có (hóa đơn bị từ chối, login) | không |
| `matbao` | `needs_attention` | tra cứu theo `MTChieu` tìm thấy thứ có thể không phải nháp của đơn này (`matbao_lookup_mismatch`) | không |
| `matbao` | `draft_created` (giữ nguyên) | `matbao_sign_failed`, `matbao_not_eligible`, `matbao_draft_deleted` (chỉ do đồng bộ đặt/xóa; cảnh báo khi chuyển sang trạng thái bất thường, không lặp khi trạng thái giữ nguyên) | không |
| `system` | `pending` → `failed` | xếp hàng đợi lỗi (sweep thử thêm một lần, sau đó là lỗi cuối) | chỉ sweep |
| `system` | `failed` | exception không lường trước | không |

- `InvoiceErrorCode` có 39 mã (gồm ba mã cảnh báo trạng thái Mắt Bão, xem dưới). Lỗi người mua chỉ nêu tên trường sai, không bao giờ nêu giá trị hay CCCD, và đơn vẫn `completed`.
- `InvoiceErrorCode::is_auto_retryable()` là công tắc retry: `matbao_transport`, `matbao_http_temporary`, `matbao_response_unreadable` và `matbao_duplicate_reference`. Một lần create-invoice lỗi theo cách này vẫn có thể đã tạo nháp, nên retry MUST tra cứu theo `MTChieu` trước.
- Hoàn tiền toàn phần chuyển đơn sang `refunded` (`order_not_completed`, không cảnh báo); hoàn tiền một phần giữ `completed` (`order_refunded`, cảnh báo).
- Mỗi lỗi admin cần xử lý fire `do_action( 'einvoice_matbao_invoice_needs_attention', InvoiceRecord $invoice, InvoiceErrorCode $code )` một lần. Đơn mà shop chủ động chuyển khỏi `completed`, và lỗi còn đang chờ retry, không fire.
- `InvoiceRecord` có `buyer_name` (tên cá nhân hoặc tên doanh nghiệp), nên listener cảnh báo không được chuyển tiếp cột này.

### Thay đổi đơn sau khi có nháp

- `OrderChangeWatcher` so đơn với `order_state` (digest có khóa của số tiền, người mua (tên, công ty, email, SĐT, địa chỉ thanh toán gồm dòng 1, dòng 2, thành phố, tỉnh/bang, quốc gia, và yêu cầu hóa đơn) và tổng hoàn tiền, schema v5; không có dữ liệu cá nhân đọc được) một lần mỗi request ở `shutdown`.
- Sau `draft_created`, khi công tắc tự cập nhật tắt (mặc định), thay đổi chỉ đặt `order_amounts_changed`, `order_buyer_changed` hoặc `order_refunded_after_draft` (kind `order`, status không đổi), thêm ghi chú không có dữ liệu cá nhân và fire `einvoice_matbao_invoice_needs_attention` một lần mỗi thay đổi. Nháp không bao giờ bị hủy hay tạo lại; kế toán sửa tay hoặc dùng nút "Cập nhật nháp". Cảnh báo ở lại trên dòng đến thay đổi tiếp theo hoặc lần restart.
- Khi công tắc bật (`auto_update_draft`, lưu qua `POST /settings/draft-update`) và đổi `amounts` hoặc `buyer` mà không hoàn tiền, watcher không ghi cảnh báo mà xếp một action Action Scheduler `einvoice_matbao_update_draft` cho đơn (gộp các lần lưu; không gọi HTTP ở `shutdown`; không xếp được thì quay về cảnh báo). Hoàn tiền luôn chỉ cảnh báo.

#### Cập nhật nháp

Nút "Cập nhật nháp" (`POST /invoices/{id}/update-draft`, cần `confirm=1`) và action nền cùng gọi `DraftUpdater::update()`. Cách làm đã kiểm chứng trên demo ([demo-overwrite-draft](research/demo-overwrite-draft.md)): gửi lại `create-invoice` cùng `MTChieu` với `KTraMTChieuTrung=2` và **không gửi `MaTraCuu`** (kèm `MaTraCuu` thì nhận 304 và không ghi đè). Ghi đè thay toàn bộ nháp, nên mọi chỉnh sửa tay của kế toán trên nháp sẽ mất; `maSoHDon` giữ nguyên.

- `DraftUpdater` điều phối; `DraftUpdateLookup` tra cứu theo `MTChieu` ngay trước khi ghi đè, chỉ tiếp tục khi đúng một dòng cùng `MTChieu` và còn là Nháp; `DraftUpdateRecorder` ghi attempt, trạng thái, ghi chú đơn và hook.
- Mẫu, ký hiệu và `NLap` lấy từ hàng đã lưu, không theo mẫu mặc định hiện tại. Snapshot người mua chụp lại từ đơn hiện tại **trước** khi gọi; không hợp lệ thì không gửi, giữ snapshot cũ.
- Khóa theo hóa đơn: một dòng trong bảng options tạo bằng `INSERT IGNORE` (atomic), khóa quá 5 phút bị coi là bỏ dở và được lấy lại (đóng các attempt đang mở thành `abandoned`); mỗi lần giữ khóa có owner token riêng. Request thua khóa nhận `BUSY` (409).
- Thành công: attempt `updated`, ghi chú đơn, `do_action( 'einvoice_matbao_draft_updated', InvoiceRecord $invoice )`, xóa lỗi cũ và giữ `draft_created`. Thất bại: attempt `update_failed`. Cả hai outcome không tính vào chu kỳ retry.
- Không còn là nháp (đã phát hành, nhiều dòng, `MTChieu` khác) → không gọi create, ghi `order_changed_after_issue`. Mắt Bão lỗi, transport lỗi hoặc không tìm thấy nháp → `draft_update_failed`, không tự retry. Hai mã này giữ `draft_created` và ghi bằng `InvoiceRepository::record_warning()` (tăng `alert_cycle` nên cảnh báo được gửi lại đúng một lần).
- `order_state` được ghi nhớ (compare-and-swap) sau cả thành công lẫn thất bại để lần lưu đơn sau không đổi gì thì không xếp lại action (chống vòng lặp); thay đổi xen giữa không bị nuốt.
- Action nền chạy lại kiểm tra công tắc: action xếp lúc công tắc bật sẽ bỏ qua nếu admin đã tắt; nút thủ công không phụ thuộc công tắc. Lý do lỗi chỉ lưu câu cố định kèm mã Mắt Bão/HTTP, không lưu message tự do của Mắt Bão (có thể lặp lại dữ liệu người mua).
- Nút chỉ hiện khi `draft_created`, Mắt Bão chưa báo trạng thái khác Nháp và đơn chưa hoàn tiền.
- Chưa kiểm chứng trên demo: hành vi với hóa đơn đã ký/phát hành, địa chỉ người mua có bị ghi đè không.
- Digest dùng khóa `wp_salt('auth')`. Xoay salt của site làm đổi mọi digest, nên lần lưu kế tiếp của mỗi đơn đã có nháp sẽ sinh một cảnh báo `order_amounts_changed` hoặc `order_buyer_changed` giả (không đổi gì khác). Không dùng khóa riêng: khóa suy từ `EINVOICE_MATBAO_ENCRYPTION_KEY` sẽ không có trên site thiếu hằng này, và đổi khóa nào cũng có cùng hệ quả, nên rủi ro được ghi lại thay vì xử lý. Digest bỏ qua thứ tự dòng và khoảng trắng lặp.
- Trước khi có nháp, người sửa đơn (capability `edit_shop_orders`: Shop Manager và Administrator) sửa người mua sẽ chụp lại snapshot (validate trước; sai thì giữ snapshot cũ và cảnh báo `buyer_invalid`). Sau một attempt có thể đã tới Mắt Bão, snapshot được giữ, vì việc nhận nháp có sẵn có thể mang theo người mua cũ; thay đổi được cảnh báo khi nháp tồn tại. Sửa bởi user không có `edit_shop_orders` (customer, tiến trình nền) không bao giờ chụp lại. Form sửa trong cột Billing do `Admin\OrderBuyerRequestBox` render và `Buyer\BuyerRequestEdit` xử lý (CCCD để trống giữ nguyên, lỗi lưu hiện sau khi reload).
- Thay đổi qua code bỏ qua hook CRUD của WooCommerce (SQL trực tiếp) không được phát hiện.

### Đồng bộ trạng thái Mắt Bão (`MatbaoStatusSync`)

Code nằm trong `src/Invoice/MatbaoStatusSync.php`; enum `MatbaoStatus` (`src/Invoice/MatbaoStatus.php`) là nơi duy nhất phân loại trạng thái (`is_final()`, `alert_code()`, `group()`). Trạng thái lưu ở các cột `matbao_*` của bảng invoice (schema `VERSION = '6'`), tách khỏi `status` plugin.

- Action `einvoice_matbao_status_sync`, recurring mỗi giờ (`HOUR_IN_SECONDS`), group `einvoice-matbao`, đăng ký `as_schedule_recurring_action` khi `action_scheduler_init`. Deactivate và uninstall hủy group nên không cần code vòng đời riêng.
- Hằng số: `SYNC_LIMIT = 200` hóa đơn mỗi lượt, `LOOKUP_CHUNK = 20` tham chiếu mỗi lần gọi `invoice-detail-batch`, `SYNC_WINDOW_DAYS = 30`. Cửa sổ tính theo `COALESCE(issued_on, DATE(created_at))` so với ngày Asia/Ho_Chi_Minh.
- Chọn: `status = draft_created`, có `matbao_invoice_id` và mẫu, `matbao_status` NULL hoặc không thuộc `FINAL_VALUES` (0, 4). Thứ tự `matbao_checked_at IS NOT NULL, matbao_checked_at, id`. Hóa đơn `draft_created` có từ trước nâng cấp được chọn luôn.
- Gom theo `template_form|template_series`, chia lô 20. Không có credential thì bỏ cả lượt. Lỗi tạm thời (`MatbaoError::is_retryable()`: transport, HTTP 5xx/408/429, 2xx không đọc được, kể cả lỗi đăng nhập) dừng cả lượt ngay, `touch_matbao_checked` lô đó, log `warn` qua `Monitor::log` (không event) và gọi `StatusSyncBackoff::record_failure()`. Lỗi không tạm thời chỉ bỏ lô đó, các lô sau vẫn chạy.
- Tạm nghỉ (`StatusSyncBackoff`, option `einvoice_matbao_status_sync_backoff` = `{failures, until}`, autoload false): thang 900, 1800, 3600, 7200, 14400, 21600 giây theo số lần lỗi liên tiếp (`PAUSE_SECONDS`, bậc cuối lặp). Khi đang nghỉ, `sync_batch()` return sớm, không gửi request. Mỗi lỗi xếp lại một action một lần `einvoice_matbao_status_sync_retry` tại `until` (không unique, để không giữ thời điểm cũ); recurring hourly không bị đụng.
- Tra cứu thành công (client trả `MatbaoLookup`, kể cả 301/`notFound`) gọi `clear()`: xóa option, hủy action retry, bất kể `apply()` trả gì. Không có state thì không ghi option.
- `sync_one()` (nút *Kiểm tra trạng thái*) không bị chặn khi đang nghỉ; thành công thì `clear()`, lỗi không ghi `record_failure()`. `sync_batch()` và `sync_one()` cùng đường `apply()`.
- Ghép kết quả theo `maSoHDon` = `matbao_invoice_id`. Không khớp dòng nào nhưng có trong `notFound` hoặc errorCode 301 thì ghi `matbao_status = 0`; dòng không parse được hoặc vắng ở cả hai danh sách thì giữ nguyên và log `warn`. Client: `find_invoices_by_references()` trả `MatbaoLookup { invoices, not_found }`.
- "Đã xóa" (0) chỉ được ghi khi có 301 hoặc `notFound`. Không bao giờ suy từ việc thiếu dòng hay lỗi transport/HTTP.
- Ghi bằng `InvoiceRepository::record_matbao_status()` với `WHERE id = %d AND status = 'draft_created' AND matbao_invoice_id = %s AND matbao_status IS NULL` khi trạng thái đã đọc là NULL, hoặc `matbao_status = %d` khi có giá trị (giá trị đã đọc). Kết quả `STALE` không cảnh báo. Cron và nút thủ công chạy đồng thời chỉ một bên thắng nên cảnh báo một lần.
- Trạng thái có `alert_code()` (2, 6, 0) được ghi kèm `error_code`, `error_kind`, `status_reason`, `alert_cycle + 1`, rồi fire `DraftInvoiceWorkflow::NEEDS_ATTENTION_ACTION` khi trạng thái đổi. Trạng thái không cảnh báo xóa `error_code` nếu đang là một trong ba mã `matbao_*` (`is_matbao_status_warning()`), bằng `CASE WHEN` trong cùng câu UPDATE. Mã `order_*_changed` và các mã khác không bị đụng.
- `update_status()` khi gán `matbao_invoice_id` mới (`mark_created`) đặt mọi cột `matbao_*` về NULL, nên nháp tạo lại được đồng bộ lại từ đầu.
- Mã mới trong `InvoiceErrorCode`: `matbao_sign_failed`, `matbao_not_eligible`, `matbao_draft_deleted`. Đều `needs_attention() = true`, `kind() = matbao`, có `hint()`.
- Trang admin: query arg `invoice` (`InvoicePage::detail_url()`; `requested_invoice()` chỉ nhận `[1-9][0-9]{0,18}`, sai thì mở danh sách) mở thẳng chi tiết; render hiển thị qua `Admin\MatbaoStatusView`, dùng chung cho danh sách, chi tiết và meta box. Meta box link chi tiết chỉ với `manage_options`.

### Cảnh báo (admin notice và Lark)

`Alert\InvoiceAlerts` nghe `einvoice_matbao_invoice_needs_attention` và `einvoice_matbao_retries_exhausted`:

- Ghi một cảnh báo cho mỗi (đơn, mã lỗi, chu kỳ cảnh báo) vào option không autoload (`add_option` không làm gì khi tên đã có; race giữa hai writer tệ nhất gửi trùng một tin Lark).
- Xếp tin Lark qua Action Scheduler (`einvoice_matbao_send_alert`) để lần chạy hóa đơn không phải chờ Lark.
- Mỗi lần restart hóa đơn (admin gửi lại, đơn hủy rồi hoàn thành lại) tăng `alert_cycle`, kể cả khi dừng trước mọi attempt, nên cùng lỗi sẽ cảnh báo lại.
- Tin Lark gồm số đơn, nhãn, mã lỗi, hướng dẫn xử lý và đường dẫn admin tới đơn (`Cách xử lý: …`).
- Hướng dẫn lấy từ `InvoiceErrorCode::hint()`, nguồn duy nhất cho tin Lark, admin notice, meta box đơn hàng, chi tiết hóa đơn và context `invoice.hint` của event giám sát. Mỗi mã lỗi mới phải có nhánh trong `match` của `hint()`; `match` không có `default`, nên thiếu nhánh sẽ ném `UnhandledMatchError` và `InvoiceErrorCodeTest::test_every_code_has_a_hint` bắt lỗi này.

Lark là best-effort. Lỗi mạng, HTTP 5xx, 408 hoặc 429 được retry tối đa 3 lần sau 1, 5 và 15 phút; lỗi khác (4xx khác, webhook sai hoặc thiếu) không retry. Tin lỗi được log không có dữ liệu cá nhân và hiện thành ghi chú trong admin notice; không bao giờ đụng hóa đơn hay xếp action tạo nháp.

Notice hiện cho user `manage_options` (tối đa 10 cảnh báo mở, một query), có link tới đơn và tắt được. Sweep phục hồi xóa cảnh báo có hóa đơn đã gửi lại, đã xong hoặc bị xóa, và cảnh báo đã tắt quá 30 ngày.

#### Tin tiến độ (`Alert\ProgressNotifications`)

Tin tiến độ là tin Lark độc lập với `Alert\InvoiceAlerts`, bật/tắt bằng hai công tắc riêng (`Settings::lark_notify_draft()`, `lark_notify_issued()`). Mặc định tắt. Module chỉ nghe hook công khai của workflow và không bao giờ sửa hóa đơn:

- `einvoice_matbao_draft_created` (`DraftInvoiceWorkflow::DRAFT_CREATED_HOOK`): `do_action( hook, InvoiceRecord $invoice )`. `$invoice` được đọc lại sau `mark_created`, status `draft_created`, `matbao_invoice_id` đã khớp. Chỉ fire khi tạo nháp thành công (kể cả nháp được adopt và nháp tạo lại).
- `einvoice_matbao_matbao_status_changed` (`MatbaoStatusSync::STATUS_CHANGED_HOOK`): `do_action( hook, InvoiceRecord $invoice, ?int $from, int $to )`. Chỉ fire khi trạng thái Mắt Bão đổi; `$from` là `null` khi chưa đọc lần nào. Tin chỉ gửi khi `$to` là milestone (`MatbaoStatus::is_milestone()`: `ISSUED`, `FORM04_APPROVED`).
- **Payload là `InvoiceRecord` đầy đủ, có dữ liệu người mua** (tên, MST, CCCD, địa chỉ...). Listener phải tự bảo vệ: không log, không gửi ra ngoài payload này, và không giữ lâu hơn cần thiết.
- Hai hook phát bất kể công tắc; công tắc chỉ được kiểm tra khi xếp action và khi gửi. Listener ném lỗi được bắt, log và báo qua `CaughtFailure`, không ảnh hưởng hóa đơn.

Action `einvoice_matbao_send_progress` (`ProgressNotifications::SEND_ACTION`, group `einvoice-matbao`):

- Args `array( int $order_id, string $event, string $value, int $attempt )`; `$event` là `draft_created` hoặc `matbao_status` (`$value` là mã trạng thái). Trạng thái không lưu DB; args của action là toàn bộ state.
- Retry: chỉ với `LarkError` retryable, tối đa 3 lần, dùng chung `InvoiceAlerts::LARK_BACKOFF_SECONDS` (1, 5, 15 phút). Lỗi khác không retry. Khi gửi, công tắc được kiểm tra lại; tắt thì bỏ tin.
- Deactivate hủy action đang chờ (xem mục Deactivate).
- Rủi ro: nếu Lark đã nhận tin nhưng phản hồi lỗi retryable (timeout, 5xx) thì retry có thể gửi trùng một tin.
- Không tạo admin notice: lỗi cuối cùng chỉ log (không có webhook hay dữ liệu cá nhân) và báo qua `CaughtFailure`.

### Đơn vị tính (`DVTinh`)

Mặc định cửa hàng đặt ở tab **Xuất hóa đơn**; fee và shipping luôn dùng giá trị này. Sản phẩm hoặc biến thể có thể override; biến thể không có override riêng thì kế thừa sản phẩm cha (meta `_einvoice_matbao_unit`).

Giới hạn: đơn vị theo sản phẩm chỉ sửa được ở màn hình sửa sản phẩm (và panel biến thể). Quick edit, bulk edit và import CSV chưa hỗ trợ; chúng giữ nguyên override đang có.

### Yêu cầu xuất hóa đơn ở Classic checkout

- Checkbox **Yêu cầu xuất hóa đơn** dưới form billing mở lựa chọn cá nhân/doanh nghiệp. Cá nhân cần CCCD (12 chữ số) cùng tên, số điện thoại và địa chỉ billing; doanh nghiệp cần tên doanh nghiệp, MST (10 chữ số, hoặc 13 với `-` tùy chọn), cùng số điện thoại, email và địa chỉ billing. Không còn ô địa chỉ hóa đơn riêng: địa chỉ hóa đơn luôn lấy từ billing (address 1, address 2, city, state, nối bằng ", ").
- `BuyerRules` chỉ validate cấu trúc (không xác minh danh tính) ở server qua hook checkout của WooCommerce và lần nữa khi tạo đơn; `assets/src/checkout.ts` (build bằng `bun run build`) làm tương tự ở trình duyệt. Không tick thì người mua là vãng lai; khi đó `BuyerSnapshotter` gửi tên, địa chỉ, SĐT và email billing nếu hợp lệ (SĐT/email sai bị bỏ qua), còn `NMua_Ten` dùng tên billing nếu có, không thì dùng tên cấu hình.
- CCCD chỉ lưu trong order meta, mã hóa bằng `EINVOICE_MATBAO_ENCRYPTION_KEY`; thiếu khóa thì lựa chọn cá nhân bị tắt và bị server từ chối. Log, ghi chú đơn và dòng invoice chỉ hiện 4 số cuối; chuỗi 12 chữ số trong thông điệp lỗi Mắt Bão cũng được che như vậy.
- Meta yêu cầu và snapshot bị gỡ khỏi response REST đơn WooCommerce (wc/v2, wc/v3 và wc/v4 experimental).
- Khi đơn hoàn thành và dòng invoice được giữ chỗ, người mua được kiểm tra lại bằng `BuyerRules` (billing có thể đã sửa); sai thì nháp lỗi với lý do chỉ nêu tên trường. Nếu hợp lệ, **snapshot người mua** được chụp vào order meta và mọi lần gửi dựng payload từ snapshot (không từ đơn hiện tại).
- Blocks checkout dùng lại `BuyerRules`, `BuyerRequestStore::from_input` và `BuyerSnapshotter`; quy tắc trình duyệt trong `assets/src/checkout-rules.ts` được kiểm bằng `bun run test`.

### Yêu cầu xuất hóa đơn ở Checkout Blocks

- Block `einvoice-matbao/invoice-request` (con của Checkout fields block, tự chèn sau contact information qua `blockHooks`) có cùng checkbox và trường.
- Additional Checkout Fields API của WooCommerce không ẩn được trường theo loại người mua và không tránh được việc lưu CCCD, nên block là integration block (`assets/src/checkout-blocks.ts`) gửi tới một Store API checkout extension chỉ ghi (`extensions.einvoice-matbao`, `BlocksCheckout`).
- Server validate lại ở `woocommerce_store_api_checkout_update_order_from_request` bằng `BuyerRules` và lưu bằng `BuyerRequestStore::from_input`, nên gọi Store API trực tiếp cũng bị kiểm như vậy (HTTP 400 với thông điệp tiếng Việt). Extension không có data callback: CCCD không bao giờ được trả lại trong response Store API, cart extensions, ghi chú đơn hay session.
- Hook cũng fire khi PUT/PATCH với đơn pending/failed trong session (thanh toán lại sau khi lỗi). Các lần gọi này bị bỏ qua: chỉ `POST` đặt hàng mới validate và lưu, nên yêu cầu đang gõ dở không nhận 400 và CCCD mã hóa chỉ được ghi một lần, lúc đặt hàng thật. POST thanh toán lại trên đơn failed lưu yêu cầu bình thường. Đơn nháp (`checkout-draft`) không bao giờ giữ CCCD.
- Schema giới hạn độ dài (CCCD 12, MST 14, địa chỉ và tên 400), giới hạn `buyer_type` là `individual`/`business`, và `request_invoice` chỉ nhận boolean (WordPress REST còn nhận `"true"`/`1`); giá trị khác là HTTP 400, không bao giờ âm thầm thành vãng lai.
- Trên Checkout page do WooCommerce tạo, block không tự hiện ở front end (`blockHooks` chỉ chèn khi editor lưu trang); trên site đã tùy biến trang Checkout trước khi kích hoạt, admin thêm block trong editor. Seam server được kiểm bằng `tests/integration/BlocksCheckoutBuyerTest.php`; UI block được kiểm bằng browser E2E (`tests/e2e`).

### Dữ liệu cá nhân

`Privacy\BuyerPersonalData` đăng ký exporter và eraser của WordPress (`einvoice-matbao`). Cả hai tìm đơn có billing email là địa chỉ được yêu cầu (gồm đơn khách) cùng đơn của user có email đó, mười đơn mỗi trang, như WooCommerce.

- **Export:** một item mỗi đơn có snapshot chứa dữ liệu cá nhân (cá nhân, doanh nghiệp hoặc khách vãng lai): loại người mua, tên, MST, địa chỉ, CCCD, điện thoại, email, `MTChieu` và trạng thái hóa đơn. CCCD được xuất ở dạng che 4 số (`********1234`), không bao giờ giải mã: ADR 0002 chỉ giữ số đầy đủ trong order meta mã hóa, file export được tải về và gửi mail, và người đó đã biết số của mình. Không xuất ciphertext hay secret. Với đơn vãng lai, các trường lấy từ dữ liệu billing được snapshot (tên, địa chỉ, SĐT, email); đơn không có dữ liệu thì không xuất gì.
- **Erase:** xóa `_einvoice_buyer_request` và `_einvoice_buyer_snapshot` khỏi đơn (bản thân đơn WooCommerce không đổi), thay `buyer_name` trong dòng invoice bằng text `[deleted]` của core và xóa bản sao giá trị người mua khỏi `status_reason` và thông điệp attempt. Dòng invoice và attempt, `MTChieu`, status và mã hóa đơn Mắt Bão được giữ cho kế toán, báo là `items_retained` kèm thông điệp; thông điệp cũng nói nháp hoặc hóa đơn đã tạo trên Mắt Bão nằm ngoài plugin và phải xử lý ở đó.
- **Thứ tự với eraser của WooCommerce:** eraser plugin chạy priority 5, trước order eraser của WooCommerce (10), nên vẫn tìm được đơn theo billing email. Khi WooCommerce ẩn danh một đơn (eraser với "Remove personal data from orders" bật, hoặc xóa theo lịch), plugin xóa dữ liệu đơn đó qua `woocommerce_privacy_remove_order_personal_data`.
- **Erase khi đang gửi:** khi hóa đơn còn chờ gửi hoặc retry, quyền được xóa thắng. Meta người mua bị xóa, nên attempt tiếp theo lỗi dữ liệu người mua và hóa đơn thành lỗi để admin xử lý; nháp đã tạo trên Mắt Bão vẫn ở đó. Thông điệp eraser nói rõ điều này.
- Đơn mọi trạng thái đều được xử lý, gồm thùng rác và checkout draft. Export cũng liệt kê tên người mua trên dòng invoice và lý do trạng thái (số ID được che bằng `Invoice\Redactor`).
- **Giới hạn:** giá trị ngắn hơn 3 ký tự không được tìm trong text tự do. Ghi chú đơn cho số ID đã nộp chỉ giữ bản che (`********1234`) và không bị xóa, ở đây lẫn khi uninstall. Export không bao giờ có số ID đầy đủ: người cần số đó phải yêu cầu cửa hàng, cửa hàng xác minh danh tính và đọc tay từ order meta mã hóa.

### Deactivate và uninstall

Deactivate hủy mọi action đang xếp của plugin (group `einvoice-matbao`: nháp, sweep phục hồi, gửi cảnh báo `einvoice_matbao_send_alert`, gửi tin tiến độ `einvoice_matbao_send_progress`, đồng bộ `einvoice_matbao_status_sync` và retry sau tạm nghỉ `einvoice_matbao_status_sync_retry`); dữ liệu giữ nguyên và sweep được xếp lại sau khi kích hoạt lại.

`uninstall.php` chỉ chạy khi WordPress xóa plugin. File nạp `Uninstall\Uninstaller` theo đường dẫn, nên chạy được khi không có `vendor/` và khi WooCommerce đã gỡ (khi đó action được hủy trực tiếp trong bảng Action Scheduler). Trên multisite, chạy trên mọi site.

| Dữ liệu | Uninstall mặc định | Bật "Xóa toàn bộ dữ liệu" |
|---|---|---|
| Credential Mắt Bão và Lark (`einvoice_matbao_credentials`) | xóa | xóa |
| Transient (token Mắt Bão, cache mẫu), xóa theo tên để phủ cả persistent object cache; tên token nằm trong option `einvoice_matbao_token_keys` | xóa | xóa |
| Bản ghi cảnh báo `einvoice_matbao_alert_*` (chỉ order id, mã lỗi và cờ Lark) và danh sách tên token | xóa | xóa |
| Action đang xếp trong group `einvoice-matbao` | hủy | hủy |
| Bảng `{prefix}einvoice_matbao_invoice` và `_attempt` | giữ | drop |
| Order meta `_einvoice_buyer_request` (gồm CCCD mã hóa `id_encrypted`), `_einvoice_buyer_snapshot` (legacy và HPOS) | giữ | xóa |
| Ghi chú đơn có CCCD đã che | giữ | giữ |
| Product meta `_einvoice_matbao_unit` | giữ | xóa |
| Mọi option `einvoice_matbao_*` khác (cài đặt, schema version) | giữ | xóa |
| Đơn hàng và sản phẩm WooCommerce | giữ | giữ |

Công tắc nằm ở phần **Gỡ plugin** trong tab **Nâng cao** (`POST settings/uninstall`): mặc định tắt, cần Administrator và nonce `wp_rest` như mọi route cài đặt, bật lên phải gõ `XOA HET DU LIEU`. Tắt không cần xác nhận. Hóa đơn trên Mắt Bão không bao giờ bị ảnh hưởng. Xóa meta trên shop rất lớn chạy một câu lệnh mỗi key, không chia batch.

## Giám sát lỗi (module `Monitoring`)

Code nằm trong `src/Monitoring/`. Tính năng mặc định tắt; cấu hình và cách bật xem [Hướng dẫn sử dụng](huong-dan-su-dung.md#giám-sát-lỗi-sentry).

```text
 Code nghiệp vụ / hook ──> Monitor (facade static) ──> Backend (interface)
                                                         |
                                                  SentryBackend (adapter duy nhất gọi Sentry\…)
                                                         |  Redactor (Scrubber) lọc mọi dữ liệu trước khi vào Hub
                                                         v
                                                  WpHttpClient ──> wp_remote_post (timeout 3s, backoff 60s)
```

- **`Monitor`** là facade duy nhất mà module nghiệp vụ gọi: `capture_exception`, `capture_needs_attention`, `log`, `start_transaction`/`finish_transaction`, `span`, `check_in`, `with_order_context`, `with_failure_detail`, `failure_detail_for`, `send_test_event`. Chỉ lỗi của chính phần đo bị nuốt (ghi tên class qua `InternalFailure`); `span()` và `with_order_context()` chạy callback của caller đúng một lần và ném lại exception nghiệp vụ nguyên vẹn.
- **`MonitoringConfig`** là value object cấu hình đã hiệu lực (cờ bật, DSN và nguồn `constant|ui|none`, sample rate, environment, release, site). `Monitor::is_active()` chỉ đọc cấu hình này, không tải SDK, và cache theo request. Hub Sentry chỉ được dựng lần gọi đầu tiên.
- **`SentryBackend`** và **`WpHttpClient`** là hai lớp duy nhất tham chiếu namespace `Sentry\…`. `SentryBackend` dựng `Options` với `default_integrations=false`, `send_default_pii=false`, `server_name=''`, và một `Hub` riêng; không gọi `\Sentry\init()` và không dùng `Sentry\Logs\Logs`/`LogsAggregator` (chúng đọc hub toàn cục). Logs được buffer riêng (tối đa 100) và flush bằng `captureEvent`.
- **`Scrubber`** (implement `Redactor`) lọc theo hai lớp: giá trị người mua đã biết (`with_order_context` nạp vào, chỉ giá trị ≥ 3 ký tự) và mẫu regex (email, URL, CCCD, MST, Bearer, chuỗi liền có chữ số). Tag đi qua allowlist `Scrubber::TAG_ALLOWLIST`. Frame `vars` trong stacktrace không nằm ở `Scrubber` mà bị xóa trong `before_send` của `SentryBackend`.
- **`OrderRedaction`** gom giá trị người mua của đơn cho `with_order_context`; **`CaughtFailure`** là chỗ duy nhất cho mọi `catch` đang `error_log` (issue có tag `component`/`order_id`, context `invoice` khi biết đơn và tìm được hóa đơn, và log `error`).
- **`Backend::capture_exception` / `capture_message`** nhận thêm `array $contexts` (tên context ⇒ mảng scalar) sau `$known`. `SentryBackend` gọi `setContext()` cho từng context trong `withScope`; mọi context đi qua `Redactor::value()` như `extra`.
- **`InvoiceContext`** dựng context `invoice` (dùng chung cho event needs-attention và `CaughtFailure`). **`FailureDetail`** là value object chi tiết lỗi, gắn với `(order_id, error_code)`. **`Invoice\LineFailure`** (readonly) mô tả dòng gây lỗi: `item_id`, `item_type`, `product_id`, `variation_id`, `sku`, `name`, `tax_rate_ids`; nằm ở `InvoiceDataError::$line_failure` và luôn có với mã lỗi theo dòng.
- **`Scrubber::TAG_ALLOWLIST`** gồm `product_id` và `matbao.api_code` ngoài các tag cũ.
- **`SentryDsn`** kiểm tra DSN (trim trước khi validate, `http|https`, có public key, project id số); **`MonitorSlug::for_host()`** tạo slug cron monitor ổn định và ≤ 50 ký tự.

### Phủ lỗi mở rộng: helper và quy tắc

- **`AdminFailure::report($e, $route, $order_id = null)`** cho 7 route admin (`AdminFailure::ROUTES`: `invoices.check_status`, `invoices.resend_lost_draft`, `invoices.resend_template_change`, `settings.test_matbao`, `settings.list_templates`, `settings.save_template`, `settings.test_lark`). Level `warning`, tag `component=admin`, `route`, `error_kind`; fingerprint `[admin-matbao|admin-lark, route, kind]`. Có đơn thì chạy trong `with_order_context`; route Lark nạp URL, path và secret webhook làm giá trị đã biết để che.
- **`HookGuard::run($hook, $callback, $known = null)`** bọc thân callback đã đăng ký (không đổi danh tính callback), gửi exception với tag `component=hook`, `hook`, rồi ném lại nguyên vẹn; lỗi khi báo cáo không bao giờ thay exception gốc. `$hook` là tên hook đã đăng ký; với filter dùng chung callback thì lấy `current_filter()` (`filter_response`: tag `hook` là `woocommerce_rest_prepare_shop_order_object` ở REST v3 hoặc `woocommerce_rest_api_v4_orders_item_response` ở v4), exporter/eraser dùng `wp_privacy_personal_data_exporters` / `wp_privacy_personal_data_erasers`. Exception cố ý ném cho người dùng (validation checkout) phải ném **ngoài** closure được bọc, nên không bị báo.
- **`SchemaGuard`** (`maybe_upgrade()`, `install('activate'|'upgrade')`): bọc `Schema::install()`, báo exception (rethrow) và thiếu bảng sau khi cài (chỉ kiểm tra khi giám sát bật). **`UninstallEntry`** (nạp từ `uninstall.php`, không cần file plugin chính) tự định nghĩa `EINVOICE_MATBAO_FILE` và `EINVOICE_MATBAO_VERSION` (đọc từ header) rồi gọi **`UninstallReporter::run()`**: `Monitor::warm_up()` trước khi option DSN bị xóa, bắt lỗi, `flush`, xóa lại option backoff, ném lại.
- **`PdfFailureCounter::record($order_id, $reason)`**: transient `einvoice_matbao_pdf_fail_<md5(order|reason)>` (count + first), ngưỡng 3 trong 24 giờ, đúng một warning ở lần thứ 3; không lưu gì khi giám sát tắt.
- **Breadcrumb:** `Monitor::breadcrumb($category, $message, $data, $level)`; category dùng `log` (mọi `Monitor::log`), `invoice.workflow`, `matbao`; SDK giữ tối đa 50 (`max_breadcrumbs`), dữ liệu qua `Redactor` như event. **`BreadcrumbOwner`** gắn breadcrumb với một đơn: vào ngữ cảnh đơn khác (`with_order_context`) hoặc bắt đầu action mới (`begin_unit`) thì xóa breadcrumb cũ; breadcrumb ghi trước khi biết đơn được đơn đầu tiên nhận. Khi action lỗi, breadcrumb của nó được giữ cho event, action kế tiếp bắt đầu sạch.
- **Flush sau phản hồi:** `Monitor` đăng ký `flush_at_shutdown` ở hook `shutdown` với priority `PHP_INT_MAX`. Khi `Backend::has_pending()`, gọi `fastcgi_finish_request` hoặc `litespeed_finish_request` (nếu có) rồi mới `flush`. Lưu ý: `PHP_INT_MAX` chỉ bảo đảm chạy sau các callback `shutdown` có priority thấp hơn; callback `shutdown` khác cùng priority hoặc `register_shutdown_function` chạy sau không đi qua lần flush này, và request đã đóng phản hồi vẫn chiếm worker PHP cho đến khi flush xong.
- **Tag allowlist** thêm `hook` và `route` vào `Scrubber::TAG_ALLOWLIST`; tag khác vẫn bị bỏ.

### Điểm đo và vì sao chọn các hook đó

- **Action Scheduler** (`ActionSchedulerTracing`): `action_scheduler_begin_execute`/`after_execute`/`failed_execution` mở transaction `queue.task` chỉ cho group `einvoice-matbao`, và gửi check-in cho hook `einvoice_matbao_recover_stuck_invoices`. Dùng `begin_execute` thay vì `before_execute` vì hook sau chạy trước khi Action Scheduler kiểm tra trạng thái pending. Đây là hook duy nhất cần cron monitor; không sửa `DraftInvoiceWorkflow::sweep()`.
- **REST** (`RestTracing`): `rest_request_before_callbacks`/`rest_request_after_callbacks` cho route `einvoice-matbao/v1/*`, op `http.server`, tên là route pattern (không có query). Dùng cặp `rest_request_*_callbacks` vì `rest_post_dispatch` không chạy với `rest_do_request()` nội bộ. Dùng hook chuẩn của WP để không phải đụng từng controller.
- **HTTP ra ngoài:** `MatbaoClient::request()` bọc span `http.client`; `LarkClient` dùng span mô tả `POST lark-webhook` không có URL, vì path webhook chứa token.
- **Logs:** `InvoiceRepository` log `invoice status changed` sau mỗi lần đổi trạng thái thành công; `from` lấy từ trạng thái caller đang giữ, không SELECT lại.
- **Issues:** `InvoiceAlerts::on_needs_attention` gọi `capture_needs_attention` sau dedup của `AlertStore`, nên mỗi (đơn, lỗi, chu kỳ) gửi một lần.

### Hình dạng event needs-attention

| Phần | Nội dung |
|---|---|
| `message` | `Hóa đơn cần xử lý: <nhãn> – Đơn #<id>` (level `warning`) |
| Tag | `order_id`, `error_code`, `error_kind`, `invoice.status`, `site`; thêm `product_id` khi lỗi ở dòng sản phẩm và `matbao.api_code` khi Mắt Bão trả mã lỗi |
| `contexts.invoice` | `order_id`, `invoice_id`, `reference`, `status`, `error_code`, `label`, `hint`, `status_reason`, `admin_path` |
| `contexts.line` | Chỉ khi lỗi theo dòng xảy ra trong cùng request: `item_id`, `item_type`, `product_id`, `variation_id`, `sku`, `name`, `tax_rate_ids` |
| `contexts.matbao` | Chỉ khi lỗi Mắt Bão xảy ra trong cùng request: loại lỗi, HTTP status, mã lỗi API, `target_sent`, có retry hay không |
| Fingerprint | `['needs-attention', <code>]`, không đổi; message đổi không ảnh hưởng gom issue |

- `admin_path` chỉ giữ path và các query `page`, `action`, `id`, `post` (bỏ scheme, host, nonce, fragment). ID 10 hoặc 12 chữ số vẫn bị `Scrubber` che, và bộ lọc được ưu tiên.
- `contexts.line` và `contexts.matbao` chỉ tồn tại trong request có lỗi. `FailureDetail` được đăng ký bằng `Monitor::with_failure_detail()` quanh đúng lần `record_error()`, và gỡ ngay khi callback kết thúc; sweep xử lý nhiều đơn không làm rò chi tiết sang đơn khác. Cảnh báo `order_*_changed` phát trong lúc đó không bị gắn chi tiết vì khác mã lỗi.
- Context của event (closure của capture needs-attention và `CaughtFailure`) chạy trong `Monitor::guard`: lỗi dựng context chỉ được `InternalFailure` ghi lại, còn trạng thái, mã lỗi và lịch retry của hóa đơn vẫn như khi giám sát tắt. `FailureDetail` được dựng trong `with_failure_detail()` với try/catch riêng: nếu lỗi thì ghi `InternalFailure`, và callback vẫn chạy đúng một lần nhưng không có phạm vi chi tiết (event không có `line`/`matbao`).
- Action Scheduler: mọi exception của action được trace đều có context `action` (`hook`, `action_id`), kể cả action không liên quan đơn.
- Chỉ khi tham số đầu tiên (`args[0]`) là số nguyên dương thì mới có tag `order_id`, context ngữ cảnh đơn, và exception được gửi trong `Monitor::with_order_context()` để `Scrubber` che giá trị người mua có trong message.

### Kiểm thử với `SentrySink`

Test tích hợp không gửi HTTP thật. `tests/integration/Support/SentrySink::install(FakeHttp $http, host, project)` đăng ký một Sentry giả trên `FakeHttp`, parse envelope và cho các assert:

```php
$sink = SentrySink::install( $this->http );
$sink->respond_with( 429, array( 'retry-after' => '30' ) ); // hoặc fail_transport()
// ... chạy luồng ...
$this->assertCount( 1, $sink->events() );
$this->assertSame( 1, $sink->request_count() );
```

- `events()`, `transactions()`, `logs()`, `check_ins()` trả các item đã parse; `raw_bodies()` và `envelope_headers()` cho test kiểm tra không lộ dữ liệu.
- Hàng test bật giám sát dùng `MonitoringFixture::enable_monitoring()` (lưu DSN UI trỏ `sentry.test` project 3, bật cờ, reset `Monitor`). Gọi `reset_monitoring()` trong `tear_down()`.
- Test thay redactor bằng bản ném lỗi để chứng minh event bị bỏ (không gửi) khi chính bộ lọc lỗi.
- `MonitoringOverrides::allowed()` quyết định khi nào filter override cấu hình (chỉ trong test suite hoặc môi trường `local`/`development`); hàm thuần này có test ma trận đầu vào.

### Hiệu năng, metric và request path

- **`MetricAttributes`** lọc thuộc tính metric theo danh sách cho phép (khóa lạ bị bỏ; giá trị lạ của `error_code`, `endpoint`, `status_class`, `hook` thành `other`), nên metric không mang dữ liệu người dùng hay máy chủ. **`MetricBuffer`** gom metric đến khi flush; **`MetricFactory`** dựng các đối tượng `Metric`; `SentryBackend` dựng envelope `trace_metric` bằng `Event::createMetrics()` rồi gửi qua `captureEvent()` (không dùng `\Sentry\trace_metrics()`). Cả bốn thuộc tính (`error_code`, `endpoint`, `status_class`, `hook`) lạ đều rơi về `other`.
- **`SqlShape`** biến SQL đã prepare thành mẫu (số đứng riêng thành `%d`, mọi literal có dấu nháy làm cả mô tả bị lọc) để Rustrak gom shape và phát hiện N+1. `InvoiceRepository` bọc truy vấn qua `traced()`; truy vấn của WooCommerce không được trace.
- **`SendBudget`** giới hạn tổng thời gian gửi lúc shutdown (khoảng 3 giây, được xóa sau khi gửi xong); hết ngân sách thì không gửi thêm và không mở circuit breaker của `WpHttpClient`.
- **`RequestTracing`** quyết định lấy mẫu request checkout (Classic, Blocks) và lưu đơn bằng `request_sample_rate` / `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE`, độc lập với tỉ lệ của tác vụ nền. Request đã nằm trong transaction REST của plugin thì thành span con.
- **`DeferredTransactions`** giữ transaction của request path (tối đa 10, giữ nguyên thời điểm kết thúc và trace header) để gửi sau khi đã đóng phản hồi; không có `fastcgi_finish_request`/`litespeed_finish_request` thì bỏ.
- `SentrySink::metrics()` trả các item `trace_metric` đã parse cho test tích hợp.

### Rustrak cho kiểm chứng thủ công

`compose.yaml` có service `rustrak` (profile `rustrak`, image ghim `rustrak/rustrak-server:v0.38.1`, cổng `127.0.0.1:${EINV_RUSTRAK_PORT:-18099}`, `RUSTRAK_N_PLUS_ONE_MIN_DURATION_MS=10`), mặc định không chạy. `docker compose up -d` thường không khởi động nó; dùng `docker compose --profile rustrak up -d --wait rustrak` (admin dev `dev@example.com` / `devpassword123`, chỉ dành cho dev).

`scripts/rustrak-verify.sh` chạy end to end: tạo project, đặt DSN và tỉ lệ request bằng hằng trong `wp-config.php` (xóa khi thoát), dùng Mắt Bão giả của `tests/e2e` để tạo hóa đơn, chạy recovery sweep với hơn 5 hóa đơn kẹt và đồng bộ trạng thái, rồi kiểm qua API Rustrak: bốn metric, issue N+1 trên `einvoice_matbao_attempt`, `queue.latency_ms` của transaction tạo nháp và check-in `ok` của monitor status sync. Script đổi mật khẩu admin và thêm hằng E2E vào site dev, nên chỉ chạy trên stack dev.

## Quy tắc tạo nháp và giới hạn đã biết

- **Tiền nguyên VND:** dòng có net, tax hoặc total lẻ bị từ chối (`failed`), bất kể `price_num_decimals`. Fee và shipping 0 đồng bị bỏ khỏi hóa đơn; dòng sản phẩm miễn phí được gửi với `TSuat` theo bảng ánh xạ như mọi dòng khác (cần thuế suất đã lưu, xem trên).
- **Chiết khấu:** plugin gửi đơn giá sau giảm trong `DGia`, `TLCKhau` = `STCKhau` = 0 và `ThTienChuaCK` = `ThTien` = net. Demo chấp nhận cả shape này lẫn shape giá niêm yết (`DGia` gốc, `TLCKhau`, `STCKhau`) với cùng tổng; hóa đơn vì vậy không hiện giá gốc hay % chiết khấu. API **không** đối chiếu chéo các trường của dòng, nên `DraftPayloadBuilder` phải tự giữ số học nhất quán.
- **`DGia` không chia hết** (net 100000, số lượng 3): làm tròn 6 chữ số thập phân; demo chấp nhận vì `ThTien` được gửi tường minh.
- **`TgTTTBChu`** (tổng tiền bằng chữ) có dấu tiếng Việt; demo chấp nhận.
- **Retry dùng Action Scheduler**, nên các khoảng chờ là cận dưới: WP-Cron phải chạy thì retry mới chạy.
- **Chống trùng phía Mắt Bão không nguyên tử:** demo ngày 31/10/2026 cho thấy 5 request song song cùng `MTChieu`/mẫu tạo 2 nháp (ADR [0001](adr/0001-matbao-reference-as-sole-dedup-key.md)). Plugin không bao giờ gửi hai create đồng thời cho một đơn (`UNIQUE(order_id)`, claim `pending -> sending`, tra cứu trước retry). Nếu tra cứu vẫn trả nhiều nháp cho một `MTChieu`, plugin không chọn mà dừng ở `matbao_lookup_mismatch` cho admin.
- **Kiểm tra trùng theo từng mẫu:** cùng `MTChieu` dưới mẫu khác tạo được nháp mới. Tra cứu chỉ tìm một mẫu (`mauSo`/`kiHieu` bắt buộc), nên nháp dưới mẫu khác không thấy; vì vậy đổi mẫu mặc định dừng thay vì tạo mới.
- **Response tra cứu không có tổng tiền hay người mua:** kiểm tra tổng chỉ chạy khi Mắt Bão trả `tgTTTBSo`; so `nMua_Ten`/`nMua_MST` với snapshot chỉ chạy khi response có các trường này.
- **Sweep cũng chạy trên Action Scheduler:** nếu Action Scheduler ngừng hẳn, không gì được phục hồi và không có cảnh báo.
- **Nháp được nhận qua tra cứu** giữ `NLap` mà Mắt Bão báo, có thể sớm hơn ngày nhận.
- **Mã lỗi 308 và 327** của Mắt Bão chưa tái hiện được trên demo; mẫu không tồn tại hoặc hết số trả lỗi 201 "Trường 'KHMSHDon','KHHDon' bị thiếu hoặc không hợp lệ.".
- **Chưa kiểm chứng:** ký, phát hành và hành vi production; Mắt Bão có tự làm mới token 24 giờ sớm hay không.

Kết quả đầy đủ trên API demo: [research/e2e-demo-results.md](research/e2e-demo-results.md).

## Phiên bản ghim và giới hạn môi trường

Hai tổ hợp được kiểm thử: tối thiểu được hỗ trợ và mới nhất.

| Thành phần | Tối thiểu (`docker/min.env`) | Mới nhất (mặc định `compose.yaml`) |
|---|---|---|
| WordPress | 6.6.2 (`wordpress:6.6.2-php8.2-apache`) | 7.1.4 (`wordpress:7.1.4-php8.5-apache`) |
| PHP | 8.2 (từ image WordPress) | 8.5 (từ image WordPress) |
| WP-CLI | `wordpress:cli-2.12.0-php8.2` | `wordpress:cli-2.12.0-php8.5` |
| WooCommerce | 9.8.7 | 11.2.1 |
| MariaDB | 11.8 | 11.8 |
| wp-phpunit | ~6.6.0 (`einv-setup` cài vào `/opt/wp-phpunit`) | ~7.1.0 (`composer.lock`) |

- `scripts/check.sh --min` dùng project `<COMPOSE_PROJECT_NAME>-min` trên cổng `EINV_HTTP_PORT`+1 (mặc định 8081). Không chạy cả hai tổ hợp cùng lúc trong một worktree: chúng dùng chung bind mount `vendor/`.
- Ghi đè preset bằng `EINV_WORDPRESS_IMAGE`, `EINV_WPCLI_IMAGE`, `EINV_WOOCOMMERCE_VERSION`, `EINV_WP_PHPUNIT_VERSION` và `EINV_WP_PHPUNIT_DIR`.
- Nâng phiên bản đồng bộ: `docker/Dockerfile`, `compose.yaml`, `docker/min.env` và `composer.json`.
- Các phiên bản trung gian (PHP 8.3/8.4, WordPress 6.7–7.0, WooCommerce 9.9–11.1) không được kiểm thử trực tiếp.
- Bug core WooCommerce 9.8: Store API checkout trả 500 ("Undefined array key") khi không bật cổng thanh toán nào. Không phải lỗi plugin; fixture integration bật `bacs`.
- WooCommerce 9.8 không có REST API `wc/v4`, nên test privacy đơn v4 bị bỏ qua trên tổ hợp tối thiểu (feature-detect).
- PHPCS `testVersion` không có tác dụng (không cài PHPCompatibility); mức sàn PHP được bảo đảm bằng PHPStan (`phpVersion` 80200) và `php -l` trên PHP 8.2.
- WP-CLI 2.12 in deprecation notice của PHP 8.5 khi chạy `einv-setup`; vô hại.
- Kích hoạt khi thiếu WooCommerce bị core WordPress từ chối qua header `Requires Plugins`. Nếu WooCommerce bị tắt hoặc gỡ sau đó, plugin tự tắt ở request admin kế tiếp và hiện admin notice tiếng Việt.
- Không có `composer install` (thiếu `vendor/`), plugin đứng yên thay vì fatal. Gói phát hành phải gồm `vendor/` build bằng `composer install --no-dev`.

## CI

Mỗi mối quan tâm một workflow trong `.github/workflows/`:

| Workflow | Trigger | Việc làm |
|---|---|---|
| `assets.yml` | PR, `main` | test bun, build, kiểm tra CSS scope và không dùng CDN |
| `php.yml` | PR, `main` | matrix `PHP (min)` / `PHP (latest)`: PHPCS, PHPStan, hai bộ PHPUnit, floor guard |
| `e2e.yml` | `main` | browser E2E từ replay cache đã commit (`tests/e2e`) |
| `release.yml` | tag `v*.*.*` | kiểm tag, gọi ba workflow trên, đóng gói, smoke, publish |

- `PHP (min)` chạy thêm `php -l` trên PHP 8.2; cả hai job chạy `composer analyse:floor-guard`. Browser E2E và smoke zip chỉ chạy trên tổ hợp mới nhất.
- `assets`, `php` và `e2e` có `workflow_call`, nên `release.yml` dùng lại làm cổng.

## Phát hành

1. Nâng `Version:` và `EINVOICE_MATBAO_VERSION` trong `einvoice-matbao.php` cùng lúc (`scripts/plugin-version.sh` kiểm tra) và merge vào `main`.
2. Tạo và đẩy tag: `git tag vX.Y.Z && git push origin vX.Y.Z` (`vX.Y.Z-rc.N` tạo prerelease).
3. `release.yml` kiểm tag = header = hằng số, chạy các workflow assets, PHP và E2E làm cổng, build zip bằng `scripts/build-zip.sh`, cài zip vào WordPress + WooCommerce sạch (`scripts/smoke-zip.sh`), attest provenance và publish Release với ghi chú tự sinh, file zip và `.sha256`.

Build local bằng `scripts/build-zip.sh` (cần bun, zip, curl và Docker hoặc PHP ≥ 8.2 + Composer); kết quả ở `dist/`.

- Thư viện đóng kèm (Sentry SDK, Guzzle PSR-7, Symfony, PSR) được `scripts/scope-vendor.sh` đổi namespace sang `LTTech\EinvoiceMatbao\Vendor\…` bằng PHP-Scoper (`scoper.inc.php`), để plugin khác mang bản Sentry/Guzzle riêng không xung đột. Phar PHP-Scoper ghim version + sha256 trong `scripts/php-scoper.sha256`; symbol WordPress/WooCommerce/Action Scheduler giữ nguyên, lấy từ `php-stubs/*` đúng version trong `composer.lock`.
- Dev/test dùng `vendor/` chưa scope; chỉ zip phát hành được scope. `scripts/smoke-zip.sh` kiểm tra zip không còn namespace thư viện chưa prefix, kích hoạt được khi một mu-plugin đã nạp `Sentry\SentrySdk` và `GuzzleHttp\Psr7\Request` chưa scope, và gửi event, transaction, log, check-in thật tới một Sentry giả trong container.
- Thứ tự build: `scripts/build-zip.sh` chạy `scope-vendor.sh` (phar PHP-Scoper ghim sha256, không thêm vào `composer.json`), dump lại autoload, và fail nếu registry rename lỗi. Chạy `scripts/smoke-zip.sh dist/einvoice-matbao-X.Y.Z.zip` để kiểm tra lại kết quả.
- **Giới hạn đã biết:** cài từ source checkout (chưa scope) có thể xung đột nếu site đã nạp một bản Sentry SDK khác. Đây là giới hạn của bản source, không phải của zip phát hành.
- **Giới hạn đã biết:** cài từ source checkout (chưa scope) trên site đã chạy Sentry: số lượng event bị plugin loại bỏ (client report) có thể được cộng vào client report của site. Chỉ là con số đếm, không chứa dữ liệu cá nhân; zip phát hành không bị ảnh hưởng.
- Đổi DSN, cờ bật hoặc sample rate không cần build lại; mọi thứ chạy từ cấu hình lưu trong DB và hằng wp-config.

## Browser E2E và kiểm tra API demo Mắt Bão

`tests/e2e/` chứa bộ test trình duyệt (checkout, cài đặt, hóa đơn, lỗi và retry, thay đổi đơn, đơn vị tính và phân quyền; server Mắt Bão giả; là cổng CI của pipeline phát hành) và harness có bảo vệ cho API demo. Xem [tests/e2e/README.md](../tests/e2e/README.md) và [research/e2e-demo-results.md](research/e2e-demo-results.md).

## Quy ước dự án

- Tài liệu viết tiếng Việt; code comments, commit (Conventional Commits) và PR viết tiếng Anh; chuỗi UI tiếng Việt qua text domain `einvoice-matbao`. Chi tiết trong [`AGENTS.md`](../AGENTS.md).
- Issue và spec nằm trong GitHub Issues ([`agents/issue-tracker.md`](agents/issue-tracker.md)); thay đổi hành vi đi qua OpenSpec (`openspec/`).
