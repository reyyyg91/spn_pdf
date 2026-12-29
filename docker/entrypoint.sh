#!/bin/sh
set -e
cd /app
mkdir -p storage/jobs
# Volume Railway/Docker di-mount saat runtime; pastikan direktori ada dan bisa ditulis.
chmod u+rwx storage storage/jobs 2>/dev/null || true

python3 worker.py &
WPID=$!
trap 'kill "$WPID" 2>/dev/null || true; exit 0' INT TERM

PORT="${PORT:-8000}"
exec php \
  -d upload_max_filesize=256M \
  -d post_max_size=260M \
  -d max_execution_time=300 \
  -d memory_limit=512M \
  -S "0.0.0.0:${PORT}" \
  -t public
