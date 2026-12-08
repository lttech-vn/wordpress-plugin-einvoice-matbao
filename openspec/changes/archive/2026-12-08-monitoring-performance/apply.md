# Apply Receipt

> Generated at the end of the apply phase to mark code-implementation
> complete and provide verify with the state it needs.
> Overwritten on each apply iteration; iteration counter grows.

**Change**: `monitoring-performance`
**Iteration**: `1`
**Applied at**: `2026-12-08 17:19`
**Executor**: `subagent-driven-development` (implementer: `superspec.implementer`, task reviewer and final whole-branch reviewer: `superspec.task-reviewer`)

---

## Workspace

- **Worktree path**: `/Users/naicoi/Projects/wordpress/wordpress-plugin-einvoice-matbao.monitoring-performance`
- **Worktree branch**: `monitoring-performance`
- **Feature branch**: `feat/monitoring-performance`
- **Base branch**: `main`

---

## Commits

- **Range**: `0455fe1..b7ddd7a` (this receipt commit follows `b7ddd7a`)
- **Count**: `24`

---

## Tasks

- **Completed**: `39 of 39` checkboxes in tasks.md flipped to `- [x]`
- **Remaining**: `none`

---

## Contract deviations

- `DeferredTransactions` (`hold`/`take`) and `Backend` known-value parameters: `list<string>` → `array<int, string>` in docblocks, because phpcs rejects `list<>`; behaviour unchanged (Task 1, internal).
- `MetricFactory::build` (new, internal): extracted from `SentryBackend::metric()` after Task 1 review so `SentryBackend` only orchestrates; row added to plan.md.
- `Backend::begin_send_budget`: `begin_send_budget( INF )` clears the budget after the shutdown flush instead of adding a `clear()` method (final review fix, internal).
- Test location: `test_status_sync_lookup_503_still_ok` lives in `MatbaoStatusSyncTest` instead of `RecoveryMonitorTest` (needs that file's helpers); recorded in plan.md Task 4.
- Spec wording: scenario "Failure counted by error code" changed from HTTP 503 to HTTP 400, because 503 maps to `matbao_http_temporary`; no behaviour change.
- Test-only seam: e2e mu-plugin routes `einv-e2e/v1/monitoring/constants` and `/monitoring/reset` feed the existing `einvoice_matbao_monitoring_constants` filter (Task 8).

---

## Lanes

| Task | Lane branch | Lane range | Review | Merge commit |
|---|---|---|---|---|
| `1` | `sequential` | `0455fe1..0276c0a` | Approved after 1 fix round | n/a |
| `5` | `sequential` | `22cf6ad..4176daf` | Approved | n/a |
| `2` | `sequential` | `38cb2b8..5fe901a` | Approved | n/a |
| `3` | `sequential` | `23d366f..173e5f2` | Approved | n/a |
| `4` | `sequential` | `72f8c4b..e95992d` | Approved after 1 fix round | n/a |
| `6` | `sequential` | `c52c878..407a8a1` | Approved after 1 fix round | n/a |
| `7` | `sequential` | `d1cfd7f..72178a8` | Approved after 1 fix round (first attempt stopped: hung test run) | n/a |
| `8` | `sequential` | `cb95211..b70c281` | Approved | n/a |
| final | `sequential` | `3d062f2..b7ddd7a` | Whole-branch review: Needs fixes → fix wave → Ready to merge | n/a |

Evidence at the end of apply: `composer test` 1488 + 9 OK; `scripts/check.sh` exit 0; `scripts/rustrak-verify.sh` 5/5 PASS on Rustrak v0.38.1; release zip smoke with `trace_metric` PASS; e2e replay 89/89.

---

## Next step

Run `/opsx-verify`.
