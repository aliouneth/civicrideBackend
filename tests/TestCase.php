<?php

namespace Tests;

use App\Models\SafetyInspection;
use App\Models\User;
use App\Support\SafetyChecklist;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    /**
     * Authenticate as a driver who has already passed today's pre-trip safety
     * inspection, for feature tests focused on dispatch/ride behavior.
     */
    protected function actingAsClearedDriver(User $user): void
    {
        $responses = [];
        foreach (SafetyChecklist::questions() as $id => $meta) {
            $responses[] = [
                'question_id' => $id,
                'category' => $meta['category'],
                'question_text' => $meta['question_text'],
                'answer' => true,
                'note' => null,
            ];
        }

        SafetyInspection::create([
            'id' => Str::uuid()->toString(),
            'driver_id' => $user->id,
            'status' => 'PASSED',
            'responses' => $responses,
        ]);

        Sanctum::actingAs($user);
    }
}
