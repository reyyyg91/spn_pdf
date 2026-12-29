<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';

ini_set('display_errors', '0');
ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', '1');
}
session_start();
if (empty($_SESSION['spn_init'])) {
    session_regenerate_id(true);
    $_SESSION['spn_init'] = true;
}
$_SESSION['spn_csrf'] ??= bin2hex(random_bytes(24));
$_SESSION['spn_jobs'] ??= [];
spn_headers();

$action = (string) ($_GET['action'] ?? '');

if ($action === 'download') {
    $job = (string) ($_GET['job'] ?? '');
    $dir = spn_owned($job);
    $status = spn_read($dir . '/status.json');
    $file = $dir . '/hasil.pdf';
    if (($status['state'] ?? '') !== 'done' || !is_file($file)) {
        spn_fail('PDF hasil belum tersedia.', 404);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="SPN_PDF_' . $job . '.pdf"');
    header('Content-Length: ' . (string) filesize($file));
    header('Cache-Control: private, no-store');
    readfile($file);
    exit;
}

if ($action === 'meta') {
    spn_json(['ok' => true] + spn_boot_payload());
}

if ($action === 'status') {
    $dir = spn_owned((string) ($_GET['job'] ?? ''));
    spn_json(['ok' => true, 'status' => spn_public_status(spn_read($dir . '/status.json'))]);
}

if ($action !== '') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        spn_fail('Metode tidak didukung.', 405);
    }
    $csrf = $_SERVER['HTTP_X_SPN_CSRF'] ?? ($_POST['csrf'] ?? '');
    if (!is_string($csrf) || !hash_equals($_SESSION['spn_csrf'], $csrf)) {
        spn_fail('Token keamanan tidak valid. Muat ulang halaman.', 403);
    }

    if ($action === 'create') {
        if (!is_dir(SPN_STORAGE) && !mkdir(SPN_STORAGE, 0700, true) && !is_dir(SPN_STORAGE)) {
            spn_fail('Folder penyimpanan tidak dapat dibuat.', 500);
        }
        $job = bin2hex(random_bytes(16));
        $dir = spn_path($job);
        if (!mkdir($dir, 0700) || !mkdir($dir . '/inputs', 0700)) {
            spn_fail('Gagal membuat pekerjaan.', 500);
        }
        spn_write($dir . '/manifest.json', ['files' => [], 'bytes' => 0, 'created_at' => time()]);
        spn_write($dir . '/status.json', ['state' => 'uploading', 'percent' => 0, 'message' => 'Mengunggah file']);
        spn_remember_job($job);
        spn_json(['ok' => true, 'job' => $job, 'max_file_bytes' => SPN_MAX_FILE_BYTES]);
    }

    if ($action === 'upload') {
        $dir = spn_owned((string) ($_POST['job'] ?? ''));
        $status = spn_read($dir . '/status.json');
        if (($status['state'] ?? '') !== 'uploading') {
            spn_fail('Unggah sudah ditutup.', 409);
        }
        if (!isset($_FILES['pdf']) || !is_array($_FILES['pdf'])) {
            spn_fail('Berkas PDF belum dipilih.');
        }
        $f = $_FILES['pdf'];
        if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            spn_fail('Gagal unggah. Periksa upload_max_filesize dan post_max_size di PHP (kode: ' . ($f['error'] ?? '-') . ').');
        }
        $size = (int) $f['size'];
        if ($size < 5 || $size > SPN_MAX_FILE_BYTES) {
            spn_fail('Ukuran satu PDF harus antara 5 byte dan 250 MB.');
        }
        $name = basename(str_replace('\\', '/', (string) ($f['name'] ?? 'file.pdf')));
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf') {
            spn_fail('Hanya file .pdf yang diperbolehkan.');
        }
        $src = (string) $f['tmp_name'];
        if (!is_uploaded_file($src)) {
            spn_fail('Unggahan tidak sah.');
        }
        $fh = fopen($src, 'rb');
        $header = $fh ? fread($fh, 1024) : '';
        if ($fh) {
            fclose($fh);
        }
        if (!is_string($header) || strpos($header, '%PDF-') === false) {
            spn_fail('Isi berkas bukan PDF yang valid.');
        }
        $lock = fopen($dir . '/manifest.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            spn_fail('Gagal mengunci pekerjaan.', 500);
        }
        $manifest = spn_read($dir . '/manifest.json');
        $files = $manifest['files'] ?? [];
        if (count($files) >= SPN_MAX_FILES || ($manifest['bytes'] ?? 0) + $size > SPN_MAX_JOB_BYTES) {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Batas jumlah file atau total ukuran terlampaui.');
        }
        $id = bin2hex(random_bytes(16));
        if (!move_uploaded_file($src, $dir . '/inputs/' . $id . '.pdf')) {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Tidak dapat menyimpan file.', 500);
        }
        $files[] = ['id' => $id, 'name' => spn_clip($name, 180), 'size' => $size];
        $manifest['files'] = $files;
        $manifest['bytes'] = ($manifest['bytes'] ?? 0) + $size;
        $ok = spn_write($dir . '/manifest.json', $manifest);
        flock($lock, LOCK_UN);
        fclose($lock);
        if (!$ok) {
            spn_fail('Gagal mencatat unggahan.', 500);
        }
        spn_json(['ok' => true, 'id' => $id, 'name' => $name]);
    }

    if ($action === 'finalize') {
        $dir = spn_owned((string) ($_POST['job'] ?? ''));
        $lock = fopen($dir . '/manifest.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            spn_fail('Gagal mengunci pekerjaan.', 500);
        }
        $status = spn_read($dir . '/status.json');
        if (($status['state'] ?? '') !== 'uploading') {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Pekerjaan sudah diproses.', 409);
        }
        $manifest = spn_read($dir . '/manifest.json');
        $files = $manifest['files'] ?? [];
        $order = json_decode((string) ($_POST['order'] ?? ''), true);
        if (!is_array($order) || count($order) < 2 || count($order) !== count($files)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Harus ada minimal dua PDF dan semua file harus terurut.');
        }
        $known = array_column($files, 'id');
        if (count(array_unique($order)) !== count($order) || array_diff($known, $order) || array_diff($order, $known)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Urutan file tidak valid.');
        }
        $mode = (string) ($_POST['mode'] ?? 'lossless');
        if (!in_array($mode, ['lossless', 'balanced', 'small'], true)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Mode kompresi tidak valid.');
        }
        if ($mode !== 'lossless' && !spn_has_ghostscript()) {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Ghostscript belum terpasang. Gunakan mode Kualitas asli atau instal Ghostscript.');
        }
        $manifest['order'] = $order;
        $manifest['mode'] = $mode;
        $ok = spn_write($dir . '/manifest.json', $manifest) && spn_write($dir . '/status.json', ['state' => 'queued', 'percent' => 0, 'message' => 'Menunggu worker Python']);
        flock($lock, LOCK_UN);
        fclose($lock);
        if (!$ok) {
            spn_fail('Gagal membuat antrean.', 500);
        }
        spn_json(['ok' => true]);
    }

    if ($action === 'cancel') {
        $dir = spn_owned((string) ($_POST['job'] ?? ''));
        $lock = fopen($dir . '/manifest.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            spn_fail('Gagal mengunci pekerjaan.', 500);
        }
        $status = spn_read($dir . '/status.json');
        $state = (string) ($status['state'] ?? '');
        if ($state === 'processing' || is_file($dir . '/claim.lock')) {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Pekerjaan sedang diproses dan tidak dapat dibatalkan.', 409);
        }
        if (!in_array($state, ['uploading', 'queued'], true)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            spn_fail('Pekerjaan ini tidak dapat dibatalkan.', 409);
        }
        $ok = spn_write($dir . '/status.json', ['state' => 'cancelled', 'percent' => 0, 'message' => 'Pekerjaan dibatalkan.']);
        flock($lock, LOCK_UN);
        fclose($lock);
        if (!$ok) {
            spn_fail('Gagal membatalkan pekerjaan.', 500);
        }
        spn_json(['ok' => true]);
    }

    spn_fail('Endpoint tidak ditemukan.', 404);
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path !== '/' && $path !== '/index.php') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Halaman tidak ditemukan.';
    exit;
}

