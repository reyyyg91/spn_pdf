const $ = (id) => document.getElementById(id);

const bootEl = document.getElementById('spn-boot');
const boot = bootEl ? JSON.parse(bootEl.textContent) : {};
const limits = boot.limits || { max_files: 5000, max_file_bytes: 250 * 1024 * 1024, max_job_bytes: 8 * 1024 ** 3 };

let chosen = [];
let busy = false;
let currentJob = null;
let abortCtrl = null;
let dragFrom = null;
let metaTimer = null;

const picker = $('picker');
const drop = $('drop');

function formatSize(bytes) {
    if (bytes < 1024) return bytes.toLocaleString('id-ID') + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toLocaleString('id-ID', { maximumFractionDigits: 1 }) + ' KB';
    if (bytes < 1024 * 1024 * 1024) return (bytes / 1048576).toLocaleString('id-ID', { maximumFractionDigits: 2 }) + ' MB';
    return (bytes / 1073741824).toLocaleString('id-ID', { maximumFractionDigits: 2 }) + ' GB';
}

function totalBytes() {
    return chosen.reduce((sum, item) => sum + item.file.size, 0);
}

function showBanner(message, kind) {
    const banner = $('banner');
    banner.textContent = message;
    banner.className = 'banner ' + (kind || 'info');
    banner.classList.toggle('hidden', !message);
}

function showReject(messages) {
    const box = $('rejectNotice');
    if (!messages.length) {
        box.classList.add('hidden');
        box.textContent = '';
        return;
    }
    box.classList.remove('hidden');
    box.textContent = messages.join(' ');
}

function setWorkerState(online) {
    const pill = $('workerPill');
    pill.dataset.online = online ? '1' : '0';
    $('workerLabel').textContent = online ? 'Worker siap' : 'Worker belum berjalan';
}

function applyGhostscript(available) {
    const balanced = $('modeBalanced');
    const small = $('modeSmall');
    balanced.disabled = !available;
    small.disabled = !available;
    $('gsHint').classList.toggle('hidden', available);
    if (!available && document.querySelector('input[name="mode"]:checked')?.value !== 'lossless') {
        document.querySelector('input[name="mode"][value="lossless"]').checked = true;
    }
}

async function refreshMeta() {
    try {
        const res = await fetch('?action=meta', { cache: 'no-store' });
        const json = await res.json();
        if (!json.ok) return;
        setWorkerState(!!json.worker_online);
        applyGhostscript(!!json.ghostscript);
        if (!json.worker_online) {
            showBanner('Worker Python belum berjalan. Jalankan python worker.py agar penggabungan bisa diproses.', 'warn');
        } else if ($('banner').classList.contains('warn')) {
            showBanner('', '');
        }
    } catch {
        setWorkerState(false);
    }
}

function addFiles(items) {
    if (busy) return;
    const rejected = [];
    for (const file of items) {
        const isPdf = file.name.toLowerCase().endsWith('.pdf') || file.type === 'application/pdf';
        if (!isPdf) {
            rejected.push(file.name + ' dilewati karena bukan PDF.');
            continue;
        }
        if (file.size > limits.max_file_bytes) {
            rejected.push(file.name + ' melebihi ' + formatSize(limits.max_file_bytes) + '.');
            continue;
        }
        if (file.size < 5) {
            rejected.push(file.name + ' terlalu kecil atau kosong.');
            continue;
        }
        if (chosen.length >= limits.max_files) {
            rejected.push('Maksimal ' + limits.max_files.toLocaleString('id-ID') + ' file.');
            break;
        }
        chosen.push({ file, localId: crypto.randomUUID() });
    }
    showReject(rejected);
    render();
}

