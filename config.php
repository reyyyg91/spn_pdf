<?php
declare(strict_types=1);

const SPN_STORAGE = __DIR__ . '/storage/jobs';
const SPN_HEARTBEAT = __DIR__ . '/storage/worker.heartbeat';
const SPN_MAX_FILES = 5000;
const SPN_MAX_FILE_BYTES = 250 * 1024 * 1024; // batas per berkas: 250 MB
const SPN_MAX_JOB_BYTES = 8 * 1024 * 1024 * 1024; // batas total: 8 GB
const SPN_MAX_SESSION_JOBS = 30;
const SPN_WORKER_STALE_SECONDS = 8;

function spn_json(array $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function spn_fail(string $message, int $code = 400): never {
    spn_json(['ok' => false, 'error' => $message], $code);
}

function spn_path(string $job): string {
    return SPN_STORAGE . '/' . $job;
}

function spn_id(string $id): bool {
    return (bool) preg_match('/^[a-f0-9]{32}$/D', $id);
}

function spn_read(string $file): array {
    $raw = @file_get_contents($file);
    $obj = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($obj) ? $obj : [];
}

function spn_write(string $file, array $value): bool {
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $payload = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
    if ($payload === false || file_put_contents($tmp, $payload, LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $file)) {
        if (is_file($file)) {
            @unlink($file);
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }
    }
    return true;
}

function spn_owned(string $job): string {
    if (!spn_id($job) || !in_array($job, $_SESSION['spn_jobs'] ?? [], true)) {
        spn_fail('Pekerjaan tidak ditemukan dalam sesi ini.', 403);
    }
    $path = spn_path($job);
    if (!is_dir($path)) {
        spn_fail('Pekerjaan tidak ditemukan.', 404);
    }
    return $path;
}

function spn_headers(): void {
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
}

function spn_clip(string $text, int $max): string {
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $max, 'UTF-8');
    }
    return substr($text, 0, $max);
}

function spn_has_ghostscript(): bool {
    $names = PHP_OS_FAMILY === 'Windows' ? ['gswin64c', 'gswin32c', 'gs'] : ['gs'];
    $path = getenv('PATH') ?: '';
    $exts = PHP_OS_FAMILY === 'Windows' ? ['.exe', '.bat', '.cmd', ''] : [''];
    foreach (explode(PATH_SEPARATOR, $path) as $dir) {
        $dir = trim($dir);
        if ($dir === '') {
            continue;
        }
        foreach ($names as $name) {
            foreach ($exts as $ext) {
                if (is_file($dir . DIRECTORY_SEPARATOR . $name . $ext)) {
                    return true;
                }
            }
        }
    }
    if (PHP_OS_FAMILY === 'Windows') {
        foreach (glob('C:\\Program Files\\gs\\gs*\\bin\\gswin64c.exe') ?: [] as $candidate) {
            if (is_file($candidate)) {
                return true;
            }
        }
    }
    return false;
}

function spn_worker_online(): bool {
    if (!is_file(SPN_HEARTBEAT)) {
        return false;
    }
    $mtime = @filemtime(SPN_HEARTBEAT);
    return is_int($mtime) && (time() - $mtime) <= SPN_WORKER_STALE_SECONDS;
}

function spn_public_status(array $status): array {
    $state = (string) ($status['state'] ?? '');
    $allowed = ['uploading', 'queued', 'processing', 'done', 'failed', 'cancelled'];
    if (!in_array($state, $allowed, true)) {
        $state = 'failed';
    }
    $percent = (int) ($status['percent'] ?? 0);
    $percent = max(0, min(100, $percent));
    $message = spn_clip((string) ($status['message'] ?? ''), 400);
    return ['state' => $state, 'percent' => $percent, 'message' => $message];
}

function spn_boot_payload(): array {
    return [
        'csrf' => $_SESSION['spn_csrf'],
        'limits' => [
            'max_files' => SPN_MAX_FILES,
            'max_file_bytes' => SPN_MAX_FILE_BYTES,
            'max_job_bytes' => SPN_MAX_JOB_BYTES,
        ],
        'ghostscript' => spn_has_ghostscript(),
        'worker_online' => spn_worker_online(),
    ];
}

function spn_remember_job(string $job): void {
    $jobs = $_SESSION['spn_jobs'] ?? [];
    $jobs[] = $job;
    if (count($jobs) > SPN_MAX_SESSION_JOBS) {
        $jobs = array_slice($jobs, -SPN_MAX_SESSION_JOBS);
    }
    $_SESSION['spn_jobs'] = array_values($jobs);
}
