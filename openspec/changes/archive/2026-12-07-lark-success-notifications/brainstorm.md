## Design Summary

**Mục đích.** Hiện plugin chỉ gửi tin Lark khi hóa đơn có lỗi cần admin xử lý (capability `failure-alerts`). Kế toán và chủ shop không biết khi nào nháp đã nằm trên Mắt Bão hay khi nào hóa đơn đã được cơ quan thuế cấp mã. Muốn biết thì phải mở wp-admin hoặc Mắt Bão. Change này thêm **tin thông báo tiến độ** vào cùng group Lark để người dùng nắm các mốc quan trọng của hóa đơn mà không phải đi kiểm tra.

**Hai loại tin mới**

| Sự kiện | Khi nào gửi |
|---|---|
| Đã tạo nháp | Mỗi lần hóa đơn của đơn nhận một nháp trên Mắt Bão: tạo mới, nhận lại nháp đã có qua tra cứu, hoặc tạo lại sau khi nháp bị xóa |
| Trạng thái Mắt Bão đạt mốc người dùng cần nắm | Khi trạng thái chuyển sang **4 "Đã cấp mã/tiếp nhận"** hoặc **9 "[Mẫu 04/SS] CQT đã phê duyệt"** |

Không gửi tin cho các trạng thái trung gian (1, 3, 5, 7, 8) hay mã lạ ngoài bảng. Các trạng thái bất thường 0, 2, 6 vẫn chỉ đi qua alert lỗi như hiện nay, không có thêm tin tiến độ.

**Điều kiện gửi**
- Mỗi lần chuyển trạng thái gửi đúng một tin, bất kể ai phát hiện ra: đồng bộ hằng giờ, nút "Kiểm tra trạng thái" hay lần tra cứu khi khách tải PDF.
- Nháp có cảnh báo `tax_total_mismatch` vẫn nhận tin "Đã tạo nháp". Alert lỗi về thuế vẫn gửi riêng như hiện nay.
- Mỗi đơn nhận tin riêng, không gom theo lượt đồng bộ. Trong một chu kỳ nháp bình thường, một đơn có tối đa 2 tin tiến độ.

**Bật/tắt.** Tab Thông báo có thêm hai công tắc riêng: "Báo khi tạo nháp" và "Báo khi hóa đơn được cấp mã/phê duyệt". Cả hai mặc định **tắt**, kể cả trên site đã có webhook, để site đang chạy không bỗng dưng nhận thêm tin. Hai công tắc dùng chung webhook và secret Lark hiện có. Công tắc "Bật cảnh báo Lark" hiện tại vẫn chỉ áp dụng cho alert lỗi.

**Nội dung tin.** Tin chỉ gồm số đơn, nhãn sự kiện hoặc trạng thái Mắt Bão, và liên kết admin tới đơn. Áp dụng đúng giới hạn privacy của `failure-alerts`: không dữ liệu người mua, không URL webhook, secret hay token, và không ghi chú CQT.

**Ràng buộc giữ nguyên**
- Gửi tin luôn chạy bất đồng bộ. Gửi lỗi không bao giờ làm đổi hóa đơn hay làm hóa đơn bị gửi lại.
- Thử lại lỗi tạm thời theo cùng quy tắc của alert (60/300/900 giây).
- Đồng bộ trạng thái không bao giờ đổi workflow hóa đơn.

**Goals.** Người dùng biết khi nháp đã sẵn sàng để ký, và khi hóa đơn đã hoàn tất với cơ quan thuế.
**Non-goals.** Không có webhook hay kênh Lark thứ hai. Không gom tin. Không cho chọn danh sách trạng thái. Không làm admin notice cho tin tiến độ. Không gửi bù cho các sự kiện đã xảy ra trước khi bật công tắc.
**Anti-goals.** Tin tiến độ làm ngập group, khiến tin lỗi bị bỏ qua. Bật tính năng mà làm chậm hay làm hỏng việc tạo hóa đơn. Lộ dữ liệu người mua.