function render() {
    $('filearea').classList.toggle('hidden', !chosen.length);
    $('count').textContent = chosen.length.toLocaleString('id-ID') + ' file dipilih';
    $('totalSize').textContent = 'Total ' + formatSize(totalBytes());
    const canStart = !busy && chosen.length >= 2 && totalBytes() <= limits.max_job_bytes;
    $('start').disabled = !canStart;
    $('clear').disabled = busy;
    $('cancel').classList.toggle('hidden', !busy);
    $('choose').disabled = busy;
    drop.setAttribute('aria-disabled', busy ? 'true' : 'false');

    if (chosen.length < 2) {
        $('startHint').textContent = 'Pilih minimal 2 file PDF untuk mulai menggabungkan.';
    } else if (totalBytes() > limits.max_job_bytes) {
        $('startHint').textContent = 'Total ukuran melebihi ' + formatSize(limits.max_job_bytes) + '. Hapus beberapa file.';
    } else {
        $('startHint').textContent = chosen.length.toLocaleString('id-ID') + ' file siap digabung, total ' + formatSize(totalBytes()) + '.';
    }

    const list = $('files');
    const frag = document.createDocumentFragment();
    chosen.forEach((item, i) => {
        const li = document.createElement('li');
        li.draggable = !busy;
        li.dataset.index = String(i);

        const handle = document.createElement('span');
        handle.className = 'handle';
        handle.setAttribute('aria-hidden', 'true');
        handle.textContent = '⋮⋮';

        const num = document.createElement('span');
        num.className = 'number';
        num.textContent = String(i + 1).padStart(2, '0');

        const name = document.createElement('span');
        name.className = 'filename';
        name.textContent = item.file.name;
        name.title = item.file.name;

        const size = document.createElement('small');
        size.textContent = formatSize(item.file.size);

        const controls = document.createElement('div');
        controls.className = 'reorder';

        const up = document.createElement('button');
        up.type = 'button';
        up.textContent = '↑';
        up.title = 'Naikkan';
        up.setAttribute('aria-label', 'Naikkan ' + item.file.name);
        up.disabled = busy || i === 0;
        up.onclick = () => move(i, -1);

        const down = document.createElement('button');
        down.type = 'button';
        down.textContent = '↓';
        down.title = 'Turunkan';
        down.setAttribute('aria-label', 'Turunkan ' + item.file.name);
        down.disabled = busy || i === chosen.length - 1;
        down.onclick = () => move(i, 1);

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.textContent = '×';
        remove.title = 'Hapus';
        remove.setAttribute('aria-label', 'Hapus ' + item.file.name);
        remove.disabled = busy;
        remove.onclick = () => {
            chosen.splice(i, 1);
            render();
        };

        controls.append(up, down, remove);
        li.append(handle, num, name, size, controls);
        frag.append(li);
    });
    list.replaceChildren(frag);
}

function move(i, dir) {
    const j = i + dir;
    if (j < 0 || j >= chosen.length) return;
    [chosen[i], chosen[j]] = [chosen[j], chosen[i]];
    render();
}

function moveTo(from, to) {
    if (from === to || from < 0 || to < 0 || from >= chosen.length || to >= chosen.length) return;
    const [item] = chosen.splice(from, 1);
    chosen.splice(to, 0, item);
    render();
}

$('choose').onclick = () => picker.click();
picker.addEventListener('change', (e) => {
    addFiles(e.target.files);
    picker.value = '';
});

drop.addEventListener('click', (e) => {
    if (e.target.closest('button')) return;
    if (!busy) picker.click();
});
drop.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        if (!busy) picker.click();
    }
});
drop.addEventListener('dragover', (e) => {
    e.preventDefault();
    if (!busy) drop.classList.add('hover');
});
drop.addEventListener('dragleave', () => drop.classList.remove('hover'));
drop.addEventListener('drop', (e) => {
    e.preventDefault();
    drop.classList.remove('hover');
    addFiles(e.dataTransfer.files);
});

$('files').addEventListener('dragstart', (e) => {
    const li = e.target.closest('li');
    if (!li || busy) return;
    dragFrom = Number(li.dataset.index);
    li.classList.add('dragging');
    e.dataTransfer.effectAllowed = 'move';
});
$('files').addEventListener('dragend', (e) => {
    const li = e.target.closest('li');
    if (li) li.classList.remove('dragging');
    dragFrom = null;
});
$('files').addEventListener('dragover', (e) => {
    e.preventDefault();
});
$('files').addEventListener('drop', (e) => {
    e.preventDefault();
    const li = e.target.closest('li');
    if (!li || dragFrom === null) return;
    moveTo(dragFrom, Number(li.dataset.index));
});

$('clear').onclick = () => {
    if (busy || !chosen.length) return;
    if ($('clear').dataset.confirm !== '1') {
        $('clear').dataset.confirm = '1';
        $('clear').textContent = 'Klik lagi untuk menghapus';
        setTimeout(() => {
            $('clear').dataset.confirm = '0';
            $('clear').textContent = 'Hapus semua';
        }, 3000);
        return;
    }
    chosen = [];
    $('clear').dataset.confirm = '0';
    $('clear').textContent = 'Hapus semua';
    showReject([]);
    render();
};

async function api(action, data, signal) {
    const res = await fetch('?action=' + action, {
        method: 'POST',
        headers: { 'X-SPN-CSRF': boot.csrf },
        body: data,
        signal,
    });
    let json;
    try {
        json = await res.json();
    } catch {
        throw Error('Server tidak mengembalikan JSON. Periksa batas unggahan PHP dan konfigurasi server.');
    }
    if (!res.ok || !json.ok) throw Error(json.error || 'Terjadi kesalahan server.');
    return json;
}

