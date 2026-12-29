# WP-2.58.1 Label Sales Langsung Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Sales tanpa koordinator hanya diberi label peringatan bila tidak memiliki atasan langsung yang sah; Sales langsung di bawah Supervisor/BM/Manager tetap menampilkan `Atasan:` tanpa label peringatan.

**Architecture:** Pertahankan `OrganizationTeamChartService` sebagai satu-satunya pembentuk data chart. Validasi atasan memakai parent yang sudah dihitung dari sumber legacy/graf chart, tanpa query tambahan per pengguna atau perluasan scope. `AdminUserUpdateRequest` tidak diubah; satu komentar di service dan satu tes kesetaraan menjaga aturan tetap selaras.

**Tech Stack:** Laravel 13, PHP 8.3, PHPUnit, Blade, Eloquent collections.

**Spec:** User request WP-2.58.1 and approved Approach 1.

## Global Constraints

- Basis branch: `origin/main` `443c941c`; branch `wp-2-58-1-label-sales-langsung`.
- Ubah hanya paket WP-2.58.1; jangan mengubah tombol, drag, endpoint pindah, otorisasi, atau `AdminUserUpdateRequest`.
- Atasan sah tepat: aktif, akun terverifikasi, primary role `supervisor`/`branch_manager`/`manager`, cabang utama sama.
- Parent wajib berasal dari sumber yang sudah dipakai chart menurut mode legacy/graf.
- Jangan menambah query per pengguna dan jangan memperluas scope.
- Perubahan perilaku wajib memiliki migrasi changelog idempoten dan catatan PRD.

## Review Focus

- Sales tanpa koordinator dengan atasan sah: tidak ada label peringatan dan `Atasan:` tampil — tes chart utama.
- Sales tanpa koordinator tanpa atasan: label dan hitungan tetap muncul — tes chart utama.
- Atasan beda cabang atau tidak aktif/tidak terverifikasi: dianggap tidak sah — tes focused.
- Atasan dengan role tidak sah: dianggap tidak sah — tes focused.
- Mode graf memakai parent graf, bukan `supervisor_user_id` legacy — tes focused.

### Task 1: Chart classification and focused coverage

**Files:**
- Modify: `app/Services/OrganizationTeamChartService.php`
- Modify: `resources/views/crm/organization/_team-node-row.blade.php`
- Test: `tests/Feature/OrganizationTeamChartTest.php`

**Interfaces:**
- Existing `chartForBranch()` keeps using `$reportingParentByUserId` from legacy or graph mode.
- Existing node fields `without_coordinator` and `supervisor_name` remain the view contract.

- [x] **Step 1: Run the existing focused chart test**

Run: `php artisan test --compact tests/Feature/OrganizationTeamChartTest.php`
Expected: current branch test fails because the prepared assertions expect direct Sales under a valid supervisor not to be marked without coordinator.

- [x] **Step 2: Add/retain focused cases**

Use existing feature-test factories/helpers to cover: valid same-branch active and verified Supervisor/BM/Manager; no coordinator and no valid parent; parent from another branch; inactive or unverified parent; invalid parent role; and graph-mode parent source. Assert both node flags/labels and branch summary counts. Add a comment naming `AdminUserUpdateRequest::validDirectSupervisor()` as the parity reference without modifying that request.

- [x] **Step 3: Implement the minimum service change**

In `chartForBranch()`, derive a valid direct supervisor from the already-resolved `$reportingParent` / `$reportingParentByUserId`: require active account, verified account, allowed role, and same primary branch. Set `without_coordinator` only when the Sales has no valid coordinator and no valid direct supervisor. Keep `supervisor_name` sourced from the existing reporting parent so invalid/cross-branch parents can still be represented for diagnostics without making the parent valid.

- [x] **Step 4: Implement the minimum view change**

Show `Atasan: ...` for every Sales node with a non-null reporting parent name when the parent is valid for the Sales, including Sales directly under a Supervisor/BM/Manager. Do not change move controls or any non-Sales display.

- [x] **Step 5: Run focused tests**

Run: `php artisan test --compact tests/Feature/OrganizationTeamChartTest.php tests/Feature/OrganizationTeamChartMoveTest.php`
Expected: PASS with existing move behavior unchanged.

- [x] **Step 6: Add changelog and PRD log entries**

Add one idempotent migration entry in Indonesian and one WP-2.58.1 status/log entry. Do not add a new permission, migration data, or unrelated documentation.

- [x] **Step 7: Verify and commit**

Run `composer audit`, `composer test`, `vendor/bin/pint --dirty --test`, `git diff --check`, `npm run build` if frontend output changes, and `graphify update .`. Commit only WP-2.58.1 changes with a descriptive message.

- [x] **Step 8: Push, open PR, and verify CI**

Push without force, open a separate PR against `main`, wait for PHP/Laravel and Frontend CI to pass, and report commit, files, tests, CI, and intentional non-changes.
