<?php

namespace App\Http\Controllers;

use App\Models\TrackingPhoto;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class TrackingPhotoController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()

    {

        $tracking = TrackingPhoto::latest()->first();


        return view('startup_view.trackapp', compact('tracking'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }


    public function latest()
    {
        return response()->json(
            TrackingPhoto::latest()->first()
        );
    }

    /**
     * Store a newly created resource in storage.
     */

    public function store(Request $request)
    {
        // Validasi input
        $validator = Validator::make($request->all(), [
            'image' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:10240',
            ],

            'android_id' => [
                'required',
                'string',
                'max:128',
            ],

            'latitude' => [
                'required',
                'numeric',
                'between:-90,90',
            ],

            'longitude' => [
                'required',
                'numeric',
                'between:-180,180',
            ],

            'accuracy' => [
                'required',
                'numeric',
                'min:0',
            ],

            'timestamp' => [
                'required',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        // Timestamp harus berupa nilai scalar.
        $timestamp = $request->input('timestamp');

        if (!is_scalar($timestamp)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid timestamp.',
            ], 422);
        }

        $imagePath = null;

        try {
            // Simpan gambar pada public disk.
            $imagePath = $request->file('image')
                ->store('tracking', 'public');

            if (!$imagePath) {
                throw new \RuntimeException('Image storage failed.');
            }

            // Simpan data tracking.
            $tracking = TrackingPhoto::create([
                'android_id' => trim($request->input('android_id')),
                'image' => $imagePath,
                'latitude' => $request->input('latitude'),
                'longitude' => $request->input('longitude'),
                'accuracy' => $request->input('accuracy'),
                'timestamp' => $timestamp,
            ]);

            Log::info('Tracking photo uploaded', [
                'tracking_id' => $tracking->id,
            ]);

            // Hanya kembalikan field yang diperlukan.
            return response()->json([
                'success' => true,
                'message' => 'Tracking uploaded successfully',
                'data' => $tracking->only([
                    'id',
                    'android_id',
                    'image',
                    'latitude',
                    'longitude',
                    'accuracy',
                    'timestamp',
                    'created_at',
                ]),
            ], 201);
        } catch (\Throwable $e) {

            // Hapus gambar jika penyimpanan database gagal.
            if ($imagePath !== null) {
                Storage::disk('public')->delete($imagePath);
            }

            Log::error('Tracking upload failed', [
                'message' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Internal server error.',
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(TrackingPhoto $trackingPhoto)
    {


        return response()->json([

            'success' => true,

            'data' => $trackingPhoto

        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(TrackingPhoto $trackingPhoto)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, TrackingPhoto $trackingPhoto)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(
        TrackingPhoto $trackingPhoto
    ) {



        if (
            Storage::disk('public')
            ->exists($trackingPhoto->image)
        ) {


            Storage::disk('public')
                ->delete(
                    $trackingPhoto->image
                );
        }



        $trackingPhoto->delete();



        return response()->json([


            'success' => true,


            'message' =>
            'Deleted successfully'


        ]);
    }
}
