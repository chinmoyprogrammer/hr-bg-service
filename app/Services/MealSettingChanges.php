<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Meal facility / free meal / office residence changes planned for a date (employee_meal_setting_changes, written by
 * hr-admin-backend App\Services\MealSettings) start on that date: they are copied to employee_official_information and
 * the old ERP is told when the meal facility changed. The meals themselves already follow the date in hr-admin-backend.
 */
class MealSettingChanges
{
    const COLUMNS = ['meal' => 'is_mealable', 'free' => 'is_free_meal', 'residence' => 'is_resident_meal'];

    /** returns how many employees changed; one that fails (e.g. the old ERP refuses) is tried again the next day */
    public static function apply(string $date): int
    {
        $due = fn() => DB::table('employee_meal_setting_changes')->whereNull('deleted_at')->whereNull('applied_at')
            ->whereDate('effective_from', '<=', $date);
        $done = 0;
        foreach ($due()->distinct()->pluck('employee_user_id') as $id) {
            try {
                $done += DB::transaction(function () use ($id, $date, $due) {
                    $official = fn() => DB::table('employee_official_information')->where('employee_user_id', $id)->whereNull('deleted_at');
                    $before = $official()->lockForUpdate()->first(['is_mealable']);
                    if (!$before) {
                        return 0;
                    }
                    // the latest row of each setting up to the date, so a row missed on its own day can not undo a newer one
                    $set = [];
                    $rows = DB::table('employee_meal_setting_changes')->where('employee_user_id', $id)->whereNull('deleted_at')
                        ->whereDate('effective_from', '<=', $date)->orderBy('effective_from')->orderBy('id')->get(['setting', 'value', 'effective_from']);
                    foreach ($rows as $r) {
                        $set[self::COLUMNS[$r->setting]] = (int) $r->value;
                        if ($r->setting === 'meal') {
                            $set['meal_effective_date'] = substr($r->effective_from, 0, 10);
                        }
                    }
                    if (!($set['is_mealable'] ?? 0)) {
                        $set['is_free_meal'] = 0; // no meal facility -> no free meal either
                    }
                    $now = date('Y-m-d H:i:s');
                    $official()->update($set + ['updated_at' => $now]);
                    $due()->where('employee_user_id', $id)->update(['applied_at' => $now]);

                    // blocking: the old ERP must take it too, otherwise nothing is saved here
                    if ((int) $before->is_mealable !== (int) ($set['is_mealable'] ?? 0)) {
                        (new OldErpEmployeeService())->saveEmployeeDataToOldErp($id);
                    }
                    return 1;
                });
            } catch (\Throwable $e) {
                Log::error('MealSettingChanges: change not applied', ['employee_user_id' => $id, 'error' => $e->getMessage()]);
            }
        }
        return $done;
    }
}
