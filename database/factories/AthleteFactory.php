<?php

namespace Database\Factories;

use App\Models\Athlete;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class AthleteFactory extends Factory
{
    protected $model = Athlete::class;

    public function definition(): array
    {
        $gender        = $this->faker->randomElement(['M', 'F']);
        $birth = $this->faker->dateTimeBetween('-50 years', '-8 years');
        $categories = app(\App\Services\WeightCategoryService::class);
        $age = $categories->getAgeCategoryFromAge(\Carbon\Carbon::instance($birth)->age);
        $maxWeight = match ($age) {
            'Benjamin' => 28.9,
            'Minime' => 29.9,
            default => 100,
        };
        $weight = $this->faker->randomFloat(1, 18, $maxWeight);

        return [
            'first_name'          => $this->faker->firstName($gender === 'M' ? 'male' : 'female'),
            'last_name'           => $this->faker->lastName(),
            'birth_date'          => $birth->format('Y-m-d'),
            'gender'              => $gender,
            'weight'              => $weight,
            'age_category'        => $age,
            'weight_category'     => $categories->getWeightCategoryFromWeight($weight, $age, $gender),
            'club'                => $this->faker->company() . ' TK',
            'nationality'         => 'Sénégalais(e)',
            'license_number'      => 'SEN-' . $this->faker->numerify('####'),
            'registration_status' => 'pending',
            'payment_status'      => 'unpaid',
            'event_id'            => Event::factory(),
            'coach_id'            => null,
        ];
    }

    public function validated(): self
    {
        return $this->state([
            'registration_status' => 'validated',
            'payment_status'      => 'validated',
            'payment_amount'      => 5000,
            'receipt_number'      => Athlete::generateReceiptNumber(),
        ]);
    }

    public function pending(): self
    {
        return $this->state(['registration_status' => 'pending', 'payment_status' => 'unpaid']);
    }
}
