# Apply Receipt

> Generated at the end of the apply phase to mark code-implementation
> complete and provide verify with the state it needs.
> Overwritten on each apply iteration; iteration counter grows.

**Change**: `update-draft-on-order-change`
**Iteration**: `1`
**Applied at**: `2026-12-10 19:30`
**Executor**: `subagent-driven-development`

---

## Workspace

- **Worktree path**: `/Users/naicoi/Projects/wordpress/wordpress-plugin-einvoice-matbao.update-draft-on-order-change`
- **Worktree branch**: `update-draft-on-order-change`
- **Feature branch**: `spec/update-draft-on-order-change`
- **Base branch**: `main`

---

## Commits

- **Range**: `7fa1fc0..c05cf76`
- **Count**: `17`

---

## Tasks

- **Completed**: `14 of 14` checkboxes in tasks.md flipped to `- [x]`
- **Remaining**: none

---

## Contract deviations

> Contracts changed during apply, each with its reason. Cumulative:
> keep entries from earlier iterations. Write `none` if there are none.

Tất cả là hợp đồng nội bộ (không `public`); đã cập nhật trong `plan.md` mục Contracts.

- `DraftUpdateRecorder`: thêm `start()` để mở attempt trước lookup, nên lookup lỗi hoặc không phải nháp cũng có dòng `update_failed` trong lịch sử; thêm hằng `DRAFT_UPDATED_HOOK`, `OUTCOME_UPDATED`, `OUTCOME_UPDATE_FAILED`.
- `DraftLookupResult` (enum mới, file riêng): kiểu trả về của `DraftUpdateLookup::find_single_draft()` (`FOUND`, `NOT_DRAFT`, `AMBIGUOUS`, `MISSING`).
- `DraftUpdater::send`: lưu snapshot người mua TRƯỚC khi gọi Mắt Bão, có chủ đích (khi bị từ chối snapshot đi trước nháp; `order_state` vẫn được ghi nhớ và cảnh báo `draft_update_failed` hiển thị).
- `DraftUpdateRecorder::success`: ghi cảnh báo `tax_total_mismatch` qua `record_warning` sau `update_status` khi payload có chênh lệch thuế (để `alert_cycle` tăng và cảnh báo không bị nuốt).
- `DraftUpdater::run()`: thoát sớm khi công tắc `auto_update_draft` tắt (action xếp hàng lúc bật không được ghi đè sau khi admin tắt); nút thủ công `update()` không phụ thuộc công tắc.
- Lý do lỗi của lần cập nhật chỉ lưu câu cố định kèm mã Mắt Bão/HTTP, không lưu message tự do của Mắt Bão (có thể lặp lại dữ liệu người mua mà `Redactor` và luồng xóa dữ liệu cá nhân không che hết).
- `InvoiceRepository::claim_update()`: khóa ghi `{timestamp}:{token}` thay vì chỉ timestamp, giữ token trên instance; `release_update()` chỉ xóa đúng khóa của instance; attempt mở của runner cũ chỉ đóng `abandoned` sau khi chiếm khóa lần hai thành công.
- Giá trị lưu của `auto_update_draft`: `'1'` (bật) hoặc `''` (tắt), theo `delete_data_on_uninstall`, thay vì `'1'`/`'0'` trong bản plan đầu.

---

## Lanes

> One row per plan task. Lane branch is `<change-name>--task-<N>` or
> `sequential`. The Commit range above covers the lane merges too.

| Task | Lane branch | Lane range | Review | Merge commit |
|---|---|---|---|---|
| Task 1 | sequential | `7fa1fc0..761fea3` | approve (task reviewer) | none |
| Task 2 | sequential | `761fea3..559ac05` | approve (parent diff check) | none |
| Task 3 | sequential | `27c0a38..888dff2` | approve with 1 Medium fixed in `888dff2` (task reviewer) | none |
| Task 4 | sequential | `4c21cb8..6e022cf` | approve (parent diff check, full suite re-run) | none |
| Task 5 | sequential | `c27d6f9..1f696de` | approve (parent diff check) | none |
| Task 6 | sequential | `1c24f5a..fbac7cf` | approve (parent check; e2e replay 92 passed) | none |
| Whole branch | sequential | `7fa1fc0..cc7e61a` | approve with notes, fixed in `c05cf76` | none |

---

## Next step

Run `/opsx-verify`. Bằng chứng kiểm tra cuối trên `c05cf76` (chạy trong Docker): `composer lint` exit 0; `composer analyse` exit 0; `composer test:integration` OK 1566 tests (baseline 1488); `composer test:without-woocommerce` OK 9; `bun run e2e:replay` 92 passed, exit 0 (gồm 3 test mới của `order-changes.army.ts`).

Chưa kiểm chứng (đã ghi trong design.md): hành vi Mắt Bão khi ghi đè lên hóa đơn đã ký/phát hành (demo không ký thử) và việc địa chỉ người mua có bị ghi đè không.
