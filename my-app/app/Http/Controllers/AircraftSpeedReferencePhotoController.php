<?php

namespace App\Http\Controllers;

use App\Models\AircraftSpeedReference;
use App\Services\ImageProcessingException;
use App\Services\ImageProcessor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AircraftSpeedReferencePhotoController extends Controller
{
    /**
     * Upload or replace one of the type's two photos (slot 1 = exterior,
     * slot 2 = cabin — the same two slots a Tail has).
     *
     * New files are written first and the old ones deleted only after the
     * swap is committed, so a failure part-way never leaves a type with no
     * photo or with orphaned files.
     */
    public function store(
        Request $request,
        AircraftSpeedReference $aircraftSpeedReference,
        ImageProcessor $processor
    ): RedirectResponse {
        $request->validate([
            'photo' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:10240'],
            'slot' => ['required', 'integer', 'in:1,2'],
        ], [
            'photo.uploaded' => 'The photo couldn\'t be uploaded. It may be too large — try a smaller one.',
            'photo.mimetypes' => 'Use a JPG, PNG or WEBP photo.',
            'photo.max' => 'The photo may not be larger than 10 MB.',
        ]);

        try {
            $files = $processor->process($request->file('photo'), "aircraft-types/{$aircraftSpeedReference->id}");
        } catch (ImageProcessingException $e) {
            throw ValidationException::withMessages(['photo' => $e->getMessage()]);
        }

        $slot = (int) $request->input('slot');
        $old = $aircraftSpeedReference->photos()->where('slot', $slot)->get();

        try {
            DB::transaction(function () use ($aircraftSpeedReference, $files, $slot) {
                // Builder delete: rows only, files are removed below once
                // the new photo is safely saved.
                $aircraftSpeedReference->photos()->where('slot', $slot)->delete();
                $aircraftSpeedReference->photos()->create($files + [
                    'slot' => $slot,
                    'is_main' => $slot === 1,
                    'position' => $slot,
                ]);
            });
        } catch (\Throwable $e) {
            Storage::disk('public')->delete(array_values($files));

            throw $e;
        }

        $old->each->deleteFiles();

        return Redirect::back()->with('success', 'Photo saved.');
    }

    public function destroy(AircraftSpeedReference $aircraftSpeedReference, int $slot): RedirectResponse
    {
        $aircraftSpeedReference->photos()->where('slot', $slot)->get()->each->delete();

        return Redirect::back()->with('success', 'Photo deleted.');
    }
}
