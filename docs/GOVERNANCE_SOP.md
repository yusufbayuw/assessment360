# Governance hasil dan retensi (REV-02)

Kebijakan ini melengkapi, bukan menggantikan, siklus periode, persetujuan
publikasi, kebijakan privasi dan portal pegawai. Semua keputusan administratif
wajib ditulis tanpa identitas penilai, isi jawaban atau data pribadi yang tidak
diperlukan. Tidak ada proses penghapusan historis baru.

## Koreksi hasil seluruh periode (D-01 A)

1. SDM/pengolah hasil berizin memeriksa indikasi kesalahan dan memilih **Tahan
   hasil untuk peninjauan** pada Pengolahan Hasil. Periode final, terpublikasi
   atau terarsip tetap pada tahap semula tetapi validitasnya ditahan. Laporan
   resmi dan akses skor dihentikan; ekspor terkait kedaluwarsa. Catat distribusi
   file yang telah terunduh dan beri pemberitahuan kepada penerimanya secara
   internal: sistem tidak dapat menarik file yang sudah disalin.
2. Pemeriksa berizin publikasi yang berbeda dari pengaju menelaah alasan.
   Jika hasil asal sah, pilih **Pulihkan status hasil**. Ekspor yang telah
   kedaluwarsa harus dibuat ulang. Tidak ada pengubahan snapshot maupun
   konfirmasi lama.
3. Jika tidak sah, gunakan **Duplikasi Periode** dari periode asal, tinjau
   kebijakan dan jadwal, lalu pemeriksa memilih **Tetapkan draf pengganti**.
   Peserta dan unit beku harus sama dengan asal; instrumen, respon dan hasil
   pengganti mengikuti alur normal. Draf yang belum dijadwalkan bisa dilepas
   oleh pemeriksa dengan alasan. Jangan menghapus atau menimpa data asal.
4. Publikasikan hasil pengganti sesuai kebijakan publikasi periode dan
   pemeriksa koreksi yang berbeda dari pengaju. Asal menjadi **Digantikan**.
   Pegawai hanya mendapat tautan hasil pengganti miliknya sendiri apabila
   portal pengganti aktif dan hasilnya dirilis. Konfirmasi asal bukan
   konfirmasi pengganti. Jika pengganti bermasalah setelah mulai dikumpulkan,
   tahan pemanfaatan hasil dan eskalasi; jangan memutus tautan secara manual.

## Tinjauan retensi (D-02 A)

Administrator Sistem menetapkan hari per kelas data pada Pengaturan Aplikasi
> Tinjauan Retensi Data. Kosong berarti belum ada jadwal tinjauan. Respons
menggunakan tanggal pengolahan; snapshot menggunakan tanggal publikasi atau
pengolahan; teks konfirmasi menggunakan tanggal konfirmasi atau penyelesaian
klarifikasi; log audit menggunakan tanggal pencatatan. Data tanpa tanggal
yang dapat dipastikan harus diperiksa, bukan dianggap kedaluwarsa.

Lihat ringkasan tersimpan dan filter Perlu tinjauan retensi pada Periode
Penilaian. Periode aktif, koreksi terbuka, klarifikasi terbuka, serta periode
dengan penahanan retensi tidak menjadi kandidat tinjauan periodik. Gunakan
aksi penahanan dan pelepasan yang terpisah dengan alasan; tidak mengubah
publikasi. Indikator usia log audit bersifat inventaris administratif global,
bukan daftar data yang boleh dihapus. Kebijakan baru hanya mengubah indikator;
tidak membuat tugas penghapusan, anonymization job atau batas retensi backup.
Retensi draf dan ekspor existing tetap berlaku. Keputusan final penyimpanan,
pemusnahan, legal hold dan backup mengikuti SOP organisasi yang disetujui
secara terpisah; aplikasi ini tidak mengotomatisasi pemusnahan.

## Konfirmasi pegawai (D-03 A)

SDM mengawasi Konfirmasi Hasil Pegawai. Saring konfirmasi wajib yang melewati
tenggat, klarifikasi belum selesai, dan penyelesaian administratif. Lakukan
tindak lanjut manusia terlebih dahulu. Jika mode wajib, belum ada penerimaan,
hasil masih berlaku, dan tenggat telah lewat atau pegawai nonaktif/akses
dicabut, SDM dapat memilih **Selesaikan Administratif**, dengan alasan.
Tanpa tenggat dan pegawai aktif dengan akses tidak dicabut, jangan menyatakan
terlambat; tindak lanjuti secara manual.

Penyelesaian administratif bukan persetujuan, bukan penerimaan hasil dan tidak
membuat tanggal konfirmasi palsu. Catatan terpisah tetap di histori; penerimaan
asli yang masih diizinkan dapat dicatat kemudian oleh pegawai sendiri.
Klarifikasi yang sudah diminta harus diselesaikan melalui alur klarifikasi,
bukan ditutup administratif. Status periode tetap mengikuti alur existing.
Riwayat alasan hanya untuk pengelola berwenang; anonimitas tetap berlaku.

## Pengendalian perubahan

Sebelum menerapkan migrasi di lingkungan yang disetujui, verifikasi backup dan
prosedur pemulihan. Uji migrasi naik/turun pada database kosong terisolasi.
Rollback yang menghilangkan histori governance sengaja ditolak; gunakan backup
yang terverifikasi, bukan menghapus riwayat. Perubahan ini tidak melakukan
deployment atau perubahan konfigurasi production.
