<?php

namespace App\Support\Insights\Duties;

use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Platform\Counted;

/** ما تأخّر من الالتزامات أو دخل مهلةَ تنبيهه بدليلٍ وبلا دليل، والخطرُ الذي فات موعدُ مراجعته أو علت درجتُه بلا ضابطٍ أو مسؤول */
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

    /** ومعه نظرةُ اليوم إلى ملفّات الأدلّة على القرص، قبل الحكم بها */
    protected function cases(string $companyId): ?array
    {
        Proof::lookCompany($companyId);

        return parent::cases($companyId);
    }

    protected function all(string $companyId): array
    {
        $out = [];
        $bare = 0;
        foreach (DutyBook::forCompany($companyId) as $d) {
            if ($d['state'] === DutyJudge::NONE && $d['claim'] !== null) $bare++;
            [$end, $rank, $says] = match (true) {
                $d['state'] === DutyJudge::LATE => ['late', 0, 'تأخّر: '],
                self::unproven($d) => ['due', 2, 'يقترب موعدُه بلا دليل: '],
                $d['state'] === DutyJudge::SOON => ['soon', 3, 'ينتهي قريباً: '],
                default => [null, 0, ''],
            };
            if ($end === null) continue;
            // تاريخُ الدليل لا يُكتب في تنبيه: قارئُه يرى الالتزامَ وقد لا يرى الوثيقة
            $why = $d['by'] === null || $d['deadline'] === $d['due'] ? $d['why'] . ($d['deadline'] ? '. الموعد ' . $d['deadline'] : '') : ($end === 'late' ? 'انتهى دليلُه ولم يُجدَّد' : 'ينتهي دليلُه قريباً');
            if ($d['by'] !== null && $end === 'due') $why = 'لا دليلَ قائماً عليه. الموعد ' . $d['deadline'];
            // المتأخّرُ مفتاحٌ غيرُ القريب: ما قيل عنه «قريباً» يُقال مرّةً أخرى حين يفوت
            $out["{$d['key']}:{$end}"] = ['rank' => $rank, 'owner_id' => $d['owner_id'], 'title' => $says . $d['title'], 'subject' => mb_substr($d['title'], 0, 120), 'body' => $why . '.',
                'severity' => $rank === 0 ? 'high' : 'medium', 'module' => $d['module'], 'record_id' => $d['id'], 'fields' => ['title', 'due']];
        }
        foreach (RiskBook::forCompany($companyId) as $r) {
            if (! $r['urgent']) continue;
            $out["{$r['key']}:risk"] = ['rank' => 1, 'owner_id' => $r['owner_id'], 'title' => 'خطر: ' . $r['title'], 'subject' => mb_substr($r['title'], 0, 120), 'body' => $r['needs'] . '.', 'severity' => 'high', 'module' => 'issues', 'record_id' => $r['id'],
                'fields' => ['title', 'reviewOn', 'likelihood', 'severity', 'controls']];
        }
        if ($bare > 0) $out['unproven'] = ['rank' => 4, 'title' => Counted::of($bare, 'duty') . ' كُتب أنّها سليمةٌ ولا دليلَ عليها', 'subject' => null, 'body' => 'أسنِد لكلٍّ منها دليلَه بتاريخ سريانه.', 'severity' => 'medium',
            'link' => route('compliance.board', ['company' => $companyId, 'tab' => 'duties', 'state' => DutyJudge::NONE], false)];

        return $out;
    }

    /** داخل مهلته ولا دليلَ يُعرف أنّه يغطّيه @param array<string, mixed> $d */
    public static function unproven(array $d): bool
    {
        return $d['near'] && in_array($d['state'], [DutyJudge::NONE, DutyJudge::UNKNOWN], true);
    }
}
