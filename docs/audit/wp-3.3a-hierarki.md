# Audit WP-3.3a — Sumber Data Hierarki Supervisor dan Kesiapan Cutover Graph Organisasi

**Status:** Audit code-free; tidak mengubah sumber baca produksi, migrasi, konfigurasi, atau data.

**Branch:** `prd-v3/wp-3.3a-audit-hierarki`

**Base:** `a7f9af5240453af5b3e90f9ac74cddce76c3ccbd`

**Cakupan:** `users.supervisor_user_id`, `sales_coordinator_sales`, dan `organization_assignments` untuk relasi `REPORTS_TO` serta `SALES_TEAM_MEMBER_OF`; jalur tulis/baca, scope, monitoring, Team History, ekspor, import, cutover, dan rancangan editor draft.

## 1. Ringkasan 10 baris

1. `organization_assignments` adalah model graph kanonis, tetapi mode baca default masih `legacy`.
2. `users.supervisor_user_id` tetap menjadi proyeksi kompatibilitas dan masih dibaca langsung pada beberapa jalur administrasi/lifecycle.
3. `sales_coordinator_sales` juga tetap menjadi proyeksi kompatibilitas; penulisan normal dilakukan bersamaan dengan assignment graph.
4. `OrganizationGraphService` menyediakan validasi, assignment historis, traversal descendant, transaksi, lock, dan audit.
5. `OrganizationScopeService` menjadi pintu utama scope modul dan memilih legacy/shadow/graph melalui `OrganizationGraphModeService`.
6. Shadow/parity sudah mengukur mismatch berdasarkan dimensi akses, termasuk loss, expansion, konflik, dan assignment yang hilang.
7. Backfill aman untuk dry-run, tetapi write sengaja dibatasi pada lingkungan terisolasi/non-production dengan identity guard.
8. `/organization` sudah menulis graph melalui `move`/`assign`, bukan editor draft; perubahan langsung belum memiliki tahap persetujuan.
9. Buku Saku, monitoring SPV/coordinator, Team History, dan ekspor pada umumnya memakai fasad scope, tetapi sebagian jalur administrasi dan laporan legacy masih membaca tabel lama.
10. Cutover produksi belum siap: evidence yang ada mencatat empat access-loss mismatch di SOL dan status runbook tetap NOT READY sampai parity serta health gate bersih.

## 2. Kesimpulan eksekutif

### Temuan utama

- **Sumber kanonis belum aktif.** `config/organization.php` menetapkan `graph_mode` dari `ORGANIZATION_GRAPH_MODE`, default `legacy`. `OrganizationGraphModeService` hanya menerima `legacy`, `shadow`, atau `graph`; mode selain itu jatuh ke `legacy`.
- **Guard rollout berlapis.** Mode `shadow`/`graph` tidak berlaku global secara otomatis: environment aman, allowlist user/cabang valid, dan allowlist harus mencakup viewer/cabang. Jika salah satu guard gagal, pembacaan kembali ke legacy.
- **Dual-write kompatibilitas sudah ada pada jalur utama.** `ReportingHierarchyService::assignSupervisor()` memanggil graph; `SalesCoordinatorAssignmentService` memanggil graph lalu mempertahankan row `sales_coordinator_sales`. `OrganizationBackfillService` hanya menulis assignment graph, bukan menghapus proyeksi legacy.
- **Sisa pembacaan langsung masih signifikan.** `AdminUserController` memuat `supervisor`, `currentCoordinatorSales`, dan `currentSalesCoordinators`; filter admin memakai `where('supervisor_user_id', ...)`. `UserLifecycleService` memeriksa child legacy sebelum lifecycle akun. `SalesFeeReportService` membaca `sales_coordinator_sales` langsung.
- **Scope bisnis sudah lebih terpusat.** `OrganizationScopeService`, `ReportingHierarchyService`, dan `SalesTeamScopeService` memberi jalur kompatibilitas untuk banyak modul. Namun hasil efektif tetap dapat berbeda menurut mode, feature flag, workspace, branch/project scope, dan allowlist.