function update(label, percent, detail = '') {
    $('status').textContent = label;
    $('percent').textContent = percent + '%';
    $('bar').style.width = percent + '%';
    $('track').setAttribute('aria-valuenow', String(percent));
    $('detail').textContent = detail;
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function cancelJob() {
    if (!busy) return;
    if (abortCtrl) abortCtrl.abort();
    if (currentJob) {
        try {
            const fd = new FormData();
            fd.append('job', currentJob);
            await api('cancel', fd);
        } catch {
            // Pembatalan sisi klien tetap dilanjutkan meski server menolak, misalnya saat sudah diproses.
        }
    }
}

$('cancel').onclick = () => {
    cancelJob();
};

$('again').onclick = () => {
    $('progressarea').classList.add('hidden');
    $('download').classList.add('hidden');
    $('again').classList.add('hidden');
    update('Memulai...', 0, '');
    chosen = [];
    render();
    drop.focus();
};

$('start').onclick = async () => {
    if (busy || chosen.length < 2) return;
    if (totalBytes() > limits.max_job_bytes) {
        showBanner('Total ukuran melebihi batas pekerjaan.', 'error');
        return;
    }

    busy = true;
    abortCtrl = new AbortController();
    currentJob = null;
    render();
    $('progressarea').classList.remove('hidden');
    $('download').classList.add('hidden');
    $('again').classList.add('hidden');
    showBanner('', '');

    try {
        update('Membuat pekerjaan', 0);
        const created = await api('create', new FormData(), abortCtrl.signal);
        currentJob = created.job;
        const order = [];
        for (let i = 0; i < chosen.length; i++) {
            update('Mengunggah PDF', Math.floor((i / chosen.length) * 65), `${i + 1} dari ${chosen.length}: ${chosen[i].file.name}`);
            const fd = new FormData();
            fd.append('job', currentJob);
            fd.append('pdf', chosen[i].file, chosen[i].file.name);
            const response = await api('upload', fd, abortCtrl.signal);
            order.push(response.id);
        }
        const fd = new FormData();
        fd.append('job', currentJob);
        fd.append('order', JSON.stringify(order));
        fd.append('mode', document.querySelector('input[name="mode"]:checked').value);
        await api('finalize', fd, abortCtrl.signal);
        update('Menunggu proses Python', 65, 'Biarkan halaman ini terbuka untuk memantau kemajuan.');

        let queuedAt = Date.now();
        let misses = 0;
        while (true) {
            if (abortCtrl.signal.aborted) throw Error('Dibatalkan.');
            await sleep(1500);
            let json;
            try {
                const res = await fetch('?action=status&job=' + encodeURIComponent(currentJob), { cache: 'no-store', signal: abortCtrl.signal });
                json = await res.json();
                misses = 0;
            } catch (err) {
                if (abortCtrl.signal.aborted) throw Error('Dibatalkan.');
                misses += 1;
                if (misses >= 5) throw Error('Gagal membaca status pekerjaan. Periksa koneksi ke server.');
                continue;
            }
            if (!json.ok) throw Error(json.error || 'Gagal membaca status.');
            const s = json.status;
            if (s.state === 'queued' && Date.now() - queuedAt > 12000) {
                update('Menunggu worker Python', 65, 'Worker belum mengambil pekerjaan. Pastikan python worker.py sedang berjalan.');
            } else {
                const label = s.state === 'done' ? 'PDF berhasil digabung'
                    : s.state === 'failed' ? 'Pemrosesan gagal'
                    : s.state === 'cancelled' ? 'Pekerjaan dibatalkan'
                    : s.state === 'queued' ? 'Menunggu worker Python'
                    : 'Menggabungkan PDF';
                update(label, s.state === 'done' ? 100 : 65 + Math.round((s.percent || 0) * 0.35), s.message || '');
            }
            if (s.state === 'failed') throw Error(s.message || 'Proses gagal.');
            if (s.state === 'cancelled') throw Error('Pekerjaan dibatalkan.');
            if (s.state === 'done') {
                $('download').href = '?action=download&job=' + encodeURIComponent(currentJob);
                $('download').classList.remove('hidden');
                $('again').classList.remove('hidden');
                showBanner('PDF berhasil digabung. Unduh hasil sebelum menutup halaman.', 'ok');
                break;
            }
        }
    } catch (e) {
        const message = e.name === 'AbortError' ? 'Pekerjaan dibatalkan.' : e.message;
        update('Terjadi kesalahan', 0, message);
        showBanner(message, 'error');
        if (currentJob && message !== 'Pekerjaan dibatalkan.') {
            try {
                const fd = new FormData();
                fd.append('job', currentJob);
                await api('cancel', fd);
            } catch {
                // Job mungkin sudah masuk antrean atau sedang diproses.
            }
        }
    } finally {
        busy = false;
        abortCtrl = null;
        render();
    }
};

applyGhostscript(!!boot.ghostscript);
setWorkerState(!!boot.worker_online);
if (!boot.worker_online) {
    showBanner('Worker Python belum berjalan. Jalankan python worker.py agar penggabungan bisa diproses.', 'warn');
}
render();
refreshMeta();
metaTimer = setInterval(refreshMeta, 5000);
window.addEventListener('beforeunload', () => {
    if (metaTimer) clearInterval(metaTimer);
});
