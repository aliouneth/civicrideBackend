<?php

namespace App\Support;

/** Canonical pre-trip safety questions shared by the web and mobile clients. */
final class SafetyChecklist
{
    public const CATEGORIES = [
        [
            'id' => 'driver_fitness',
            'title' => 'Driver Fitness & Readiness',
            'questions' => [
                ['id' => 'license_valid', 'question_text' => "Is your driver's license valid, active, and in your possession?"],
                ['id' => 'fit_rested', 'question_text' => 'Are you well-rested, free from fatigue, and fit to drive safely today?'],
                ['id' => 'free_from_impairment', 'question_text' => 'Are you completely free from the influence of alcohol, illicit substances, or any medication that impairs driving?'],
                ['id' => 'driving_hours_remaining', 'question_text' => 'Do you have sufficient available driving hours remaining under regulatory limits to complete your assigned shift?'],
            ],
        ],
        [
            'id' => 'exterior_mechanical',
            'title' => 'Exterior & Mechanical Vehicle Checks',
            'questions' => [
                ['id' => 'tires_safe', 'question_text' => 'Are all tires properly inflated with safe tread depth, and free of visible cuts, bulges, or loose lug nuts?'],
                ['id' => 'lights_working', 'question_text' => 'Are your headlights, brake lights, turn signals, hazard lights, and reverse lights working properly?'],
                ['id' => 'windshield_wipers_mirrors', 'question_text' => 'Is your windshield free of vision-obstructing cracks, and are your wipers, washer fluid, and mirrors clean and functional?'],
                ['id' => 'no_leaks_or_damage', 'question_text' => 'Is the area beneath the vehicle free of fresh oil, coolant, or fuel leaks, and is the body free of new damage?'],
            ],
        ],
        [
            'id' => 'interior_brakes_safety',
            'title' => 'Interior, Brakes & Safety Equipment',
            'questions' => [
                ['id' => 'brakes_steering', 'question_text' => 'Do your service brakes, parking brake, and steering feel responsive without unusual noises or play?'],
                ['id' => 'no_critical_warnings', 'question_text' => 'Is the dashboard free of active critical warning lights (e.g., Check Engine, ABS, Brake, Airbag, or Low Tire Pressure)?'],
                ['id' => 'seatbelt_horn', 'question_text' => 'Are your seatbelt and horn functioning properly?'],
                ['id' => 'safety_equipment', 'question_text' => 'Are required safety items present and accessible (e.g., first aid kit, fire extinguisher, reflective triangles, registration, and proof of insurance)?'],
            ],
        ],
        [
            'id' => 'cargo_transit',
            'title' => 'Cargo & Transit Readiness',
            'questions' => [
                ['id' => 'cargo_secured', 'question_text' => 'Is all cargo/equipment properly balanced, secured, and within safe limits?'],
                ['id' => 'doors_latches_restraints', 'question_text' => 'Are all vehicle doors, latches, ramps/liftgates, and passenger restraints functioning and locked?'],
            ],
        ],
    ];

    /** @return array<string, array{category: string, question_text: string}> */
    public static function questions(): array
    {
        $questions = [];
        foreach (self::CATEGORIES as $category) {
            foreach ($category['questions'] as $question) {
                $questions[$question['id']] = [
                    'category' => $category['id'],
                    'question_text' => $question['question_text'],
                ];
            }
        }

        return $questions;
    }

    public static function hasQuestion(string $id): bool
    {
        return isset(self::questions()[$id]);
    }

    public static function textFor(string $id): ?string
    {
        return self::questions()[$id]['question_text'] ?? null;
    }

    public static function categoryFor(string $id): ?string
    {
        return self::questions()[$id]['category'] ?? null;
    }
}