### Penilaian kesiapan

**Tidak siap untuk cutover canonical graph di produksi.** Dasarnya:

1. Runbook `docs/product/PRD_V3_CUTOVER_RUNBOOK.md` mensyaratkan `organization:backfill --dry-run`, `organization:parity`, dan `organization:cutover-health` lulus.
2. Evidence `docs/ORGANIZATION_GRAPH_CUTOVER_PREPARATION_PHASE_2_7.md` mencatat 19 viewer, 133 perbandingan, dan empat mismatch access loss di cabang SOL.
3. Mismatch tersebut mencakup `sales_team_membership`, `team_members`, `reporting_descendants`, dan `supervisor_coordinator_membership`; tidak ada expansion, tetapi tetap merupakan kehilangan akses yang belum boleh diterima.
4. `docs/ORGANIZATION_PARITY_REMEDIATION_PHASE_2_5.md` menyatakan status NOT READY dan production read mode `graph_mode=legacy`.

## 3. Peta sumber relasi

### 3.1 `users.supervisor_user_id`

| Jenis | Lokasi | Bukti perilaku |
|---|---|---|
| Model legacy | `app/Models/User.php` | `supervisor(): BelongsTo` dan `directReports(): HasMany` memakai `supervisor_user_id`. |
| Form user | `app/Http/Requests/AdminUserStoreRequest.php`, `AdminUserUpdateRequest.php` | Validasi field, pemeriksaan role/cabang/status atasan. |
| Administrasi | `app/Http/Controllers/Crm/AdminUserController.php` | Filter daftar memakai `where('supervisor_user_id', ...)`; memuat relasi supervisor. |
| Compatibility writer | `app/Services/ReportingHierarchyService.php` | `assignSupervisor()` meneruskan ke `OrganizationGraphService::assign()`, lalu menyinkronkan proyeksi legacy melalui jalur kompatibilitas yang ada. |
| Import | `app/Services/UserImportExecutionService.php` | Menghubungkan supervisor dari email internal atau `supervisor_user_id`, lalu memanggil `assignOnboardingSupervisor()`/`assignSupervisor()`. |
| Seeder | `database/seeders/BukuSakuSalesUatTeamSeeder.php`, `SalesCoordinatorWeekDemoSeeder.php` | Membuat user dengan `supervisor_user_id` langsung. Seeder belum menjadi bukti bahwa semua data graph canonical tersedia. |
| Lifecycle guard | `app/Services/UserLifecycleService.php` | Mengecek `users.supervisor_user_id` untuk mengetahui apakah akun masih menjadi atasan pengguna lain. |
| Backfill reader | `OrganizationBackfillService` | Membaca legacy parent, mendeteksi orphan, cycle, perubahan sumber, dan konflik sebelum membuat `REPORTS_TO`. |

**Risiko:** perubahan langsung pada kolom legacy atau data lama yang tidak melalui fasad dapat membuat graph dan proyeksi berbeda. Jalur admin filter/lifecycle masih dapat mempertahankan ketergantungan legacy setelah mode graph diaktifkan.

### 3.2 `sales_coordinator_sales`

| Jenis | Lokasi | Bukti perilaku |
|---|---|---|
| Model legacy | `app/Models/User.php`, `app/Models/SalesCoordinatorSales.php` | Relasi current coordinator dan current sales coordinator memakai tabel pivot dengan tanggal aktif. |
| Form/admin | `app/Http/Controllers/Crm/AdminUserController.php` | Memuat assignment coordinator dan membangun pilihan `coordinatorSales`. |
| Writer | `app/Services/SalesCoordinatorAssignmentService.php` | `sync()`/`assign()` memvalidasi user, lock row, mengakhiri mapping lama, memanggil `graph->assignSalesTeamMember()`, lalu membuat/memperbarui row legacy. |
| Import | `app/Services/UserImportExecutionService.php` | Memanggil `SalesCoordinatorAssignmentService::assign()` setelah provisioning user. |
| Backfill reader | `OrganizationBackfillService` | Membaca current rows, mendeteksi multiple active coordinator, orphan, role/cabang invalid, dan perubahan sumber. |
| Direct report | `app/Services/SalesFeeReportService.php` | Membaca `sales_coordinator_sales` secara langsung untuk laporan fee. |
| Compatibility scope | `app/Services/SalesTeamScopeService.php` | Memilih graph atau legacy berdasarkan mode dan mencatat shadow comparison. |

