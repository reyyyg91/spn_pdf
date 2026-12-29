# Deploy SPN PDF di Railway

Panduan ini menempatkan **SPN PDF** (PHP + worker Python + `storage/jobs`, tanpa database) di [Railway](https://railway.com) memakai `Dockerfile` yang sudah ada. Aplikasi **tidak** ditulis ulang ke Node.

**Status deploy:** akun Railway, repo GitHub, dan URL publik **harus Anda buat sendiri**. Lingkungan penyusunan panduan ini tidak punya login Railway, tidak punya remote GitHub, dan Docker tidak terpasang, jadi tidak ada layanan yang di-deploy dan unggah 2 PDF di Railway **belum diuji**.

Angka plan di bawah dicek pada **29 Desember 2026** dari dokumentasi resmi Railway. Kuota dapat berubah; cocokkan lagi di dashboard sebelum membayar.

Sumber resmi:

- [Dockerfiles](https://docs.railway.com/builds/dockerfiles)
- [Using Volumes](https://docs.railway.com/volumes)
- [Volumes reference](https://docs.railway.com/volumes/reference)
- [Healthchecks](https://docs.railway.com/deployments/healthchecks)
- [Public networking specs](https://docs.railway.com/networking/public-networking/specs-and-limits)
- [Monorepo / root directory](https://docs.railway.com/deployments/monorepo)
- [Free plan](https://docs.railway.com/pricing/free-plan)
- [Pricing plans](https://docs.railway.com/pricing/plans)
- [Pricing](https://railway.com/pricing)
- [Infrastructure as Code](https://docs.railway.com/infrastructure-as-code)

---

## Apakah Railway cocok?

**Bisa secara teknis**, dengan syarat:

1. Build dari `Dockerfile` (PHP + Python + Ghostscript dalam satu kontainer).
2. Volume **wajib** di-mount ke **`/app/storage`**. Tanpa volume, job hilang setiap deploy/restart.
3. Proses harus mendengar `PORT` yang diberikan Railway dan bind `0.0.0.0` — `docker/entrypoint.sh` sudah melakukan ini.
4. Plan **Free** kurang cocok untuk aplikasi ini (lihat tabel). Untuk uji sungguhan, pakai **Trial** (sementara) atau **Hobby** ke atas, lalu naikkan RAM dan volume sesuai ukuran PDF.

Batas aplikasi di `config.php`: **250 MB per file**, **8 GB per pekerjaan**. Batas itu **tidak muat** di volume Free/Trial (0,5 GB) maupun Hobby (5 GB). Job 8 GB membutuhkan volume lebih besar (plan **Pro**, volume bisa dinaikkan) plus RAM yang cukup untuk PyMuPDF.

---

## Batas plan (dicek 29 Des 2026)

| | Free | Trial (30 hari, akun baru) | Hobby ($5/bulan) | Pro ($20/bulan) |
|--|------|----------------------------|------------------|-----------------|
| Biaya | $0, kredit pemakaian $5/bulan | $0, kredit sekali $5 / 30 hari | $5 + kredit pemakaian $5 | $20 + kredit $20 |
| RAM maks / layanan | **0,5 GB** | **1 GB** | hingga 48 GB | jauh lebih besar |
| CPU maks / layanan | 1 vCPU | 2 vCPU | hingga 48 vCPU | jauh lebih besar |
| Volume | **0,5 GB**, 1 volume | **0,5 GB** | **5 GB** (bisa di-resize) | default lebih besar, bisa dinaikkan |
| Tidur saat idle | Ya, setelah 5–10 menit tanpa trafik keluar | Tidak | Tidak (always-on) | Tidak |
| Domain kustom (kontainer) | Tidak | Ya | Ya | Ya |
| Cocok untuk SPN PDF? | **Tidak** untuk pemakaian nyata | Hanya uji PDF **kecil** | Uji/tugas dengan PDF kecil–sedang; **bukan** 8 GB/job | Lebih dekat ke batas 8 GB, tetap pantau RAM/disk |

Catatan jujur:

- Image Docker menjalankan PHP (`memory_limit=512M` di entrypoint) **dan** worker PyMuPDF. Di Free, 0,5 GB RAM mudah kehabisan saat menggabungkan PDF.
- Volume 0,5 GB tidak cukup untuk satu file 250 MB plus hasil gabungan. Volume Hobby 5 GB tidak cukup untuk satu job 8 GB.
- Free menidurkan layanan. Worker yang hanya menulis disk **tidak** dihitung sebagai trafik keluar, jadi layanan bisa tidur di tengah antrean.
- Kredit $5/bulan di Free kira-kira setara 0,5 GB RAM menyala terus, atau 0,25 vCPU, atau 100 GB egress — pemakaian nyata memakai ketiganya sekaligus. Jika kredit habis, layanan berhenti sampai siklus berikutnya.
- Trial berakhir setelah 30 hari **atau** kredit $5 habis; layanan berhenti sampai Anda pindah ke Free atau upgrade.
- Edge Railway: body request harus selesai diunggah dalam **5 menit**. Tidak ada batas ukuran body yang dipublikasikan, tetapi file 250 MB di koneksi lambat bisa kena timeout ini.
- Setiap unggah file adalah request terpisah (satu PDF per request), jadi batas 5 menit berlaku per file, bukan per seluruh job.
- Gabung PDF yang lama berjalan di worker latar, bukan di request HTTP, jadi timeout 15 menit request tidak memotong proses gabung. Yang memotong adalah RAM, disk, restart, atau sleep.

Rekomendasi praktis:

- Demo 2 PDF kecil: Trial atau Hobby, RAM minimal 1 GB, volume sesuai plan.
- Mendekati 250 MB/file: Hobby dengan volume 5 GB hanya muat beberapa file; bersihkan job lama.
- Target 8 GB/job: **bukan** Free/Trial/Hobby. Pertimbangkan Pro (volume besar) atau VPS/Oracle ([ORACLE.md](./ORACLE.md)).

---

## Yang harus Anda siapkan

1. Akun [GitHub](https://github.com).
2. Akun [Railway](https://railway.com) (login GitHub lebih mudah). Jangan kirim token Railway ke chat.
3. Git di komputer Anda, lalu push folder proyek.
4. Pilih plan sesuai tabel di atas. Kartu kredit diperlukan untuk Hobby/Pro.

Tanpa langkah 1–3, deploy tidak bisa dilanjutkan dari sisi kode.

Repo Git di mesin penyusunan panduan ini **belum ada**. Railway CLI, `gh`, dan Docker juga **tidak terpasang**.

---

## 1. Push kode ke GitHub

Ada dua tata letak yang umum.

### A. Repo hanya berisi `SPN_PDF` (disarankan)

Isi repo = isi folder `SPN_PDF` (`Dockerfile` ada di root repo).

```powershell
cd "D:\TUGAS KIA\SPN_PDF_Web_PHP_Python\SPN_PDF"
git init
git add Dockerfile docker config.php worker.py requirements.txt public storage/jobs/.gitkeep docs README.md render.yaml .dockerignore .gitignore .gitattributes .railway
git commit -m "Siapkan SPN PDF untuk deploy Railway"
```

Buat repo kosong di GitHub, lalu:

```powershell
git branch -M main
git remote add origin https://github.com/<akun-anda>/<nama-repo>.git
git push -u origin main
```

Jangan commit `storage/jobs/*` (sudah di `.gitignore`) atau `.venv`.

### B. Repo berisi folder induk `SPN_PDF_Web_PHP_Python`

`Dockerfile` ada di `SPN_PDF/Dockerfile`. Nanti di Railway, **Root Directory** harus `SPN_PDF`.

```powershell
cd "D:\TUGAS KIA\SPN_PDF_Web_PHP_Python"
git init
git add SPN_PDF
git commit -m "Siapkan SPN PDF untuk deploy Railway"
git branch -M main
git remote add origin https://github.com/<akun-anda>/<nama-repo>.git
git push -u origin main
```

---

## 2. Buat proyek Railway dari GitHub

1. Buka [https://railway.com](https://railway.com) dan login.
2. **New Project** → **Deploy from GitHub repo**.
3. Izinkan akses Railway ke GitHub jika diminta, lalu pilih repo.
4. Railway akan membangun layanan. Di log build, cari `Using detected Dockerfile!`.
5. Jika repo memakai tata letak B: buka layanan → **Settings** → **Root Directory** = `SPN_PDF`. Tanpa ini Railway tidak menemukan `Dockerfile` di root.

Builder: pastikan memakai **Dockerfile**, bukan Railpack. Jika `Dockerfile` ada di root direktori sumber, Railway memakainya otomatis.

Jangan menambah `railway.toml` / `railway.json` untuk layanan **baru**. Config as Code sudah usang; layanan baru tidak bisa memilihnya, dan file lama berhenti dibaca pada **2027-01-01**. Healthcheck diatur di dashboard (langkah 4) atau lewat Infrastructure as Code.

File `.railway/railway.ts` di repo ini hanya untuk CLI (`railway config apply`) setelah Anda login. Deploy GitHub **tidak** membaca file itu secara otomatis.

---

## 3. Pasang volume ke `/app/storage`

Tanpa langkah ini, unggahan dan `hasil.pdf` hilang saat deploy ulang.

1. Di kanvas proyek, klik kanan atau `Ctrl+K` / `⌘K` → buat **Volume**.
2. Hubungkan volume ke layanan SPN PDF.
3. **Mount path:** `/app/storage`  
   Railway menaruh berkas aplikasi di `/app`, dan kode menulis ke `storage/jobs` relatif terhadap `/app`.
4. Ukuran volume mengikuti plan (Free/Trial 0,5 GB, Hobby 5 GB). Di Hobby/Pro volume bisa di-resize.

Instruksi Docker `VOLUME` **tidak dipakai**. Builder Railway menolak `VOLUME` di Dockerfile. Volume hanya dipasang dari dashboard atau IaC.

Volume di-mount sebagai `root`. Image ini berjalan sebagai root, jadi izin tulis biasanya cukup. Jika nanti image diganti user non-root, set variabel `RAILWAY_RUN_UID=0`.

Layanan yang punya volume **tidak bisa** memakai replica. Redeploy volume menimbulkan downtime singkat.

---

## 4. Healthcheck, PORT, dan domain

1. Layanan → **Settings** → **Healthcheck path:** `/`  
   Halaman utama mengembalikan HTTP 200. Timeout default 300 detik biasanya cukup; image pertama kali bisa lama karena memasang PyMuPDF dan Ghostscript.
2. Railway menyuntik variabel **`PORT`**. Entrypoint sudah menjalankan  
   `php -S 0.0.0.0:${PORT} -t public`.  
   Jangan override start command kecuali Anda tahu dampaknya. Jika terpaksa, bungkus shell: `/bin/sh -c "exec /entrypoint.sh"` — lebih aman biarkan `CMD` Dockerfile.
3. Setelah deploy hijau: **Settings** → **Networking** → **Public Networking** → **Generate Domain**.
4. Buka `https://<nama>.up.railway.app`.

Jika muncul **Application failed to respond**, biasanya proses tidak mendengar `PORT` atau tidak bind `0.0.0.0`. Cek log: harus ada PHP built-in server dan baris `SPN PDF worker berjalan`.

Healthcheck memakai hostname `healthcheck.railway.app`. Aplikasi ini tidak memfilter Host, jadi tidak perlu daftar putih.

---

## 5. Variabel yang tidak perlu diubah

Biarkan Railway yang mengisi `PORT`. Tidak ada database dan tidak ada API key.

Opsional, hanya jika paham risikonya:

- Jangan set `PORT` manual kecuali healthcheck/domain salah deteksi port.
- RAM/CPU diatur dari plan dan slider resource layanan, bukan dari variabel.

---

## 6. Uji gabung 2 PDF

Pakai **2 PDF kecil** (masing-masing di bawah 1 MB) untuk uji pertama.

1. Buka URL Railway. Pastikan indikator worker **online** dalam beberapa detik.
2. Pilih 2 PDF, atur urutan, mode **Kualitas asli**.
3. Klik **Gabungkan PDF**. Tunggu status selesai.
4. Unduh `hasil.pdf` dan buka. Jumlah halaman harus sama dengan jumlah halaman kedua sumber.
5. Redeploy atau restart layanan. Jika volume benar, folder job lama masih ada di disk (daftar di UI terikat sesi browser, jadi job lama tidak otomatis muncul di halaman).

Checklist:

- [ ] Log build memakai Dockerfile.
- [ ] Volume terpasang di `/app/storage`.
- [ ] Domain publik terbuka lewat HTTPS.
- [ ] Worker online.
- [ ] Gabung 2 PDF kecil berhasil.
- [ ] Setelah restart, berkas di volume tidak hilang.

Jika worker offline: buka log, cari error Python/PyMuPDF. Jika unggah gagal: cek batas PHP 256 MB di entrypoint, timeout 5 menit edge, dan sisa ruang volume.

---

## 7. Setelah uji berhasil

Aplikasi ini masih prototipe. Sebelum URL dibagikan luas:

- Tambah autentikasi (Railway tidak menyediakan login aplikasi).
- Batasi ukuran file di `config.php` agar muat volume plan Anda.
- Hapus job lama di volume secara berkala.
- Pantau pemakaian RAM/CPU/kredit di halaman usage Railway.
- Jangan jalankan lebih dari satu replica (volume + satu worker).

---

## Jika ingin memakai CLI (opsional)

Hanya jika Anda sudah login di komputer sendiri. Jangan menempel token di chat.

```powershell
npm i -g @railway/cli
railway login
cd "D:\TUGAS KIA\SPN_PDF_Web_PHP_Python\SPN_PDF"
railway link
railway config plan
```

`railway config apply` mengubah proyek Railway. Baca dulu hasil `plan`. File `.railway/railway.ts` meminta builder Dockerfile, healthcheck `/`, dan volume di `/app/storage`. Sumber GitHub tetap dihubungkan dari dashboard jika file IaC tidak mendeklarasikan repo.

---

## Masalah umum

| Gejala | Penyebab yang sering | Apa yang dicek |
|--------|----------------------|----------------|
| Build gagal di awal, log hampir kosong | Dockerfile masih berisi `VOLUME` | Pastikan `Dockerfile` di repo sudah tanpa `VOLUME` |
| Railpack, bukan Docker | Root directory salah | Root = folder yang berisi `Dockerfile` |
| 502 / Application failed to respond | Tidak listen `$PORT` / `0.0.0.0` | Log start; entrypoint proyek ini sudah benar |
| Worker offline | Volume tidak writable, atau proses Python crash | Log `SPN PDF worker`; mount `/app/storage` |
| Job hilang setelah deploy | Volume belum dipasang | Settings volume, path `/app/storage` |
| Kehabisan memori | Plan Free 0,5 GB | Naikkan RAM; uji PDF kecil dulu |
| Disk penuh | Volume 0,5–5 GB | Hapus job lama atau naikkan volume/plan |
| Unggah putus | Timeout body 5 menit | File lebih kecil atau koneksi lebih cepat |
| Layanan tidur di Free | Tidak ada trafik keluar | Upgrade Hobby, atau jangan andalkan Free |

Lihat juga [HOSTING.md](./HOSTING.md) dan [ORACLE.md](./ORACLE.md).
