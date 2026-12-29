# SPN PDF — satu kontainer: PHP (web) + Python worker (PyMuPDF)
FROM php:8.3-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        python3 \
        python3-pip \
        ghostscript \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY requirements.txt .
RUN pip3 install --no-cache-dir --break-system-packages -r requirements.txt

COPY config.php worker.py ./
COPY public ./public
COPY storage/jobs/.gitkeep ./storage/jobs/
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

ENV PORT=8000
EXPOSE 8000

# Jangan pakai instruksi VOLUME: builder Railway menolaknya.
# Persistensi: docker run -v ...:/app/storage, atau volume Railway di-mount ke /app/storage.
RUN mkdir -p /app/storage/jobs

CMD ["/entrypoint.sh"]