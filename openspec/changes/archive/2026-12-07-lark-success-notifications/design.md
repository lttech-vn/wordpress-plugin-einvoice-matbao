## Context

Hạ tầng Lark hiện có gồm ba phần:
- `LarkClient::send_text()`: ký request, timeout 10 giây, phân loại lỗi tạm thời bằng `LarkError::$retryable`.
- `InvoiceAlerts`: listener của hook needs-attention. Nó ghi alert vào `AlertStore` (option theo cặp order/code/cycle), xếp action `einvoice_matbao_send_alert` và thử lại theo `LARK_BACKOFF_SECONDS` (60/300/900).
- Công tắc `Settings::lark_enabled()`.

Phần gửi tin và thử lại của alert gắn chặt với `AlertStore` (trạng thái `lark`, `lark_retries`, admin notice).

Hai điểm phát sự kiện mới:
- `DraftInvoiceWorkflow::mark_created()`: đường duy nhất ghi `draft_created`, dùng cho tạo mới, nhận lại qua `settle_by_lookup` và tạo lại sau khi nháp bị xóa.
- `MatbaoStatusSync::apply()`: dùng chung cho đồng bộ hằng giờ, `sync_one()` của nút "Kiểm tra trạng thái" và lần tra cứu khi khách tải PDF. `InvoiceRepository::record_matbao_status()` chỉ ghi khi `matbao_status` vẫn bằng giá trị lúc đọc, nên mỗi lần chuyển trạng thái chỉ có một tiến trình nhận `RecordResult::WRITTEN`.

## Goals / Non-Goals

**Goals:**
- Thêm hai loại tin tiến độ mà không đổi hành vi alert lỗi, admin notice hay giám sát lỗi.
- Không thêm bảng hay option lưu trạng thái tin.

**Non-Goals:**
- Không refactor `InvoiceAlerts` và `AlertStore`.
- Không có hàng đợi gom tin, không có webhook thứ hai.

## Decisions

1. **Hai hook public phát từ workflow; lớp mới `Alert\ProgressNotifications` lắng nghe.**
   - `einvoice_matbao_draft_created( InvoiceRecord $invoice )` phát sau khi `mark_created` ghi xong, trước phần cảnh báo thuế. Payload là bản ghi đọc lại bằng `find()`, không phải `$invoice` cũ vẫn đang `sending`. Hook chỉ phát khi bản đọc lại có status `draft_created` và đúng `matbao_invoice_id` vừa ghi, vì `update_status()` trả `void`.
   - `einvoice_matbao_matbao_status_changed( InvoiceRecord $invoice, ?int $from, int $to )` phát trong `apply()` khi kết quả là `RecordResult::WRITTEN`, `$to` khác `$read->matbao_status` và `$to` không null. Payload là bản ghi đọc lại bằng `find()` như `notify()`; `find()` trả null thì bỏ qua.
   - Cả hai được bọc try/catch như `notify()`: listener lỗi không làm hỏng lần tạo nháp hay lượt đồng bộ.
   - Lý do: giữ workflow không phụ thuộc Lark, giống cách alert đang làm. Hook public cho bên thứ ba bám vào. Phương án gọi thẳng lớp Lark từ workflow bị loại vì nó trộn trách nhiệm.

2. **Danh sách trạng thái đáng báo nằm trong `MatbaoStatus::is_milestone()`**, đúng với 4 và 9. Listener lọc theo hàm này, nên hook vẫn phát cho mọi lần đổi trạng thái để bên thứ ba dùng được.

3. **Không có store riêng; trạng thái gửi nằm trong args của action.** Action `einvoice_matbao_send_progress` có args `[order_id, event, value, attempt]`:
   - `event`: `draft_created` hoặc `matbao_status`.
   - `value`: mã trạng thái với `matbao_status`; chuỗi rỗng với `draft_created`.
   - `attempt`: số lần đã thử, bắt đầu từ 0.

   Lần thử lại xếp một action mới với `attempt + 1`, chờ theo `InvoiceAlerts::LARK_BACKOFF_SECONDS`. Chống trùng dựa vào workflow: hook chỉ phát một lần cho mỗi lần chuyển (claim `sending` trước `mark_created`, guard của `record_matbao_status`). Action **không** dùng `unique`, vì cờ này của Action Scheduler so theo hook/group chứ không so args, nên sẽ chặn tin của các đơn khác đang chờ.
   - Rủi ro còn lại: Action Scheduler chạy lại một action đã gửi xong nhưng chưa kịp đánh dấu hoàn tất, dẫn tới gửi trùng một tin. Rủi ro này được chấp nhận, giống mức "worst case one duplicate" mà `AlertStore` đã ghi nhận.
   - Lý do: tin tiến độ không có admin notice hay dismiss nên không cần trạng thái bền. Không đổi schema, không phải dọn khi gỡ plugin. Phương án dùng chung `AlertStore` bị loại (xem brainstorm).