**Risiko:** tabel legacy memiliki kemungkinan lebih dari satu assignment aktif; graph menolak kondisi ambigu pada jalur strict, sedangkan pembaca legacy tertentu dapat tetap menghasilkan hasil berbeda. Laporan fee perlu dipastikan ikut mengikuti sumber kanonis atau secara eksplisit diberi status legacy.

### 3.3 `organization_assignments`

`database/migrations/2026_10_03_121440_create_organization_assignments_table.php` membuat tabel dengan:

- `user_id`, `parent_user_id`, `relationship_type`;
- `branch_id`, `project_id`, `organization_unit_id`;
- `started_at`, `ended_at`, `is_active`, `is_primary`;
- `source`, `changed_by`, `reason`, `lock_version`;
- foreign key restrict/null sesuai kebutuhan audit.

`OrganizationAssignment` menyediakan scope/konstanta untuk `REPORTS_TO` dan `SALES_TEAM_MEMBER_OF`. Model ini mendukung riwayat, effective date, konflik optimistic lock, dan pemisahan dua jenis relasi.

## 4. Jalur tulis dan sinkronisasi

### 4.1 `OrganizationGraphService::assign()` dan `move()`

`OrganizationGraphService` adalah boundary write utama:

- `assign()` memvalidasi parent, effective date, role/cabang, cycle, current assignment, lalu menutup assignment lama dan membuat assignment baru di dalam transaksi.
- `assignSalesTeamMember()` melakukan lock terhadap Sales dan Coordinator, menolak lebih dari satu assignment aktif, mengakhiri assignment lama, dan membuat row graph `SALES_TEAM_MEMBER_OF` dengan `source`, `reason`, actor, branch, dan version.
- `move()` memeriksa expected assignment/version, authorization actor, parent, cycle, dan tanggal hari ini sebelum perubahan.
- Audit ditulis melalui `AccountAuditService` untuk perubahan reporting dan Sales-team.
- Traversal `directChildren()`/`descendantIds()` membaca assignment graph valid, bukan `supervisor_user_id`.

### 4.2 `BranchAssignmentService`

`BranchAssignmentService` hanya mengelola keanggotaan cabang (`branch_user`) dan primary branch. Ia:

- menolak cabang tidak aktif;
- membatasi transfer antar-cabang kepada Superadmin;
- mempertahankan membership historis;
- menggunakan transaksi dan `AccountAuditService`.

Service ini **tidak** menulis `supervisor_user_id`, `sales_coordinator_sales`, atau `organization_assignments`. Dampaknya perlu dicatat: perpindahan cabang tidak otomatis merapikan assignment organisasi; validasi graph kemudian harus menjadi gate untuk relasi lintas cabang.

### 4.3 Form user dan import

Form admin masih menerima `supervisor_user_id` dan coordinator sebagai konsep UI legacy/kompatibilitas. `UserImportExecutionService` memprovision user, mengatur branch/project, lalu memasang coordinator dan supervisor. Import sudah memakai service boundary, tetapi import tidak boleh dianggap sebagai bukti bahwa semua row legacy yang ada sudah memiliki assignment graph.

### 4.4 `/organization` dan drag-drop

Routes:

