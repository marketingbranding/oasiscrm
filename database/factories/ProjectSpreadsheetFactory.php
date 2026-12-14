<?php

namespace Database\Factories;

use App\Models\LeadMaster;
use App\Models\ProjectSpreadsheet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectSpreadsheet>
 */
class ProjectSpreadsheetFactory extends Factory
{
    public function definition(): array
    {
        return [
            'lead_master_id' => LeadMaster::query()->value('id'),
            'spreadsheet_id' => fake()->bothify('1???????????????????????????????'),
            'template_version' => null,
            'is_active' => true,
            'last_checked_at' => null,
            'last_status' => null,
            'last_error' => null,
        ];
    }
}
