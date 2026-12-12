## Design Summary

**Vấn đề.** Thông tin xuất hóa đơn mà checkout thêm vào ngoài billing (loại người mua, tên doanh nghiệp, MST, CCCD) chỉ được ghi khi khách tự checkout trên website. Trên màn hình sửa đơn của WooCommerce không có chỗ nào để xem hay sửa các thông tin này. Hệ quả:

- Đơn do nhân viên tạo hộ khách (đặt qua điện thoại, tại cửa hàng, khách không checkout trực tiếp) luôn thành người mua vãng lai.
- Khách nhập sai MST, tên doanh nghiệp hoặc CCCD thì không ai sửa được, kể cả Administrator.
- Spec hiện tại chỉ chụp lại snapshot khi người sửa là Administrator (`order-change-handling` → "Admin buyer edit before draft updates the snapshot", scenario "Non-admin edit"). Nhân viên bán hàng thường có vai trò Shop Manager nên sửa billing xong snapshot vẫn giữ bản cũ.

**Mục tiêu.** Nhân viên có quyền sửa đơn hàng có thể tạo, sửa hoặc xóa yêu cầu xuất hóa đơn của một đơn ngay trên màn hình sửa đơn, trong khu vực billing. Dữ liệu được lưu và kiểm tra theo cùng luật với checkout, rồi đi qua luồng hóa đơn hiện có: chụp lại snapshot, tự cập nhật nháp hoặc cảnh báo.

**Người dùng nhìn thấy gì** (màn hình sửa đơn, cột Billing, ở chế độ sửa):

```
Billing                                  [bút sửa]
  ... các trường billing của WooCommerce ...
  -------------------------------------------
  [x] Yêu cầu xuất hóa đơn
      Loại:  ( ) Cá nhân   (o) Doanh nghiệp
      Tên doanh nghiệp: [Công ty TNHH ABC      ]
      Mã số thuế:       [0312345678           ]
      -- hoặc khi Cá nhân --
      CCCD: đã lưu ********1234
            [ nhập CCCD mới để thay đổi ]  (để trống = giữ nguyên)
```

Ở chế độ xem (chưa bấm sửa), khu vực billing hiển thị tóm tắt: loại người mua, tên doanh nghiệp/MST hoặc CCCD đã mask, hoặc "Không yêu cầu xuất hóa đơn".

**Goals**
- Nhân viên có quyền sửa đơn tạo được yêu cầu cho đơn chưa có, sửa yêu cầu đang có, hoặc bỏ tick để chuyển về người mua vãng lai.
- Dùng cùng luật validate với checkout: cá nhân cần CCCD 12 số và khóa mã hóa; doanh nghiệp cần MST 10/13 số; cả hai đều kiểm tra billing của đơn sau khi lưu.
- Sửa yêu cầu được tính là "người mua thay đổi", đi qua luồng thay đổi đơn đã có trong spec.
- Mỗi lần thay đổi yêu cầu đều được ghi chú lại trên đơn.

**Non-goals**
- Không thêm thao tác ký, điều chỉnh hoặc thay thế hóa đơn trên Mắt Bão. Xử lý hóa đơn đã phát hành vẫn là việc thủ công của kế toán.
- Không đổi luồng checkout Classic/Blocks.
- Không thêm trang hay quyền quản trị mới. Settings và trang hóa đơn vẫn chỉ dành cho Administrator.

**Anti-goals** (hoạt động được nhưng vẫn là thất bại)
- CCCD đầy đủ xuất hiện ở bất kỳ đâu trong admin (HTML, ghi chú đơn, log, REST) hoặc bị lưu ở dạng rõ.
- Lưu một yêu cầu không hợp lệ rồi mới phát hiện lỗi lúc gửi hóa đơn.
- Lưu đơn bị lỗi hoặc mất dữ liệu billing chỉ vì phần yêu cầu xuất hóa đơn không hợp lệ.

## Alternatives Considered

### Alternative A: Thêm vào billing fields của WooCommerce (`woocommerce_admin_billing_fields`)
- **Approach**: Khai báo loại người mua, tên doanh nghiệp, MST, CCCD như các trường billing bổ sung; WooCommerce core tự hiển thị và lưu.
- **Pros**: Nằm đúng trong form billing; ít code giao diện.
- **Cons**: Core lưu mỗi trường thành meta `_billing_*` dạng rõ, nên CCCD bị lưu không mã hóa. Dữ liệu tách khỏi `_einvoice_buyer_request`, phải đồng bộ hai nơi. Core điền lại giá trị cũ vào form, nên CCCD đầy đủ bị đưa ra HTML. Không chặn được lưu khi dữ liệu không hợp lệ.
- **Why not chosen**: Vi phạm `buyer-snapshot-privacy` → "Citizen ID kept only in encrypted order meta" và anti-goal về CCCD.

