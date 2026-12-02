<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceLog;
use App\Models\Notification;
use App\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class TrackingController extends Controller
{
    public function index()
    {
        return view('admin-banceuy.tracking');
    }


    public function store(Request $r)
    {
        // Identitas perangkat dapat dikirim melalui body atau header.
        $deviceId = trim((string) (
            $r->input('device_id') ?? $r->header('device_id', '')
        ));

        $androidId = trim((string) (
            $r->input('android_id') ?? $r->header('android_id', '')
        ));

        // Validasi seluruh input.
        $data = array_merge($r->all(), [
            'device_id' => $deviceId,
            'android_id' => $androidId,
        ]);

        $validator = validator($data, [
            'device_id' => 'required|string|max:128',
            'android_id' => 'required|string|max:128',

            'lat' => 'nullable|numeric|between:-90,90',
            'lon' => 'nullable|numeric|between:-180,180',

            'notif_title' => 'nullable|string|max:200',
            'notif_text' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'ok' => false,
                'message' => 'Invalid request data',
                'errors' => $validator->errors(),
            ], 422);
        }

        // GPS harus dikirim berpasangan.
        $hasLat = $r->filled('lat');
        $hasLon = $r->filled('lon');

        if ($hasLat !== $hasLon) {
            return response()->json([
                'ok' => false,
                'message' => 'Latitude dan longitude harus dikirim bersamaan.',
            ], 422);
        }

        $type = strtolower(trim((string) $r->header('X-Type', '')));

        // Proses gambar sebelum menyimpan data lainnya.
        $imagePath = null;

        if ($type === 'image') {
            $raw = $r->getContent();

            if (!$raw) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Image payload kosong.',
                ], 400);
            }

            // Maksimal 10 MB.
            if (strlen($raw) > 10 * 1024 * 1024) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Ukuran gambar maksimal 10 MB.',
                ], 413);
            }

            $imgInfo = @getimagesizefromstring($raw);

            if ($imgInfo === false) {
                return response()->json([
                    'ok' => false,
                    'message' => 'File bukan gambar yang valid.',
                ], 422);
            }

            // Hanya format gambar yang diperbolehkan.
            $allowedTypes = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            ];

            $mime = $imgInfo['mime'] ?? '';

            if (!isset($allowedTypes[$mime])) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Format gambar tidak diizinkan.',
                ], 422);
            }

            // Batasi dimensi gambar untuk mengurangi risiko resource exhaustion.
            $width = $imgInfo[0];
            $height = $imgInfo[1];

            if (
                $width < 1 ||
                $height < 1 ||
                ($width * $height) > 40000000
            ) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Dimensi gambar tidak valid atau terlalu besar.',
                ], 422);
            }

            $fileName = 'img_' .
                \Illuminate\Support\Str::uuid() .
                '.' . $allowedTypes[$mime];

            $imagePath = 'uploads/' . $fileName;

            $saved = \Illuminate\Support\Facades\Storage::disk('public')
                ->put($imagePath, $raw);

            if (!$saved) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Gagal menyimpan gambar.',
                ], 500);
            }
        }

        try {
            // Daftarkan perangkat.
            $device = Device::firstOrCreate(
                ['device_id' => $deviceId],
                ['android_id' => $androidId]
            );

            // Simpan notifikasi.
            $title = $r->input('notif_title');
            $text = $r->input('notif_text');

            if (!empty($title) || !empty($text)) {
                Notification::create([
                    'device_id' => $device->id,
                    'type' => 'app',
                    'message' => trim(($title ?? '') . ' ' . ($text ?? '')),
                ]);
            }

            // Simpan GPS.
            if ($hasLat && $hasLon) {
                $lat = (float) $r->input('lat');
                $lon = (float) $r->input('lon');

                if ($lat == 0 || $lon == 0) {
                    return response()->json([
                        'ok' => false,
                        'message' => 'Koordinat GPS tidak valid.',
                    ], 422);
                }

                $last = DeviceLog::where('device_id', $device->id)
                    ->latest()
                    ->first();

                if ($last && $last->created_at->gt(now()->subSeconds(5))) {
                    return response()->json([
                        'ok' => true,
                        'skip' => 'too fast',
                    ]);
                }

                if (
                    $last &&
                    (float) $last->lat === $lat &&
                    (float) $last->lon === $lon
                ) {
                    return response()->json([
                        'ok' => true,
                        'skip' => 'duplicate',
                    ]);
                }

                DeviceLog::create([
                    'device_id' => $device->id,
                    'lat' => $lat,
                    'lon' => $lon,
                ]);
            }

            // Simpan informasi gambar ke database.
            if ($imagePath !== null) {
                Upload::create([
                    'device_id' => $device->id,
                    'file_path' => $imagePath,
                    'original_name' => basename($imagePath),
                ]);
            }

            Log::info('Tracking request processed', [
                'has_gps' => $hasLat && $hasLon,
                'has_notification' => !empty($title) || !empty($text),
                'has_image' => $imagePath !== null,
            ]);

            return response()->json([
                'ok' => true,
                'message' => 'Tracking data received.',
            ]);
        } catch (\Throwable $e) {
            // Hapus file jika proses database gagal.
            if ($imagePath !== null) {
                \Illuminate\Support\Facades\Storage::disk('public')
                    ->delete($imagePath);
            }

            Log::error('Tracking processing failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Internal server error.',
            ], 500);
        }
    }


    public function devices()
    {
        return Device::all()->map(function ($d) {

            $last = $d->logs()->latest()->first();
            $img  = $d->uploads()->latest()->first();

            return [
                'device_id' => $d->device_id,
                'android_id' => $d->android_id,
                'lat' => $last->lat ?? null,
                'lon' => $last->lon ?? null,
                'image' => $img ? asset('storage/' . $img->file_path) : null,
            ];
        });
    }

    public function live()
    {
        $devices = Device::with([
            'logs' => function ($q) {
                $q->latest()->limit(1);
            },
            'uploads' => function ($q) {
                $q->latest()->limit(1);
            }
        ])->get();

        $data = $devices->map(function ($d) {

            $log = $d->logs->first();
            $upload = $d->uploads->first();

            return [
                'device_id' => $d->device_id,
                'android_id' => $d->android_id,
                'lat' => $log->lat ?? null,
                'lon' => $log->lon ?? null,
                'last_upload' => $upload ? $upload->created_at->format('d M Y H:i:s') : null,
            ];
        });

        return response()->json($data);
    }
}
