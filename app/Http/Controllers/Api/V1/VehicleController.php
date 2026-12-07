<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Services\SecurityAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Agency-owned fleet vehicles. All reads are tenant-scoped by the model's
 * global scope; `vehicles.manage` gates every write. A vehicle with ride
 * history is retired, never deleted.
 */
class VehicleController extends Controller
{
    public function index(Request $request)
    {
        abort_if(! $request->user()->canDo('vehicles.view'), 403);

        $data = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:64'],
            'status' => ['sometimes', 'nullable', Rule::in(Vehicle::STATUSES)],
        ]);

        $query = Vehicle::with('drivers.user')
            ->when($data['q'] ?? null, function ($query, string $term): void {
                $like = '%'.$term.'%';
                $query->where(fn ($inner) => $inner
                    ->where('plate', 'like', $like)
                    ->orWhere('make', 'like', $like)
                    ->orWhere('model', 'like', $like)
                    ->orWhere('label', 'like', $like));
            })
            ->when($data['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->orderBy('label')
            ->orderBy('id');

        return $request->page
            ? $query->cursorPaginate($request->page)
            : $query->cursorPaginate(25);
    }

    public function show(Request $request, Vehicle $vehicle)
    {
        abort_if(! $request->user()->canDo('vehicles.view'), 403);

        return response()->json($vehicle->load(['drivers.user']));
    }

    public function store(Request $request)
    {
        abort_if(! $request->user()->canDo('vehicles.manage'), 403);

        $data = $request->validate($this->rules());
        $vehicle = Vehicle::create($data);

        SecurityAuditLogger::record('vehicle.created', $request, actor: $request->user(), subject: $vehicle, context: ['plate' => $vehicle->plate]);

        return response()->json($vehicle->load('drivers.user'), 201);
    }

    public function update(Request $request, Vehicle $vehicle)
    {
        abort_if(! $request->user()->canDo('vehicles.manage'), 403);

        $data = $request->validate($this->rules($vehicle, updating: true));
        $vehicle->update($data);

        SecurityAuditLogger::record('vehicle.updated', $request, actor: $request->user(), subject: $vehicle, context: ['fields' => array_keys($data)]);

        return response()->json($vehicle->fresh(['drivers.user']));
    }

    public function destroy(Request $request, Vehicle $vehicle)
    {
        abort_if(! $request->user()->canDo('vehicles.manage'), 403);

        if ($vehicle->assignments()->exists()) {
            return response()->json([
                'message' => 'This vehicle has ride history. Retire it instead of deleting.',
            ], 422);
        }

        SecurityAuditLogger::record('vehicle.deleted', $request, actor: $request->user(), subject: $vehicle, context: ['plate' => $vehicle->plate]);
        $vehicle->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(?Vehicle $vehicle = null, bool $updating = false): array
    {
        $required = $updating ? 'sometimes' : 'required';

        return [
            'label' => ['nullable', 'string', 'max:64'],
            'make' => [$required, 'string', 'max:64'],
            'model' => [$required, 'string', 'max:64'],
            'year' => [$required, 'integer', 'min:1990', 'max:'.(now()->year + 1)],
            'color' => [$required, 'string', 'max:32'],
            'plate' => [
                $required, 'string', 'max:16',
                Rule::unique('vehicles', 'plate')
                    ->where('tenant_id', app()->bound('tenant') ? app('tenant')->id : null)
                    ->ignore($vehicle?->id),
            ],
            'seats' => ['sometimes', 'integer', 'min:1', 'max:30'],
            'type' => ['sometimes', Rule::in(Vehicle::TYPES)],
            'status' => ['sometimes', Rule::in(Vehicle::STATUSES)],
            'insurance_expiry' => ['nullable', 'date'],
            'registration_expiry' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
