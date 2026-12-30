<?php

namespace App\Support\Insights\Duties;

use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Platform\Counted;

/** ما تأخّر أو يقترب من الالتزامات، والخطرُ الذي فات موعدُ مراجعته أو علت درجتُه بلا ضابطٍ أو مسؤول */
final class DutyWatch extends KeptWatch
{
    public function feature(): string
    {
        return DutyBook::FEATURE;
    }

    public function domain(): string
    {
        return 'compliance';
    }

    public function kind(): string
    {
        return 'duty_followup';
    }

    public function module(): string
    {
        return 'compliance';
    }

    protected function followUp(): CaseFollowUp
    {
        return new DutyFollowUp();
    }

    protected function all(string $companyId): array
    {
        $late = $soon = $risks = [];
        $bare = 0;
        foreach (DutyBook::forCompany($companyId) as $d) {
            if ($d['state'] === DutyJudge::NONE && $d['claim'] !== null) $bare++;
            if (! in_array($d['state'], [DutyJudge::LATE, DutyJudge::SOON], true)) continue;
            $is = $d['state'] === DutyJudge::LATE;
            // المتأخّرُ مفتاحٌ غيرُ القريب: ما قيل عنه «قريباً» يُقال مرّةً أخرى حين يفوت
            $case = ['title' => ($is ? 'تأخّر: ' : 'ينتهي قريباً: ') . $d['title'], 'subject' => mb_substr($d['title'], 0, 120), 'body' => $d['why'] . ($d['deadline'] ? '. الموعد ' . $d['deadline'] : '') . '.',
                'severity' => $is ? 'high' : 'medium', 'module' => $d['module'], 'record_id' => $d['id'], 'fields' => ['title', 'due'], 'recipients' => self::told($d['module'], $companyId, $d['owner_id'])];
            if ($is) $late["{$d['key']}:late"] = $case;
            else $soon["{$d['key']}:soon"] = $case;
        }
        foreach (RiskBook::forCompany($companyId) as $r) {
            if (! $r['late'] && ! ((int) $r['score'] >= 12 && $r['needs'] !== null)) continue;
            $risks["{$r['key']}:risk"] = ['title' => 'خطر: ' . $r['title'], 'subject' => mb_substr($r['title'], 0, 120), 'body' => $r['needs'] . '.', 'severity' => 'high', 'module' => 'issues', 'record_id' => $r['id'],
                'fields' => ['title', 'reviewOn', 'likelihood', 'severity', 'controls'], 'recipients' => self::told('issues', $companyId, $r['owner_id'])];
        }
        $claims = $bare === 0 ? [] : ['unproven' => ['title' => Counted::of($bare, 'duty') . ' كُتب أنّها سليمةٌ ولا دليلَ عليها', 'subject' => null, 'body' => 'أسنِد لكلٍّ منها دليلَه بتاريخ سريانه.', 'severity' => 'medium',
            'link' => route('compliance.board', ['company' => $companyId, 'tab' => 'duties', 'state' => DutyJudge::NONE], false)]];

        return $late + $risks + $soon + $claims;
    }
}
