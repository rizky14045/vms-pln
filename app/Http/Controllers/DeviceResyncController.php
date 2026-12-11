<?php

namespace App\Http\Controllers;

use App\Services\DeviceResyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceResyncController extends Controller
{
    public function __construct(protected DeviceResyncService $deviceResyncService)
    {
    }

    /**
     * Kirim data + foto (upload manual) satu user ke VaultSite untuk pertama kali.
     */
    public function process(Request $request, int $user): JsonResponse
    {
        $request->validate([
            'person_image' => 'required|file|image|mimes:png,jpeg,jpg|max:10240',
        ], [
            'person_image.required' => 'Foto wajib dipilih.',
            'person_image.image'    => 'File harus berupa gambar.',
            'person_image.mimes'    => 'Format foto harus PNG, JPEG, atau JPG.',
            'person_image.max'      => 'Ukuran foto maksimal 10 MB.',
        ]);

        $log = $this->deviceResyncService->process($user, $request->file('person_image'), auth()->id());

        return response()->json([
            'status'    => $log->status === 'success',
            'user_id'   => $log->user_id,
            'step'      => $log->step,
            'message'   => $log->message,
            'new_image' => $log->new_person_image,
        ]);
    }
}