- `GET /organization` → `OrganizationWorkspaceController@index`;
- `PATCH /organization/users/{user}/move` → `move`;
- `PATCH /organization/users/{user}/unit` → `moveToUnit`;
- `DELETE /organization/users/{user}/structure` → `removeFromStructure`.

Semua write memerlukan `organization.move_user` dan `not.impersonating`, sedangkan halaman memerlukan `organization.view`. `resources/js/organization-workspace.js` membangun payload `parent_user_id` dan memanggil endpoint move saat drag-drop.

**Temuan:** editor saat ini bersifat langsung/operasional. Belum ada draft immutable, persetujuan, atau tombol **Terapkan** yang membungkus beberapa perubahan sebagai satu proposal. `OrganizationWorkspaceController` sudah memakai `OrganizationGraphService`, `OrganizationScopeService`, dan `WorkspaceAccessService`, sehingga dapat menjadi dasar editor draft tanpa menulis akses baru di controller.

## 5. Komponen backfill, shadow, parity, health, remediation

### 5.1 `OrganizationBackfillService`

Fungsi utama:

- `run(true)` melakukan dry-run semua user;
- `runControlled()` mewajibkan pilihan user eksplisit untuk write;
- write menolak production, membutuhkan `confirm-isolated`, marker isolated/non-production, dan database identity yang cocok;
- preflight memblokir write jika ada konflik, cycle, orphan, inactive parent, invalid role, multiple active coordinator, atau cross-scope anomaly;
- actual write dibungkus transaksi dan memakai `OrganizationGraphService`;
- operasi idempoten: assignment yang sudah ekuivalen dihitung `already_migrated`.

Backfill membaca seluruh sumber legacy, tetapi write hanya membuat graph. Tidak ada penghapusan data legacy dan tidak ada pemalsuan riwayat untuk data lama.

### 5.2 `OrganizationGraphShadowService`

Service in-memory sederhana yang mencatat counter per dimensi:

- `dimension.equivalent`;
- `dimension.mismatch`;
- `dimension.failure`.

Ia tidak menjadi sumber data dan tidak menyimpan personal data. Lifetime counter mengikuti instance/request; untuk evidence produksi, hasil harus dikirim ke mekanisme observability atau command snapshot yang aman bila dibutuhkan lintas request. Saat ini ia berfungsi sebagai accumulator bagi service yang membandingkan legacy dan graph.

### 5.3 `OrganizationParityService`

Dimensi yang dibandingkan mencakup:

- `visible_users`;
- `team_members`;
- `branch_ids`;
- `project_ids`;
- `reporting_descendants`;
- `sales_team_membership`;
- `supervisor_coordinator_membership`.

Laporan juga membawa configured/effective mode, classification, severity, access direction, confidence, suspected source, recommended resolution, affected modules, dan evidence. Filter mendukung only differences, loss/expansion, critical, unknown, conflicts, viewer, branch, role, scope, serta module.

**Kekuatan:** parity tidak hanya membandingkan jumlah; ia mengidentifikasi arah perubahan akses. **Batas:** parity membuktikan perbedaan pada viewer/filter yang dipindai, bukan otomatis seluruh kombinasi permission, module, branch, project, dan historical record.

### 5.4 `OrganizationCutoverHealthService`

Health menggabungkan:

- missing user count;
- parity reports dan aggregate mismatch;
- backfill dry-run;
- graph mode;
- shadow evidence bila `controlledEvidence` diminta;
- integrity/cycle/conflict gate;
- keputusan `isReady()`.

Command `organization:cutover-health` hanya membaca dan dapat menghasilkan JSON machine-readable. `--controlled-evidence` menaikkan syarat bukti; ini cocok sebagai gate sebelum mode graph, bukan sebagai mekanisme perbaikan otomatis.

### 5.5 `OrganizationGraphRemediationService`

`applyApproved()` menerima approval terstruktur berisi user, parent, classification, confidence, expected legacy parent, expected graph parent, reason, dan relationship type. Service memvalidasi approval, memakai transaksi, memanggil graph service, dan membatasi remediation pada keputusan yang telah disetujui.

