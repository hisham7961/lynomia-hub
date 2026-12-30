<?php

namespace Database\Factories;

use App\Models\PayrollRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollRun> */
class PayrollRunFactory extends Factory
{
    protected $model = PayrollRun::class;

    public function definition(): array
    {
        return [
            // شهرٌ لا يتكرّر للشركة نفسِها (`PayrollRun::booted`) — و`unique()` على
            // رقمِ الشهر لا على لحظةٍ: لحظتان فريدتان قد تقعان في الشهر نفسِه
            'name' => 'مسيّر ' . fake()->words(2, true),
            'month' => now()->startOfMonth()->subMonths(fake()->unique()->numberBetween(1, 180))->format('Y-m'),
            'status' => 'مسودة',
            'currency' => 'د.ك',
        ];
    }
}
