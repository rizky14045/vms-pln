{{-- Kirim data user ke VaultSite (super-admin): otomatis pakai foto folder IMPORT FOTO, modal upload kalau tidak ada --}}
@role('super-admin')
@if (!empty($deviceSendFolderError))
<div class="fixed bottom-4 right-4 z-40 px-4 py-3 rounded-lg text-sm text-white shadow" style="background-color:#fd7e14; max-width: 420px;">
    Foto otomatis tidak aktif: {{ $deviceSendFolderError }}. Tombol hanya bisa dipakai dengan upload manual.
</div>
@endif
<div id="deviceSendModal" class="hidden fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
    <div style="max-width: 460px" class="bg-white dark:bg-neutral-800 rounded-xl shadow-lg w-full p-6">
        <h3 class="text-lg font-semibold mb-1">Kirim ke Server</h3>
        <p class="text-sm text-gray-500 mb-4">
            <span id="deviceSendName" class="font-medium text-gray-800 dark:text-gray-100"></span>
            · Kartu <span id="deviceSendCard"></span>
        </p>

        <form id="deviceSendForm">
            <p id="deviceSendReason" class="hidden text-sm mb-3" style="color:#fd7e14;"></p>
            <label class="block text-sm font-medium mb-1">Foto wajah (JPG / PNG)</label>
            <input type="file" id="deviceSendFile" name="person_image" accept="image/jpeg,image/png" required
                class="block w-full text-sm border rounded px-3 py-2">
            <img id="deviceSendPreview" class="hidden mt-3 rounded border" style="max-height: 220px; margin-left:auto; margin-right:auto;" alt="Preview foto">

            <p id="deviceSendResult" class="hidden text-sm mt-3 mb-0"></p>

            <div class="flex justify-end gap-2 mt-5">
                <button type="button" id="deviceSendCancel" class="px-4 py-2 rounded-md bg-gray-300 text-gray-800">Tutup</button>
                <button type="submit" id="deviceSendSubmit" style="background-color: #007BFF;" class="px-4 py-2 rounded-md text-white">Kirim</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('deviceSendModal');
    const form = document.getElementById('deviceSendForm');
    const fileInput = document.getElementById('deviceSendFile');
    const preview = document.getElementById('deviceSendPreview');
    const result = document.getElementById('deviceSendResult');
    const submitBtn = document.getElementById('deviceSendSubmit');
    const cancelBtn = document.getElementById('deviceSendCancel');
    const baseUrl = @json(url('/device-resync'));
    const csrf = @json(csrf_token());
    let currentUserId = null;
    let sending = false;

    function showResult(text, ok) {
        result.textContent = text;
        result.style.color = ok ? '#198754' : '#dc3545';
        result.classList.remove('hidden');
    }

    function close() {
        if (sending) return;
        modal.classList.add('hidden');
    }

    function cellsOf(userId) {
        return document.querySelectorAll('.device-send-cell[data-user-id="' + userId + '"]');
    }

    function markSuccess(userId) {
        cellsOf(userId).forEach(function (cell) {
            cell.innerHTML = '<span style="background-color: rgb(20, 216, 53)" class="px-2 py-1 text-white rounded-full text-xs">Terkirim</span>';
        });
    }

    function markFailed(userId, text) {
        cellsOf(userId).forEach(function (cell) {
            const b = cell.querySelector('.device-send-btn');
            const p = cell.querySelector('.device-send-error');
            if (b) { b.disabled = false; b.textContent = b.dataset.hasPhoto === '1' ? 'Kirim Ulang' : 'Upload & Kirim'; b.style.backgroundColor = '#dc3545'; }
            if (p) { p.textContent = text.length > 80 ? text.slice(0, 77) + '...' : text; p.classList.remove('hidden'); }
        });
    }

    // Kirim satu user. file = null -> server ambil foto otomatis dari folder IMPORT FOTO.
    async function send(userId, file) {
        const body = new FormData();
        if (file) body.append('person_image', file);
        const res = await fetch(baseUrl + '/' + userId, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: body,
        });
        const data = await res.json().catch(() => ({}));
        if (res.status === 422 && data.errors) {
            return { ok: false, step: 'validasi', text: Object.values(data.errors).flat().join(' ') };
        }
        if (data.status) return { ok: true };
        return { ok: false, step: data.step, text: 'Gagal (' + (data.step || 'HTTP ' + res.status) + '): ' + (data.message || 'Terjadi kesalahan.') };
    }

    function openModal(btn, reason) {
        currentUserId = btn.dataset.userId;
        document.getElementById('deviceSendName').textContent = btn.dataset.name;
        document.getElementById('deviceSendCard').textContent = btn.dataset.card;
        const reasonEl = document.getElementById('deviceSendReason');
        reasonEl.textContent = reason || '';
        reasonEl.classList.toggle('hidden', !reason);
        form.reset();
        preview.classList.add('hidden');
        result.classList.add('hidden');
        submitBtn.disabled = false;
        submitBtn.textContent = 'Kirim';
        modal.classList.remove('hidden');
    }

    document.addEventListener('click', async function (e) {
        const btn = e.target.closest('.device-send-btn');
        if (!btn || sending) return;

        if (btn.dataset.hasPhoto !== '1') {
            openModal(btn, 'Foto orang ini tidak ada di folder IMPORT FOTO. Pilih foto manual.');
            return;
        }

        if (!confirm('Kirim data, foto, dan akses level ' + btn.dataset.name + ' (kartu ' + btn.dataset.card + ') ke server?')) return;

        sending = true;
        const userId = btn.dataset.userId;
        btn.disabled = true;
        btn.textContent = 'Mengirim…';
        try {
            const r = await send(userId, null);
            if (r.ok) {
                markSuccess(userId);
            } else if (r.step === 'cari_foto') {
                markFailed(userId, r.text);
                sending = false;
                openModal(btn, r.text);
            } else {
                markFailed(userId, r.text);
            }
        } catch (err) {
            markFailed(userId, 'Gagal menghubungi server aplikasi: ' + err.message);
        }
        sending = false;
    });

    fileInput.addEventListener('change', function () {
        const file = fileInput.files[0];
        if (!file) { preview.classList.add('hidden'); return; }
        preview.src = URL.createObjectURL(file);
        preview.classList.remove('hidden');
    });

    cancelBtn.addEventListener('click', close);
    modal.addEventListener('click', function (e) { if (e.target === modal) close(); });

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        if (sending || !currentUserId || !fileInput.files[0]) return;

        sending = true;
        submitBtn.disabled = true;
        submitBtn.textContent = 'Mengirim…';
        result.classList.add('hidden');

        try {
            const r = await send(currentUserId, fileInput.files[0]);
            if (r.ok) {
                showResult('Berhasil dikirim ke server.', true);
                markSuccess(currentUserId);
            } else {
                showResult(r.text, false);
                markFailed(currentUserId, r.text);
            }
        } catch (err) {
            showResult('Gagal menghubungi server aplikasi: ' + err.message, false);
        }

        sending = false;
        submitBtn.disabled = false;
        submitBtn.textContent = 'Kirim';
    });

    window.addEventListener('beforeunload', function (e) { if (sending) { e.preventDefault(); e.returnValue = ''; } });
});
</script>
@endrole