$boot = spn_boot_payload();
$maxFilesLabel = number_format(SPN_MAX_FILES, 0, ',', '.');
$maxFileMb = (int) (SPN_MAX_FILE_BYTES / (1024 * 1024));
$maxJobGb = (int) (SPN_MAX_JOB_BYTES / (1024 * 1024 * 1024));
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="Gabungkan banyak berkas PDF menjadi satu file sesuai urutan yang Anda tentukan.">
    <title>SPN PDF | Gabungkan Banyak PDF</title>
    <link rel="icon" href="favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <a class="skip" href="#kerja">Langsung ke alat penggabung</a>
    <header class="site-header">
        <div class="wrap header-inner">
            <div class="brand">
                <img class="brand-mark" src="favicon.svg" width="40" height="40" alt="">
                <div>
                    <strong>SPN PDF</strong>
                    <span>Penggabung dokumen PDF</span>
                </div>
            </div>
            <p class="worker-pill" id="workerPill" data-online="<?= $boot['worker_online'] ? '1' : '0' ?>">
                <span class="dot" aria-hidden="true"></span>
                <span id="workerLabel"><?= $boot['worker_online'] ? 'Worker siap' : 'Worker belum berjalan' ?></span>
            </p>
        </div>
    </header>

    <main class="wrap" id="kerja">
        <section class="intro">
            <p class="kicker">Alat lokal untuk menyusun dokumen</p>
            <h1>Gabungkan PDF sesuai urutan Anda</h1>
            <p>Unggah minimal dua berkas, atur urutan halaman gabungan, pilih kualitas hasil, lalu unduh satu file PDF.</p>
        </section>

        <div class="banner hidden" id="banner" role="status"></div>

        <section class="panel" aria-labelledby="judul-unggah">
            <div class="panel-head">
                <div>
                    <p class="step">Langkah 1</p>
                    <h2 id="judul-unggah">Pilih dan urutkan PDF</h2>
                </div>
                <p class="limit-chip">Maks. <?= htmlspecialchars($maxFilesLabel, ENT_QUOTES, 'UTF-8') ?> file</p>
            </div>

            <div class="drop" id="drop" tabindex="0" role="button" aria-controls="picker" aria-describedby="dropHelp">
                <div class="drop-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 16V5"/><path d="M8 8.5 12 4.5 16 8.5"/><path d="M5 16.5v2A1.5 1.5 0 0 0 6.5 20h11a1.5 1.5 0 0 0 1.5-1.5v-2"/></svg>
                </div>
                <h3>Tarik dan lepas PDF di sini</h3>
                <p id="dropHelp">atau pilih beberapa file sekaligus dari perangkat Anda</p>
                <button class="btn btn-secondary" id="choose" type="button">Pilih file PDF</button>
                <input type="file" id="picker" accept=".pdf,application/pdf" multiple hidden>
                <p class="hint">Hanya PDF · maks. <?= $maxFileMb ?> MB per file · <?= $maxJobGb ?> GB total per pekerjaan</p>
            </div>

            <div class="notice hidden" id="rejectNotice" role="alert"></div>

            <div id="filearea" class="hidden">
                <div class="filetitle">
                    <div>
                        <strong id="count">0 file dipilih</strong>
                        <p id="totalSize">Total 0 B</p>
                    </div>
                    <button class="text-btn" id="clear" type="button">Hapus semua</button>
                </div>
                <p class="hint">File paling atas akan muncul pertama di PDF hasil. Geser baris atau gunakan tombol naik/turun.</p>
                <ol id="files" class="filelist" aria-label="Daftar PDF yang akan digabung"></ol>
            </div>
        </section>

        <section class="panel" aria-labelledby="judul-kualitas">
            <div class="panel-head">
                <div>
                    <p class="step">Langkah 2</p>
                    <h2 id="judul-kualitas">Pilih kualitas hasil</h2>
                </div>
            </div>
            <fieldset class="modes">
                <legend class="sr-only">Mode kompresi PDF</legend>
                <label>
                    <input type="radio" name="mode" value="lossless" checked>
                    <span class="mode">
                        <strong>Kualitas asli</strong>
                        <small>Menggabungkan halaman tanpa menurunkan kualitas. Cocok jika hasil harus tetap tajam.</small>
                    </span>
                </label>
                <label>
                    <input type="radio" name="mode" value="balanced" id="modeBalanced">
                    <span class="mode">
                        <strong>Seimbang</strong>
                        <small>Kompresi gambar sekitar 150 dpi. Memerlukan Ghostscript.</small>
                    </span>
                </label>
                <label>
                    <input type="radio" name="mode" value="small" id="modeSmall">
                    <span class="mode">
                        <strong>Ukuran kecil</strong>
                        <small>Kompresi lebih kuat sekitar 100 dpi. Gambar dapat kehilangan detail. Memerlukan Ghostscript.</small>
                    </span>
                </label>
            </fieldset>
            <p class="hint hidden" id="gsHint">Ghostscript tidak terdeteksi di server ini. Mode Seimbang dan Ukuran kecil dinonaktifkan.</p>

            <div class="actions">
                <div class="action-main">
                    <button id="start" class="btn btn-primary" type="button" disabled>Gabungkan PDF</button>
                    <button id="cancel" class="btn btn-ghost hidden" type="button">Batalkan</button>
                </div>
                <p class="hint" id="startHint">Pilih minimal 2 file PDF untuk mulai menggabungkan.</p>
            </div>

            <div id="progressarea" class="progress hidden" aria-live="polite">
                <div class="progress-top">
                    <strong id="status">Memulai...</strong>
                    <span id="percent">0%</span>
                </div>
                <div class="track" role="progressbar" aria-label="Kemajuan penggabungan" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="track">
                    <div id="bar"></div>
                </div>
                <p class="substatus" id="detail"></p>
                <div class="result-actions">
                    <a id="download" class="btn btn-success hidden" href="#">Unduh hasil PDF</a>
                    <button id="again" class="btn btn-secondary hidden" type="button">Gabungkan file lain</button>
                </div>
            </div>
        </section>
    </main>

    <footer class="site-footer">
        <div class="wrap">
            <p>SPN PDF memproses dokumen di server lokal Anda. Jangan membuka layanan ini ke internet publik tanpa autentikasi, kuota, dan proteksi tambahan.</p>
        </div>
    </footer>

    <script type="application/json" id="spn-boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) ?></script>
    <script src="assets/app.js"></script>
</body>
</html>
