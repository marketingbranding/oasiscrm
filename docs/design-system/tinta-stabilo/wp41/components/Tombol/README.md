# Tombol

Tombol menjalankan satu aksi dan menyebut hasilnya dalam kalimat biasa ("Simpan rencana", bukan "SUBMIT").

- **Aksen (stabilo)**: aksi utama layar, paling banyak satu per layar (mis. "Kirim ke koordinator").
- **Utama (tinta)**: aksi penting lain atau aksi utama bila stabilo sudah dipakai untuk hal lain.
- **Sekunder**: alternatif ("Salin kemarin", "Batal" di dialog). Batas `--garis-kontrol`.
- **Teks**: navigasi ringan ("Lihat semua").
- **Bahaya**: membatalkan/menghapus; selalu dengan konfirmasi.

Tinggi minimal `--tinggi-sentuh`. Di dialog, tombol konfirmasi dan batal harus berbeda jelas (utama vs sekunder). Kelas: `ts-tombol ts-tombol--aksen|utama|sekunder|teks|bahaya`.
