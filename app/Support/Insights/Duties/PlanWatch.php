<?php

namespace App\Support\Insights\Duties;

use App\Support\Insights\Commerce\CaseFollowUp;

/** خطّةُ استمراريةٍ لم تُتمرَّن في مدّتها، أو لم ينجح آخرُ تمرينها */
final class PlanWatch extends KeptWatch
{
    public function feature(): string
    {
        return PlanBook::FEATURE;
    }

    public function domain(): string
    {
        return 'continuity';
    }

    public function kind(): string
    {
        return 'continuity_followup';
    }

    public function module(): string
    {
        return 'policies';
    }

    protected function followUp(): CaseFollowUp
    {
        return new PlanFollowUp();
    }

    protected function all(string $companyId): array
    {
        $out = [];
        foreach (PlanBook::forCompany($companyId) as $p) {
            if (! in_array($p['state'], ['late', 'failed'], true)) continue;
            $out["{$p['key']}:{$p['state']}"] = ['rank' => $p['state'] === 'late' ? 0 : 1, 'owner_id' => $p['owner_id'], 'title' => PlanBook::STATES[$p['state']] . ': ' . $p['title'], 'subject' => mb_substr($p['title'], 0, 120), 'severity' => 'high', 'module' => 'policies', 'record_id' => $p['id'],
                'body' => $p['state'] === 'late' ? 'كان موعدُ تمرينها ' . $p['due'] . '.' : 'التمرينُ في ' . $p['last']['day'] . '. ما كُشف فيه في صفحة الخطّة.', 'fields' => ['title']];
        }

        return $out;
    }
}