**Batas:** approval saat ini adalah input service, bukan workflow UI draft/approval lengkap. Belum ada model proposal yang mengikat approval ke snapshot data, actor approver, expiry, dan rollback package.

## 6. Perbandingan perilaku legacy dan graph

| Area | Legacy | Graph | Divergensi yang harus ditutup |
|---|---|---|---|
| Parent langsung | `users.supervisor_user_id` / relasi User | current `REPORTS_TO` | orphan, parent berbeda, assignment belum dibackfill, effective date. |
| Descendant | compatibility hierarchy/legacy path pada mode legacy | `OrganizationGraphService::descendantIds()` | cycle, assignment inactive, role/cabang invalid, graph missing. |
| Sales-team | `sales_coordinator_sales` | `SALES_TEAM_MEMBER_OF` | multiple active rows, coordinator berbeda, role/cabang tidak sah. |
| Buku Saku | `OrganizationScopeService` memilih visible IDs berdasarkan mode; beberapa jalur memakai compatibility service | graph descendant/team assignment jika mode effective graph | mismatch owner visibility dapat memengaruhi list, detail, edit, transfer, autocomplete, dan AI read tools. |
| Monitoring SPV/coordinator | `SalesTeamScopeService` legacy branch/team mapping | graph assignment dengan strict validation | coordinator mapping dan reporting hierarchy dapat tidak sama; evidence SOL menunjukkan access loss. |
| Team History | feature flag hierarchical monitoring; `TeamHistoryService` langsung memakai graph descendant dan scope modul | graph only untuk hierarchy | perilaku dapat berbeda dari viewer yang masih membaca legacy di modul lain; direct child selection memerlukan child graph. |
| Ekspor | controller/service memakai `OrganizationScopeService` untuk branch/project/user IDs; contoh `SalesFeeReportService` membaca pivot legacy langsung | graph melalui scope bila mode graph | ekspor dapat tidak paralel dengan halaman jika service report belum dipindahkan. |
| Admin user/lifecycle | direct legacy relation/filter/guard | graph service untuk assignment baru | mode graph tidak otomatis mengubah query legacy ini. |

### Divergent case yang terkonfirmasi dari evidence

Evidence Phase 2.7 mencatat:

- viewer 12: `sales_team_membership`, legacy-only `11, 20, 21, 22, 23`, klasifikasi `SALES_COORDINATOR_MAPPING`;
- viewer 13: `team_members` dan `reporting_descendants`, legacy-only `11, 12, 20, 21, 22, 23`, klasifikasi `MISSING_GRAPH_ASSIGNMENT`;
- viewer 13: `supervisor_coordinator_membership`, legacy-only `12`, klasifikasi `MISSING_GRAPH_ASSIGNMENT`.

Tidak ada access expansion pada evidence itu, tetapi access loss tetap security-relevant dan harus diselesaikan atau diberi keputusan pemilik produk sebelum cutover.

## 7. Command dan halaman operasional yang tersedia

| Command/route | Fungsi | Mutasi |
|---|---|---|
| `organization:backfill --dry-run` | Menghitung proposal dan konflik backfill | Tidak menulis |
| `organization:backfill --write --confirm-isolated --user=...` | Write terbatas pada lingkungan aman/terisolasi | Menulis graph; bukan command produksi |
| `organization:parity` | Membandingkan hasil legacy vs graph, dengan filter dan JSON | Tidak menulis |
| `organization:cutover-health` | Menggabungkan parity, backfill, integrity, dan mode gate | Tidak menulis |
| `/organization` | Workspace tree dan struktur organisasi | Halaman baca; write melalui aksi terotorisasi |
| `PATCH /organization/users/{user}/move` | Memindahkan parent | Menulis melalui graph transaction |
| `PATCH /organization/users/{user}/unit` | Memindahkan unit | Menulis melalui graph/workspace boundary |
| `DELETE /organization/users/{user}/structure` | Menghapus dari struktur | Menulis melalui endpoint terotorisasi |

