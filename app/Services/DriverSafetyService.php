<?php

namespace App\Services;

use App\Models\SafetyDefect;
use App\Models\SafetyInspection;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\SafetyChecklist;
use App\Support\UserTimezone;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Daily pre-trip safety inspection, defect resolution, and dispatch gating. */
final class DriverSafetyService
{
    /** @return array<string, mixed> */
    public function statusFor(User $user, ?string $timezone = null): array
    {
        $zone = UserTimezone::isValid($timezone) ? $timezone : UserTimezone::tenantDefault();

        if (! $user->isRole('driver')) {
            return [
                'hasPassedToday' => true,
                'openDefects' => [],
                'requiresResolution' => false,
                'requiresInspection' => false,
                'blocked' => false,
                'passed_at' => null,
                'timezone' => $zone,
                'questions' => SafetyChecklist::CATEGORIES,
            ];
        }

        [$dayStart, $dayEnd] = UserTimezone::dayBounds($zone);
        $passed = SafetyInspection::query()
            ->where('driver_id', $user->id)
            ->where('status', 'PASSED')
            ->where('created_at', '>=', $dayStart)
            ->where('created_at', '<', $dayEnd)
            ->latest('created_at')
            ->first();

        $openDefects = SafetyDefect::query()
            ->where('driver_id', $user->id)
            ->where('status', 'OPEN')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (SafetyDefect $defect): array => $this->formatDefect($defect))
            ->values()
            ->all();

        $requiresResolution = count($openDefects) > 0;
        $requiresInspection = $passed === null;

