{{-- Tombol "Kirim ke Server" per baris (super-admin). $visitor = registrasi terakhir user. --}}
@php($deviceSend = $deviceSendStatuses[$visitor->user_id] ?? null)
@if (!$deviceSend)
    <span class="text-neutral-400">-</span>
@elseif ($deviceSend['status'] === 'success')
    <span style="background-color: rgb(20, 216, 53)" class="px-2 py-1 text-white rounded-full text-xs">Terkirim</span>
@else
    <div class="device-send-cell" data-user-id="{{ $visitor->user_id }}">
        <button type="button"
            class="device-send-btn px-3 py-1 rounded-md text-white text-xs"
            style="background-color: {{ $deviceSend['status'] === 'failed' ? '#dc3545' : ($deviceSend['has_photo'] ? '#007BFF' : '#fd7e14') }};"
            data-user-id="{{ $visitor->user_id }}"
            data-name="{{ $visitor->user->name ?? '-' }}"
            data-card="{{ $visitor->user->id_card_number ?? '-' }}"
            data-has-photo="{{ $deviceSend['has_photo'] ? '1' : '0' }}"
            @if ($deviceSend['message']) title="Gagal sebelumnya: {{ $deviceSend['message'] }}" @endif>
            @if (!$deviceSend['has_photo'])
                Upload &amp; Kirim
            @elseif ($deviceSend['status'] === 'failed')
                Kirim Ulang
            @else
                Kirim ke Server
            @endif
        </button>
        <p class="device-send-error text-xs mt-1 mb-0 {{ $deviceSend['status'] === 'failed' ? '' : 'hidden' }}" style="color:#dc3545; max-width: 220px; margin-left:auto; margin-right:auto;">{{ \Illuminate\Support\Str::limit($deviceSend['message'] ?? '', 80) }}</p>
    </div>
@endif