Runbook juga mensyaratkan operator menjalankan command read-only dan menyimpan evidence. Agent tidak boleh mengaktifkan mode graph, melakukan production backfill, atau mematikan sinkronisasi produksi.

## 8. Rancangan parity read-only yang aman untuk produksi

Perintah read-only yang direkomendasikan:

```bash
php artisan organization:backfill --dry-run
php artisan organization:parity --only-differences --json
php artisan organization:parity --only-loss --json
php artisan organization:parity --only-critical --json
php artisan organization:cutover-health --controlled-evidence --json
```

### Batas data

Output produksi harus berupa counts dan klasifikasi, bukan personal data:

- jumlah viewer yang dipindai;
- jumlah perbandingan;
- jumlah equivalent/mismatch/failure;
- jumlah access loss/expansion;
- jumlah `SECURITY_CRITICAL`, `STRUCTURAL`, `UNKNOWN`;
- jumlah orphan, cycle, missing assignment, multiple active assignment, invalid role/cross-scope;
- jumlah per branch/module/dimension memakai ID internal atau label agregat yang telah disetujui, tanpa nama/NIK/nomor HP/alamat;
- hash/snapshot ID untuk korelasi evidence, bukan payload user.

`--json` sebaiknya disimpan ke lokasi evidence terproteksi dan aksesnya dibatasi. Jangan menyalin detail `details`/`proposals` yang memuat user identity ke log umum. Jika command yang ada mencetak detail personal, operator harus memakai wrapper/output filter read-only atau menyempurnakan command sebelum produksi; tidak boleh menganggap `--json` otomatis anonim.

### Gate

1. Dry-run tidak mempunyai unresolved conflict, cycle, orphan, inactive parent, invalid relationship, atau missing graph assignment.
2. Parity tidak mempunyai access loss maupun expansion yang belum disetujui.
3. Tidak ada security-critical mismatch.
4. Evidence controlled tersedia untuk seluruh viewer/cabang yang akan diaktifkan.
5. Snapshot masih segar sesuai Pengaturan/runbook.
6. Production read source tetap `legacy` selama observasi.

## 9. Rancangan editor organisasi draft + “Terapkan”

### Model yang diusulkan

1. Pengguna berwenang membuka `/organization` dan mengubah tree lokal menjadi draft; tidak ada write ke graph saat drag-drop.
2. Draft menyimpan operasi minimal: `user_id`, `old_parent_id`, `new_parent_id`, `relationship_type`, `branch_id`, `effective_date`, `reason`, dan expected `assignment_id`/`lock_version`.
3. UI menampilkan diff ringkas tanpa membuka data pribadi tambahan; validasi client hanya UX, server menjadi otoritatif.
4. Tombol **Terapkan** mengirim satu proposal dengan seluruh operasi dan idempotency key.
5. Server memeriksa permission, workspace, policy, target/parent scope, version, cycle, role, branch, dan assignment yang berubah sejak draft dibuat.
6. Server menjalankan satu `DB::transaction()`; setiap operasi menggunakan `OrganizationGraphService::move()` atau `assign()` sesuai jenis relasi.
7. Semua operasi membawa actor, source `organization_workspace_draft`, reason, effective date, dan audit event. Jika satu operasi gagal, seluruh transaction rollback.
8. Response mengembalikan applied/failed status dan snapshot terbaru; conflict meminta user memuat ulang, bukan memaksa overwrite.
9. Untuk perubahan berisiko/berlintas unit, proposal masuk approval state. Approver harus berbeda dari pembuat jika kebijakan produk mengharuskannya.
10. Rollback bukan delete: buat draft kebalikan berbasis assignment history/version, tetap melalui graph service dan audit.

### Batas implementasi

