#!/usr/bin/env python3
"""SPN PDF worker (PyMuPDF). Run separately from PHP."""
import argparse
import json
import os
import shutil
import subprocess
import sys
import time
from pathlib import Path

try:
    import pymupdf
except ImportError:
    print('Modul PyMuPDF belum ada: python -m pip install -r requirements.txt', file=sys.stderr)
    sys.exit(1)

ROOT = Path(__file__).resolve().parent
JOBS = ROOT / 'storage' / 'jobs'
HEARTBEAT = ROOT / 'storage' / 'worker.heartbeat'


def atomic_json(path: Path, data: dict):
    temp = path.with_name(path.name + f'.{os.getpid()}.tmp')
    with temp.open('w', encoding='utf-8') as f:
        json.dump(data, f, ensure_ascii=False, indent=2)
        f.flush()
        os.fsync(f.fileno())
    temp.replace(path)


def read_json(path: Path):
    with path.open(encoding='utf-8') as f:
        return json.load(f)


def progress(job: Path, state: str, percent: int, message: str):
    atomic_json(job / 'status.json', {'state': state, 'percent': percent, 'message': message})


def beat():
    HEARTBEAT.parent.mkdir(parents=True, exist_ok=True)
    HEARTBEAT.write_text(str(int(time.time())), encoding='utf-8')


def format_size(num_bytes: int) -> str:
    if num_bytes < 1024:
        return f'{num_bytes} B'
    if num_bytes < 1024 * 1024:
        return f'{num_bytes / 1024:.1f} KB'
    if num_bytes < 1024 * 1024 * 1024:
        return f'{num_bytes / (1024 * 1024):.2f} MB'
    return f'{num_bytes / (1024 * 1024 * 1024):.2f} GB'


def public_error(exc: Exception) -> str:
    if isinstance(exc, (ValueError, FileNotFoundError, RuntimeError)):
        message = str(exc).replace(str(ROOT), '').strip()
        return message[:400] or 'Pemrosesan gagal.'
    return 'Pemrosesan gagal. Periksa berkas PDF lalu coba lagi.'


def ghostscript_bin() -> str | None:
    return shutil.which('gs') or shutil.which('gswin64c') or shutil.which('gswin32c')