**Liên quan spec hiện có**
- `failure-alerts`, các requirement "Lark message content and privacy", "Lark delivery is asynchronous", "Signed Lark request and success check", "Lark failures never affect the invoice", "Lark retry for temporary failures": giữ nguyên. Tin tiến độ áp dụng cùng các quy tắc này.
- `failure-alerts`, requirement "Lark alert switch": **làm rõ phạm vi**. Công tắc này chỉ điều khiển alert lỗi, không điều khiển tin tiến độ.
- `matbao-status-sync`, requirement "Abnormal status alerted once per transition", scenario "Issued is not alerted": giữ nguyên. Hook needs-attention vẫn không phát cho trạng thái 4. Tin tiến độ là kênh riêng.
- `matbao-status-sync`, requirement "Sync never changes the invoice workflow": giữ nguyên.
- `admin-settings`, requirement "Settings grouped by tab": tab Thông báo có thêm hai công tắc.

## Alternatives Considered

### Alternative A: Mở rộng alert lỗi hiện có cho cả sự kiện thành công
- **Approach**: Coi "đã tạo nháp" và "đã cấp mã" là các mã alert mới, đi qua cùng hook needs-attention và kho alert.
- **Pros**: Ít code mới. Tận dụng sẵn phần dedupe, retry và trạng thái gửi.
- **Cons**: Sai nghĩa: alert là việc admin cần xử lý, nên sẽ hiện admin notice và ảnh hưởng cleanup cũng như monitoring (event Sentry cho mỗi alert). Phải vá nhiều chỗ để loại tin tiến độ ra.
- **Why not chosen**: Trộn hai khái niệm "cần xử lý" và "để biết", làm hỏng các requirement hiện có của admin notice và error-monitoring.

### Alternative B: Webhook hoặc group Lark thứ hai cho tin tiến độ
- **Approach**: Thêm webhook và secret riêng cho tin tiến độ.
- **Pros**: Tách kênh hoàn toàn, tin lỗi không bị lẫn.
- **Cons**: Thêm credential mã hóa, thêm form và nút test. Thêm việc cấu hình cho người dùng.
- **Why not chosen**: Lưu lượng mỗi đơn tối đa 2 tin, và hai công tắc mặc định tắt đã đủ để kiểm soát. Có thể thêm sau nếu thực tế bị ngập.

### Alternative C: Gom tin theo lượt đồng bộ
- **Approach**: Mỗi lượt đồng bộ gửi một tin tóm tắt, ví dụ "N hóa đơn đã cấp mã".
- **Pros**: Ít tin hơn khi shop có nhiều đơn.
- **Cons**: Cần hàng đợi gom riêng. Lần phát hiện từ nút thủ công hay từ khách tải PDF không thuộc lượt nào. Tin "Đã tạo nháp" vẫn phải gửi riêng từng đơn.
- **Why not chosen**: Phức tạp hơn mà chưa có nhu cầu.

## Agreed Approach

Một kênh **thông báo tiến độ** riêng, tách khỏi alert lỗi, dùng chung webhook và hạ tầng gửi Lark hiện có (gửi bất đồng bộ, ký request, thử lại). Workflow tạo nháp và đồng bộ trạng thái phát sự kiện. Kênh thông báo lắng nghe, lọc theo hai công tắc mới và gửi từng tin. Phương án này giữ alert đúng nghĩa "cần xử lý", không thêm credential và chỉ thêm hai công tắc. Nó thắng A vì không phá các requirement hiện có, thắng B và C vì đơn giản hơn cho lưu lượng thực tế.

## Key Decisions

1. Chỉ báo các mốc người dùng cần nắm: đã tạo nháp, trạng thái 4 và trạng thái 9.
2. Nháp tạo lại sau khi bị xóa nhận lại tin "Đã tạo nháp".
3. Mỗi lần chuyển trạng thái chỉ gửi một tin, kể cả khi nhiều nguồn cùng phát hiện.
4. Hai công tắc riêng, mặc định tắt, dùng chung webhook. Công tắc alert lỗi giữ nguyên ý nghĩa.
5. Nội dung tin tối giản, cùng giới hạn privacy với tin alert.
6. Tin tiến độ không có admin notice và không tạo event giám sát cho mỗi tin. Lỗi gửi chỉ được log hoặc báo về giám sát như lỗi gửi alert.
7. Không gửi bù cho sự kiện đã xảy ra khi công tắc tắt hoặc trước khi nâng cấp.

## Open Questions

- Không còn câu hỏi chặn. Cách chống gửi trùng khi Action Scheduler chạy lại tác vụ, và cách dùng chung phần gửi và retry với alert, sẽ quyết trong `design.md`.