### Alternative B: Khối riêng ngay sau billing, plugin tự lưu
- **Approach**: Plugin hiển thị khối "Yêu cầu xuất hóa đơn" ngay dưới địa chỉ billing trên màn hình sửa đơn (cả chế độ xem lẫn chế độ sửa), và tự xử lý lưu khi đơn được lưu, ghi vào `_einvoice_buyer_request` theo đúng dạng checkout đang dùng.
- **Pros**: Đúng chỗ nhân viên tìm (trong billing). Dữ liệu một nguồn, cùng dạng với checkout; CCCD vẫn mã hóa và mask. Kiểm tra được với billing mới vì việc lưu chạy sau khi core đã lưu billing.
- **Cons**: Cần tự viết phần giao diện và xử lý lưu cho admin, cả màn hình HPOS lẫn màn hình đơn dạng post cũ.
- **Why not chosen**: Đây là phương án được chọn.

### Alternative C: Đặt trong meta box "Hóa đơn Mắt Bão" ở sidebar
- **Approach**: Thêm form sửa yêu cầu vào meta box hóa đơn đang có.
- **Pros**: Gom mọi thứ về hóa đơn vào một chỗ; meta box đã tồn tại.
- **Cons**: Nằm xa billing, trong khi tên, địa chỉ, SĐT, email lại sửa ở billing, nên nhân viên phải sửa ở hai nơi. Sidebar hẹp, khó nhập. Không đúng mong muốn "nằm trong phần billing".
- **Why not chosen**: Sai vị trí so với yêu cầu, và tách rời thông tin người mua làm hai chỗ.

## Agreed Approach

**Alternative B.** Người dùng đã đồng ý. Đây là phương án duy nhất vừa đặt thông tin xuất hóa đơn đúng chỗ nhân viên tìm (cạnh billing), vừa giữ được dạng lưu và cơ chế mã hóa CCCD đang dùng cho checkout. Nhờ vậy snapshot, validate, cảnh báo và tự cập nhật nháp hoạt động mà không phải phân nhánh theo nguồn dữ liệu.

## Key Decisions

1. **Ai được sửa: nhân viên có quyền sửa đơn hàng** (quyền sửa đơn của WooCommerce, mặc định có ở Shop Manager và Administrator), không giới hạn ở Administrator. Lý do: nhân viên là người trực tiếp xử lý đơn.
   - **Thay đổi requirement đã có:** `order-change-handling` → "Admin buyer edit before draft updates the snapshot". Scenario "Non-admin edit" hiện quy định snapshot giữ nguyên khi người sửa không phải Administrator. Sau thay đổi, snapshot được chụp lại khi người sửa có quyền sửa đơn. Sửa từ ngữ cảnh không có người dùng hoặc người dùng không có quyền sửa đơn vẫn giữ snapshot cũ. Các điều kiện khác giữ nguyên: chưa có nháp, chưa attempt nào có thể đã tới Mắt Bão.
2. **CCCD không bao giờ hiện đầy đủ.** Admin chỉ thấy bản mask 4 số cuối và một ô "nhập CCCD mới". Ô trống thì giữ CCCD đã lưu; có nhập thì validate và thay bằng số mới (mã hóa, mask mới). Ô CCCD không bao giờ được điền lại giá trị.
3. **Cho sửa ở mọi trạng thái hóa đơn**, kể cả khi đã có nháp. Thay đổi sau nháp đi qua luồng hiện có: công tắc tự cập nhật nháp bật thì xếp tác vụ cập nhật, tắt thì cảnh báo `order_buyer_changed`. Xử lý hóa đơn đã ký trên Mắt Bão vẫn là việc thủ công, đã có cảnh báo, plugin không chặn thêm.
4. **Không hợp lệ thì không lưu phần yêu cầu.** Khi dữ liệu xuất hóa đơn (kết hợp billing mới) không qua luật validate, yêu cầu cũ giữ nguyên. Các thay đổi khác của đơn (billing, dòng hàng, trạng thái) vẫn được lưu bình thường. Nhân viên thấy thông báo lỗi trong admin nêu tên trường sai, không chứa giá trị đã nhập.
5. **Bỏ tick "Yêu cầu xuất hóa đơn" thì xóa yêu cầu**, đơn trở thành người mua vãng lai. Thay đổi này đi qua luồng thay đổi người mua như mục 3.
6. **Ghi chú đơn cho mỗi thay đổi.** Ghi chú nêu ai sửa, loại người mua trước/sau, và các trường đã đổi theo tên (ví dụ "MST", "tên doanh nghiệp", "CCCD (********1234)"). Chỉ dùng bản mask cho CCCD. Ghi chú là ghi chú nội bộ, không gửi cho khách.
7. **Không có khóa mã hóa:** lựa chọn "Cá nhân" bị vô hiệu kèm ghi chú như ở checkout. Doanh nghiệp vẫn dùng được, còn yêu cầu cá nhân đã lưu từ trước vẫn hiển thị bản mask.
8. **Đơn tạo mới trong admin** dùng cùng khối và cùng luật: nhân viên tạo đơn, nhập billing và yêu cầu xuất hóa đơn, rồi lưu.

## Open Questions

- Không còn câu hỏi mở về nghiệp vụ. Các chi tiết kỹ thuật (hook lưu, xử lý HPOS và màn hình đơn dạng post, cách hiển thị thông báo lỗi sau khi lưu, cách nới điều kiện chụp lại snapshot) để cho `design.md`.
