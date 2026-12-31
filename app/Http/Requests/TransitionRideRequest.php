<?php

namespace App\Http\Requests;

use App\Models\CancellationReason;
use App\Models\Ride;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class TransitionRideRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        // Reviewing a submission is a dispatch-only action: ride execution or
        // generic cancellation permission is not enough.
        $ride = $this->route('ride');
        if ($ride instanceof Ride && $ride->isSubmitted()) {
            return $user->canDo('rides.review_submissions');
        }

        // Drivers execute rides; dispatch roles may cancel or close out trips.
        return $user->canDo('rides.execute')
            || $user->canDo('rides.cancel')
            || $user->canDo('rides.complete');
    }

    public function rules(): array
    {
        return [
            'to_code' => ['required', 'string', 'in:submitted_by_support_team,assigned,en_route,at_pickup,transporting,at_destination,completed,cancelled,pending,unassigned'],
            'note' => ['nullable', 'string', 'max:2000'],
            'incident' => ['nullable', 'string', 'max:2000'],
            'reason' => [
                'nullable',
                'string',
                'max:500',
                // When cancelling, the reason must be a valid active cancellation reason code
                function ($attribute, $value, $fail) {
                    if ($this->to_code === 'cancelled' && $value !== null) {
                        $exists = CancellationReason::where('code', $value)
                            ->where('is_active', true)
                            ->exists();
                        if (! $exists) {
                            $fail('The selected cancellation reason is not valid.');
                        }
                    }
                },
            ],
            // Driver opt-in to cancelling the linked return leg with this ride.
            'cancel_return_ride' => ['nullable', 'boolean'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'mileage_claimed' => ['required_if:to_code,completed', 'numeric', 'min:0'],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $ride = $this->route('ride');
            if (! $ride instanceof Ride || ! $ride->isSubmitted()) {
                return;
            }

            if ($this->input('to_code') === 'cancelled' && blank($this->input('reason'))) {
                $validator->errors()->add('reason', 'A cancellation reason is required to reject a submission.');
            }

            // Accepting promotes a minimal submission to a normal bookable ride,
            // so it must satisfy the same shape as StoreRideRequest. Errors are
            // reported by field so dispatch can fix them in the review form.
            if ($this->input('to_code') === 'pending') {
                $completeness = \Illuminate\Support\Facades\Validator::make([
                    'passenger_info' => $ride->passenger_info,
                    'pickup_address' => $ride->pickup_address,
                    'pickup_lat' => $ride->pickup_lat,
                    'pickup_lng' => $ride->pickup_lng,
                    'dropoff_address' => $ride->dropoff_address,
                    'dropoff_lat' => $ride->dropoff_lat,
                    'dropoff_lng' => $ride->dropoff_lng,
                    'scheduled_pickup_at' => $ride->scheduled_pickup_at,
                ], [
                    'passenger_info.name' => ['required', 'string', 'max:255'],
                    'passenger_info.phone' => ['required', 'string', 'max:32'],
                    'pickup_address' => ['required', 'string', 'max:500'],
                    'pickup_lat' => ['required', 'numeric', 'between:-90,90'],
                    'pickup_lng' => ['required', 'numeric', 'between:-180,180'],
                    'dropoff_address' => ['required', 'string', 'max:500'],
                    'dropoff_lat' => ['required', 'numeric', 'between:-90,90'],
                    'dropoff_lng' => ['required', 'numeric', 'between:-180,180'],
                    'scheduled_pickup_at' => ['required', 'date'],
                ]);

                foreach ($completeness->errors()->messages() as $field => $messages) {
                    foreach ($messages as $message) {
                        $validator->errors()->add($field, $message);
                    }
                }
            }
        }];
    }
}