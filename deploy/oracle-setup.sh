#!/usr/bin/env bash
# Setup SPN PDF on Ubuntu (Oracle Cloud Always Free or similar VPS).
# Idempotent. Does not contain passwords. Does not run Certbot.
# Usage (from the project root, after code is on the VM):
#   sudo bash deploy/oracle-setup.sh
# Optional environment:
#   APP_ROOT=/var/www/spn-pdf
#   SERVER_NAME=_
#   INSTALL_GHOSTSCRIPT=1
#   OPEN_FIREWALL=1
#   SPN_BASIC_AUTH_USER=spn
#   SPN_BASIC_AUTH_PASS=   # if empty and USER is set, password is prompted

set -euo pipefail

if [[ "${EUID}" -ne 0 ]]; then
  echo "Jalankan sebagai root: sudo bash deploy/oracle-setup.sh" >&2
  exit 1
fi

if [[ ! -f /etc/os-release ]]; then
  echo "Tidak dapat mendeteksi OS." >&2
  exit 1
fi
# shellcheck source=/dev/null
. /etc/os-release
if [[ "${ID:-}" != "ubuntu" ]]; then
  echo "Skrip ini hanya untuk Ubuntu. OS terdeteksi: ${ID:-unknown}" >&2
  exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
APP_ROOT="${APP_ROOT:-/var/www/spn-pdf}"
SERVER_NAME="${SERVER_NAME:-_}"
INSTALL_GHOSTSCRIPT="${INSTALL_GHOSTSCRIPT:-1}"
OPEN_FIREWALL="${OPEN_FIREWALL:-1}"
SITE_NAME="spn-pdf"
NGINX_AVAIL="/etc/nginx/sites-available/${SITE_NAME}"
NGINX_ENABLED="/etc/nginx/sites-enabled/${SITE_NAME}"
WORKER_UNIT="/etc/systemd/system/spn-pdf-worker.service"
HTPASSWD_FILE="/etc/nginx/spn-pdf.htpasswd"

need_cmd() {
  command -v "$1" >/dev/null 2>&1
}

echo "==> Memasang paket Ubuntu"
export DEBIAN_FRONTEND=noninteractive
apt-get update
PKGS=(nginx php-fpm php-cli php-mbstring php-xml python3 python3-venv python3-pip curl ca-certificates rsync)
if [[ "${INSTALL_GHOSTSCRIPT}" == "1" ]]; then
  PKGS+=(ghostscript)
fi
if [[ -n "${SPN_BASIC_AUTH_USER:-}" ]]; then
  PKGS+=(apache2-utils)
fi
apt-get install -y "${PKGS[@]}"

if [[ ! -f "${REPO_ROOT}/public/index.php" || ! -f "${REPO_ROOT}/worker.py" ]]; then
  echo "Tidak menemukan public/index.php dan worker.py di ${REPO_ROOT}" >&2
  exit 1
fi

echo "==> Menyiapkan ${APP_ROOT}"
mkdir -p "${APP_ROOT}"
if [[ "$(readlink -f "${REPO_ROOT}")" != "$(readlink -f "${APP_ROOT}")" ]]; then
  rsync -a \
    --exclude '.venv/' \
    --exclude '__pycache__/' \
    --exclude 'storage/jobs/' \
    --exclude 'storage/worker.heartbeat' \
    "${REPO_ROOT}/" "${APP_ROOT}/"
fi

mkdir -p "${APP_ROOT}/storage/jobs"
if [[ ! -f "${APP_ROOT}/storage/jobs/.gitkeep" ]]; then
  touch "${APP_ROOT}/storage/jobs/.gitkeep"
fi

echo "==> Virtualenv Python + PyMuPDF"
if [[ ! -x "${APP_ROOT}/.venv/bin/python" ]]; then
  python3 -m venv "${APP_ROOT}/.venv"
fi
"${APP_ROOT}/.venv/bin/pip" install --upgrade pip
"${APP_ROOT}/.venv/bin/pip" install -r "${APP_ROOT}/requirements.txt"
"${APP_ROOT}/.venv/bin/python" -c "import pymupdf"

PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
PHP_FPM_SERVICE="php${PHP_VER}-fpm"
systemctl enable --now "${PHP_FPM_SERVICE}"
PHP_SOCK="/run/php/php${PHP_VER}-fpm.sock"
if [[ ! -S "${PHP_SOCK}" ]]; then
  PHP_SOCK="$(ls /run/php/php*-fpm.sock 2>/dev/null | head -n 1 || true)"
fi
if [[ -z "${PHP_SOCK}" ]]; then
  echo "Socket PHP-FPM tidak ditemukan di /run/php" >&2
  exit 1
fi

echo "==> Drop-in php.ini untuk PHP ${PHP_VER}"
PHP_INI_BODY="$(cat <<'EOF'
file_uploads=On
upload_max_filesize=256M
post_max_size=260M
max_execution_time=300
max_input_time=300
memory_limit=512M
EOF
)"
install -d "/etc/php/${PHP_VER}/fpm/conf.d" "/etc/php/${PHP_VER}/cli/conf.d"
printf '%s\n' "${PHP_INI_BODY}" > "/etc/php/${PHP_VER}/fpm/conf.d/99-spn-pdf.ini"
printf '%s\n' "${PHP_INI_BODY}" > "/etc/php/${PHP_VER}/cli/conf.d/99-spn-pdf.ini"

