<?php

namespace App\Services;

use App\Models\LeadMaster;
use App\Models\ProjectSpreadsheet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ProjectSpreadsheetService
{
    public function extractSpreadsheetId(?string $input): ?string
    {
        $value = trim((string) $input);
        if ($value === '') {
            return null;
        }

        if (preg_match('#/spreadsheets/d/([A-Za-z0-9_-]+)#', $value, $matches)) {
            return $matches[1];
        }

        if (preg_match('/^[A-Za-z0-9_-]+$/', $value)) {
            return $value;
        }

        throw new InvalidArgumentException('ID spreadsheet tidak valid. Gunakan ID file atau URL spreadsheet Google.');
    }

    public function saveForProject(User $actor, LeadMaster $project, ?string $spreadsheetInput, ?bool $leadPushEnabled = null): ?ProjectSpreadsheet
    {
        if (! $actor->isSuperadmin()) {
            abort(403, 'Hanya Superadmin yang dapat mengatur file spreadsheet proyek.');
        }

        $spreadsheetId = $this->extractSpreadsheetId($spreadsheetInput);

        return DB::transaction(function () use ($project, $spreadsheetId, $leadPushEnabled): ?ProjectSpreadsheet {
            $row = ProjectSpreadsheet::query()->where('lead_master_id', $project->id)->first();

            if ($spreadsheetId === null) {
                $row?->delete();

                return null;
            }

            $row ??= new ProjectSpreadsheet(['lead_master_id' => $project->id]);
            $row->fill([
                'spreadsheet_id' => $spreadsheetId,
                'is_active' => true,
                'lead_push_enabled' => $leadPushEnabled ?? $row->lead_push_enabled ?? false,
            ]);

            // Reset status check when the target file changes.
            if ($row->isDirty('spreadsheet_id')) {
                $row->fill([
                    'last_checked_at' => null,
                    'last_status' => null,
                    'last_error' => null,
                ]);
            }
            $row->save();

            return $row->refresh();
        });
    }
}
