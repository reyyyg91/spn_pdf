# Panduan hosting SPN PDF (tanpa database)

Aplikasi membutuhkan **dua proses sekaligus**:

- Server **PHP** (folder `public/`)
- **Worker Python** (`worker.py`)

plus folder **`storage/jobs`** yang bisa **ditulis** dan idealnya **persisten** (PDF besar, banyak job).

**Vercel tidak cocok** untuk versi ini — lihat [VERCEL.md](./VERCEL.md).

Deploy ke VM Ubuntu di Oracle Cloud Always Free: **[ORACLE.md](./ORACLE.md)**.

Deploy Docker di Railway (langkah GitHub, volume, domain, batas plan): **[RAILWAY.md](./RAILWAY.md)**.

---

## Rekomendasi singkat (urutan)

| Opsi | Cocok untuk | Catatan |
|------|-------------|---------|
| **A. Lokal / Laragon / VPS sendiri** | Tugas, tim kecil, data sensitif | Paling dekat dengan README; kontrol penuh atas limit PHP & disk |
| **A2. Oracle Cloud Always Free** | VM Ubuntu gratis (utamakan A1.Flex) | Langkah Console + Nginx/PHP-FPM/systemd: [ORACLE.md](./ORACLE.md) |
| **B. Render / Railway / Fly.io + Docker** | Ingin URL publik tanpa mengelola OS | Pakai `Dockerfile` di repo ini; pasang **volume disk** untuk `/app/storage`. Railway: [RAILWAY.md](./RAILWAY.md) |
| **C. Hanya UI di Vercel** | Landing page | Tidak menjalankan penggabung PDF; tidak disarankan tanpa rewrite |

**Langkah paling konkret untuk “online” dengan kode saat ini:** deploy **Docker** di **Render** (atau Railway) dengan volume penyimpanan.

---

## Opsi A — Windows (Laragon) atau VPS (Linux)

### Laragon / lokal (sudah ada di README)

Dua terminal: `php -S ... -t public` dan `python worker.py`. Cocok untuk pengembangan dan demo internal.

### VPS Linux (contoh Ubuntu)

1. Pasang PHP 8.1+, Python 3.10+, Ghostscript (`apt install ghostscript`).
2. Clone/upload proyek ke mis. `/var/www/spn-pdf`.
3. `python3 -m venv .venv && . .venv/bin/activate && pip install -r requirements.txt`
4. Atur **Nginx** atau Apache: `root` = `.../public`, PHP-FPM.
5. Jalankan worker sebagai **systemd service** (selalu hidup), contoh unit:

```ini
[Unit]
Description=SPN PDF worker
After=network.target

[Service]
Type=simple
WorkingDirectory=/var/www/spn-pdf
ExecStart=/var/www/spn-pdf/.venv/bin/python worker.py
Restart=always
User=www-data

[Install]
WantedBy=multi-user.target
```

6. Pastikan `storage/jobs` milik user web server, writable.
7. **HTTPS** (Let's Encrypt), batasi akses (VPN, Basic Auth, atau login) — README menyebut ini prototipe untuk lingkungan tepercaya.

Untuk VM Oracle Cloud Always Free (buat akun, buka port 80/443 di security list dan `iptables`, skrip `deploy/oracle-setup.sh`), ikuti **[ORACLE.md](./ORACLE.md)**.

---

## Opsi B — Docker (Render, Railway, Fly.io)

Repo menyertakan `Dockerfile` yang menjalankan **PHP + worker** dalam satu kontainer (`docker/entrypoint.sh`).

### Uji di komputer Anda

```bash
cd SPN_PDF
docker build -t spn-pdf .
docker run --rm -p 8000:8000 -v spn-data:/app/storage spn-pdf
```

Buka `http://localhost:8000`. Volume `spn-data` menyimpan job antar restart.

### Deploy di Render

1. Push proyek ke Git (GitHub/GitLab).
2. Di Render: **New → Web Service**, pilih repo, **Runtime: Docker**, Dockerfile path = `Dockerfile`.
3. Tambah **Persistent Disk** (mis. 10 GB) mount ke **`/app/storage`** — tanpa ini, job hilang saat deploy ulang.
4. Deploy. Render memetakan variabel **`PORT`**; entrypoint sudah memakainya.
5. Opsional: impor `render.yaml` sebagai Blueprint (sesuaikan plan/disk).

**Perhatian biaya & limit:** plan gratis sering **tidak** punya disk persisten besar; proses gabung PDF boros **RAM/CPU**. Untuk produksi sungguhan, naikkan plan dan pantau penggunaan.

### Deploy di Railway

Ikuti langkah lengkap di **[RAILWAY.md](./RAILWAY.md)** (GitHub, New Project, root directory, volume `/app/storage`, healthcheck `/`, generate domain, uji 2 PDF).

Ringkas:

1. Push repo, **New Project → Deploy from GitHub**, pastikan build memakai `Dockerfile`. Jika repo berisi folder induk, set **Root Directory** = `SPN_PDF`.
2. Tambah **volume** mount ke **`/app/storage`**. Jangan mengandalkan instruksi `VOLUME` di Dockerfile — builder Railway menolaknya.
3. Healthcheck path `/`. Generate domain publik.
4. Plan Free (0,5 GB RAM, volume 0,5 GB, layanan tidur) kurang cocok. Batas aplikasi 250 MB/file dan 8 GB/job tidak muat di volume Free/Trial/Hobby.

`railway.toml` tidak ditambahkan: Config as Code usang untuk layanan baru (berhenti dibaca 2027-01-01). Pengaturan deploy dilakukan di dashboard, atau opsional lewat `.railway/railway.ts` setelah login CLI.

### Fly.io (ringkas)

```bash
fly launch --dockerfile Dockerfile
fly volumes create spn_storage --size 10
# di fly.toml, mount volume ke /app/storage dan map port 8000
fly deploy
```

(Sesuaikan dengan dokumentasi Fly terbaru untuk `[[mounts]]` dan `http_service.internal_port`.)

---

## Konfigurasi produksi

- **Ghostscript:** sudah ada di image Docker (`gs`); mode Seimbang/Ukuran kecil aktif jika terdeteksi.
- **Batas file/job:** ubah konstanta di `config.php`; sesuaikan juga `-d upload_max_filesize` di `docker/entrypoint.sh` jika perlu.
- **Keamanan publik:** tambahkan autentikasi, rate limit, dan pembersihan `storage/jobs` — belum built-in.
- **Satu worker:** jangan jalankan beberapa `worker.py` pada **satu** folder `storage/jobs` yang sama.

---

## Checklist setelah deploy

- [ ] Halaman utama terbuka; indikator **worker online** hijau/setelah beberapa detik.
- [ ] Uji gabung 2 PDF kecil → unduh `hasil.pdf`.
- [ ] Restart layanan → job lama masih ada (jika volume dipasang).
- [ ] HTTPS aktif.

Jika ada masalah, cek log kontainer untuk PHP dan baris `SPN PDF worker berjalan` dari Python.