Jangan membuat service scope kedua atau menulis query scope baru di controller. Reuse `WorkspaceAccessService`, `OrganizationScopeService`, policy/middleware yang ada, `OrganizationGraphService`, `AccountAuditService`, dan mekanisme konflik `lock_version`. Tambahkan model proposal hanya bila approval/draft memang disetujui sebagai kebutuhan produk; untuk satu perpindahan sederhana, editor langsung yang ada lebih murah dan sudah transaction-safe.

## 10. Staged cutover yang disarankan

### Tahap 0 — Freeze keputusan

- Tetapkan pemilik data dan keputusan untuk setiap mismatch.
- Bekukan perubahan desain role/scope selama baseline.
- Pastikan backup dan restore drill tersedia.

### Tahap 1 — Baseline read-only

- Jalankan backfill dry-run dan parity counts.
- Simpan evidence anonim dengan timestamp, commit, config mode, dan checksum.
- Perbaiki orphan, cycle, multiple active coordinator, invalid role, dan cross-branch.

### Tahap 2 — Remediation terkontrol

- Gunakan `OrganizationGraphRemediationService` hanya dari approval yang dapat ditelusuri.
- Perbaiki sumber legacy melalui service yang melakukan dual-write; jangan melakukan SQL manual tanpa audit.
- Ulangi parity sampai tidak ada loss/expansion tidak terjelaskan.

### Tahap 3 — Shadow

- Set `ORGANIZATION_GRAPH_MODE=shadow` hanya pada user/cabang allowlist.
- Pantau mismatch/failure minimal sesuai keputusan produk; runbook mensyaratkan observasi legacy sebelum canonical graph.
- Jangan mematikan proyeksi legacy.

### Tahap 4 — Canary graph

- Aktifkan `graph` untuk satu cabang/user allowlist yang parity-nya bersih.
- Jalankan smoke test Buku Saku, monitoring, Team History, ekspor, autocomplete, deep link, dan AI read tools.
- Bandingkan counts dan access direction selama jeda observasi.

### Tahap 5 — Perluasan bertahap

- Perluas satu cabang per perubahan konfigurasi.
- Setiap perubahan: backup, clear/cache, health check, smoke test, observasi minimal 24 jam, keputusan lanjut/rollback.
- Rollback mode ke `legacy`; jangan rollback migrasi graph.

### Tahap 6 — Retirement legacy read

- Hanya setelah seluruh modul dan laporan tidak lagi membaca legacy secara langsung, atau pembacaan itu disahkan sebagai compatibility projection.
- Pertahankan kolom/tabel projection untuk kompatibilitas sampai seluruh consumer internal dan import/export selesai dimigrasikan.
- Dokumentasikan tanggal, owner, dan syarat deprecation sebelum penghapusan apa pun.

## 11. Risiko dan mitigasi

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Graph missing assignment | Access loss dan monitoring kosong | Backfill dry-run, remediation approval, parity gate. |
| Legacy dan graph parent berbeda | User terlihat pada team berbeda | Version check, conflict stop, owner decision. |
| Multiple coordinator aktif | Scope ambigu atau kebocoran/kehilangan akses | Strict integrity gate; pilih satu mapping dengan audit. |
| Direct legacy reader tertinggal | Halaman dan ekspor tidak konsisten | Inventory semua reader; fasad scope; regression tests per modul. |
| Cycle di legacy | Descendant salah atau infinite traversal | Cycle detection sebelum write; blokir cutover. |
| Cross-branch assignment | Scope lintas cabang | Validasi branch di graph; parity security-critical. |
| Draft stale | Overwrite perubahan operator lain | `assignment_id` + `lock_version`, conflict response, reload. |
| Rollback tidak lengkap | Struktur kembali sebagian | Satu transaction per apply; rollback sebagai inverse audited draft. |
| Shadow counter hanya in-memory | Evidence hilang antar-request | Snapshot command/telemetry agregat yang anonim dan terproteksi. |
| Output parity memuat identitas | Kebocoran data pribadi di log/evidence | Counts-only production output; detail hanya akses terbatas. |
| Seeder menulis legacy saja | Environment baru tidak representatif | Seeder dual-write atau seed graph eksplisit; cek parity setelah seed. |
| Perubahan branch tidak merapikan hierarchy | Relasi stale lintas cabang | Review transfer sebagai workflow organisasi terpisah. |

