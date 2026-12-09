# OASIS — Tinta & Stabilo

Rencana kerja ditulis seperti di kertas: pulpen biru untuk yang sudah pasti, stabilo kuning untuk yang direncanakan dan yang perlu dilakukan sekarang. Sistem ini menggantikan gaya brutalis hitam-kuning OASIS yang lama, diputuskan owner 3 Desember 2026.

Pengguna utama: sales di lapangan (HP, satu tangan, sering di bawah matahari), koordinator dan SPV (laptop dan HP), admin cabang dan BM (laptop).

## Prinsip

1. **Satu stabilo per layar.** `--stabilo` menandai satu hal: yang direncanakan, aksi utama, atau yang baru. Kalau dua hal sama-sama distabilo, satu harus mundur ke `--stabilo-muda` atau tinta.
2. **Kalimat sebelum kartu angka.** Halaman ringkasan dibuka dengan satu kalimat berisi angka terpenting ("Kamu sudah 312 dari 480 menit, 2 agenda belum ada foto"), bukan deretan kartu statistik.
3. **Kertas di atas meja.** Konten di `--kertas` bersudut lembut di atas `--latar`. Batas dibentuk oleh warna, bukan garis tebal atau bayangan berat.
4. **Gerak hanya sebagai jawaban.** Animasi muncul karena pengguna melakukan sesuatu (menyelesaikan, mengirim, mengisi slot), tidak pernah sebagai hiasan. Hormati `prefers-reduced-motion`.
5. **Jari, bukan kursor.** Semua yang bisa diketuk minimal `--tinggi-sentuh` (44px).

## Isi tulisan

- Bahasa Indonesia sehari-hari, kalimat biasa (huruf besar hanya di awal). **Tidak ada label huruf kapital semua**, tidak ada pemisah titik tengah ( · ) di judul.
- Sapa dengan "kamu" untuk sales dan koordinator; nada menyarankan, bukan menilai ("Masih ada 2 slot kosong" bukan "Agenda belum lengkap!").
- Jam ditulis format Indonesia: `08.00`, rentang `08.00–09.30`. Tanggal: `Rabu, 9 Des`.
- Tombol menyebut hasilnya: "Simpan rencana", "Kirim ke koordinator", "Batalkan agenda" — dan pesan sesudahnya memakai kata yang sama ("Rencana tersimpan").
- Pesan error menjelaskan apa yang terjadi dan cara memperbaikinya, tanpa minta maaf.

## Warna

| Token | Pakai untuk |
| --- | --- |
| `--tinta` `#1C2B6B` | Teks utama, tombol utama, blok selesai di penggaris, cincin fokus |
| `--stabilo` `#FFD23F` | Satu aksen per layar; teks di atasnya selalu `--tinta` |
| `--stabilo-muda` | Baris/menu terpilih |
| `--kertas` / `--latar` | Permukaan kerja / latar aplikasi |
| `--teks-sekunder` | Keterangan dan metadata |
| `--garis-kontrol` | Batas isian, chip, tombol sekunder (lolos 3:1) |
| `--garis`, `--garis-halus` | Dekorasi dan pemisah baris saja |
| `--selesai`, `--peringatan`, `--bahaya` (+ `-muda`) | Status, selalu bersama ikon atau kata |

Hanya satu tema (terang). Mode gelap belum direncanakan.

## Huruf

- **Bricolage Grotesque** (`--font-judul`, 700–800) untuk judul dan angka penting.
- **Figtree** (`--font-isi`, 400–700) untuk semua isi. Figtree sudah dipakai OASIS sekarang.
- Keduanya dari Google Fonts; di aplikasi disarankan di-host sendiri (`public/fonts`) supaya tidak bergantung jaringan luar.
- **Tanpa huruf mono.** Angka di tabel dan penggaris memakai `font-variant-numeric: tabular-nums`.

## Bentuk dan ruang

- Kartu `--sudut-kartu` (16px), kertas halaman dan dialog `--sudut-besar` (22px), isian dan tombol `--sudut-kecil` (10px), chip dan lencana `--sudut-pil`.
- Jarak dari skala `--jarak-*` (4/8/12/16/24/32). Padding kartu HP 16px, laptop 24px.
- Tepi bergerigi struk hanya di momen "sobek dan kirim" (agenda dikirim ke koordinator).

## Elemen khas: penggaris hari

Garis waktu 08.00–17.00 selebar layar. Setiap agenda adalah blok selebar menitnya:

- **stabilo** = direncanakan, **tinta** = selesai, **putus-putus `--garis`** = kosong, **arsir** = istirahat.
- Garis vertikal tinta tipis menandai "sekarang".
- Dipakai di Buku Saku (HP) dan per baris sales di layar koordinator/SPV (laptop).

Lihat komponen **Penggaris**.

## Gerak

Durasi 150–250 ms, `ease-out`. Momen yang boleh bergerak: centang tergambar saat selesai, blok tumbuh saat slot diisi, struk tersobek saat dikirim, sapuan stabilo saat sesuatu baru disimpan. Tanpa animasi masuk per bagian dan tanpa hover yang bergerak di setiap kartu. Dengan `prefers-reduced-motion: reduce` semua menjadi perubahan instan.

## Komponen

Kelas CSS ada di `components/bundle.css` dengan awalan `ts-`. Di OASIS, komponen Blade `x-crm.*` yang sudah ada diberi gaya ini di balik kelas tema `.tema-tinta` pada `<body>`, aktif per cabang lewat feature flag (pilot).

| Komponen | Isi |
| --- | --- |
| Tombol | Utama (tinta), aksen (stabilo, satu per layar), sekunder (garis), teks, bahaya |
| Chip | Pilihan kegiatan/durasi/tempat; terpilih = stabilo |
| Kertas | Kartu dan panel |
| Isian | Input dengan label, keterangan, error |
| Status | Lencana direncanakan/selesai/peringatan/error |
| Penggaris | Penggaris hari 08.00–17.00 |

## Peluncuran (diputuskan 9 Des 2026)

Pilot per cabang: tema baru di balik feature flag per cabang (cabang pilot dulu, mulai dari Buku Saku). Cabang lain tetap tampilan lama sampai tema siap. CSS lama (6.810 baris, 703 `!important`) dirapikan bertahap, bukan ditulis ulang sekaligus.