def merge(job: Path):
    manifest = read_json(job / 'manifest.json')
    by_id = {item['id']: item for item in manifest['files']}
    order = manifest['order']
    if len(order) < 2 or len(set(order)) != len(order) or set(order) != set(by_id):
        raise ValueError('Manifest urutan tidak valid.')
    mode = manifest.get('mode', 'lossless')
    if mode not in ('lossless', 'balanced', 'small'):
        raise ValueError('Mode kompresi tidak dikenal.')
    gs = ghostscript_bin()
    if mode != 'lossless' and not gs:
        raise RuntimeError('Ghostscript belum terpasang. Gunakan mode Kualitas asli atau instal Ghostscript.')

    temp_out = job / 'gabungan.tmp.pdf'
    final_out = job / 'hasil.pdf'
    try:
        output = pymupdf.open()
        count_pages = 0
        try:
            for i, uid in enumerate(order, 1):
                source = job / 'inputs' / (uid + '.pdf')
                if not source.is_file():
                    raise FileNotFoundError('PDF masukan hilang: ' + by_id[uid]['name'])
                with pymupdf.open(source) as current:
                    if current.needs_pass:
                        raise ValueError('PDF terenkripsi memerlukan penghapusan kata sandi lebih dahulu: ' + by_id[uid]['name'])
                    if not current.is_pdf or current.page_count == 0:
                        raise ValueError('PDF tidak valid atau tanpa halaman: ' + by_id[uid]['name'])
                    output.insert_pdf(current, links=True, annots=True)
                    count_pages += current.page_count
                if i == len(order) or i % max(1, len(order) // 100) == 0:
                    progress(job, 'processing', min(88, int(i / len(order) * 88)),
                             f'Menggabungkan file {i:,}/{len(order):,} ({count_pages:,} halaman)')
                    beat()
            output.save(str(temp_out), garbage=4, deflate=True, deflate_images=True,
                        deflate_fonts=True, use_objstms=1)
        finally:
            output.close()
        if mode == 'lossless':
            os.replace(temp_out, final_out)
        else:
            progress(job, 'processing', 90, 'Mengoptimalkan ukuran PDF menggunakan Ghostscript')
            beat()
            dpi = '150' if mode == 'balanced' else '100'
            command = [gs, '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.6',
                       '-dBATCH', '-dNOPAUSE', '-dSAFER', '-dAutoRotatePages=/None',
                       '-dDetectDuplicateImages=true', '-dCompressFonts=true',
                       '-dDownsampleColorImages=true', '-dColorImageDownsampleType=/Bicubic',
                       f'-dColorImageResolution={dpi}',
                       '-dDownsampleGrayImages=true', '-dGrayImageDownsampleType=/Bicubic',
                       f'-dGrayImageResolution={dpi}',
                       '-dDownsampleMonoImages=true', f'-dMonoImageResolution={dpi}',
                       '-sOutputFile=' + str(final_out), str(temp_out)]
            completed = subprocess.run(command, capture_output=True, text=True, timeout=7200)
            if completed.returncode != 0:
                raise RuntimeError('Ghostscript gagal memproses PDF.')
            if final_out.stat().st_size >= temp_out.stat().st_size:
                os.replace(temp_out, final_out)
            else:
                temp_out.unlink(missing_ok=True)
        with pymupdf.open(final_out) as verified:
            if verified.page_count != count_pages:
                raise RuntimeError('Verifikasi halaman gagal. Hasil tidak lengkap.')
        progress(job, 'done', 100,
                 f'Selesai: {len(order):,} PDF, {count_pages:,} halaman, {format_size(final_out.stat().st_size)}')
    finally:
        temp_out.unlink(missing_ok=True)


def valid_job_dir(job: Path) -> bool:
    return job.is_dir() and len(job.name) == 32 and all(c in '0123456789abcdef' for c in job.name)


def recover_interrupted():
    if not JOBS.exists():
        return
    for job in JOBS.iterdir():
        if not valid_job_dir(job):
            continue
        try:
            status = read_json(job / 'status.json')
        except (OSError, ValueError):
            continue
        if status.get('state') == 'processing':
            (job / 'hasil.pdf').unlink(missing_ok=True)
            (job / 'claim.lock').unlink(missing_ok=True)
            progress(job, 'failed', 0, 'Pemrosesan terhenti karena worker berhenti. Jalankan penggabungan lagi.')


def claim_job(job: Path) -> bool:
    lockfile = job / 'claim.lock'
    try:
        fd = os.open(str(lockfile), os.O_CREAT | os.O_EXCL | os.O_WRONLY)
        os.close(fd)
        return True
    except FileExistsError:
        return False


def scan_once():
    JOBS.mkdir(parents=True, exist_ok=True)
    beat()
    for job in sorted(JOBS.iterdir(), key=lambda p: p.stat().st_mtime):
        if not valid_job_dir(job):
            continue
        try:
            status = read_json(job / 'status.json')
        except (OSError, ValueError):
            continue
        if status.get('state') != 'queued':
            continue
        if not claim_job(job):
            continue
        try:
            status = read_json(job / 'status.json')
        except (OSError, ValueError):
            (job / 'claim.lock').unlink(missing_ok=True)
            continue
        if status.get('state') != 'queued':
            (job / 'claim.lock').unlink(missing_ok=True)
            continue
        progress(job, 'processing', 0, 'Worker Python mulai menggabungkan PDF')
        try:
            merge(job)
        except Exception as exc:
            (job / 'hasil.pdf').unlink(missing_ok=True)
            progress(job, 'failed', 0, public_error(exc))
        finally:
            (job / 'claim.lock').unlink(missing_ok=True)
        return True
    return False


def main():
    parser = argparse.ArgumentParser(description='SPN PDF merge worker')
    parser.add_argument('--once', action='store_true', help='Proses maksimal satu job kemudian keluar')
    parser.add_argument('--interval', type=float, default=2, help='Interval pemeriksaan antrean (detik)')
    args = parser.parse_args()
    recover_interrupted()
    if args.once:
        scan_once()
        return
    print('SPN PDF worker berjalan. Ctrl+C untuk berhenti.', flush=True)
    try:
        while True:
            if not scan_once():
                time.sleep(max(0.5, args.interval))
            beat()
    except KeyboardInterrupt:
        print('\nWorker dihentikan.')
        HEARTBEAT.unlink(missing_ok=True)


if __name__ == '__main__':
    main()