4. **Kiểm tra công tắc ở cả hai đầu.**
   - Lúc nhận hook: công tắc tắt thì không xếp action. Nhờ vậy sự kiện xảy ra khi công tắc tắt không bao giờ được gửi bù.
   - Lúc gửi: công tắc đã bị tắt hoặc webhook đã bị xóa thì bỏ tin, không thử lại.

5. **Lần thử lại dùng chung logic với alert, không trích lớp dùng chung.** Quy tắc thử lại chỉ dài khoảng 10 dòng: kiểm tra `LarkError::$retryable` và đọc mảng backoff. Trích lớp dùng chung sẽ phải refactor phần alert đang ổn định. Lớp mới chỉ dùng lại `LarkClient` và hằng `LARK_BACKOFF_SECONDS`.

6. **Lỗi gửi.** Hết lần thử hoặc gặp lỗi không thử lại được thì gọi `error_log` không kèm URL, và `CaughtFailure::report($failure, 'progress_notifications', 'Lark progress message failed', $order_id)`. Gửi thành công không tạo event giám sát.

7. **Cài đặt.** Hai khóa mới trong option `einvoice_matbao_settings`: `lark_notify_draft` và `lark_notify_issued`, giá trị `'1'`/`'0'`. Thiếu khóa thì coi là tắt.
   - Route `POST /settings/lark` nhận thêm `notify_draft` và `notify_issued`.
   - Nhánh "tắt mà không cần webhook" hiện nay mở rộng thành: cả ba công tắc đều tắt và không nhập webhook/secret, thì lưu cả ba rồi trả về.
   - Mọi trường hợp có công tắc bật đều đi qua kiểm tra webhook như hiện tại.
   - Giữ nguyên hai notice hiện có. Nhánh tắt (cả ba công tắc tắt) trả "Đã tắt cảnh báo Lark. Webhook đã lưu được giữ nguyên.", câu này vẫn đúng khi mọi tin Lark đều tắt. Các trường hợp khác đi qua đường lưu webhook và trả "Đã lưu webhook Lark (mã hóa).". Nhờ vậy khi chỉ tắt tin tiến độ, notice không nói sai rằng cảnh báo đã tắt, và test hiện có không bị ảnh hưởng.

8. **Nội dung tin**, theo text domain `einvoice-matbao`:
   - Nháp: `Đã tạo hóa đơn nháp – Đơn #%1$d – Chờ ký trên Mắt Bão – %2$s`
   - Trạng thái: `Hóa đơn đã hoàn tất – Đơn #%1$d – %2$s – %3$s`, với `%2$s` là `MatbaoStatus::label()`.
   - Link là `get_edit_order_url()`. Tin không có số tiền, tên người mua hay ghi chú CQT.

## Risks / Trade-offs

- [Gửi trùng khi Action Scheduler chạy lại action] → Chấp nhận, tối đa một tin, như alert.
- [Hook `matbao_status_changed` phát trong vòng đồng bộ 200 hóa đơn, có thể xếp tới 200 action] → Mỗi action là một insert. Action Scheduler đã xử lý tải tương tự với alert.
- [Shop có nhiều đơn sẽ nhận nhiều tin] → Hai công tắc mặc định tắt, mỗi đơn tối đa 2 tin trong một chu kỳ nháp.
- [Đổi nhánh tắt trong `save_lark`] → Có test hồi quy cho route hiện có (`SettingsCredentialsRestTest`, `SettingsFailureModesRestTest`).

## Migration Plan

Không có migration. Khóa mới thiếu thì mặc định tắt. Khi plugin bị vô hiệu hóa, action thuộc `DraftInvoiceWorkflow::GROUP` bị hủy theo cơ chế hiện có. Rollback bằng cách gỡ bản mới: các khóa cài đặt thừa bị bỏ qua.

## Open Questions

Không có.
