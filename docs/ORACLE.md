# Deploy SPN PDF di Oracle Cloud Always Free

Panduan ini menempatkan **SPN PDF** (PHP native + worker Python + `storage/jobs`, tanpa database) pada satu VM Ubuntu di **Oracle Cloud Infrastructure (OCI) Always Free**.

Aplikasi ini **prototipe untuk lingkungan tepercaya**. Untuk akses internet publik wajib ada **HTTPS** dan **pembatasan akses** (minimal HTTP Basic Auth). Panduan ini tidak menulis ulang aplikasi ke Node.

**Status deploy:** akun Oracle, VM, dan situs publik **harus Anda buat sendiri**. Lingkungan penyusunan panduan ini tidak memiliki kredensial OCI, jadi tidak ada instance yang dibuat dan tidak ada uji unggah di server Oracle.

Angka Always Free di bawah dicek pada **29 Desember 2026** dari dokumentasi resmi Oracle. Kuota dapat berubah; selalu cocokkan label **Always Free-eligible** di Console sebelum membuat resource.

Sumber resmi:

- [Always Free Resources](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm)
- [Oracle Cloud Infrastructure Free Tier](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier.htm)
- [FAQ Free Tier](https://www.oracle.com/cloud/free/faq/)
- [Free Tier: Install Apache and PHP on an Ubuntu Instance](https://docs.oracle.com/en-us/iaas/Content/developer/apache-on-ubuntu/01oci-ubuntu-apache-summary.htm) (pola security list + `iptables`)
- [Launching Your First Linux Instance](https://docs.oracle.com/en-us/iaas/Content/Compute/tutorials/first-linux-instance/overview.htm)

---

## Batasan Always Free yang relevan

| Resource | Yang didapat (dokumentasi resmi, dicek 29 Des 2026) | Artinya untuk SPN PDF |
|----------|------------------------------------------------------|------------------------|
| **VM.Standard.A1.Flex** (Ampere/Arm) | Total **2 OCPU** dan **12 GB** RAM. Setara 1.500 jam OCPU + 9.000 jam GB per bulan. Bisa 1 VM 2 OCPU / 12 GB, atau 2 VM 1 OCPU. | **Pilihan utama.** Cukup untuk PHP-FPM + satu worker + gabung PDF kecil/sedang. |
| **VM.Standard.E2.1.Micro** (AMD) | Hingga **2** instance. Masing-masing **1/8 OCPU** (bisa burst), **1 GB RAM**, jaringan internet hingga **50 Mbps**. | Cadangan jika A1 kehabisan kapasitas. RAM 1 GB ketat untuk PyMuPDF; uji hanya PDF kecil. |
| Region | Compute Always Free hanya di **home region** tenancy. A1 tidak tersedia di South Korea North (Chuncheon). | Pilih home region dengan hati-hati saat daftar; tidak bisa diganti belakangan. |
| Image | Ubuntu termasuk image Always Free-eligible. Untuk Arm, pakai image Ubuntu biasa, **bukan** Minimal. | Panduan ini memakai **Ubuntu 24.04 LTS**. |
| Block storage | **200 GB** gabungan boot + block volume di home region. Minimum boot volume disebut **47 GB** di satu bagian dokumen dan **50 GB** di bagian lain; default Console biasanya sekitar 50 GB. 5 backup volume. | Satu VM dengan boot ~50–100 GB masih di dalam kuota. Job PDF 8 GB butuh ruang; bersihkan `storage/jobs`. |
| Object Storage | 20 GB (akun Always Free setelah trial) | Tidak dipakai arsitektur saat ini. |
| Outbound | **10 TB per bulan** | Cukup untuk unduhan hasil PDF pada pemakaian tugas/tim kecil. |
| Load balancer Always Free | 1 flexible LB, **10 Mbps** | Jangan diandalkan untuk unggah PDF besar. Panduan ini memakai IP publik VM langsung. |
| VCN | Akun Free Tier (bukan paid, tanpa kredit trial) hingga **2 VCN** | Wizard instance biasanya membuat 1 VCN. |
| Idle compute | VM dapat **direklamasi** jika selama **7 hari**: CPU p95 &lt; 20%, jaringan &lt; 20%, dan (khusus A1) memori &lt; 20%. | Worker yang menganggur bisa terlihat idle. Pakai instance secara nyata; pantau Console. |
| Akun idle | FAQ: akun yang idle **30 hari** atau lebih dapat dianggap ditinggalkan lalu ditangguhkan. | Login dan pakai layanan secara berkala. |
| Kapasitas | Error **out of host capacity** = shape Always Free sedang habis di home region. Coba availability domain lain atau tunggu. | Sering terjadi pada A1. Jangan langsung membuat shape berbayar. |
| Setelah trial 30 hari / US$300 | Resource Always Free tetap. Jika A1 melebihi **2 OCPU / 12 GB**, semua instance A1 dinonaktifkan lalu dihapus setelah 30 hari kecuali upgrade berbayar. | Selama trial, tetap di batas Always Free. Jangan memakai kredit trial untuk VM lebih besar. |
| Kartu saat daftar | Kebanyakan pengguna perlu nomor ponsel dan **kartu kredit**, atau kartu debit yang berfungsi seperti kartu kredit. Kartu debit PIN, virtual, sekali pakai, dan prepaid **tidak diterima**. Oracle dapat menahan otorisasi sementara (biasanya lepas 3–5 hari) tanpa tagihan, kecuali Anda upgrade. | Siapkan kartu yang diterima. Satu akun Free Tier per orang. |
| Dukungan | Always Free saja: tidak ada SLA dan tidak bisa tiket My Oracle Support. | Anda mengelola VM sendiri (update, backup, firewall). |

Halaman [Arm-Based Compute](https://docs.oracle.com/en-us/iaas/Content/Compute/References/arm.htm) masih menulis 3.000 jam OCPU / 18.000 jam GB (setara 4 OCPU / 24 GB). Untuk Always Free, ikuti halaman **Always Free Resources** yang sudah menyebut **2 OCPU dan 12 GB**.

---

## Yang harus Anda kerjakan sendiri

1. Daftar akun Oracle Cloud (ponsel + kartu sesuai syarat Oracle).
2. Buat VM Ubuntu Always Free di home region, simpan private key SSH.
3. Buka port 80/443 di security list **dan** firewall instance.
4. Unggah atau clone kode ke VM.
5. Jalankan instalasi (skrip opsional atau langkah manual di bawah).
6. Jika ada domain: arahkan DNS, lalu pasang Let's Encrypt.
7. Aktifkan HTTPS dan Basic Auth sebelum membagikan URL.
8. Uji checklist di akhir dokumen.

Tanpa langkah 1–2, sisa panduan tidak bisa dijalankan.

---

## 1. Daftar akun Oracle Cloud

1. Buka [https://www.oracle.com/cloud/free/](https://www.oracle.com/cloud/free/) lalu **Start for free**.
2. Isi data yang valid. Satu orang hanya boleh satu akun Free Trial / Always Free.
3. Verifikasi email dan nomor ponsel.
4. Masukkan kartu sesuai FAQ Oracle (lihat tabel di atas). Jangan upgrade ke akun berbayar kecuali Anda memang ingin itu.
5. **Pilih home region** yang dekat dengan pengguna. Compute Always Free hanya bisa dibuat di region ini.
6. Tunggu provisioning tenancy selesai, lalu masuk ke [https://cloud.oracle.com](https://cloud.oracle.com).
7. Aktifkan MFA untuk akun Console.

Catatan trial: kredit US$300 berlaku hingga 30 hari. Resource yang memakai kredit (shape/disk di luar Always Free) akan **direklamasi** setelah trial jika akun tidak di-upgrade. Resource berlabel Always Free tetap ada.

Opsional: buat compartment khusus, misalnya `spn-pdf`, di **Identity & Security → Compartments**.

---

## 2. Buat VM Ubuntu Always Free

Utamakan **VM.Standard.A1.Flex**. Pakai E2.1.Micro hanya jika A1 gagal karena kapasitas.

1. Console → **Compute → Instances → Create instance**.
2. Name: `spn-pdf`. Compartment: root atau `spn-pdf`.
3. Placement: biarkan default. Jika ada pilihan, pakai availability domain **Always Free Eligible**. Jika A1 gagal kapasitas dan region punya beberapa AD, coba AD lain.
4. **Image:** Canonical Ubuntu **24.04** (atau 22.04 jika 24.04 tidak muncul). Untuk A1 pilih image **aarch64** standar, bukan Minimal. Pastikan image bertanda Always Free-eligible.
5. **Shape:**
   - Utama: **Ampere → VM.Standard.A1.Flex**, **2 OCPU**, **12 GB** memory. Harus tampil Always Free-eligible.
   - Cadangan: **VM.Standard.E2.1.Micro**.
6. **Networking:** Create new VCN + **public subnet**. **Assign a public IPv4 address: Yes**.
7. **SSH keys:** Generate a key pair, lalu **Save Private Key**. Atau unggah public key Anda. Private key tidak bisa diunduh ulang.
8. **Boot volume:** biarkan default (~50 GB) atau naikkan selama total boot+block tetap ≤ 200 GB. Jangan menambah volume berbayar.
9. Create. Tunggu status **Running**. Catat **Public IP**.

Username SSH image Ubuntu: **`ubuntu`**.

Dari Windows (PowerShell), ganti path kunci dan IP:

```powershell
ssh -i $env:USERPROFILE\Downloads\ssh-key-spn.key ubuntu@IP_PUBLIK_ANDA
```

Jika OpenSSH menolak izin file kunci:

```powershell
icacls $env:USERPROFILE\Downloads\ssh-key-spn.key /inheritance:r
icacls $env:USERPROFILE\Downloads\ssh-key-spn.key /grant:r "$env:USERNAME:(R)"
```

---

## 3. Buka port 80 dan 443

Harus dibuka di **dua** tempat. Security list saja tidak cukup: image Ubuntu OCI memakai `iptables` yang menolak trafik masuk selain SSH. UFW biasanya nonaktif; dokumentasi Oracle untuk Ubuntu memakai `iptables`, bukan UFW.

### 3a. Security list VCN (Console)

1. **Networking → Virtual cloud networks** → VCN instance Anda.
2. Buka subnet publik → **Default Security List** (atau security list yang terpasang di subnet itu).
3. **Add Ingress Rules**, dua kali:

| Stateless | Source | IP Protocol | Destination port | Keterangan |
|-----------|--------|-------------|------------------|------------|
| Unchecked (stateful) lebih sederhana | `0.0.0.0/0` | TCP | `80` | HTTP |
| Unchecked | `0.0.0.0/0` | TCP | `443` | HTTPS |

Tutorial resmi Oracle memakai aturan **stateless** untuk port 80. Stateful juga benar selama tidak mencampur aturan stateless+stateful untuk trafik yang sama. Biarkan aturan SSH 22 yang sudah ada.

Jika Anda memakai Network Security Group pada VNIC, tambahkan aturan yang sama di NSG itu.

### 3b. Firewall instance (SSH ke VM)

```bash
sudo iptables -C INPUT -m state --state NEW -p tcp --dport 80 -j ACCEPT 2>/dev/null \
  || sudo iptables -I INPUT 1 -m state --state NEW -p tcp --dport 80 -j ACCEPT
sudo iptables -C INPUT -m state --state NEW -p tcp --dport 443 -j ACCEPT 2>/dev/null \
  || sudo iptables -I INPUT 1 -m state --state NEW -p tcp --dport 443 -j ACCEPT
sudo apt-get update
sudo apt-get install -y iptables-persistent
sudo netfilter-persistent save
```

Tutorial Oracle menyisipkan aturan HTTP di posisi `INPUT 6` agar berada sebelum REJECT. Menyisipkan di posisi 1 juga menempatkan ACCEPT sebelum REJECT, selama aturan SSH tidak dihapus. Skrip `deploy/oracle-setup.sh` membuka 80/443 secara idempotent.

Cek:

```bash
sudo iptables -L INPUT -n --line-numbers
```

Jangan menghapus aturan ACCEPT untuk port 22.

---

## 4. Unggah atau clone kode

Letakkan proyek di `/var/www/spn-pdf`. Document root Nginx nanti adalah `/var/www/spn-pdf/public`. Folder `storage/` harus tetap **di luar** document root.

### Opsi clone (jika kode sudah di Git)

```bash
sudo apt-get update
sudo apt-get install -y git
sudo mkdir -p /var/www
sudo git clone URL_REPO_ANDA /var/www/spn-pdf
# Jika repo berisi folder induk, masuk ke folder SPN_PDF:
# contoh: /var/www/spn-pdf/SPN_PDF  → sesuaikan APP_ROOT
```

Ganti `URL_REPO_ANDA`. Jika repo privat, pakai deploy key; jangan menaruh token di skrip.

### Opsi unggah dari Windows

Di PowerShell, dari folder induk proyek:

```powershell
scp -i $env:USERPROFILE\Downloads\ssh-key-spn.key -r "D:\TUGAS KIA\SPN_PDF_Web_PHP_Python\SPN_PDF" ubuntu@IP_PUBLIK_ANDA:/tmp/spn-pdf
```

Lalu di VM:

```bash
sudo mkdir -p /var/www/spn-pdf
sudo rsync -a --delete \
  --exclude '.venv/' \
  --exclude '__pycache__/' \
  --exclude 'storage/jobs/' \
  --exclude 'storage/worker.heartbeat' \
  /tmp/spn-pdf/ /var/www/spn-pdf/
sudo mkdir -p /var/www/spn-pdf/storage/jobs
```

Jangan menyalin `.venv` Windows. Virtualenv dibuat ulang di Linux.

Pastikan ada berkas ini:

```bash
ls /var/www/spn-pdf/public/index.php /var/www/spn-pdf/worker.py /var/www/spn-pdf/config.php /var/www/spn-pdf/requirements.txt
```

---

## 5. Instalasi otomatis (opsional)

Setelah kode ada di VM:

```bash
cd /var/www/spn-pdf
sudo bash deploy/oracle-setup.sh
```

Skrip itu untuk Ubuntu, aman diulang (idempotent), dan **tidak** berisi password. Ia memasang Nginx, PHP-FPM, Python venv, PyMuPDF, Ghostscript, menulis unit systemd worker, drop-in `php.ini`, membuka `iptables` 80/443, dan **tidak** menjalankan Certbot.

Variabel lingkungan opsional (tidak wajib):

```bash
# Nama server Nginx. Default: _  (terima akses lewat IP)
sudo SERVER_NAME=pdf.contoh.anda bash deploy/oracle-setup.sh

# Basic Auth. Password diminta secara interaktif jika SPN_BASIC_AUTH_PASS tidak di-set.
sudo SPN_BASIC_AUTH_USER=spn bash deploy/oracle-setup.sh

# Lewati Ghostscript
sudo INSTALL_GHOSTSCRIPT=0 bash deploy/oracle-setup.sh
```

Jangan menaruh password di riwayat shell bersama jika mesin dipakai orang lain. Lebih aman biarkan skrip meminta password.

Lanjut ke [langkah 8](#8-https-dengan-lets-encrypt-atau-akses-http-lewat-ip) untuk HTTPS, lalu [checklist uji](#10-checklist-uji).

---

## 6. Instalasi manual: PHP, Python, venv, PyMuPDF, Ghostscript

Lewati bagian ini jika skrip di langkah 5 sudah berhasil.

```bash
sudo apt-get update
sudo apt-get install -y nginx php-fpm php-cli php-mbstring php-xml \
  python3 python3-venv python3-pip ghostscript curl
```

`php-fpm` di Ubuntu 24.04 memasang PHP 8.3 (`php8.3-fpm`). Jangan `apt install php` tanpa nama paket: metapackage itu dapat menarik Apache dan bentrok dengan Nginx di port 80.

Ghostscript opsional. Tanpa `gs`, mode **Kualitas asli** tetap jalan; mode Seimbang dan Ukuran kecil nonaktif.

```bash
cd /var/www/spn-pdf
sudo python3 -m venv .venv
sudo .venv/bin/pip install --upgrade pip
sudo .venv/bin/pip install -r requirements.txt
sudo .venv/bin/python -c "import pymupdf; print(pymupdf.__doc__)"
gs --version
php -v
```

Hak akses: PHP-FPM dan worker berjalan sebagai `www-data`, jadi keduanya harus bisa menulis `storage/`.

```bash
sudo mkdir -p /var/www/spn-pdf/storage/jobs
sudo chown -R www-data:www-data /var/www/spn-pdf/storage
sudo chown -R root:www-data /var/www/spn-pdf
sudo find /var/www/spn-pdf -type d -exec chmod 755 {} \;
sudo find /var/www/spn-pdf -type f -exec chmod 644 {} \;
sudo chmod 755 /var/www/spn-pdf/.venv/bin/python
sudo chmod -R u+rwX,g+rX,o-rwx /var/www/spn-pdf/storage
sudo chmod 755 /var/www/spn-pdf/worker.py
```

`storage` mode `750`, pemilik `www-data`. Jangan menaruh `storage` atau `config.php` di dalam `public/`.

---

## 7. Nginx + PHP-FPM, php.ini, systemd worker

### 7a. php.ini (unggah 250 MB per file)

Aplikasi membatasi 250 MB per berkas (`config.php`). PHP harus mengizinkan sedikit di atas itu. Satu berkas per request, jadi `max_file_uploads` tidak perlu 5000.

Buat drop-in (berlaku untuk FPM; salin juga ke CLI jika perlu):

```bash
PHP_VER=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
sudo tee /etc/php/${PHP_VER}/fpm/conf.d/99-spn-pdf.ini >/dev/null <<'EOF'
file_uploads=On
upload_max_filesize=256M
post_max_size=260M
max_execution_time=300
max_input_time=300
memory_limit=512M
EOF
sudo cp /etc/php/${PHP_VER}/fpm/conf.d/99-spn-pdf.ini /etc/php/${PHP_VER}/cli/conf.d/99-spn-pdf.ini
sudo systemctl restart php${PHP_VER}-fpm
```

Nginx juga harus mengizinkan body besar: `client_max_body_size 260m;`

Pada E2.1.Micro (1 GB RAM), `memory_limit=512M` plus worker Python bisa kehabisan memori. Untuk shape itu, turunkan uji ke PDF kecil atau pakai A1.

### 7b. Nginx, document root = `public`

Cari socket FPM:

```bash
ls /run/php/
```

Biasanya `/run/php/php8.3-fpm.sock` di Ubuntu 24.04 atau `/run/php/php8.1-fpm.sock` di Ubuntu 22.04.

```bash
PHP_SOCK=$(ls /run/php/php*-fpm.sock | head -n 1)
sudo tee /etc/nginx/sites-available/spn-pdf >/dev/null <<EOF
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;

    root /var/www/spn-pdf/public;
    index index.php;

    client_max_body_size 260m;
    client_body_timeout 300s;

    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Referrer-Policy no-referrer always;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:${PHP_SOCK};
        fastcgi_read_timeout 300s;
    }

    location ~ /\. {
        deny all;
    }
}
EOF
sudo ln -sfn /etc/nginx/sites-available/spn-pdf /etc/nginx/sites-enabled/spn-pdf
sudo rm -f /etc/nginx/sites-enabled/default
sudo nginx -t
sudo systemctl enable --now nginx php${PHP_VER}-fpm
sudo systemctl reload nginx
```

Ganti `server_name _;` dengan domain Anda jika sudah ada, misalnya `pdf.contoh.anda`.

Uji dari VM:

```bash
curl -I http://127.0.0.1/
```

Harus HTTP 200. Dari komputer Anda: `http://IP_PUBLIK_ANDA`.

### 7c. systemd untuk `worker.py`

Satu proses worker saja. Jangan jalankan worker kedua pada `storage/jobs` yang sama.

```bash
sudo tee /etc/systemd/system/spn-pdf-worker.service >/dev/null <<'EOF'
[Unit]
Description=SPN PDF worker
After=network.target

[Service]
Type=simple
WorkingDirectory=/var/www/spn-pdf
ExecStart=/var/www/spn-pdf/.venv/bin/python /var/www/spn-pdf/worker.py
Restart=always
RestartSec=3
User=www-data
Group=www-data
Nice=5

[Install]
WantedBy=multi-user.target
EOF
sudo systemctl daemon-reload
sudo systemctl enable --now spn-pdf-worker
sudo systemctl status spn-pdf-worker --no-pager
```

Log:

```bash
journalctl -u spn-pdf-worker -f
```

Harus muncul `SPN PDF worker berjalan`. Halaman web menampilkan **Worker siap** setelah heartbeat tertulis.

### 7d. Pembatasan akses (wajib sebelum URL dibagikan)

README menyatakan prototipe ini untuk lingkungan tepercaya. Untuk publik, tambahkan minimal HTTP Basic Auth. Ini **bukan** pengganti HTTPS: tanpa TLS, password Basic Auth ikut terkirim dalam bentuk mudah dibaca.

```bash
sudo apt-get install -y apache2-utils
sudo htpasswd -c /etc/nginx/spn-pdf.htpasswd spn
```

`htpasswd` akan meminta password. Jangan memakai password contoh.

Di blok `server` Nginx, tambahkan:

```nginx
    auth_basic "SPN PDF";
    auth_basic_user_file /etc/nginx/spn-pdf.htpasswd;
```

Lalu `sudo nginx -t && sudo systemctl reload nginx`.

Opsi lebih ketat: batasi `allow` ke IP Anda, atau taruh VM di belakang VPN. Aplikasi belum punya login pengguna, rate limit, atau kuota per orang.

---

## 8. HTTPS dengan Let's Encrypt, atau akses HTTP lewat IP

### Jika sudah ada domain

1. Buat record **A** (dan **AAAA** jika memakai IPv6) yang menunjuk ke IP publik VM.
2. Pastikan port 80 terbuka (Let's Encrypt HTTP-01 memakai HTTP).
3. Set `server_name` di Nginx ke domain itu, reload Nginx.
4. Pasang sertifikat:

```bash
sudo apt-get install -y certbot python3-certbot-nginx
sudo certbot --nginx -d pdf.contoh.anda
sudo certbot renew --dry-run
```

Certbot mengubah konfigurasi Nginx, menambah `listen 443 ssl`, dan biasanya mengalihkan HTTP ke HTTPS. Setelah itu, cookie sesi PHP memakai `Secure` karena `index.php` memeriksa `$_SERVER['HTTPS']`.

Uji: `https://pdf.contoh.anda` tanpa peringatan sertifikat.

### Jika belum ada domain

Anda bisa membuka `http://IP_PUBLIK_ANDA` sebagai **langkah awal uji**. Let's Encrypt pada praktiknya menerbitkan sertifikat untuk nama domain; akses hanya-IP tidak mendapat HTTPS tepercaya dengan alur Certbot biasa.

Risiko akses HTTP lewat IP:

- Unggahan PDF, cookie sesi, token CSRF, dan password Basic Auth dapat dibaca atau diubah di jaringan.
- Browser menandai situs **Tidak aman**.
- Siapa pun yang menemukan IP dapat mencoba memakai penggabung PDF dan menghabiskan disk/CPU VM.
- IP publik VM bisa berubah jika instance dibuat ulang, kecuali Anda memakai reserved public IP (cek apakah itu masih Always Free di Console).

Jangan memakai mode HTTP+IP untuk dokumen sungguhan atau data orang lain. Segera pasang domain + Let's Encrypt + Basic Auth, atau batasi sumber IP.

---

## 9. Setelah trial, kapasitas, dan operasional

- Pantau **Billing & Cost Management**. Resource Always Free tidak ditagih; shape atau disk di luar kuota bisa ditagih jika akun berbayar atau masih memakai kredit trial.
- Sebelum hari ke-30, pastikan A1 total ≤ 2 OCPU dan ≤ 12 GB.
- Hapus job lama di `storage/jobs` secara terjadwal. Jangan hapus folder job yang `processing`.
- Cadangkan boot volume (Always Free: 5 backup) sebelum eksperimen besar.
- Update keamanan Ubuntu: `sudo apt-get update && sudo apt-get upgrade`.
- Jika instance direklamasi karena idle, data di boot volume ikut hilang kecuali ada backup. Always Free tidak menjamin VM tetap hidup selamanya.

---

## 10. Checklist uji

Centang setelah deploy di VM Anda. Lingkungan penyusunan panduan ini **tidak** menjalankan uji ini di Oracle.

- [ ] `http://IP_PUBLIK` atau `https://domain-anda` membuka halaman **SPN PDF | Gabungkan Banyak PDF**.
- [ ] Indikator worker menjadi **Worker siap** dalam beberapa detik.
- [ ] `systemctl is-active nginx php8.3-fpm spn-pdf-worker` bernilai `active` (sesuaikan versi PHP).
- [ ] Unggah **2 PDF kecil**, atur urutan, klik **Gabungkan PDF**, status selesai, lalu **Unduh hasil PDF**.
- [ ] Berkas hasil terbuka dan urutan halaman sesuai.
- [ ] `curl -I http://IP/../config.php` atau akses `http://IP/config.php` **tidak** menampilkan sumber PHP (`config.php` di luar `public/`).
- [ ] Folder `storage/jobs` tidak bisa diunduh lewat URL.
- [ ] Jika Basic Auth aktif, browser meminta username/password.
- [ ] Jika domain ada: HTTPS valid, HTTP dialihkan ke HTTPS.
- [ ] Restart VM (`sudo reboot`), lalu worker kembali **siap** dan halaman terbuka.
- [ ] Mode Seimbang hanya aktif jika `gs` terpasang.

Jika worker tidak siap:

```bash
sudo systemctl status spn-pdf-worker --no-pager
journalctl -u spn-pdf-worker -n 50 --no-pager
ls -l /var/www/spn-pdf/storage/worker.heartbeat
```

Jika unggah gagal, cek `upload_max_filesize` / `post_max_size` dan `client_max_body_size`.

Jika halaman timeout dari internet, ulangi langkah 3: security list **dan** `iptables`.

---

## Perintah inti (ringkas)

Di VM, setelah kode ada di `/var/www/spn-pdf` dan port 80/443 sudah dibuka di Console:

```bash
sudo bash /var/www/spn-pdf/deploy/oracle-setup.sh
sudo systemctl status spn-pdf-worker --no-pager
curl -I http://127.0.0.1/
```

HTTPS jika DNS sudah mengarah ke VM:

```bash
sudo apt-get install -y certbot python3-certbot-nginx
sudo certbot --nginx -d domain-anda
```

Kembali ke ikhtisar hosting: [HOSTING.md](./HOSTING.md).
