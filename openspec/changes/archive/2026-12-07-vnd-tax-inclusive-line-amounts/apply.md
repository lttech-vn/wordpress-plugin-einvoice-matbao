# Apply Receipt

> Generated at the end of the apply phase to mark code-implementation
> complete and provide verify with the state it needs.
> Overwritten on each apply iteration; iteration counter grows.

**Change**: `vnd-tax-inclusive-line-amounts`
**Iteration**: `1`
**Applied at**: `2026-12-07 18:29`
**Executor**: `subagent-driven-development` (implementer: `superspec.implementer`; task and final reviewer: `superspec.task-reviewer`)

---

## Workspace

- **Worktree path**: `/Users/naicoi/Projects/wordpress/wordpress-plugin-einvoice-matbao.vnd-tax-inclusive-line-amounts`
- **Worktree branch**: `vnd-tax-inclusive-line-amounts`
- **Feature branch**: `fix/vnd-tax-inclusive-lines`
- **Base branch**: `main`

---

## Commits

- **Range**: `d33f1bf..5005ff1` (receipt update commit follows)
- **Count**: `18` (+1 receipt update)

---

## Tasks

- **Completed**: `15 of 15` checkboxes in tasks.md flipped to `- [x]`
- **Remaining**: none

---

## Contract deviations

none

---

## Lanes

| Task | Lane branch | Lane range | Review | Merge commit |
|---|---|---|---|---|
| Task 1 | sequential | `d33f1bf..366f8df` | approved (3 cosmetic Minor, not fixed) | n/a |
| Task 2 | sequential | `312a64f..fe284ca` | approved (Minor fixed in final wave) | n/a |
| Task 3 | sequential | `2cfb68c..0e882ab` | approved (note/hook Minor fixed in final wave) | n/a |
| Task 4 | sequential | `5e69981..f8ac174` | approved (UI labels corrected by controller) | n/a |
| Task 5 | sequential | `9fb5f43..8b95678` | controller-run E2E; covered by final review | n/a |
| Final review fix wave | sequential | `0ed9955..76718a8` | final review: with fixes → re-review: all addressed | n/a |
| Doc follow-up | sequential | `76718a8..3b5785e` | user-guide wording from re-review note | n/a |
| Acceptance tests | sequential | `0a378df..5005ff1` | 4 tests from AC matrix; RED on pre-change code, GREEN now | n/a |

---

## Verification evidence (apply)

- Acceptance tests `TaxInclusiveInvoiceAcceptanceTest` (Store API checkout, 10%/5%/3.5%, per-line rounding, resend of a blocked order): 4/4 pass; all 4 fail on `d33f1bf` code. Full integration at `5005ff1`: 1277 tests OK; lint and phpstan clean.
- `composer check` at `3b5785e`: lint clean, phpstan no errors, floor guard OK, integration 1273 tests OK, without-WooCommerce 8 tests OK.
- E2E local: order #24 placed through Checkout (Blocks) with prices including tax 8% (55000×3 + 60000), completed in wp-admin → `draft_created`; payload to fake Mat Bao matches spec (TThue 12222/4444, ThTien 152778/55556, TgTTTBSo 225000).
- Mat Bao demo: draft `SPVT261207181522` (55000×3, 8%) with the plugin-built payload, sent from the host because Kiri containers had no outbound internet; Mat Bao stored ThTien 152778, TThue 12222, TgTTTBSo 165000, DGia 50925.92593. See `docs/research/demo-tax-inclusive-draft.md`.

## Rulings made during apply

1. Tasks ran sequentially in one worktree, not parallel lanes. Cost if wrong: wall-clock time only.
2. Task 4 doc labels aligned to `InvoiceErrorCode::label()` by the controller. Cost if wrong: none.
3. The demo draft was sent from a host script, using the payload built by `DraftPayloadBuilder` inside WordPress, because the Docker VM has no outbound internet. Cost if wrong: the plugin → demo HTTP path was not exercised in this run (unchanged code path).
4. Final-review Important (hook skipped when order note throws) fixed and tested. Minor items 2–5 fixed. The stale `Evidence:` line numbers in the delta spec are left for archive.

---

## Next step

Run `/opsx-verify`.
