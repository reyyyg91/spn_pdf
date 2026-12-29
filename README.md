# SPN PDF

Aplikasi web penggabung PDF berbasis **PHP native** (UI, upload, antrean dan unduh) dan **Python/PyMuPDF** (mesin penggabungan). File diproses sesuai urutan yang disusun pengguna, bukan menurut nama alfabetis.

## Fitur

- Upload PDF dalam **request terpisah per file**, tidak terbentur `max_file_uploads` PHP untuk unggahan satu formulir.
- Urutan dokumen bisa dipindahkan ke atas, ke bawah, atau digeser sebelum dijalankan.
- Antrean job, pembaruan status otomatis, pembatalan unggah/antrean, unduh hasil setelah selesai.
- Status worker Python ditampilkan di halaman. Mode kompresi Ghostscript dinonaktifkan jika Ghostscript tidak terdeteksi.
- Mode kualitas asli menggunakan PyMuPDF yang mempertahankan halaman PDF tanpa merasterisasinya.
- Mode seimbang (150 dpi) dan kecil (100 dpi) memanfaatkan Ghostscript jika terpasang. Gambar dapat kehilangan detail; teks/vector umumnya tetap tajam.
- Validasi jumlah halaman output. Jika hasil kompresi Ghostscript lebih besar, otomatis memilih hasil awal PyMuPDF yang lebih kecil.
- Batas awal: 5.000 file, 250 MB per file, 8 GB total per pekerjaan. Ubah di `config.php`; halaman membaca batas yang sama secara otomatis.

## Prasyarat

- PHP **8.1+**. Untuk server produksi gunakan PHP-FPM/Apache/Nginx, bukan built-in development server.
- Python **3.10+**.
- Optional: **Ghostscript** dipasang dan tersedia sebagai `gs` (Linux/macOS) atau `gswin64c` (Windows) untuk dua mode kompresi gambar.
- Disk dan RAM memadai. Untuk ribuan PDF besar, RAM dapat meningkat signifikan karena metadata/objek PDF harus diproses.

## Instalasi Windows (PowerShell)

```powershell
cd SPN_PDF
python -m venv .venv
.\.venv\Scripts\Activate.ps1
python -m pip install -r requirements.txt
```

Terminal **1** (server PHP):

```powershell
php -S 127.0.0.1:8000 -t public
```

Terminal **2** (worker Python):

```powershell
.\.venv\Scripts\Activate.ps1
python worker.py
```

Buka **http://127.0.0.1:8000**. Jika `php` belum dikenali, instal PHP atau gunakan PHP dari XAMPP (`C:\xampp\php\php.exe -S 127.0.0.1:8000 -t public`). Jika menggunakan XAMPP Apache, arahkan DocumentRoot ke folder `public` dan pastikan `config.php`/`storage` **tidak** berada di direktori web publik.

## Instalasi Linux/macOS

```bash
cd SPN_PDF
python3 -m venv .venv
source .venv/bin/activate
pip install -r requirements.txt
# terminal 1
php -S 127.0.0.1:8000 -t public
# terminal 2
python worker.py
```

Untuk mode kompresi, pasang Ghostscript dari repositori OS atau situs resmi. Cek dengan `gs --version` atau `gswin64c -version`.

## Konfigurasi PHP

Sesuaikan `php.ini`, misalnya:

```ini
file_uploads=On
upload_max_filesize=256M
post_max_size=260M
max_execution_time=300
```

Restart server PHP setelah mengubah `php.ini`. Set `upload_tmp_dir` bila disk sementara tidak cukup; ruang `storage/jobs` juga harus cukup. Satu file diunggah per request. `max_file_uploads` tidak harus 5000.

## Cara menggunakan

1. Pilih atau drop banyak PDF.
2. Atur urutan dengan panah atau geser baris (urutan pertama di bagian atas).
3. Pilih mode kompresi. Mode Seimbang dan Ukuran kecil hanya aktif jika Ghostscript terpasang.
4. Klik **Gabungkan PDF**; website mengunggah tiap berkas lalu memasukkan pekerjaan ke antrean.
5. Biarkan worker Python berjalan. Ketika selesai, klik **Unduh hasil PDF**.

## Hosting

Aplikasi ini memakai **PHP + worker Python + penyimpanan berkas lokal**; **bukan** untuk Vercel dalam bentuk saat ini.

- **[docs/HOSTING.md](docs/HOSTING.md)** — panduan deploy (lokal/VPS, Docker di Render/Railway/Fly)
- **[docs/RAILWAY.md](docs/RAILWAY.md)** — deploy Docker di Railway (volume `/app/storage`, batas plan)
- **[docs/ORACLE.md](docs/ORACLE.md)** — deploy VM Ubuntu di Oracle Cloud Always Free
- **[docs/VERCEL.md](docs/VERCEL.md)** — mengapa Vercel tidak cocok tanpa rewrite arsitektur

Cepat uji dengan Docker (butuh Docker Desktop):

```bash
docker build -t spn-pdf .
docker run --rm -p 8000:8000 -v spn-data:/app/storage spn-pdf
```

## Catatan penting

- **Tidak ada jaminan hasil kecil**. Jika masukan sudah dikompresi, PDF gabungan bisa mendekati jumlah ukuran sumber. Kompresi yang lebih agresif mungkin menurunkan resolusi gambar dan merusak sebagian fitur PDF interaktif, tanda tangan digital, bookmark, atau formulir; tanda tangan digital asli tidak bisa tetap valid setelah penggabungan.
- PDF berkunci sandi ditolak; tangani secara sah dan terpisah sebelum unggah.
- `storage/jobs` menyimpan berkas yang diunggah dan output. Hapus job lama secara terjadwal setelah sesuai kebijakan retensi Anda. Jangan menghapus job yang sedang diproses.
- Aplikasi ini **prototipe untuk lokal / lingkungan tepercaya**. Untuk penggunaan internet publik, wajib menambahkan autentikasi, rate limit, kuota pengguna, batas resource per worker (RAM/CPU/waktu), pemindaian file, proteksi reverse proxy, HTTPS, penyimpanan privat dan pembersihan berkala.
- Worker menulis `storage/worker.heartbeat` agar halaman dapat menampilkan status siap/tidak. Jalankan **satu instance** worker. Claim `claim.lock` mencegah job yang sama diambil dua kali, tetapi rancangan ini tetap ditujukan untuk satu worker.
- Jika worker berhenti di tengah proses, job yang tertinggal berstatus `processing` akan ditandai gagal saat worker dijalankan lagi.
- Jika pengguna menutup browser ketika unggah berlangsung, unggahan terhenti; jika antrean sudah dibuat, Python tetap dapat menyelesaikan pekerjaan.
- File dalam `storage` bukan bagian DocumentRoot. Jangan menjalankan `php -S` dari folder proyek tanpa `-t public`.
