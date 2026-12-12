# Hướng dẫn sử dụng

Tài liệu này dành cho **chủ cửa hàng, quản trị viên WordPress và kế toán**. Nội dung gồm cài đặt, cấu hình kết nối Mắt Bão, quy trình hóa đơn hằng ngày và cách xử lý lỗi.

- **Cần biết trước:** quản trị WordPress/WooCommerce cơ bản, có tài khoản hóa đơn điện tử Mắt Bão với thông tin đăng nhập API.
- **Không bao gồm:** môi trường phát triển, kiểm thử, phát hành. Xem [Tài liệu phát triển](phat-trien.md).

> **Plugin chỉ tạo hóa đơn nháp.** Kế toán luôn kiểm tra rồi ký/phát hành trên trang quản lý của Mắt Bão. Plugin không bao giờ ký, phát hành, sửa hay hủy hóa đơn.

## Plugin làm gì

Khi một đơn WooCommerce chuyển sang **Hoàn thành** (`completed`), plugin tự tạo một **hóa đơn GTGT nháp** trên Mắt Bão từ số tiền và thuế đã lưu trên đơn.

```text
Khách đặt hàng ──> Đơn "Hoàn thành" ──> Plugin tạo nháp trên Mắt Bão ──> Kế toán kiểm tra, ký, phát hành trên Mắt Bão
  (có/không yêu cầu     (thủ công hoặc       (nền, tự thử lại khi
   xuất hóa đơn)         tự động)             Mắt Bão lỗi tạm thời)
```

Các điểm chính:

- **Mỗi đơn tối đa một hóa đơn gốc.** Thử lại, gửi lại hay chuyển trạng thái nhiều lần đều không tạo thêm hóa đơn.
- **Mọi đơn hoàn thành sau khi bật plugin đều được xử lý**, kể cả khách không yêu cầu xuất hóa đơn (gọi là *người mua vãng lai*). Đơn cũ trước khi bật plugin không được quét.
- **Trạng thái đơn không bao giờ bị đổi.** Lỗi hóa đơn chỉ hiện trên trang quản lý hóa đơn và cảnh báo.
- **Một đơn vị xuất hóa đơn, tiền VND**, phù hợp dịch vụ/sản phẩm số.

## Yêu cầu hệ thống

| Thành phần | Phiên bản tối thiểu | Đã kiểm thử đến |
|---|---|---|
| PHP | 8.2 | 8.5 |
| WordPress | 6.6 | 7.1 |
| WooCommerce | 9.8 | 11.2 |

Thêm vào đó:

- Đơn vị tiền tệ của cửa hàng là **VND**, số tiền nguyên đồng.
- **WP-Cron** (hoặc cron hệ thống gọi `wp-cron.php`) phải chạy, vì việc tạo nháp và thử lại chạy nền qua Action Scheduler.
- Hỗ trợ cả HPOS và bảng đơn cũ, cả checkout cổ điển (Classic) và Checkout Blocks.

## Cài đặt

