# Mengapa SPN PDF tidak cocok di Vercel (versi saat ini)

Aplikasi ini **bukan** situs statis atau API Node/Python sederhana. Arsitektur utamanya:

| Komponen | Peran |
|----------|--------|
| **PHP 8** (`public/index.php`) | UI, sesi, unggah berkas, antrean job |
| **Python worker** (`worker.py`) | Proses latar berkelanjutan, polling `storage/jobs` |
| **Penyimpanan berkas** | `storage/jobs` (PDF masukan, hasil, JSON) — bisa mencapai **8 GB per job** |

## Batasan platform Vercel yang bentrok

1. **PHP bukan runtime resmi**  
   Vercel tidak menjalankan PHP native seperti Apache/Nginx. Opsi tidak resmi (mis. proyek komunitas yang sudah diarsipkan) atau **Vercel Container** tetap tidak mengubah poin berikut tanpa penulisan ulang besar.

2. **Tidak ada worker latar tetap**  
   `worker.py` harus berjalan **terus-menerus** dan menulis heartbeat ke disk. **Vercel Functions** hidup hanya per permintaan (batas waktu, tidak ada loop polling).

3. **Disk tidak persisten**  
   Di serverless, filesystem (kecuali `/tmp` kecil) **read-only** dan **hilang** antar instance. Job PDF yang disimpan di `storage/jobs` tidak bisa diandalkan.

4. **Batas ukuran unggahan**  
   Body request serverless umumnya **~4,5 MB** (maksimum tertinggi masih jauh di bawah **250 MB per file** yang dipakai aplikasi). Unggah besar membutuhkan alur lain (mis. Vercel Blob dari klien) plus **rewrite** backend — tidak tersedia out of the box.

5. **Waktu proses gabung PDF**  
   Penggabungan ribuan halaman bisa memakan menit dan RAM besar. Batas eksekusi function Vercel tidak dirancang untuk pekerjaan batch seperti ini.

## Kesimpulan

**Versi PHP + worker + penyimpanan lokal ini tidak bisa di-hosting penuh di Vercel tanpa mengubah arsitektur** (mis. semua logika ke Node/Python serverless + Blob/S3 + antrean terkelola, atau komputasi di layanan terpisah).

## Opsi jika Anda tetap ingin nama domain di Vercel

Hanya masuk akal untuk **halaman promosi statis** yang mengarahkan pengguna ke aplikasi asli di VPS/Render/Railway — **bukan** menjalankan SPN PDF di Vercel.

Untuk deploy yang sesuai kode sekarang, lihat **[HOSTING.md](./HOSTING.md)** dan **[RAILWAY.md](./RAILWAY.md)**.