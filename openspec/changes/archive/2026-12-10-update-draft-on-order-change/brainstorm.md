## Design Summary

**Vấn đề.** Khi đơn đổi sau lúc có nháp (người mua, MST, dòng hàng, tiền), plugin chỉ cảnh báo (`order_buyer_changed`, `order_amounts_changed`) và kế toán phải sửa tay trên Mắt Bão. Alert Sentry đơn #936044 là ví dụ.

**Mong muốn.** Cho phép đồng bộ lại nháp từ đơn hàng, nhưng chỉ khi hóa đơn còn là nháp. Hóa đơn đã phát hành thì cấm và báo lỗi để xử lý tay.

**Điều đã kiểm chứng** (xem `docs/research/demo-overwrite-draft.md`): gửi lại `create-invoice` cùng `MTChieu`, **bỏ `MaTraCuu`**, `KTraMTChieuTrung=2` thì Mắt Bão ghi đè nháp tại chỗ: `maSoHDon` giữ nguyên, người mua, MST, dòng hàng và tổng tiền được thay hoàn toàn (không cộng dồn). `KTraMTChieuTrung` là cờ chế độ, không phải bộ đếm.

**Hành vi mới**
1. **Công tắc tự động cập nhật nháp**, mặc định tắt, trong cài đặt hóa đơn. Bật: khi đơn đổi sau nháp, hệ thống tự gửi bản cập nhật trong nền thay vì chỉ cảnh báo.
2. **Nút "Cập nhật nháp" thủ công** trong chi tiết hóa đơn, dùng được dù công tắc tắt. Có hộp xác nhận nói rõ "ghi đè toàn bộ nháp, mất mọi chỉnh sửa tay trên Mắt Bão".
3. **Chỉ áp dụng cho nháp.** Trước khi ghi đè phải tra Mắt Bão: không còn là nháp (đã ký, đã phát hành, bị xóa, hoặc trạng thái lạ) thì không gọi create, ghi lỗi mới `order_changed_after_issue` (cần xử lý tay) và phát hook needs-attention.
4. **Thông báo rõ ràng khi ghi đè:** ghi chú đơn, một dòng trong lịch sử gửi (outcome `updated`), và hook mới `einvoice_matbao_draft_updated`. Ghi chú không chứa dữ liệu cá nhân.
5. **Hoàn tiền giữ nguyên cảnh báo.** `order_refunded_after_draft` vẫn chỉ cảnh báo, kể cả khi công tắc bật; nút thủ công từ chối khi đơn đã hoàn tiền.
6. **Cập nhật lỗi không làm mất nháp.** Nháp vẫn `draft_created`; lỗi gắn vào `error_code` như các cảnh báo hiện tại, kèm cách xử lý.

**Phạm vi bao gồm:** thông tin người mua (tên, MST, địa chỉ, email, v.v.) và dòng hàng, thuế, phí, giảm giá, tổng tiền.
**Ngoài phạm vi:** hủy/xóa nháp, tạo lại nháp khi bị xóa, hoàn tiền tự động, điều chỉnh hóa đơn đã phát hành, thông báo Lark cho lần cập nhật.

**Thay đổi so với spec hiện có**
- `order-change-handling`: requirement "Post-draft order change only warns" và "Warning code priority" đổi (cảnh báo không còn là hành vi duy nhất); các requirement về snapshot, cảnh báo một lần, bỏ qua thay đổi vô nghĩa được giữ.
- `admin-invoice-management`: thêm nút và xác nhận.
- `admin-settings`: thêm công tắc.
- `matbao-api-client` / `draft-invoice-creation`: payload cập nhật dùng `KTraMTChieuTrung=2`, không `MaTraCuu`.
- `failure-alerts`: thêm mã `order_changed_after_issue`.

## Alternatives Considered