1. Tải `einvoice-matbao-X.Y.Z.zip` ở trang [Releases](https://github.com/lttech-vn/wordpress-plugin-einvoice-matbao/releases). File zip đã gồm đủ thư viện, không cần Composer hay bun.
2. (Tùy chọn) Kiểm tra file tải về:

   ```sh
   shasum -a 256 -c einvoice-matbao-X.Y.Z.zip.sha256
   # hoặc
   gh attestation verify einvoice-matbao-X.Y.Z.zip --repo lttech-vn/wordpress-plugin-einvoice-matbao
   ```

3. Trong wp-admin, mở **Plugin → Cài mới → Tải plugin lên** (*Plugins → Add New → Upload Plugin*), chọn file zip rồi **Kích hoạt**. WooCommerce phải đang hoạt động; nếu không, WordPress từ chối kích hoạt.
4. Thêm khóa mã hóa vào `wp-config.php` (mục tiếp theo) **trước khi** nhập thông tin đăng nhập.

**Cập nhật:** làm thủ công, tải bản zip mới lên và chọn thay thế plugin hiện có. Dữ liệu và cài đặt được giữ nguyên.

## Bước 1: thêm khóa mã hóa

Mật khẩu Mắt Bão, webhook Lark và số CCCD của khách được mã hóa bằng khóa đặt trong `wp-config.php`. Thêm dòng sau, phía trên dòng `/* That's all, stop editing! */`:

```php
define( 'EINVOICE_MATBAO_ENCRYPTION_KEY', '<chuỗi ngẫu nhiên, tối thiểu 32 ký tự>' );
```

Tạo chuỗi ngẫu nhiên bằng một trong các lệnh:

```sh
openssl rand -base64 48
wp eval 'echo wp_generate_password( 64, false );'
```

**Lưu ý:**

- Thiếu khóa thì plugin **không lưu** thông tin đăng nhập và hiện thông báo trong trang cài đặt. Lựa chọn xuất hóa đơn **cá nhân** ở checkout cũng bị tắt, vì không thể lưu CCCD an toàn.
- **Sao lưu khóa cùng với cơ sở dữ liệu.** Đổi hoặc mất khóa thì thông tin đăng nhập đã lưu và CCCD đã mã hóa không đọc được nữa: phải nhập lại thông tin đăng nhập, và các đơn chưa tạo nháp có CCCD sẽ báo lỗi.
- Không đưa khóa vào git, ảnh chụp màn hình hay tin nhắn.

## Bước 2: cấu hình trên trang cài đặt

Mở menu **Hóa đơn Mắt Bão** ở thanh bên trái của wp-admin (mục chính, nằm dưới WooCommerce). Chỉ Administrator (quyền `manage_options`) thấy và dùng được trang này. Trang chia thành các tab:

| Tab | Nội dung |
|---|---|
| **Hóa đơn** (mở mặc định) | Tổng quan, danh sách hóa đơn, chi tiết, gửi lại |
| **Kết nối Mắt Bão** | Thông tin đăng nhập API và mẫu hóa đơn mặc định |
| **Xuất hóa đơn** | Mã tham chiếu, người mua vãng lai, đơn vị tính, bảng Ánh xạ thuế Mắt Bão |
| **Thông báo** | Cảnh báo Lark (có công tắc bật/tắt) và giám sát lỗi Sentry |
| **Nâng cao** | Gỡ plugin |

Chuyển tab không tải lại trang; mỗi tab có đường dẫn riêng (`&tab=connection`, …) nên có thể đánh dấu trang; đường dẫn cũ `&tab=lark` và `&tab=monitoring` vẫn mở tab Thông báo. Mỗi phần có nút **Lưu** riêng.

### Kết nối Mắt Bão (tab Kết nối Mắt Bão)

| Trường | Nhập gì |
|---|---|
| Môi trường | **Demo (thử nghiệm)** để chạy thử, **Production (thật)** khi dùng chính thức |
| Mã số thuế | MST của đơn vị xuất hóa đơn |
| Tên đăng nhập, Mật khẩu | Thông tin đăng nhập API, lấy trong mục cấu hình API của trang quản lý hóa đơn Mắt Bão |

Bấm **Lưu kết nối**, rồi **Kiểm tra kết nối**. Mật khẩu đã lưu không hiển thị lại; để trống ô mật khẩu nếu không muốn đổi.

### Mẫu hóa đơn mặc định (tab Kết nối Mắt Bão)

Sau khi kết nối thành công, danh sách mẫu GTGT của năm hiện tại được tải từ Mắt Bão (kèm số hóa đơn còn lại). Chọn một **mẫu số / ký hiệu** rồi bấm **Lưu mẫu mặc định**.

**Qua năm mới:** mẫu của năm cũ không còn dùng được. Đơn hoàn thành sau đó báo lỗi *Mẫu hóa đơn hết hiệu lực* cho đến khi bạn chọn mẫu của năm mới. Hãy chọn mẫu mới ngay đầu năm.

### Mã tham chiếu và người mua vãng lai (tab Xuất hóa đơn)

- **Prefix mã tham chiếu (MTChieu):** chữ cái không dấu hoặc chữ số. Mã tham chiếu của mỗi hóa đơn là `prefix + WC + mã đơn`, tối đa 20 ký tự, ví dụ `SHOPWC1234`. Đặt prefix ngắn để còn chỗ cho mã đơn.
- **Tên người mua vãng lai (NMua_Ten):** dùng khi đơn không có tên trong thông tin thanh toán. Nếu khách đã điền tên thanh toán thì hóa đơn dùng tên đó. Để trống thì dùng *Khách hàng không lấy hóa đơn*.

### Đơn vị tính (tab Xuất hóa đơn)

**Đơn vị tính mặc định (DVTinh)**, tối đa 50 ký tự, mặc định là *Gói*. Phí và phí vận chuyển luôn dùng đơn vị mặc định.

Muốn đặt riêng cho một sản phẩm, mở trang sửa sản phẩm, điền ô **Đơn vị tính hóa đơn**. Biến thể không đặt riêng thì dùng của sản phẩm cha. Sửa nhanh, sửa hàng loạt và nhập CSV chưa hỗ trợ trường này (giá trị đã có được giữ nguyên).

### Cảnh báo Lark (tab Thông báo, tùy chọn)

Tạo **custom bot** trong group Lark nhận cảnh báo, dán **Webhook URL** và **Secret ký** (nếu bot bật ký), tick **Bật cảnh báo Lark**, bấm **Lưu webhook** rồi **Gửi tin nhắn kiểm tra**. Webhook và secret được lưu mã hóa. Bỏ tick để tạm ngừng gửi tin mà vẫn giữ webhook; khi tắt, thông báo trong wp-admin vẫn hiện kèm ghi chú đã tắt cảnh báo Lark, và các lỗi phát sinh lúc tắt không được gửi bù khi bật lại. Site đã lưu webhook từ trước khi có công tắc được coi là đang bật.

**Tin tiến độ (tùy chọn):** hai công tắc **Báo khi tạo nháp** và **Báo khi hóa đơn được cấp mã/phê duyệt** mặc định tắt, kể cả khi site đã có webhook. Hai công tắc dùng chung webhook của cảnh báo Lark, nên cần lưu webhook trước; bật công tắc khi chưa có webhook sẽ bị từ chối.

- **Báo khi tạo nháp:** gửi tin mỗi khi có hóa đơn nháp, kể cả nháp được tạo lại.
- **Báo khi hóa đơn được cấp mã/phê duyệt:** gửi tin khi trạng thái chuyển sang *Đã cấp mã/tiếp nhận* hoặc *[Mẫu 04/SS] CQT đã phê duyệt*.

Tin tiến độ có nội dung cùng mức riêng tư với tin cảnh báo: số đơn, nhãn trạng thái và đường dẫn tới đơn, không có thông tin người mua. Khi công tắc đang tắt, sự kiện xảy ra lúc đó không được gửi bù khi bật lại.

Tin Lark chỉ gồm mã đơn, loại lỗi, **Cách xử lý** (hướng dẫn cụ thể cho loại lỗi đó) và đường dẫn tới đơn trong wp-admin, không có thông tin cá nhân người mua.

### Thuế GTGT của sản phẩm (WooCommerce)

Plugin chỉ đọc thuế WooCommerce đã lưu trên đơn. Mỗi dòng chịu thuế phải có **đúng một** thuế suất, và thuế suất đó phải thuộc một hàng của bảng **Ánh xạ thuế Mắt Bão** (tab **Xuất hóa đơn**): 10%, 8%, 5%, 0%, KCT, KKKNT hoặc Khác. Cấu hình lớp thuế, điền bảng và gán cho từng loại sản phẩm theo **[Thiết lập thuế GTGT](thiet-lap-thue.md)** trước khi chạy thử.

### Chạy thử trước khi dùng thật

1. Chọn môi trường **Demo**, nhập thông tin đăng nhập demo của Mắt Bão, chọn mẫu demo.
2. Đặt một đơn thử và chuyển sang **Hoàn thành**.
3. Sau khoảng một phút (khi WP-Cron chạy), mở đơn và xem hộp **Hóa đơn Mắt Bão** báo *Đã tạo nháp*.
4. Trước khi dùng thật, thử thêm một đơn có dòng **KKKNT** (kiểm `TSuat = -2`) và một dòng thuế suất **Khác** (ví dụ 3,5%) trên Demo, vì hai loại này cần kiểm trên Mắt Bão.
5. Kiểm tra nháp trên trang demo của Mắt Bão, rồi chuyển sang **Production** và chọn mẫu thật.

## Checkout: khách yêu cầu xuất hóa đơn

Dưới phần thông tin thanh toán có ô **Yêu cầu xuất hóa đơn**. Không tick thì đơn vẫn được tạo nháp với **người mua vãng lai**. Khi đó plugin gửi các thông tin thanh toán mà khách đã điền và hợp lệ: tên, địa chỉ, số điện thoại và email. Thông tin sai định dạng (điện thoại, email) bị bỏ qua, không làm đơn lỗi.

Khi tick, khách chọn **Cá nhân** hoặc **Doanh nghiệp**:

| Loại | Cần có |
|---|---|
| Cá nhân | Họ tên và số điện thoại (lấy từ thông tin thanh toán), **số CCCD** (đúng 12 chữ số). Địa chỉ lấy từ **địa chỉ thanh toán** |
| Doanh nghiệp | **Tên doanh nghiệp**, **mã số thuế** (10 hoặc 13 chữ số, có thể có dấu `-` trước 3 số cuối). Số điện thoại và email lấy từ thông tin thanh toán. Địa chỉ xuất hóa đơn lấy từ **địa chỉ thanh toán**, nên doanh nghiệp điền **địa chỉ đăng ký** vào ô địa chỉ thanh toán |

Plugin không có ô địa chỉ xuất hóa đơn riêng. Hóa đơn ghi địa chỉ thanh toán gồm địa chỉ dòng 1, dòng 2, thành phố và tỉnh/thành, nối bằng dấu phẩy. Cửa hàng cần giữ trường địa chỉ thanh toán được bật ở checkout; nếu tắt, khách không nhập được địa chỉ và yêu cầu cá nhân hoặc doanh nghiệp sẽ báo lỗi.

Dữ liệu sai được báo ngay trên trình duyệt và kiểm tra lại ở máy chủ. Plugin chỉ kiểm tra **định dạng**, không xác minh danh tính hay tra cứu MST.

**Checkout Blocks:** plugin có block *Yêu cầu xuất hóa đơn*, tự chèn sau phần thông tin liên hệ. Nếu trang Thanh toán đã được tùy biến trước khi bật plugin, hoặc block không hiện ở trang ngoài, hãy mở trang Thanh toán trong trình soạn thảo, thêm block **Yêu cầu xuất hóa đơn** rồi lưu.

## Quy trình hằng ngày

### Plugin tạo nháp thế nào

Khi đơn chuyển sang **Hoàn thành**, plugin:

1. Chụp lại thông tin người mua tại thời điểm đó (*snapshot*). Mọi lần gửi đều dùng bản chụp này.
2. Kiểm tra dữ liệu: tiền VND nguyên đồng, thuế suất hợp lệ, tổng các dòng khớp tổng đơn, mẫu hóa đơn còn hiệu lực.
3. Gửi tạo nháp lên Mắt Bão ở chế độ nền.

Nội dung hóa đơn:

- Mỗi sản phẩm là một dòng, với **giá sau giảm** (hóa đơn không hiện giá gốc hay % chiết khấu). Phí và vận chuyển là dòng riêng; dòng phí 0 đồng bị bỏ.
- Thuế suất lấy từ thuế WooCommerce đã lưu trên từng dòng, theo bảng **Ánh xạ thuế Mắt Bão** (tab **Xuất hóa đơn**): **10%, 8%, 5%, 0%**, **KCT** (`TSuat = -1`), **KKKNT** (`TSuat = -2`), hoặc **Khác** (gửi đúng phần trăm, ví dụ 3,5%). Thuế suất không thuộc bảng (ví dụ 7%) bị chặn. Dòng không lưu thuế suất nào (kể cả sản phẩm có trạng thái thuế *Không*) bị chặn với *Sản phẩm chưa được cài đặt thuế*.
- **Ngày lập** là ngày gửi thành công lên Mắt Bão.
- **Đơn 0 đồng** không được tạo nháp; hóa đơn hiện trạng thái *Bỏ qua* để admin kiểm tra.

### Xem trạng thái hóa đơn

- **Trên trang đơn hàng:** hộp **Hóa đơn Mắt Bão** hiện trạng thái plugin, mã tham chiếu, mã hóa đơn Mắt Bão, mẫu/ký hiệu, loại lỗi và lý do. Khi đã có nháp, hộp hiện thêm trạng thái trên Mắt Bão, số hóa đơn, MCCQT và link **Xem chi tiết hóa đơn** (chỉ người có quyền `manage_options` thấy link này).
- **Danh sách đơn hàng:** bộ lọc **Hóa đơn** để lọc đơn theo trạng thái hóa đơn.
- **Hóa đơn Mắt Bão, tab Hóa đơn** (đường dẫn cũ *Danh sách hóa đơn* tự chuyển về đây):
  - Ô tổng quan: *Lỗi / cần xử lý*, *Đang chờ gửi*, *Đã tạo nháp* (tổng và hôm nay).
  - Lọc theo trạng thái, tìm theo mã đơn hoặc đầu mã tham chiếu.
  - Trang **Chi tiết**: lịch sử từng lần gửi, kết quả, thông điệp từ Mắt Bão. Số CCCD luôn được che, chỉ hiện 4 số cuối.

| Trạng thái | Ý nghĩa | Cần làm |
|---|---|---|
| Chờ gửi / Đang gửi | Đang xếp hàng hoặc đang gọi Mắt Bão; lỗi tạm thời đang chờ thử lại | Không cần, trừ khi kéo dài nhiều giờ (kiểm tra WP-Cron) |
| Đã tạo nháp | Nháp đã có trên Mắt Bão | Kế toán kiểm tra, ký, phát hành trên Mắt Bão |
| Lỗi | Dữ liệu sai hoặc Mắt Bão từ chối; không tự thử lại | Sửa nguyên nhân rồi **Gửi lại** |
| Lỗi cần xử lý | Hết lượt thử lại, hoặc tìm thấy hóa đơn không khớp trên Mắt Bão | Kiểm tra trên Mắt Bão, rồi **Gửi lại** nếu phù hợp |
| Chưa cấu hình | Thiếu kết nối, thiếu mẫu, mẫu hết hiệu lực hoặc bị từ chối | Sửa trang cài đặt rồi **Gửi lại** |
| Đã dừng | Đơn rời *Hoàn thành* hoặc được hoàn tiền trước khi gửi | Xem lại đơn; chuyển lại *Hoàn thành* để tạo tiếp |
| Bỏ qua | Đơn 0 đồng | Kiểm tra tay nếu cần hóa đơn |

### Trạng thái trên Mắt Bão

Hóa đơn có hai lớp trạng thái, không thay thế nhau:

- **Trạng thái plugin** (bảng trên): plugin đã tạo được nháp hay chưa.
- **Trạng thái trên Mắt Bão**: nháp đang ở bước nào trên Mắt Bão, plugin đọc từ Mắt Bão sau khi nháp đã được tạo.

| Mã | Nhãn hiển thị | Nhóm | Ghi chú |
|---|---|---|---|
| 0 | Đã xóa trên Mắt Bão | Lỗi | Plugin tự ghi, không phải mã của Mắt Bão. Xem [Đồng bộ](#đồng-bộ-trạng-thái-mắt-bão) |
| 1 | Nháp | Đang xử lý | |
| 2 | Lỗi ký | Lỗi | Cảnh báo, xem [Cảnh báo](#cảnh-báo) |
| 3 | Chưa gửi CQT | Đang xử lý | |
| 4 | Đã cấp mã/tiếp nhận | Đã cấp | Trạng thái cuối, không tra cứu lại |
| 5 | CQT chưa phản hồi | Đang xử lý | |
| 6 | Không đủ điều kiện cấp mã/tiếp nhận | Lỗi | Cảnh báo, xem [Cảnh báo](#cảnh-báo) |
| 7 | [Mẫu 04/SS] Chưa tạo tờ khai | Đang xử lý | |
| 8 | [Mẫu 04/SS] CQT chưa tiếp nhận | Đang xử lý | |
| 9 | [Mẫu 04/SS] CQT đã phê duyệt | Đang xử lý | |

Mã ngoài bảng (ví dụ 12, nếu Mắt Bão bổ sung) hiện đúng tên Mắt Bão trả về, không cảnh báo.

### Đồng bộ trạng thái Mắt Bão

- **Tự động mỗi giờ** (WP-Cron, nhóm *einvoice-matbao*): tối đa **200 hóa đơn** mỗi lượt đồng bộ. Chỉ chọn hóa đơn đã tạo nháp, ngày lập trong **30 ngày** gần nhất (theo giờ Việt Nam) và chưa ở trạng thái cuối (*Đã cấp mã* hoặc *Đã xóa*). Hóa đơn kiểm tra lâu nhất được ưu tiên, nên danh sách luôn xoay vòng. Hóa đơn tạo trước khi nâng cấp plugin cũng được đồng bộ.
- **Nút Kiểm tra trạng thái** trên chi tiết hóa đơn đã tạo nháp: tra cứu ngay và ghi kết quả (trạng thái Mắt Bão, số hóa đơn, MCCQT, ghi chú CQT, thời điểm đồng bộ). Hóa đơn ở trạng thái plugin khác chỉ được đọc, không ghi.
- Đồng bộ **không bao giờ** đổi trạng thái plugin, tạo lại, gửi lại hay xóa hóa đơn.
- Lỗi tra cứu (mạng, Mắt Bão lỗi) giữ nguyên trạng thái đã có. Phản hồi không đọc được hoặc không khớp hóa đơn cũng được giữ nguyên.
- Khi Mắt Bão lỗi tạm thời, lượt đồng bộ dừng và tạm nghỉ 15 phút, 30 phút, 1 giờ, 2 giờ, 4 giờ, tối đa 6 giờ, rồi tự thử lại; nút *Kiểm tra trạng thái* vẫn dùng được và lần tra cứu thành công đưa đồng bộ về mỗi giờ.
- **Đã xóa trên Mắt Bão** chỉ được ghi khi Mắt Bão báo rõ nháp không tồn tại (mã lỗi 301 hoặc danh sách *không tìm thấy*). Phản hồi lạ không bao giờ đánh dấu là đã xóa.
- Ghi chú CQT được che trước khi hiển thị.

### Liên kết đơn và hóa đơn

- Danh sách hóa đơn: cột **Đơn** mở trang sửa đơn hàng; đơn đã bị xóa hiện dạng chữ.
- Chi tiết hóa đơn: link **Xem đơn #N**.
- Hộp **Hóa đơn Mắt Bão** trên đơn: link **Xem chi tiết hóa đơn** (chỉ người có quyền `manage_options`, vì trang hóa đơn cần quyền này).
- Chi tiết hóa đơn có địa chỉ riêng (`…&tab=invoices&invoice=<ID>`). Địa chỉ này mở thẳng chi tiết; nút **Chi tiết** và **‹ Danh sách** cập nhật địa chỉ theo, nên nút Back của trình duyệt và bookmark hoạt động. Mã hóa đơn không hợp lệ thì mở danh sách.

### Khách xem hóa đơn trong My Account

Khách đã đăng nhập, là chủ đơn, thấy mục **Hóa đơn điện tử** ở trang xem đơn (My Account → Đơn hàng → Xem). Khách vãng lai (đơn không gắn tài khoản), trang cảm ơn và người khác không thấy mục này.

| Hiển thị cho khách | Khi nào |
|---|---|
| Đang xuất hóa đơn | Nháp mới tạo, chờ cấp mã, hoặc hóa đơn đã cấp nhưng thiếu mã hóa đơn trên Mắt Bão |
| Đang xử lý, cửa hàng sẽ liên hệ nếu cần | Hóa đơn lỗi hoặc cần cửa hàng xử lý; không hiện chi tiết lỗi |
| Đơn hàng không cần xuất hóa đơn | Đơn bị bỏ qua (ví dụ đơn 0 đồng) |
| Đã xuất hóa đơn | Hóa đơn đã cấp mã; hiện số hóa đơn, ký hiệu, ngày lập và nút **Tải hóa đơn (PDF)** |
| Hóa đơn đã được điều chỉnh, vui lòng liên hệ cửa hàng | Hóa đơn đã cấp nhưng bị xóa bỏ hoặc thay thế; không có nút tải |

- Nút tải chỉ có khi hóa đơn đã cấp mã, không bị xóa bỏ hay thay thế. Nháp không bao giờ có nút tải, kể cả khi ai đó tự dựng đường dẫn.
- Mỗi lần khách bấm tải, plugin kiểm tra lại trạng thái trên Mắt Bão rồi mới lấy PDF; không lưu PDF trên site. Nếu Mắt Bão lỗi hoặc không xác nhận hóa đơn, khách quay lại trang đơn với thông báo lỗi.
- Mỗi lần tải, plugin gọi Mắt Bão một lần để tra cứu và một lần để tải PDF (thêm lần đăng nhập lại nếu phiên hết hạn), nên khi Mắt Bão chậm thì khách phải chờ. Hiện chưa giới hạn số lần tải theo từng đơn.
- Đường dẫn tải có nonce theo từng đơn, chỉ dùng được khi đang đăng nhập đúng tài khoản chủ đơn.
- Lưu ý theme: mục này chèn qua hook `woocommerce_order_details_after_order_table`. Theme ghi đè template `order/order-details.php` mà không gọi hook này sẽ không hiện mục; thêm lại `do_action( 'woocommerce_order_details_after_order_table', $order )` vào template đó.

### Tự động thử lại

Khi Mắt Bão không phản hồi, lỗi máy chủ hoặc báo trùng mã tham chiếu, plugin tự thử lại sau **1 phút, 5 phút, 15 phút, 1 giờ và 6 giờ**. Không có cảnh báo trong lúc chờ. Sau lần thứ năm vẫn lỗi, hóa đơn chuyển sang **Lỗi cần xử lý** và gửi cảnh báo.

Trước mỗi lần gửi lại sau một kết quả không rõ, plugin **tra cứu Mắt Bão theo mã tham chiếu**. Nếu nháp đã được tạo thì dùng nháp đó, không tạo thêm. Khoảng thời gian chờ là tối thiểu: WP-Cron chậm thì thử lại cũng chậm.

Mỗi 15 phút, plugin cũng tự gửi tiếp các hóa đơn bị kẹt (ví dụ máy chủ khởi động lại khi đang gửi).

### Gửi lại và kiểm tra trạng thái

Trên trang chi tiết hóa đơn, Administrator có:

- **Kiểm tra trạng thái:** tra cứu nháp trên Mắt Bão. Kết quả cho biết nháp còn, đã bị xóa, hoặc không còn ở trạng thái Nháp (đã phát hành hay xử lý trên Mắt Bão). Với hóa đơn đã tạo nháp, kết quả còn được ghi vào hóa đơn và hiện ở cột *Mắt Bão* (xem [Đồng bộ trạng thái Mắt Bão](#đồng-bộ-trạng-thái-mắt-bão)); đồng bộ tự động vẫn chạy mỗi giờ.
- **Gửi lại:** dùng cho trạng thái *Lỗi*, *Lỗi cần xử lý*, *Chưa cấu hình*, *Đã dừng*. Gửi lại luôn tra cứu trước nên không tạo trùng.

Một số trường hợp cần xác nhận thêm:

- **Nháp đã bị xóa trên Mắt Bão:** plugin không tự tạo lại. Sau khi *Kiểm tra trạng thái* xác nhận nháp không còn, tick ô xác nhận để tạo lại.
- **Đã đổi mẫu mặc định khi một lần gửi trước chưa rõ kết quả** (lỗi *Mẫu hóa đơn đã đổi giữa các lần gửi*): kiểm tra trên Mắt Bão rằng **chưa có** hóa đơn nào với mẫu cũ, nhập lại mã tham chiếu để xác nhận, rồi gửi lại bằng mẫu hiện tại.
- **Thông tin người mua sai:** sửa thông tin trên đơn trước, gửi lại sẽ kiểm tra lại. Nếu vẫn sai, plugin báo tên trường cần sửa.

### Sửa đơn hoặc hoàn tiền

| Thời điểm | Plugin làm gì |
|---|---|
| **Trước khi có nháp**, Shop Manager hoặc Administrator sửa thông tin người mua | Chụp lại thông tin người mua (nếu hợp lệ) |
| **Trước khi gửi**, đơn rời *Hoàn thành*, bị hủy hoặc hoàn tiền toàn phần | Dừng, không tạo nháp |
| **Trước khi gửi**, hoàn tiền một phần | Dừng và cảnh báo |
| **Sau khi có nháp**, đổi số tiền, người mua hoặc hoàn tiền | Chỉ cảnh báo (*Số tiền đơn hàng đổi sau khi có nháp*, *Người mua đổi sau khi có nháp*, *Đơn hàng hoàn tiền sau khi có nháp*) |

**Plugin không bao giờ sửa, hủy hay tạo lại nháp đã có.** Kế toán tự điều chỉnh hoặc hủy trên Mắt Bão. Sửa dữ liệu trực tiếp trong cơ sở dữ liệu (không qua WooCommerce) thì plugin không phát hiện được.

## Sửa yêu cầu xuất hóa đơn trên đơn hàng

Shop Manager và Administrator sửa được yêu cầu xuất hóa đơn ngay trên đơn: ở cột **Billing**, bấm biểu tượng bút chì (Sửa), chỉnh rồi bấm **Cập nhật** của đơn.

- Tick **Yêu cầu xuất hóa đơn**, chọn Cá nhân hoặc Doanh nghiệp, nhập tên, mã số thuế hoặc số CCCD. **Bỏ tick** để người mua thành vãng lai.
- **Số CCCD** đã lưu chỉ hiện dạng che (`********1234`); để trống là giữ nguyên.
- Dữ liệu sai không được lưu: sau khi lưu, đầu trang hiện "Chưa lưu thông tin xuất hóa đơn" kèm lỗi, yêu cầu cũ giữ nguyên.

Chi tiết xem mục *Nhân viên sửa thông tin xuất hóa đơn* trong [README](../README.md).

## Cảnh báo

Khi một hóa đơn cần người xử lý, plugin:

- Hiện **thông báo trong wp-admin** cho Administrator (tối đa 10 cảnh báo, có đường dẫn tới đơn, bấm **Ẩn** để tắt).
- Gửi **tin Lark** nếu đã cấu hình. Lark lỗi mạng thì gửi lại tối đa 3 lần; lỗi Lark không ảnh hưởng việc tạo hóa đơn.

Mỗi lỗi chỉ cảnh báo **một lần** cho mỗi đơn. Sau mỗi lần bạn bấm *Gửi lại*, lỗi đó có thể cảnh báo lại. Cảnh báo *Mắt Bão* (lỗi ký, không đủ điều kiện, nháp bị xóa) theo quy tắc riêng ở mục *Cảnh báo từ trạng thái Mắt Bão*.

Thông báo trong wp-admin cũng hiện dòng **Cách xử lý** cho từng đơn. Hướng dẫn này trùng với hướng dẫn trong hộp **Hóa đơn Mắt Bão** trên đơn và trang chi tiết hóa đơn, nên bạn có thể làm theo cùng một cách ở mọi nơi.

### Cảnh báo từ trạng thái Mắt Bão

Khi đồng bộ hoặc *Kiểm tra trạng thái* thấy hóa đơn chuyển sang một trong ba trạng thái dưới đây, plugin cảnh báo như các cảnh báo khác (wp-admin, Lark):

| Trạng thái | Cảnh báo | Cách xử lý |
|---|---|---|
| Lỗi ký (2) | Lỗi ký trên Mắt Bão | Hóa đơn bị lỗi ký trên Mắt Bão. Mở hóa đơn trên Mắt Bão, kiểm tra chữ ký số rồi ký lại; trạng thái tự cập nhật ở lần đồng bộ sau. |
| Không đủ điều kiện (6) | Không đủ điều kiện cấp mã/tiếp nhận | Cơ quan thuế không cấp mã/tiếp nhận hóa đơn. Xem ghi chú CQT trong chi tiết hóa đơn và xử lý trên Mắt Bão (điều chỉnh hoặc thay thế). |
| Đã xóa trên Mắt Bão (0) | Nháp đã bị xóa trên Mắt Bão | Hóa đơn nháp không còn trên Mắt Bão. Kiểm tra trên Mắt Bão; nếu nháp bị xóa nhầm, mở chi tiết hóa đơn, bấm **Kiểm tra trạng thái** rồi xác nhận tạo lại. |

- Cảnh báo khi chuyển sang trạng thái bất thường; các lần kiểm tra liên tiếp giữ nguyên trạng thái không cảnh báo lại (chuyển 2 → 1 → 2 vẫn cảnh báo lại ở lần thứ hai). Hóa đơn đã cấp mã không bao giờ bị cảnh báo.
- Khi Mắt Bão cập nhật lại (ví dụ đã ký lại), cảnh báo trạng thái tự biến mất.
- Mỗi hóa đơn chỉ có một mã cảnh báo. Cảnh báo trạng thái Mắt Bão **thay** cảnh báo đơn hàng đang có (ví dụ *Số tiền đơn hàng đổi sau khi có nháp*). Khi Mắt Bão trở lại bình thường, cảnh báo đơn hàng đang có không bị xóa.

## Xử lý lỗi thường gặp

Cách xử lý đầy đủ của mỗi lỗi giống nhau ở mọi nơi: hộp **Hóa đơn Mắt Bão** trên đơn, trang chi tiết hóa đơn, tin Lark và Sentry (context `invoice.hint`). Bảng dưới đây tóm tắt.

| Lỗi hiển thị | Nguyên nhân | Cách xử lý |
|---|---|---|
| Chưa cấu hình kết nối Mắt Bão | Chưa lưu thông tin đăng nhập | Nhập ở trang cài đặt, rồi gửi lại |
| Chưa chọn mẫu hóa đơn | Chưa có mẫu mặc định | Chọn mẫu, rồi gửi lại |
| Mẫu hóa đơn hết hiệu lực | Mẫu của năm cũ hoặc hết số | Chọn mẫu khác của năm hiện tại, rồi gửi lại |
| Mắt Bão từ chối mẫu hóa đơn | Mẫu/ký hiệu không hợp lệ phía Mắt Bão | Kiểm tra mẫu trên Mắt Bão, chọn lại |
| Tiền tệ không phải VND | Cửa hàng hoặc đơn dùng tiền tệ khác | Plugin chỉ hỗ trợ VND |
| Số tiền không nguyên đồng | Tổng thanh toán của một dòng (tiền hàng cộng thuế) lẻ đồng, ví dụ giá có phần thập phân. Giá đã gồm thuế không còn gây lỗi này | Sửa giá hoặc cấu hình thuế để tổng mỗi dòng là số nguyên đồng |
| Sản phẩm chưa được cài đặt thuế | Dòng sản phẩm (kể cả 0 đồng), hoặc phí/vận chuyển có tiền, không lưu thuế suất nào (kể cả trạng thái thuế *Không*) | Cài thuế theo [Thiết lập thuế GTGT](thiet-lap-thue.md#bước-4-gán-thuế-cho-từng-loại-sản-phẩm), bấm **Tính lại** trong đơn, rồi **Gửi lại** |
| Sản phẩm có quá nhiều dòng thuế | Dòng có hai thuế suất trở lên (thường do lớp thuế của sản phẩm có nhiều dòng thuế suất) | Chỉ giữ một dòng thuế suất trong lớp thuế, sửa thuế trên dòng trong đơn, rồi bấm **Tính lại** và **Gửi lại**. Xem [Thiết lập thuế GTGT](thiet-lap-thue.md#sửa-đơn-bị-chặn-vì-thuế) |
| Thuế không khớp với thông tin thuế gửi tới Mắt Bão | Thuế suất của dòng không thuộc hàng nào trong bảng, hoặc không khớp hàng (sai phần trăm, dòng 0%/KCT/KKKNT có tiền thuế, hàng Khác dùng 0/5/8/10%, đơn không lưu phần trăm) | Mở tab **Xuất hóa đơn**, card **Ánh xạ thuế Mắt Bão**: thêm thuế suất vào đúng hàng rồi bấm **Gửi lại**. Nếu đã sửa thuế trong WooCommerce hoặc đơn không lưu phần trăm, bấm **Tính lại** trong đơn trước khi **Gửi lại** (**Tính lại** dùng cấu hình thuế hiện tại). Xem [Bước 3](thiet-lap-thue.md#bước-3-điền-bảng-ánh-xạ-thuế-mắt-bão) |
| Mã cũ: *Thiếu thuế suất đã lưu*, *Thuế suất không hỗ trợ*, *Dòng không chịu thuế có tiền thuế* | Chỉ còn trên hóa đơn lỗi trước khi có bảng ánh xạ | Làm theo *Thuế không khớp* ở trên (mở card **Ánh xạ thuế Mắt Bão**; chỉ bấm **Tính lại** khi đã sửa thuế trong WooCommerce hoặc đơn không lưu phần trăm), rồi **Gửi lại** |
| Tổng tiền lệch tổng đơn hàng | Tổng thanh toán các dòng (tiền hàng cộng thuế) không khớp số tiền khách đã trả | Kiểm tra phí, giảm giá, làm tròn của đơn |
| Tiền thuế hóa đơn lệch tiền thuế đơn hàng (cảnh báo, nháp vẫn được tạo) | Tổng thanh toán khớp nhưng tổng thuế trên nháp khác tổng thuế WooCommerce ghi trên đơn, do thuế được tách và làm tròn theo từng dòng | Đối chiếu tiền thuế từng dòng của nháp trên Mắt Bão và sửa trên nháp nếu cần trước khi ký. Xem [Thiết lập thuế GTGT](thiet-lap-thue.md) |
| Mã tham chiếu quá dài | Prefix + `WC` + mã đơn vượt 20 ký tự. Mã của đơn này đã cố định nên không gửi lại được | Xuất hóa đơn tay trên Mắt Bão. Rút ngắn prefix ở tab **Xuất hóa đơn** để các đơn sau không bị lỗi này |
| Thông tin người mua không hợp lệ | Thông tin trên đơn sai định dạng khi hoàn thành | Sửa trên đơn, rồi gửi lại |
| Thiếu khóa mã hóa để đọc CCCD / Không giải mã được CCCD | Thiếu hoặc đã đổi `EINVOICE_MATBAO_ENCRYPTION_KEY` | Khôi phục đúng khóa cũ trong `wp-config.php` |
| Không kết nối được Mắt Bão | Không liên lạc được với Mắt Bão (mạng, DNS, cấu hình máy chủ) | Bấm **Kiểm tra kết nối** ở tab **Kết nối Mắt Bão**, sau đó **Kiểm tra trạng thái** trên đơn rồi **Gửi lại** |
| Mắt Bão tạm thời lỗi | Mắt Bão trả lỗi tạm thời, plugin đã hết lượt thử lại tự động | Chờ vài phút, bấm **Kiểm tra trạng thái** trên đơn rồi **Gửi lại** |
| Không đọc được phản hồi Mắt Bão | Plugin không hiểu câu trả lời của Mắt Bão, nên không biết nháp đã tạo hay chưa | Bấm **Kiểm tra trạng thái** trước để đối chiếu trên Mắt Bão, rồi mới **Gửi lại** (tránh tạo trùng) |
| Mắt Bão từ chối hóa đơn | Mắt Bão trả lỗi nghiệp vụ hoặc đăng nhập | Xem thông điệp ở trang chi tiết, sửa rồi gửi lại |
| Hóa đơn tìm thấy không khớp đơn hàng | Trên Mắt Bão có hóa đơn cùng mã tham chiếu nhưng khác trạng thái/tổng tiền, hoặc có nhiều hóa đơn | Kiểm tra trực tiếp trên Mắt Bão, xử lý tay trước khi gửi lại |
| Không xếp được hàng đợi | Action Scheduler lỗi | Kiểm tra WP-Cron và hành động đã lên lịch (xem ngay dưới bảng) |

**Hóa đơn đứng mãi ở *Chờ gửi*:** kiểm tra WP-Cron có chạy không và mục **WooCommerce → Trạng thái → Hành động đã lên lịch** (*Status → Scheduled Actions*, nhóm `einvoice-matbao`) có hành động bị lỗi không.

## Dữ liệu cá nhân

- **CCCD** chỉ lưu dạng mã hóa trong dữ liệu đơn hàng. Danh sách, ghi chú đơn, nhật ký và cảnh báo chỉ hiện 4 số cuối (`********1234`). CCCD không bao giờ xuất hiện trong phản hồi REST API của WooCommerce.
- **Xuất dữ liệu cá nhân** (Công cụ → Xuất dữ liệu cá nhân): gồm loại người mua, tên, MST, địa chỉ, CCCD đã che, điện thoại, email, mã tham chiếu và trạng thái hóa đơn. File xuất không bao giờ có CCCD đầy đủ.
- **Xóa dữ liệu cá nhân** (Công cụ → Xóa dữ liệu cá nhân): xóa thông tin xuất hóa đơn trên đơn và tên người mua trong bảng hóa đơn. Bản ghi hóa đơn, mã tham chiếu, trạng thái và mã hóa đơn Mắt Bão được giữ cho kế toán. **Mã tra cứu** cũng được giữ trên bản ghi hóa đơn cùng các trường kế toán khác, vì nó thuộc về hóa đơn đã phát hành mà cửa hàng phải lưu giữ; mã này không bao giờ hiện cho quản trị viên, nhật ký hay giám sát lỗi. **Hóa đơn đã tạo trên Mắt Bão nằm ngoài plugin**, phải xử lý trên Mắt Bão. Nếu xóa khi hóa đơn còn chờ gửi, lần gửi sau sẽ lỗi thiếu thông tin người mua.

## Tắt và gỡ plugin

- **Tắt plugin:** hủy mọi tác vụ nền đang chờ; dữ liệu giữ nguyên. Bật lại thì hoạt động tiếp.
- **Gỡ (xóa) plugin:** luôn xóa thông tin đăng nhập Mắt Bão/Lark, bộ nhớ đệm và cảnh báo. Mặc định **giữ** bảng hóa đơn, lịch sử gửi, thông tin người mua trên đơn và cài đặt.
- **Xóa toàn bộ dữ liệu:** ở phần **Gỡ plugin** trong tab **Nâng cao**, bật tùy chọn và gõ `XOA HET DU LIEU` để xác nhận. Khi đó, xóa plugin sẽ xóa vĩnh viễn cả bảng hóa đơn, thông tin người mua trên đơn, đơn vị tính sản phẩm và cài đặt. Đơn hàng, sản phẩm WooCommerce và hóa đơn trên Mắt Bão không bị ảnh hưởng.

Nếu WooCommerce bị tắt hoặc gỡ, plugin tự tắt ở lần mở wp-admin tiếp theo và hiện thông báo.

## Giám sát lỗi (Sentry)

Tính năng này là tùy chọn, **mặc định tắt**. Khi bật, plugin gửi tới máy chủ **Sentry** do bạn chọn (tự host hoặc dịch vụ Sentry):

- **Lỗi (issues):** các exception mà plugin tự bắt được (plugin không cài trình xử lý warning/fatal PHP của site nên không gửi lỗi PHP khác), cùng cảnh báo "hóa đơn cần xử lý" (mức warning, mỗi đơn và mã lỗi một lần mỗi chu kỳ). Hiện gồm:
  - **Lỗi thao tác trong wp-admin** (mức warning): kiểm tra trạng thái, gửi lại hóa đơn mất nháp hoặc đổi mẫu, kiểm tra kết nối Mắt Bão, lấy danh sách mẫu, lưu mẫu, gửi thử Lark. Cùng một thao tác và cùng loại lỗi gom thành một issue. Giá trị webhook Lark được che trước khi gửi.
  - **Lỗi bất ngờ trong hook của plugin** trên checkout (Classic và Blocks), màn hình đơn và sản phẩm trong admin, bộ lọc danh sách đơn, REST đơn hàng, xuất và xóa dữ liệu cá nhân. Exception được gửi rồi ném lại nguyên vẹn, nên WordPress và WooCommerce xử lý như khi không bật giám sát. Lỗi nhập liệu có chủ đích ở checkout (MST, tên công ty không hợp lệ) **không** được gửi.
  - **Lỗi vòng đời:** cài hoặc nâng cấp bảng dữ liệu thất bại, hoặc thiếu bảng sau khi cài; lỗi khi gỡ plugin (gửi sau khi DSN đã bị xóa).
  - **Tải PDF của khách:** cùng một đơn và cùng một lý do thất bại 3 lần trong 24 giờ thì gửi một cảnh báo; lần thứ 4 trở đi trong cửa sổ không gửi thêm.
- **Breadcrumb:** các bước ngay trước lỗi (gọi Mắt Bão, đổi trạng thái hóa đơn, các bước tạo nháp, lên lịch thử lại), tối đa 50 mục, đi kèm event lỗi của đúng đơn đó.
- **Hiệu năng (performance):** thời gian tạo nháp, gọi API Mắt Bão và tác vụ nền; span nội bộ của từng bước workflow; span truy vấn database của bảng hóa đơn và lần thử (mô tả là mẫu SQL, không có giá trị); độ trễ hàng đợi (`queue.latency_ms`) và số lần thử lại (`queue.retry_count`) trên transaction tạo nháp; transaction cho request checkout và lưu đơn (xem [Tỉ lệ lấy mẫu](#ti-lệ-lấy-mẫu-và-hằng-wp-config)).
- **Metric:** `einvoice.invoice.created` (đếm nháp tạo xong), `einvoice.invoice.failed` (đếm hóa đơn lỗi, kèm mã lỗi), `einvoice.matbao.request.duration` (thời gian gọi Mắt Bão theo endpoint) và `einvoice.queue.latency` (độ trễ hàng đợi theo hook). Metric chỉ mang thuộc tính nằm trong danh sách cho phép, không có dữ liệu người mua.
- **Log:** ví dụ mỗi lần đổi trạng thái hóa đơn.
- **Cron monitor:** báo khi tác vụ phục hồi hóa đơn kẹt không chạy đúng lịch (slug `einvoice-matbao-recovery-…`) và khi tác vụ đồng bộ trạng thái Mắt Bão không chạy hoặc lỗi (slug `einvoice-matbao-status-sync-…`). Lần tra cứu Mắt Bão lỗi tạm thời vẫn tính là lần chạy `ok`; chỉ lỗi không bắt được của tác vụ mới gửi check-in `error`.

**Yêu cầu máy chủ:** Metrics và phát hiện N+1 cần **Rustrak từ v0.38.1** trở lên. Máy chủ Sentry cũ hơn hoặc không hỗ trợ metric chỉ bỏ qua metric, các phần còn lại vẫn hoạt động.

### Bật giám sát

1. Lấy DSN của project Sentry: có dạng `https://<public_key>@<host>/<project_id>`.
2. Mở menu **Hóa đơn Mắt Bão**, chọn tab **Thông báo** (thẻ **Giám sát lỗi (Sentry)**).
3. Bật ô **Bật gửi lỗi, hiệu năng và log lên máy chủ Sentry**, nhập **DSN** (ô này hiển thị dạng mật khẩu và không hiện lại DSN đã lưu; để trống khi muốn giữ DSN cũ).
4. Chỉnh **Tỉ lệ lấy mẫu hiệu năng** từ 0 đến 1 (mặc định 1 = ghi lại mọi giao dịch; site đông đơn nên giảm, ví dụ 0.2).
5. Bấm **Lưu cấu hình**, rồi bấm **Gửi event thử**. Thành công sẽ hiện ID event; trên Sentry, event có nội dung "einvoice-matbao test event". Thất bại thì kiểm tra lại DSN và kết nối mạng từ máy chủ WordPress.

DSN được lưu mã hóa bằng khóa `EINVOICE_MATBAO_ENCRYPTION_KEY`. Nếu đổi khóa, DSN đã lưu không đọc được và form sẽ yêu cầu nhập lại.

### Cấu hình qua wp-config.php (tùy chọn)

Các hằng sau ghi đè giá trị trên trang cài đặt; khi có hằng, ô tương ứng trên trang chuyển sang chỉ đọc với nhãn "Đặt trong wp-config":

```php
define( 'EINVOICE_MATBAO_SENTRY_DSN', 'https://<public_key>@<host>/<project_id>' );
define( 'EINVOICE_MATBAO_SENTRY_ENABLED', true );
define( 'EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE', 0.1 );
```

- `EINVOICE_MATBAO_SENTRY_DSN` chỉ được dùng khi là DSN hợp lệ; DSN sai bị bỏ qua và trang cài đặt hiện cảnh báo.
- **Đặt DSN trong hằng không tự bật giám sát.** Phải đặt `EINVOICE_MATBAO_SENTRY_ENABLED` là `true` hoặc bật công tắc trên trang.
- `EINVOICE_MATBAO_SENTRY_ENABLED` đặt là `false` sẽ tắt giám sát, dù công tắc trên trang đang bật.
- `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE` là số từ 0 đến 1; giá trị ngoài khoảng bị bỏ qua và trang cài đặt hiện cảnh báo. Khi hằng hợp lệ, ô tỉ lệ checkout/lưu đơn chỉ đọc và lần lưu form không đổi giá trị này.
- Giám sát cần extension PHP `mbstring`. Thiếu extension này thì giám sát tự tắt.

### Tỉ lệ lấy mẫu và hằng wp-config

- **Tỉ lệ lấy mẫu hiệu năng** áp dụng cho tác vụ nền (Action Scheduler) và REST của plugin.
- **Tỉ lệ lấy mẫu checkout/lưu đơn** (mặc định `0.1`) áp dụng riêng cho request đặt hàng (Classic và Blocks) và lưu đơn trong wp-admin. Tỉ lệ `0` không nạp SDK trong các callback checkout (Classic và Blocks); các hook khác (ví dụ lưu đơn trong wp-admin) vẫn tạo client khi giám sát bật, nhưng không gửi transaction ở tỉ lệ `0`. Đặt tỉ lệ khác trên trang hoặc bằng hằng `EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE` (hằng thắng giá trị trên trang).

### Dữ liệu được gửi và không gửi

**Không bao giờ gửi:**

- Thông tin người mua: tên, công ty, email, điện thoại, địa chỉ, MST, CCCD. Giá trị người mua đã biết trong đơn được che trước khi gửi.
- Thông tin đăng nhập và token Mắt Bão, webhook Lark, DSN.
- Biến của stacktrace, cookie, header, request body, tên máy chủ.

**Event gửi lên Sentry cho cảnh báo hóa đơn** có tiêu đề `Hóa đơn cần xử lý: <nhãn> – Đơn #<mã đơn>` và các ngữ cảnh:

- `invoice`: mã đơn, ID hóa đơn, mã tham chiếu, trạng thái, mã lỗi, nhãn, cách xử lý, lý do lưu trên hóa đơn và đường dẫn admin tới đơn (chỉ path, không có host, nonce hay fragment);
- `line` (chỉ khi lỗi theo dòng): dòng hàng gây lỗi gồm **tên sản phẩm**, SKU, mã sản phẩm và mã thuế. Tên sản phẩm đi qua bộ lọc như mọi dữ liệu khác, nên tên trùng tên người mua bị che;
- `matbao` (chỉ khi Mắt Bão trả lỗi trong cùng request): loại lỗi, HTTP status, mã lỗi API và việc đã gửi tới Mắt Bão hay chưa.

**Được gửi (đã che theo mẫu):** email, URL (chỉ giữ host của Mắt Bão), dãy 12 chữ số (CCCD), MST (10 chữ số, có thể kèm `-XXX`), `Bearer <token>`, và chuỗi liền từ 32 ký tự trở lên có chữ số (gồm `A-Z a-z 0-9 + = _ -`) được thay bằng `[filtered]`. Tên hook, tên route và mã lỗi không bị che vì không chứa chữ số kiểu này.

**Tag được gửi (danh sách cố định):** `site`, `order_id`, `invoice.id`, `invoice.status`, `error_code`, `error_kind`, `matbao.env`, `component`, `product_id` (khi lỗi ở dòng sản phẩm), `matbao.api_code` (khi Mắt Bão trả mã lỗi), `hook` (tên hook của lỗi hook) và `route` (thao tác admin bị lỗi, ví dụ `invoices.check_status`). Tag khác bị bỏ.

### Nhiều cửa hàng dùng chung một project Sentry

Mỗi site đăng ký monitor riêng với slug `einvoice-matbao-recovery-<host16>-<hash8>`, trong đó `<host16>` là phần đầu host viết thường (tối đa 16 ký tự) và `<hash8>` là 8 ký tự băm của host. Mọi event có tag `site` là host của site, nên có thể lọc theo từng cửa hàng trên cùng một project.

### Khuyến nghị: dùng system cron thay WP-Cron

Cron monitor chỉ đúng khi tác vụ phục hồi chạy đúng 15 phút một lần. WP-Cron chạy theo lượt truy cập, nên trên site ít khách có thể bị báo "missed check-in" giả. Trên site ít truy cập, hãy tắt WP-Cron tự động (`define( 'DISABLE_WP_CRON', true );`) và đặt cron thật của hệ thống gọi `wp-cron.php` mỗi 5 đến 15 phút.

### Gỡ plugin trên multisite

Khi gỡ plugin trên mạng multisite, uninstall chạy lần lượt trên mọi site. Lỗi ở mọi site được gửi về project cấu hình ở site đang chạy gỡ cài đặt (thường là site chính), không theo cấu hình riêng của từng site.

### Gửi sau khi trả phản hồi

Trên PHP-FPM (`fastcgi_finish_request`) và LiteSpeed (`litespeed_finish_request`), khi còn dữ liệu chờ gửi, plugin đóng phản hồi cho khách trước rồi mới gửi lên Sentry ở cuối request. Môi trường không có hai hàm này gửi ngay cuối request, nên khách có thể chờ thêm tối đa vài giây khi Sentry chậm.

**Máy chủ không có `fastcgi_finish_request` hoặc `litespeed_finish_request`** (ví dụ mod_php) **không gửi trace của request checkout và lưu đơn**: tránh làm khách chờ, plugin bỏ các transaction này thay vì gửi trước khi trả phản hồi. Lỗi (issue), metric và trace của tác vụ nền vẫn được gửi như bình thường. Thời gian gửi lúc kết thúc request bị giới hạn tổng cộng khoảng 3 giây.

### Khi máy chủ Sentry không hoạt động

Plugin chờ tối đa 3 giây cho mỗi lần gửi (2 giây để kết nối). Nếu gửi lỗi, timeout hoặc Sentry trả lỗi HTTP, plugin ngừng gửi trong 60 giây; nếu Sentry trả `429` có `Retry-After`, plugin chờ theo giá trị đó, tối đa 600 giây. Trong thời gian ngừng, dữ liệu giám sát bị bỏ, không xếp hàng. Luồng tạo hóa đơn vẫn chạy bình thường.

## Câu hỏi thường gặp

**Plugin có tự ký và phát hành hóa đơn không?**
Không. Plugin chỉ tạo nháp; ký và phát hành luôn do kế toán làm trên Mắt Bão.

**Đơn cũ trước khi cài plugin có được tạo hóa đơn không?**
Không. Chỉ đơn chuyển sang *Hoàn thành* sau khi bật plugin.

**Chuyển đơn khỏi *Hoàn thành* rồi chuyển lại có tạo hóa đơn thứ hai không?**
Không. Mỗi đơn chỉ có một hóa đơn gốc. Nếu trước đó hóa đơn *Đã dừng*, plugin gửi tiếp chính hóa đơn đó.

**Khách gửi thông tin hóa đơn sai sau khi đã có nháp thì sao?**
Plugin chỉ cảnh báo. Kế toán sửa trên Mắt Bão.

**Có gửi hóa đơn cho khách không?**
Không. Bản hiện tại không hiển thị hay gửi nháp cho khách.

**Ai được thao tác?**
Chỉ Administrator được xem trang **Hóa đơn Mắt Bão** (cả danh sách hóa đơn lẫn cài đặt), gửi lại và kiểm tra trạng thái.
