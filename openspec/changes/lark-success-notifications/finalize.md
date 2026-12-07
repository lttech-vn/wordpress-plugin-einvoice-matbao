# Finalize Receipt

**Change**: `lark-success-notifications`
**Finalized at**: `2026-12-07 15:55` (UTC)
**Outcome**: `pr-created`

---

## Branch state

- **Branch**: `feat/lark-success-notifications`
- **Base branch**: `main`
- **Final state**: `pr-open`
- **PR URL**: `<điền sau khi gh pr create>`

Deviation khỏi git-side closeout chuẩn: apply chạy khi `main` local là feature branch. User đã duyệt (trong chat) các bước sau:
- tạo `feat/lark-success-notifications` từ `cb36419`;
- đặt lại `main` local về `origin/main` (`de5485b`);
- fast-forward feature branch tới `0a8a7a0` (receipt ghi feature branch);
- push và mở PR vào `main` (escape hatch, Option 2).

---

## Workspace

- **Worktree**: `removed` (`~/Projects/wordpress/wordpress-plugin-einvoice-matbao.lark-success-notifications`, xóa bằng `wt remove`; stack Docker `einv-lark` đã `down -v`). Receipt này được commit từ worktree `wt` của feature branch.
- **Cleanup**: `removed`

---

## PR comment

- **PR comment status**: `<điền sau subroutine>`

---

## Code review

- **Code review**: `approved`
- **Reviewer tier**: human (user duyệt trong chat), sau final whole-branch review của `superspec.task-reviewer` (ready to merge)
- **Commit range reviewed**: `87a09e8..cb36419` (sau đó chỉ thêm `0a8a7a0`, sửa receipt `apply.md`)

---

## Tests

- **Baseline status at finish**: `passing`. Lệnh `composer check` chạy trên kết quả cuối `0a8a7a0`, exit 0: PHPCS sạch, PHPStan không lỗi, floor guard OK, integration `OK (1320 tests, 12237 assertions)`, without-woocommerce `OK (8 tests, 21 assertions)`.

---

## Next step

Chờ review code trên PR. Khi được duyệt, chạy `/opsx-archive` trên `feat/lark-success-notifications` (commit archive nằm ở branch này), push để cập nhật PR, rồi merge PR (`gh pr merge --squash --delete-branch` hoặc GitHub UI). Lần merge đó đưa cả code lẫn archive vào `main`.

Trước khi merge, nên kiểm tra với Lark thật theo cảnh báo trong `verify.md`.
