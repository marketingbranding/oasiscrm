# WP-2.18 Agenda Minimal Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Ubah target harian 480 menit menjadi batas minimal, tanpa lagi membatasi agenda pada jam kerja efektif, sambil mempertahankan batas tanggal dan overlap.

**Architecture:** Pertahankan `SalesWorkCalendarService` untuk menentukan hari kerja/libur dan target, tetapi gunakan jam masuk/pulang/istirahat hanya sebagai data tampilan/pengingat. `SalesAgendaReceiptService` dan `SalesDailyPlanService` memvalidasi rentang dalam hari yang sama, overlap, dan target minimal.

**Tech Stack:** Laravel 13, PHP 8.3, PHPUnit, Blade, Vite.

**Spec:** WP-2.18 owner decision, 9 Desember.

## Global Constraints

- Branch dibuat dari `origin/main` terbaru `e3739231`.
- Jangan mengubah otorisasi.
- Jangan menyentuh gaya/CSS Buku Saku; ubah hanya teks/angka progres.
- Hari kerja membutuhkan total `>= 480` menit; akhir pekan/hari libur `requires_target = false`.
- Agenda harus berada pada tanggal yang sama, rentang 00.00–23.59, dan tidak overlap dengan agenda sales yang sama.
- Menit istirahat dihitung penuh.
- Pengaturan jam masuk/pulang/istirahat hanya acuan tampilan/pengingat.

## Review Focus

- Agenda 16.00–21.00 harus dapat dibuat tanpa jam kerja efektif.
- Agenda lintas tengah malam tetap ditolak.
- Agenda yang overlap sebagian atau seluruhnya tetap ditolak.
- Total 470 ditolak dengan pesan sisa baru; total 540 dapat dikirim.
- Tampilan dan monitoring harus menyatakan target tercapai pada total di atas target.

### Task 1: Reproduce and update agenda validation tests

**Files:**
- Modify: `tests/Feature/SalesAgendaReceiptWorkflowTest.php`
- Modify: `tests/Feature/SalesAgendaReceiptAuthorizationTest.php` only if existing validation coverage belongs there
- Modify: `tests/Feature/SalesAgendaReminderTest.php` or related daily-plan test

- [ ] Add tests named with WP-2.18 behavior for 16.00–21.00 creation, 470 rejection, 540 submission, overlap rejection, midnight rejection, break-time counting, and weekend/holiday no-target behavior.
- [ ] Run focused tests and confirm new expectations fail against current behavior where applicable.

### Task 2: Implement minimal-target agenda rules

**Files:**
- Modify: `app/Services/SalesAgendaReceiptService.php`
- Modify: `app/Services/SalesDailyPlanService.php`
- Modify: `app/Http/Controllers/Crm/SalesAgendaController.php`
- Modify: `app/Services/SalesWorkCalendarService.php` only if required to preserve target/requires_target semantics

- [ ] Remove effective-work-hours validation and target maximum/sisa validation.
- [ ] Keep same-day boundary and overlap validation.
- [ ] Count raw agenda minutes, including configured break periods.
- [ ] Change send condition from equality to `total_minutes >= target_minutes`.
- [ ] Use exact message `Rencana baru <n> dari 480 menit. Tambah <sisa> menit lagi untuk mengirim.` for insufficient plans.
- [ ] Keep post-submission out-of-schedule agenda behavior unchanged.
- [ ] Run focused tests until green.

### Task 3: Update progress and coordinator monitoring copy

**Files:**
- Locate and modify only Blade/text output used by agenda progress and coordinator/SPV monitoring.
- Do not modify Buku Saku CSS or layout styling.

- [ ] Render `<n> / 480 menit` and allow values above 100%.
- [ ] Render `target tercapai` for totals `>= 480`.
- [ ] Remove `Isi 480 menit lagi` when target is met.
- [ ] Render coordinator/SPV status `Target tercapai` for totals `>= 480`.
- [ ] Add/adjust focused assertions.

### Task 4: Add changelog migration

**Files:**
- Create: `database/migrations/2026_12_09_000003_add_wp218_agenda_minimal_changelog.php`

- [ ] Add idempotent Indonesian `changed` changelog entry with `version = null`, `created_by = null`, and reversible `down()`.

### Task 5: Final verification and delivery

- [ ] Run focused agenda tests.
- [ ] Run `vendor/bin/pint --dirty --format agent`.
- [ ] Run `php artisan test --compact`.
- [ ] Run `npm run build` only if assets/markup pipeline requires it; no Buku Saku CSS changes.
- [ ] Run `git diff --check` and verify no authorization files changed.
- [ ] Commit, push `prd-v3/wp-2.18-agenda-minimal`, create draft PR to `main`, and wait for CI.