        return [
            'hasPassedToday' => $passed !== null,
            'openDefects' => $openDefects,
            'requiresResolution' => $requiresResolution,
            'requiresInspection' => $requiresInspection,
            'blocked' => $requiresResolution || $requiresInspection,
            'passed_at' => $passed?->created_at?->toIso8601String(),
            'timezone' => $zone,
            'questions' => SafetyChecklist::CATEGORIES,
        ];
    }

    /**
     * Record a PASSED or FAILED inspection. A FAILED inspection revokes the
     * caller's Sanctum token so the driver can no longer receive trips.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function recordInspection(Request $request, User $user, array $data): array
    {
        if (SafetyDefect::query()->where('driver_id', $user->id)->where('status', 'OPEN')->exists()) {
            throw ValidationException::withMessages([
                'responses' => ['Resolve your previous safety issues before starting a new inspection.'],
            ]);
        }

        $questions = SafetyChecklist::questions();
        $answers = [];
        foreach ($data['responses'] as $response) {
            $answers[$response['question_id']] = $response;
        }

        if (count($answers) !== count($questions) || count(array_diff(array_keys($questions), array_keys($answers))) > 0) {
            throw ValidationException::withMessages([
                'responses' => ['All daily safety questions must be answered.'],
            ]);
        }

        $zone = UserTimezone::fromRequest($request);
        $vehicleId = $data['vehicle_id'] ?? $user->driverProfile?->default_vehicle_id;
        if ($vehicleId !== null) {
            $vehicleExists = Vehicle::query()->whereKey($vehicleId)->exists();
            if (! $vehicleExists) {
                throw ValidationException::withMessages(['vehicle_id' => ['The selected vehicle was not found.']]);
            }
        }

        $responses = [];
        $failures = [];
        foreach ($questions as $questionId => $meta) {
            $answer = (bool) $answers[$questionId]['answer'];
            $note = $answers[$questionId]['note'] ?? null;
            $responses[] = [
                'question_id' => $questionId,
                'category' => $meta['category'],
                'question_text' => $meta['question_text'],
                'answer' => $answer,
                'note' => $note,
            ];
            if (! $answer) {
                $failures[] = [
                    'question_id' => $questionId,
                    'question_text' => $meta['question_text'],
                    'failure_note' => $note,
                ];
            }
        }

        $failed = count($failures) > 0;
        $inspection = SafetyInspection::create([
            'id' => Str::uuid()->toString(),
            'driver_id' => $user->id,
            'vehicle_id' => $vehicleId,
            'status' => $failed ? 'FAILED' : 'PASSED',
            'responses' => $responses,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
        ]);

        foreach ($failures as $failure) {
            SafetyDefect::create([
                'id' => Str::uuid()->toString(),
                'inspection_id' => $inspection->id,
                'driver_id' => $user->id,
                'question_id' => $failure['question_id'],
                'question_text' => $failure['question_text'],
                'failure_note' => $failure['failure_note'],
                'status' => 'OPEN',
            ]);
        }

        // security_events.subject_id is an integer column, while safety
        // inspections use UUID primary keys; keep the UUID in context.
        SecurityAuditLogger::record(
            $failed ? 'safety.inspection_failed' : 'safety.inspection_passed',
            $request,
            actor: $user,
            context: [
                'inspection_id' => $inspection->id,
                'defects' => count($failures),
                'vehicle_id' => $vehicleId,
            ],
        );

        if ($failed) {
            // Withhold dispatch access: the token used to submit the failed
            // inspection is revoked, and the OPEN defects block new dispatch
            // tokens until photo proof is submitted at the next login.
            $request->user()->currentAccessToken()?->delete();

            return [
                'status' => 'FAILED',
                'lockout' => true,
                'message' => 'Cannot login at this time.',
                'sub_message' => 'One or more safety requirements were not met. Fleet dispatch has been notified, and photo proof of resolution will be required at your next login.',
                'safety_status' => $this->statusFor($user, $zone),
            ];
        }

        return [
            'status' => 'PASSED',
            'lockout' => false,
            'safety_status' => $this->statusFor($user, $zone),
        ];
    }

    /**
     * Resolve every OPEN defect with photo proof and a resolution note.
     *
     * Expected multipart payload:
     *   resolutions: JSON array of { defect_id, resolution_note }
     *   photos[<defect_id>]: image file for each entry in resolutions
     *
     * @param  array<int, array{defect_id: string, resolution_note: string}>  $resolutions
     * @param  array<string, UploadedFile>  $photos
     * @return array<string, mixed>
     */
    public function resolveDefects(Request $request, User $user, array $resolutions, array $photos): array
    {
        $open = SafetyDefect::query()
            ->where('driver_id', $user->id)
            ->where('status', 'OPEN')
            ->get()
            ->keyBy('id');

        if ($open->isEmpty()) {
            throw ValidationException::withMessages(['resolutions' => ['There are no open safety defects to resolve.']]);
        }

        $byId = [];
        foreach ($resolutions as $item) {
            $byId[$item['defect_id'] ?? ''] = $item;
        }

        $errors = [];
        foreach ($open as $id => $defect) {
            if (! isset($byId[$id]) || trim((string) ($byId[$id]['resolution_note'] ?? '')) === '') {
                $errors["resolutions.{$id}.resolution_note"] = ['A resolution note is required for each defect.'];
            }
            if (! ($photos[$id] ?? null) instanceof UploadedFile) {
                $errors["photos.{$id}"] = ['Photo proof is required for each defect.'];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $zone = UserTimezone::fromRequest($request);
        $tenantId = $user->driverProfile?->tenant_id ?? $user->tenant_id;
        // Use the application's configured storage disk (S3 in production),
        // matching the existing driver-document upload path.
        $disk = Storage::disk();
        $resolved = [];

        foreach ($open as $id => $defect) {
            $file = $photos[$id];
            $path = $disk->putFile("safety-defects/tenant-{$tenantId}/driver-{$user->id}", $file);
            if ($path === false) {
                throw ValidationException::withMessages(["photos.{$id}" => ['The photo could not be stored. Please try again.']]);
            }

            try {
                $url = $disk->temporaryUrl($path, Carbon::now()->addDays(7));
            } catch (\Throwable) {
                $url = $disk->url($path);
            }

            $defect->update([
                'status' => 'RESOLVED',
                'review_status' => 'PENDING_REVIEW',
                'resolution_photo_url' => $url,
                'resolution_note' => trim((string) $byId[$id]['resolution_note']),
                'resolved_at' => Carbon::now(),
            ]);

            SecurityAuditLogger::record('safety.defect_resolved', $request, actor: $user, context: [
                'defect_id' => $defect->id,
                'inspection_id' => $defect->inspection_id,
                'question_id' => $defect->question_id,
            ]);
            $resolved[] = $this->formatDefect($defect->fresh());
        }

        return [
            'resolved' => $resolved,
            'safety_status' => $this->statusFor($user, $zone),
        ];
    }

    /** @return array<string, mixed> */
    public function formatDefect(SafetyDefect $defect): array
    {
        return [
            'id' => $defect->id,
            'inspection_id' => $defect->inspection_id,
            'driver_id' => $defect->driver_id,
            'question_id' => $defect->question_id,
            'question_text' => $defect->question_text,
            'failure_note' => $defect->failure_note,
            'status' => $defect->status,
            'review_status' => $defect->review_status,
            'resolution_photo_url' => $defect->resolution_photo_url,
            'resolution_note' => $defect->resolution_note,
            'resolved_at' => $defect->resolved_at?->toIso8601String(),
            'created_at' => $defect->created_at?->toIso8601String(),
        ];
    }
}
