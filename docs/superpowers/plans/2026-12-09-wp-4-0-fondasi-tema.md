# WP-4.0 Fondasi Tema Tinta & Stabilo Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Menambahkan fondasi tema Tinta & Stabilo yang aktif aman per cabang melalui `theme_tinta`, tanpa mengubah otorisasi, scope, atau halaman tamu.

**Architecture:** Tambahkan definisi scoped feature flag pada `AppSettingCatalog`, hitung kelas tema di layout CRM saja melalui `FeatureFlag::enabledForBranch`, lalu impor stylesheet tema setelah `app.css`. Semua token desain disalin ke `docs/design-system/tinta-stabilo/` dan diterapkan di bawah `.tema-tinta`; token OASIS lama dipetakan ulang agar komponen lama ikut berubah. Preview tema ditambahkan ke halaman Design System tanpa bergantung pada flag.

**Tech Stack:** Laravel 13, Blade, PHP 8.3, Tailwind CSS v4, Vite, PHPUnit.

**Spec:** `docs/design-system/tinta-stabilo/README.md`, `docs/design-system/tinta-stabilo/tokens.json`, `docs/design-system/tinta-stabilo/components/bundle.css`.

## Global Constraints

- Default `theme_tinta` harus off; mode yang didukung `off`, `branches`, dan `all`.
- Halaman tamu tidak boleh mendapat kelas `tema-tinta`.
- Semua aturan tema berada di bawah `.tema-tinta`.
- Semua token dari `tokens.json` harus tersedia, termasuk status muda, bayangan, jarak, tinggi sentuh, dan lebar fokus.
- Tidak menambah `!important`; jumlah pada `resources/css/app.css` tidak boleh bertambah.
- Tidak mengubah otorisasi, scope, route protection, atau perilaku produksi di luar kelas tema.
- Font tema self-hosted sebagai WOFF2 dengan lisensi OFL dan `font-display: swap`.
- Gerak tema hanya transisi warna 150ms untuk tombol/chip; reduced motion mematikannya.

## Review Focus

- Flag off/all/branches harus menghasilkan kelas hanya pada layout CRM dan cabang yang tepat; tes FeatureFlag serta render guest menutupnya.
- Nilai setting malformed atau branch null harus tetap aman/off; gunakan perilaku `FeatureFlag` yang ada dan tes branch scope.
- CSS lama memiliki `!important`; audit sebelum/sesudah harus menunjukkan jumlah tidak bertambah.
- Selector tema harus tidak bocor ke halaman tamu atau root global; tes membaca stylesheet dan layout.
- Komponen lama dengan token `--oasis-*` harus ikut berubah melalui remap, sementara token baru tetap persis dari acuan.

---

### Task 1: Salin acuan desain dan definisi flag

**Files:**
- Create: `docs/design-system/tinta-stabilo/README.md`
- Create: `docs/design-system/tinta-stabilo/tokens.json`
- Create: `docs/design-system/tinta-stabilo/components/**`
- Modify: `app/Support/AppSettingCatalog.php`
- Test: `tests/Feature/ThemeTintaFlagTest.php`

- [ ] Salin seluruh folder `OASIS-STABILO` ke `docs/design-system/tinta-stabilo/`, tanpa mengubah isinya.
- [ ] Tambahkan `theme_tinta` sebagai `scopedFeatureFlag('Tema Tinta & Stabilo')`.
- [ ] Tulis tes off, branches dengan branch terdaftar/tidak terdaftar, all, dan guest tanpa kelas.
- [ ] Jalankan tes baru dan pastikan gagal sebelum wiring layout.
- [ ] Implementasikan definisi flag minimum.
- [ ] Jalankan tes flag dan pastikan lulus.
- [ ] Commit `docs: add tinta stabilo design reference and flag`.

### Task 2: Wiring layout dan stylesheet token

**Files:**
- Modify: `resources/views/layouts/crm.blade.php`
- Create: `resources/css/tema-tinta.css`
- Modify: `vite.config.js`
- Test: `tests/Feature/ThemeTintaFlagTest.php`

- [ ] Tambahkan input Vite untuk `resources/css/tema-tinta.css` dan impor setelah `app.css` pada layout CRM.
- [ ] Tambahkan kelas `tema-tinta` hanya bila `FeatureFlag::enabledForBranch('theme_tinta', auth()->user()?->branch_id)` true.
- [ ] Tambahkan seluruh custom property token persis dari `tokens.json`, termasuk spacing, radius, shadow, motion, and control dimensions.
- [ ] Remap seluruh token lama yang dipakai layout/komponen: surface, text, border, yellow, focus, danger, warning, success, fonts, radius, shadow, control height.
- [ ] Tambahkan font-face Bricolage Grotesque 700/800 dan Figtree 400/600/700 dari `public/fonts`, `font-display: swap`, tanpa mono.
- [ ] Audit `!important` pada `resources/css/app.css` sebelum perubahan CSS dan pastikan sesudah tidak bertambah.
- [ ] Jalankan focused tests dan `npm run build`.
- [ ] Commit `feat: wire tinta stabilo theme foundation`.

### Task 3: Gaya komponen CRM dan preview Design System

**Files:**
- Modify: `resources/css/tema-tinta.css`
- Modify: `resources/views/crm/design-system/index.blade.php`
- Test: `tests/Feature/DesignSystemAccessTest.php` or `tests/Feature/DesignSystemComponentTest.php`

- [ ] Gaya komponen Blade yang diminta melalui selector/kelas tema: button, add-button, icon-button, filter-chip, card, section, field, date-field, time-field, status-badge, alert, modal, detail-modal, page-header, toolbar, empty-state, topbar, sidebar/nav.
- [ ] Terapkan tinggi sentuh minimal 44px, fokus tinta 3px, tanpa uppercase labels, tanpa mono, dan tanpa aturan gerak selain warna 150ms pada tombol/chip.
- [ ] Gunakan `selesai-muda`, `peringatan-muda`, `bahaya-muda`, `bayang-kertas`, dan `bayang-angkat` pada state yang sesuai.
- [ ] Tambahkan pembungkus `.tema-tinta` di preview Design System yang menunjukkan token, tombol, chip, card, field, status, alert, modal, dan empty state.
- [ ] Tambahkan assertion preview tema.
- [ ] Jalankan tes Design System dan build.
- [ ] Commit `feat: style crm components with tinta stabilo`.

### Task 4: Font license, changelog, verification, and PR

**Files:**
- Create: `public/fonts/*.woff2`
- Create: `public/fonts/OFL.txt`
- Create: `database/migrations/2026_12_09_******_add_tinta_stabilo_theme_changelog.php`
- Modify: `docs/product/PRD_V3_IMPLEMENTATION_LOG.md` only if WP-4 tracking is present
- Test: `tests/Feature/ThemeTintaFlagTest.php`

- [ ] Tambahkan font WOFF2 self-hosted dan lisensi OFL.
- [ ] Tambahkan changelog migration idempoten sesuai pola proyek.
- [ ] Jalankan `vendor/bin/pint --dirty --format agent`, focused tests, `composer test`, `npm ci`, `npm run build`, dan `git diff --check`.
- [ ] Verifikasi visual flag on pada 390px dan 1366px untuk Buku Saku, Agenda, Manajemen Pengguna, dan satu modal; simpan screenshot di luar source atau commit hanya artefak yang diwajibkan.
- [ ] Commit build/public assets.
- [ ] Push branch `prd-v4/wp-4.0-fondasi-tema` dan buka draft PR ke `main` tanpa merge.
