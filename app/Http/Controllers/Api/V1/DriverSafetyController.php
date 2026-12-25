<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DriverSafetyService;
use App\Support\SafetyChecklist;
use App\Support\UserTimezone;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class DriverSafetyController extends Controller
{
    public function __construct(private readonly DriverSafetyService $safety)
    {
    }

    public function status(Request $request)
    {
        return response()->json(
            $this->safety->statusFor($request->user(), UserTimezone::fromRequest($request)),
        );
    }

    public function inspection(Request $request)
    {
        $data = $request->validate([
            'responses' => ['required', 'array', 'size:'.count(SafetyChecklist::questions())],
            'responses.*.question_id' => ['required', 'string', Rule::in(array_keys(SafetyChecklist::questions()))],
            'responses.*.answer' => ['required', 'boolean'],
            'responses.*.note' => ['nullable', 'string', 'max:500'],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $result = $this->safety->recordInspection($request, $request->user(), $data);

        return response()->json($result, $result['lockout'] ? 423 : 200);
    }

    public function resolveDefects(Request $request)
    {
        $resolutions = $request->input('resolutions');
        if (is_string($resolutions)) {
            $resolutions = json_decode($resolutions, true);
        }

        $validated = Validator::make(
            ['resolutions' => $resolutions],
            [
                'resolutions' => ['required', 'array', 'min:1'],
                'resolutions.*.defect_id' => ['required', 'string'],
                'resolutions.*.resolution_note' => ['required', 'string', 'max:500'],
            ],
        )->validate();

        $photos = $request->file('photos') ?? [];
        if (! is_array($photos)) {
            $photos = [$photos];
        }

        $photoMap = [];
        foreach ($validated['resolutions'] as $index => $item) {
            $photo = $photos[$item['defect_id']] ?? $photos[$index] ?? null;
            if (! $photo instanceof UploadedFile) {
                continue;
            }
            Validator::make(
                ['photo' => $photo],
                ['photo' => ['required', 'file', 'max:8192', 'mimetypes:image/jpeg,image/png,image/webp,image/heic,image/heif']],
            )->validate();
            $photoMap[$item['defect_id']] = $photo;
        }

        return response()->json(
            $this->safety->resolveDefects($request, $request->user(), $validated['resolutions'], $photoMap),
        );
    }
}
