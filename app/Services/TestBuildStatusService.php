<?php

namespace App\Services;

use App\Enums\BugStatus;
use App\Models\TestBuild;

/**
 * Computes holistic QA build status from all linked modules and bugs so a single
 * bug or module transition can never prematurely mask remaining blockers.
 */
class TestBuildStatusService
{
    public function recalculate(TestBuild $build, bool $allowPassedTransition = false): TestBuild
    {
        if ($build->status === 'qa_passed' && ! $allowPassedTransition) {
            return $build;
        }

        $moduleStatuses = $build->modules()->pluck('status')->all();
        $bugStatuses = $build->bugs()
            ->where('status', '!=', BugStatus::Closed->value)
            ->pluck('status')
            ->map(fn ($status): string => $status instanceof BugStatus ? $status->value : (string) $status)
            ->all();

        $hasModuleBlocker = in_array('failed', $moduleStatuses, true) || in_array('blocked', $moduleStatuses, true);
        $hasBugBlocker = (bool) array_intersect($bugStatuses, [
            BugStatus::Open->value,
            BugStatus::InProgress->value,
            BugStatus::NotFixed->value,
            BugStatus::Reopen->value,
        ]);

        if ($hasModuleBlocker || $hasBugBlocker) {
            $nextStatus = 'changes_required';
        } elseif (in_array(BugStatus::Retesting->value, $bugStatuses, true)) {
            $nextStatus = 'retesting';
        } elseif (in_array(BugStatus::Fixed->value, $bugStatuses, true)) {
            $nextStatus = 'ready_for_retest';
        } elseif (in_array('testing', $moduleStatuses, true)) {
            $nextStatus = in_array($build->status, ['ready_for_retest', 'retesting'], true)
                ? 'retesting'
                : 'testing';
        } elseif ($build->status === 'changes_required') {
            $nextStatus = 'ready_for_retest';
        } else {
            $nextStatus = $build->status;
        }

        if ($nextStatus !== $build->status) {
            $build->update(['status' => $nextStatus]);
        }

        return $build;
    }
}