## 12. Keputusan pemilik produk yang diperlukan

1. Apakah `organization_assignments` menjadi sumber kanonis untuk semua modul pada fase cutover yang sama, termasuk `SalesFeeReportService`?
2. Apakah assignment Sales dapat memiliki lebih dari satu Coordinator aktif secara bisnis? Jika tidak, apakah semua konflik harus dipaksa memilih satu mapping?
3. Apakah Supervisor dan Coordinator boleh lintas cabang utama, atau harus selalu sama seperti validasi saat ini?
4. Berapa lama masa shadow dan observasi legacy sebelum canary graph?
5. Apakah Team History boleh graph-only ketika modul lain masih legacy, atau harus menunggu parity global?
6. Apakah `/organization` memerlukan approval dua orang untuk perubahan tertentu, dan perubahan apa yang termasuk kategori itu?
7. Siapa owner keputusan untuk mismatch `UNKNOWN`, `SECURITY_CRITICAL`, dan historical assignment?
8. Berapa retention evidence parity, siapa yang boleh membaca detail, dan format counts-only yang disetujui?
9. Apakah data legacy tetap dipelihara sebagai projection wajib, atau ada tanggal deprecation setelah semua reader dipindahkan?
10. Apakah ekspor dan AI read tools wajib ikut canary gate per cabang sebelum mode graph diperluas?

## 13. File dan simbol bukti utama

- `app/Models/User.php`: relasi supervisor dan coordinator legacy.
- `app/Models/OrganizationAssignment.php`: model assignment graph dan relationship constants.
- `app/Services/OrganizationGraphService.php`: `assign`, `move`, `assignSalesTeamMember`, traversal, validation, audit.
- `app/Services/OrganizationGraphModeService.php`: mode legacy/shadow/graph dan allowlist.
- `app/Services/OrganizationScopeService.php`: visible user/branch/project scope dan mode branching.
- `app/Services/ReportingHierarchyService.php`: compatibility facade untuk supervisor/reporting.
- `app/Services/SalesTeamScopeService.php`: compatibility facade untuk Sales-team.
- `app/Services/BranchAssignmentService.php`: branch membership; bukan writer hierarchy.
- `app/Services/SalesCoordinatorAssignmentService.php`: dual-write Sales-team legacy + graph.
- `app/Services/OrganizationBackfillService.php`: dry-run, guarded write, idempotency, conflict detection.
- `app/Services/OrganizationGraphShadowService.php`: mismatch counters.
- `app/Services/OrganizationParityService.php`: legacy-vs-graph dimensions dan classification.
- `app/Services/OrganizationCutoverHealthService.php`: readiness gate.
- `app/Services/OrganizationGraphRemediationService.php`: approved remediation.
- `app/Services/TeamHistoryService.php`: graph descendant + module scope.
- `app/Services/UserImportExecutionService.php`: import coordinator/supervisor wiring.
- `app/Http/Controllers/Crm/OrganizationWorkspaceController.php`: organization page and write endpoints.
- `resources/js/organization-workspace.js`: drag-drop payload and move interaction.
- `routes/web.php`: organization routes and permissions.
- `docs/product/PRD_V3_CUTOVER_RUNBOOK.md`: operator cutover gates and rollback.
- `docs/ORGANIZATION_GRAPH_CUTOVER_PREPARATION_PHASE_2_7.md`: current loss evidence.
- `docs/ORGANIZATION_PARITY_REMEDIATION_PHASE_2_5.md`: remediation status and NOT READY boundary.

## 14. PR

Akan diisi setelah branch didorong dan draft PR dibuat.
