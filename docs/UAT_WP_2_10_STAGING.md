# UAT WP 2.10 — Onboarding Sales dan Lead Stage v3

Tanggal: 2026-12-01
Host: `https://staging.oasis.marison.id`
Commit staging: `2f984666154a4e1d1a78518968bbc782201aa161`
Scope: staging saja. Production tidak disentuh.

## Bukti browser

| Area | Desktop 1440x900 | Mobile 390x844 | Console | Hasil |
|---|---|---|---|---|
| Buku Saku Sales — Lead/monitoring | Terbuka, label kanonis tampil | Tidak overflow terukur | Kosong | Lulus |
| Buku Saku Sales — Rencana Harian Sales | `MONITORING RENCANA HARIAN` tampil | Tidak overflow terukur | Kosong | Lulus |
| Buku Saku Sales — ekspor Lead | Link `EXPORT XLSX`, unduh berhasil | — | — | Lulus |
| Buku Saku Sales — ekspor Agenda | Link `EXPORT XLSX`, unduh berhasil | — | — | Lulus |
| Laporan Fee Sales | `LAPORAN FEE SALES`, filter, `EXPORT EXCEL` tampil; unduh berhasil | Belum diuji | — | Lulus parsial |
| Lead `14835` | Transisi UI `Lead Baru` → `Dihubungi`; Koreksi Data tampil | Belum diuji pada detail setelah mutasi | Kosong pada request penting | Lulus parsial |
| Agenda `16684` | Detail/status/evidence tampil | Belum diuji penuh | Kosong pada request penting | Read-only lulus |

## File ekspor yang diverifikasi

File berada di Downloads lokal, tidak di-commit:

- `buku-saku-sales_semua-cabang_semua-sales_2026-11-30_2026-12-06 (5).xlsx`
  - Sheet: `REKAP MINGGUAN`, `LEAD HARIAN`, `RENCANA HARIAN SALES`
  - Header memuat tahap kanonis dan field legacy Sheet (`Survey Lokasi`, `Berkas Awal Lengkap`, `Akad`) untuk kompatibilitas.
- `laporan-fee-sales-2026-12-01-sampai-2026-12-01.xlsx`
  - Sheet: `LAPORAN FEE SALES`
  - Header: `Sales`, `Koordinator`, `Proyek`, `Total Agenda`, `Agenda Selesai`, `Total Lead`
  - Total staging pada filter default: `0`, sesuai halaman yang menampilkan `Tidak ada Sales pada scope cabang ini.`

## Data staging terlindungi

Tidak dihapus atau diubah:

- User `117`, `UAT Sales Staging`
- User `UAT Sales Staging 2`
- Lead `14835`, `UAT-Konsumen Agenda 01`
- Agenda `16684`, `UAT-Agenda Sales 01`
- Proposal UAT yang sudah ada

Mutasi terkontrol yang dilakukan: Lead `14835` dipindah dari `Lead Baru` ke `Dihubungi` melalui UI/request tahap. Tidak ada mutasi lain pada data terlindungi.

## Flag dan data DB

- `lead_stages_v3` aktif scoped branch ID `4` (`KC MAGELANG`), value: `{"mode":"branches","branch_ids":[4]}`.
- Verifikasi server-side langsung belum selesai. `php artisan tinker` dan Laravel Boost membaca SQLite lokal, bukan DB staging; tidak boleh dianggap sebagai bukti DB staging.
- Karena itu, stage history, audit history, timestamp tahap, legacy status, notifikasi, dan payload Sheet belum dapat diverifikasi server-side.

## Blocker

1. Akun browser UAT tidak berwenang membuka `/buku-saku-sales/onboarding`; submit/approval penuh belum diuji melalui akun submitter/approver yang tepat.
2. Aksi cycle yang bergantung Sheet menampilkan `Kontrak spreadsheet cabang belum diverifikasi`; hanya stage mutation diuji.
3. Server-side staging DB belum tersedia untuk query read-only.
4. Tab Browse terpisah menampilkan `OASIS sedang offline`; tab Orca authenticated dipakai sebagai sumber bukti browser.

## Deploy dan keamanan

- Tidak ada deploy production.
- Basic Auth staging dan `.htaccess` dipertahankan; checksum `.htaccess`: `1ad6003830ac488ab8d7a5ec6f2377dd1b921963fa96c7c265a2fa986c6984f0`.
- Asset staging manual/pre-existing tidak di-reset atau dihapus: `public/.htaccess` modified, `public/build/assets/app-CWb-zvW6.js` deleted, `public/build/manifest.json` modified, `public/build/assets/app-DSEyabds.js` untracked.

## Kesimpulan

UAT browser untuk Lead Stage v3, monitoring, ekspor Lead/Agenda/Fee, dan respons mobile dasar memiliki bukti lulus pada staging. UAT onboarding penuh, integrasi Sheet cycle, dan verifikasi DB server-side tetap tertunda karena blocker akses/scope di atas. Jangan menyatakan paket onboarding penuh lulus sebelum blocker ditutup.