### Alternative A: Ghi đè bằng create-invoice + `KTraMTChieuTrung=2`
- **Approach**: Dựng lại payload từ đơn hiện tại, gửi cùng `MTChieu`, cờ `=2`, không `MaTraCuu`.
- **Pros**: Đã kiểm chứng trên demo; một request; `maSoHDon` giữ nguyên nên không có cửa sổ "mất nháp"; tái dùng payload builder và client.
- **Cons**: Phản hồi giống tạo mới nên plugin phải tự ghi nhận là cập nhật; ghi đè toàn bộ; hành vi với hóa đơn đã phát hành chỉ dựa vào tài liệu.
- **Why not chosen**: Đây là phương án được chọn.

### Alternative B: `delete-invoice` rồi `create-invoice`
- **Approach**: Xóa nháp theo `maSoHDon`, tạo lại.
- **Pros**: Ý nghĩa rõ ràng, không phụ thuộc cờ.
- **Cons**: Hai request, nếu create lỗi sau khi xóa thì mất nháp; `maSoHDon` đổi; chưa kiểm chứng `delete-invoice`; thêm một endpoint vào client.
- **Why not chosen**: Rủi ro mất nháp và chi phí cao hơn mà không có lợi ích so với A.

### Alternative C: Chỉ cải thiện cảnh báo, kế toán sửa tay
- **Approach**: Giữ hành vi hiện tại, chỉ làm hint rõ hơn.
- **Pros**: Không đổi spec, không rủi ro ghi đè.
- **Cons**: Không giải quyết yêu cầu.
- **Why not chosen**: Trái mục tiêu của change.

## Agreed Approach

Phương án A, có hai đường vào dùng chung một dịch vụ cập nhật: (1) tự động khi công tắc bật, chạy qua hàng đợi nền thay vì gọi HTTP trong `shutdown`; (2) nút thủ công cho Administrator. Cả hai đều phải tra Mắt Bão xác nhận còn là nháp ngay trước khi ghi đè; nếu không thì dừng và báo `order_changed_after_issue`. Mặc định tắt vì ghi đè làm mất chỉnh sửa tay của kế toán.

## Key Decisions

1. Công tắc tự động mặc định **tắt**; nút thủ công luôn có cho Administrator (người dùng quyết).
2. Chỉ nháp mới được cập nhật; không phải nháp thì cấm và báo lỗi (người dùng quyết).
3. Cơ chế ghi đè là `create-invoice` + `KTraMTChieuTrung=2`, không `MaTraCuu` (spike đã chứng minh).
4. Hoàn tiền không bao giờ tự cập nhật; vẫn là cảnh báo (mặc định mình đề xuất, cần duyệt).
5. Lần cập nhật dùng mẫu và `NLap` đã lưu của nháp, không đổi theo mẫu mặc định hiện tại (mặc định mình đề xuất, cần duyệt).
6. Snapshot người mua được chụp lại từ đơn hiện tại (có kiểm hợp lệ) khi cập nhật, vì đây là hành động có chủ đích của admin hoặc của công tắc; người mua không hợp lệ thì không ghi đè và báo `buyer_invalid`.
7. Cập nhật tự động chạy nền, gộp nhiều lần lưu đơn thành một lần cập nhật.
8. Lỗi cập nhật không đổi status khỏi `draft_created`.

## Open Questions

- Hành vi thật của Mắt Bão khi gửi ghi đè lên hóa đơn đã ký/phát hành chưa kiểm chứng (demo không ký thử). Thiết kế dựa vào tra trạng thái trước khi ghi đè và coi kết quả create bị từ chối là lỗi `order_changed_after_issue`.
- Cửa sổ race giữa lúc tra trạng thái và lúc ghi đè (kế toán ký đúng khoảnh khắc đó): chấp nhận dựa vào việc Mắt Bão từ chối; cần ghi trong design.
- Địa chỉ người mua có bị ghi đè không: chưa trích được từ PDF; kiểm bằng test khi apply.
- Có cần mã lỗi riêng cho "cập nhật nháp thất bại do Mắt Bão từ chối" hay dùng lại nhóm `matbao_*`: để design quyết.
