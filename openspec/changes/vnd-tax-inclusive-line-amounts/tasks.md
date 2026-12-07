## 1. Mã cảnh báo `tax_total_mismatch`

Blocked by: none

- [ ] 1.1 Viết test (`InvoiceErrorCodeTest`) cho `tax_total_mismatch`: kind `data`, nhãn, hướng dẫn đúng nguyên văn trong delta `failure-alerts`; nháp `draft_created` mang mã này được `InvoiceRecord::needs_admin()` coi là cần admin
- [ ] 1.2 Thêm `InvoiceErrorCode::TAX_TOTAL_MISMATCH`, nhãn, hướng dẫn và predicate `is_draft_data_warning()`; mở rộng `InvoiceRecord::needs_admin()` (design D5)
- [ ] 1.3 Test admin notice hiện nháp mang `tax_total_mismatch` kèm nhãn và hướng dẫn (scenario *Draft with warning shown to admin*)

## 2. Tính số tiền dòng và đối chiếu tổng trong payload

Blocked by: none

- [ ] 2.1 Viết test payload cho các scenario của *Invoice lines from stored order amounts*: dòng gồm thuế 8% (60000×1, 55000×3, 89900×4), dòng chưa thuế 50000×3, đơn 5% ba dòng (1290000, 318500, 875000), Coupon, Line fields
- [ ] 2.2 Sửa `DraftPayloadBuilder::line()`: Tổng dòng = `line_total` + Σ thuế thô (nguyên đồng, kiểm âm), `TThue` tính bằng số nguyên half-up từ Tổng dòng và phần trăm của nhóm, `ThTien` = Tổng − `TThue`, `DGia` = `line_total`/`SLuong` (design D1–D3); nhóm 0%/KCT/KKKNT vẫn kiểm thuế lưu làm tròn bằng 0
- [ ] 2.3 Viết test cho *Payload must match the order* và *VAT rate mapping* đã sửa: Tổng dòng lẻ (33333 + 3333.3) chặn `amount_not_whole_vnd`; tiền hàng lẻ của dòng gồm thuế không chặn; lệch tổng thanh toán chặn `totals_mismatch` nêu hai con số; lệch tổng thuế không chặn; *Stored taxes kept after tax calculation is turned off*
- [ ] 2.4 `build()` trả value object `DraftPayload` (`fields`, `?TaxTotalMismatch`), chỉ chặn khi `TgTTTBSo ≠ order_total`; cập nhật caller trong `DraftInvoiceWorkflow::send_claimed` và test hiện có (`DraftPayloadLineFailureTest`, `BlockedDraftInvoiceTest`) dùng `fields` mà chưa đổi hành vi workflow
- [ ] 2.5 Chạy lại toàn bộ test payload/thuế hiện có (`DraftInvoiceWorkflowTest`, `DraftPayloadLineFailureTest`, `BlockedDraftInvoiceTest`, `DraftInvoiceUnitOfMeasureTest`) xanh, không đổi kết quả với đơn giá chưa thuế

## 3. Ghi cảnh báo lệch thuế khi tạo hoặc nhận nháp

Blocked by: 1, 2

- [ ] 3.1 Viết test workflow cho *Tax total mismatch warns after draft*: lệch thuế 4444/4445 vẫn tạo nháp, `draft_created` + `tax_total_mismatch`, lý do chứa hai số, order note không có dữ liệu cá nhân, hook phát đúng một lần; thuế khớp thì không mã/không hook; create thất bại thì mang lỗi của lần gửi
- [ ] 3.2 Truyền `?TaxTotalMismatch` từ `send_claimed` vào `mark_created` (cả nhánh tạo mới và nhánh nhận nháp qua `settle_by_lookup`), ghi cảnh báo cùng `update_status`, thêm order note, phát `einvoice_matbao_invoice_needs_attention` (design D5)
- [ ] 3.3 Viết test *Later order change replaces the warning*: đơn sửa tổng sau nháp hoặc trong lúc create → `error_code` cuối `order_amounts_changed`, hook phát cho từng cảnh báo, order note thuế còn

## 4. Tài liệu thiết lập thuế

Blocked by: 2

- [ ] 4.1 Cập nhật `docs/thiet-lap-thue.md`: bỏ khuyến nghị "giá chưa gồm thuế" vì lỗi lẻ đồng; mô tả quy tắc tách thuế từng dòng (Tổng dòng, `TThue`, `ThTien`, `DGia`) kèm ví dụ 55000×3 ở 8%, khi nào còn chặn `amount_not_whole_vnd`/`totals_mismatch` và cảnh báo `tax_total_mismatch`

## 5. Kiểm chứng end-to-end

Blocked by: 3, 4

- [ ] 5.1 Chạy `composer check` (lint, phpstan, floor guard, test) trong stack `docker compose`
- [ ] 5.2 Trên stack local, cấu hình WooCommerce "giá đã gồm thuế" 8%, đặt đơn qua checkout thật (55000×3 và 60000×1), chuyển `completed`, kiểm payload gửi tới fake Mắt Bão đúng các số trong spec và hóa đơn `draft_created`
- [ ] 5.3 Gửi một nháp 55000×3 gồm thuế 8% lên Mắt Bão Demo (chỉ tạo nháp), đọc lại qua `invoice-detail` xác nhận `ThTien`, `TThue`, tổng giữ nguyên; ghi kết quả vào `docs/research/`