echo "==> Hak akses"
chown -R root:www-data "${APP_ROOT}"
find "${APP_ROOT}" -type d -exec chmod 755 {} \;
find "${APP_ROOT}" -type f -exec chmod 644 {} \;
chmod 755 "${APP_ROOT}/worker.py" || true
if [[ -d "${APP_ROOT}/.venv/bin" ]]; then
  chmod -R a+rX "${APP_ROOT}/.venv"
  find "${APP_ROOT}/.venv/bin" -type f -exec chmod 755 {} \;
fi
if [[ -f "${APP_ROOT}/deploy/oracle-setup.sh" ]]; then
  chmod 755 "${APP_ROOT}/deploy/oracle-setup.sh"
fi
chown -R www-data:www-data "${APP_ROOT}/storage"
chmod 750 "${APP_ROOT}/storage" "${APP_ROOT}/storage/jobs"

AUTH_LINES=""
if [[ -n "${SPN_BASIC_AUTH_USER:-}" ]]; then
  echo "==> HTTP Basic Auth untuk pengguna ${SPN_BASIC_AUTH_USER}"
  if [[ -n "${SPN_BASIC_AUTH_PASS:-}" ]]; then
    printf '%s\n' "${SPN_BASIC_AUTH_PASS}" | htpasswd -iB -c "${HTPASSWD_FILE}" "${SPN_BASIC_AUTH_USER}"
  else
    if [[ ! -t 0 ]]; then
      echo "Set SPN_BASIC_AUTH_PASS atau jalankan skrip di terminal agar password bisa diminta." >&2
      exit 1
    fi
    htpasswd -c "${HTPASSWD_FILE}" "${SPN_BASIC_AUTH_USER}"
  fi
  chown root:www-data "${HTPASSWD_FILE}"
  chmod 640 "${HTPASSWD_FILE}"
  AUTH_LINES=$'    auth_basic "SPN PDF";\n    auth_basic_user_file /etc/nginx/spn-pdf.htpasswd;'
elif [[ -f "${HTPASSWD_FILE}" ]]; then
  AUTH_LINES=$'    auth_basic "SPN PDF";\n    auth_basic_user_file /etc/nginx/spn-pdf.htpasswd;'
fi

echo "==> Konfigurasi Nginx"
if [[ -f "${NGINX_AVAIL}" ]] && grep -q "ssl_certificate" "${NGINX_AVAIL}"; then
  echo "Nginx ${NGINX_AVAIL} sudah berisi sertifikat TLS; berkas tidak ditimpa."
else
  cat > "${NGINX_AVAIL}" <<EOF
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name ${SERVER_NAME};

    root ${APP_ROOT}/public;
    index index.php;

    client_max_body_size 260m;
    client_body_timeout 300s;

    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Referrer-Policy no-referrer always;
${AUTH_LINES}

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
fi

ln -sfn "${NGINX_AVAIL}" "${NGINX_ENABLED}"
rm -f /etc/nginx/sites-enabled/default
nginx -t

echo "==> systemd worker"
cat > "${WORKER_UNIT}" <<EOF
[Unit]
Description=SPN PDF worker
After=network.target

[Service]
Type=simple
WorkingDirectory=${APP_ROOT}
ExecStart=${APP_ROOT}/.venv/bin/python ${APP_ROOT}/worker.py
Restart=always
RestartSec=3
User=www-data
Group=www-data
Nice=5

[Install]
WantedBy=multi-user.target
EOF

systemctl daemon-reload
systemctl enable --now "${PHP_FPM_SERVICE}" nginx
systemctl restart "${PHP_FPM_SERVICE}"
systemctl reload nginx
systemctl enable --now spn-pdf-worker
systemctl restart spn-pdf-worker

if [[ "${OPEN_FIREWALL}" == "1" ]]; then
  echo "==> Membuka TCP 80/443 di iptables instance"
  if need_cmd iptables; then
    for port in 80 443; do
      if ! iptables -C INPUT -m state --state NEW -p tcp --dport "${port}" -j ACCEPT >/dev/null 2>&1; then
        iptables -I INPUT 1 -m state --state NEW -p tcp --dport "${port}" -j ACCEPT
      fi
    done
    if need_cmd netfilter-persistent; then
      netfilter-persistent save
    elif [[ -d /etc/iptables ]]; then
      iptables-save > /etc/iptables/rules.v4
    else
      apt-get install -y iptables-persistent
      netfilter-persistent save
    fi
  fi
fi

echo
echo "Selesai. Cek:"
echo "  systemctl is-active nginx ${PHP_FPM_SERVICE} spn-pdf-worker"
echo "  curl -I http://127.0.0.1/"
echo
echo "Langkah yang masih harus Anda lakukan:"
echo "  1. Buka port 80/443 di Security List VCN (Console Oracle)."
echo "  2. Jika ada domain, arahkan DNS lalu: sudo certbot --nginx -d DOMAIN"
echo "  3. Jangan bagikan URL publik tanpa HTTPS dan pembatasan akses."
echo "  4. Ikuti checklist di docs/ORACLE.md"
