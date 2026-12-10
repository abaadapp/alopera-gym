### Task 7: Docs and full verification

- [ ] Update `docs/ARCHITECTURE.md` with a section «عمليات الاشتراك وطلبات الموافقة (2026-12-10)».
- [ ] Run the full PHP suite, plus `vitest`, `tsc`, `build` and `pint --test`, all green. Rerun alone any concurrency classes that hit «out of shared memory» while other sessions are testing.
- [ ] **Commit:** `docs(memberships): subscription operations and approval requests`
