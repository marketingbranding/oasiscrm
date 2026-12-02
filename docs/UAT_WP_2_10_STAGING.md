# UAT WP 2.10 — Onboarding Sales dan Lead Stage v3

Tanggal: 2026-12-02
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
- Query read-only melalui SSH staging dan `/opt/alt/php83/usr/bin/php artisan tinker` berhasil.
- Lead `14835`: `lead_stage=dihubungi`, `current_status=discussion`, `lead_stage_changed_at=2026-12-01T13:44:19.000000Z`.
- Riwayat tahap terakhir lead `14835`: `lead_baru` → `dihubungi`, `changed_at=2026-12-01T13:44:19.000000Z`, `actor_id=15`, `source=web`.
- User `UAT Sales Staging 2` (ID `118`): `must_change_password=true`, `password_changed_at=null`, `temporary_password_expires_at=2026-12-02T09:30:44.000000Z`. Password/hash tidak dibaca atau dicatat.
- Cache staging berhasil: `php artisan optimize` dan `php artisan view:cache` selesai tanpa error.

## Blocker dan expected behavior

1. Onboarding Sales dijalankan owner bersama Claude di Chrome; agent tidak mengulang alur onboarding. `/admin-users` adalah alur onboarding valid; `/buku-saku-sales/onboarding` bukan alur valid.
2. Aksi cycle yang bergantung Sheet menampilkan `Kontrak spreadsheet cabang belum diverifikasi`. Ini expected di staging karena sync dimatikan dan gerbang cutover belum lulus; bukan blocker UAT Lead Stage v3.
3. Tab Browse terpisah menampilkan `OASIS sedang offline`; tab Orca authenticated dipakai sebagai sumber bukti browser.

## Deploy dan keamanan

- Tidak ada deploy production.
- Basic Auth staging aktif: `GET /login` tanpa kredensial mengembalikan `401 Unauthorized` dan `WWW-Authenticate: Basic realm="OASIS Staging"`.
- `.htaccess` dipertahankan; checksum: `1ad6003830ac488ab8d7a5ec6f2377dd1b921963fa96c7c265a2fa986c6984f0`.
- `public/build` staging disamakan dengan commit melalui `git checkout -- public/build` dan `git clean -f public/build`; status Git staging kini hanya menyisakan perubahan manual `public/.htaccess`.
- Tidak menjalankan `npm build` di server.

## Kesimpulan

UAT browser untuk Lead Stage v3, monitoring, ekspor Lead/Agenda/Fee, dan respons mobile dasar memiliki bukti lulus pada staging. DB staging mengonfirmasi tahap lead dan riwayat transisi. Cache Laravel dan aset deployment sudah diverifikasi. Onboarding Sales owner sudah jalankan melalui alur `/admin-users`; integrasi Sheet cycle tetap expected `Kontrak spreadsheet cabang belum diverifikasi` selama sync/cutover belum aktif. Tidak ada perubahan production.
