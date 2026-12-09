# Penggaris

Penggaris hari menampilkan agenda sehari sebagai blok di garis waktu 08.00–17.00; elemen paling khas OASIS.

- Lebar blok = menit agenda / 540 menit (08.00–17.00). Celah 0.6% antar-blok.
- Warna: `--stabilo` direncanakan, `--tinta` selesai, arsir `--garis` istirahat, jalur putus-putus `--garis` = kosong.
- Garis "sekarang" tinta 2px dengan titik di atas; hanya untuk hari ini.
- Mengetuk slot kosong membuka form tambah rencana dengan jam terisi otomatis; blok baru tumbuh dari kiri (200 ms) — instan bila reduced motion.
- Wajib `role="img"` dan `aria-label` yang membacakan isi hari dalam kalimat.
- HP: satu penggaris di atas daftar agenda. Laptop (koordinator/SPV): satu baris penggaris per sales.
