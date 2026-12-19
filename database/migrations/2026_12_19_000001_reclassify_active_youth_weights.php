<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Keep completed competitions reproducible. Only touch withdrawn classes.
        DB::transaction(function () {
            foreach (['Benjamin' => [21, 25, 29], 'Minime' => [25, 27, 30]] as $age => $limits) {
                $allowed = array_map(fn ($limit) => "-{$limit}kg", $limits);
                DB::table('athletes')
                    ->whereIn('event_id', DB::table('events')->where('status', '<>', 'finished')->select('id'))
                    ->where('age_category', $age)
                    ->whereNotIn('weight_category', $allowed)
                    ->lockForUpdate()
                    ->chunkById(100, function ($athletes) use ($limits) {
                        foreach ($athletes as $athlete) {
                            $weight = $athlete->weigh_in_weight ?? $athlete->weight;
                            $category = null;
                            foreach ($limits as $limit) {
                                if ($weight > 0 && $weight < $limit) {
                                    $category = "-{$limit}kg";
                                    break;
                                }
                            }
                            DB::table('athletes')->where('id', $athlete->id)->update(['weight_category' => $category]);
                        }
                    });
            }
        });
    }
};
