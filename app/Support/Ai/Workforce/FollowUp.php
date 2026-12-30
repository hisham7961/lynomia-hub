<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\User;
use App\Support\Ai\Proposals\ActionProposal;
use App\Support\Ops\Remediation;

/** ما يريد الموظفُ الرقميُّ فعلَه في Hub: مهمّةُ متابعةٍ يفتحها من يعتمدها، بحقِّه هو. والمحجوبُ عنه مصدرُها لا يراها */
final class FollowUp implements ActionProposal
{
    public const KIND = 'workforce_followup';

    private static function run(AiProposal $p): ?AiRun
    {
        return AiRun::query()->with('deployment')->find((string) $p->current_value);
    }

    /** @return array{title:string, why:string} */
    private static function draft(AiProposal $p): array
    {
        $d = (array) json_decode((string) $p->proposed_value, true);

        return ['title' => (string) ($d['title'] ?? ''), 'why' => (string) ($d['why'] ?? '')];
    }

    public function canAct(User $u, AiProposal $p): bool
    {
        $r = self::run($p);

        return $r !== null && hub_can($u, 'tasks', 'a') && Drafts::readable($u, $r);
    }

    public function summary(AiProposal $p): string
    {
        $d = self::draft($p);

        return 'تُفتح مهمة: ' . $d['title'] . ($d['why'] === '' ? '' : ' — ' . $d['why']);
    }

    /** لا صفحةَ تُعدَّل فيها قبل الاعتماد: تُعتمد أو تُرفض، والمسودةُ تحتها في صفحة المهمّة نفسِها */
    public function url(AiProposal $p): ?string
    {
        return null;
    }

    public function stale(AiProposal $p): ?string
    {
        $r = self::run($p);

        return match (true) {
            $r === null => 'لم تعد جولة العمل موجودة',
            in_array($r->state, ['returned', 'stopped'], true) => 'أُعيدت المسودة التي بُني عليها',
            in_array($r->state, ['review', 'accepted'], true) => null,
            default => 'المسودة لم تكتمل بعد',
        };
    }

    public function apply(User $u, AiProposal $p, array $input): array
    {
        $r = self::run($p);
        $d = self::draft($p);
        if ($r === null || $d['title'] === '') return ['ok' => false, 'why' => 'الاقتراح ناقص'];
        $res = Remediation::open(['kind' => 'digital', 'module' => 'tasks', 'record' => (string) $p->record_id, 'key' => 'digital:' . $r->id, 'title' => $d['title'],
            'body' => trim($d['why'] . "\n\nاقترحها «" . $r->deployment?->name . '» (موظف رقمي) واعتمدها إنسان.'), 'company_id' => $r->company_id, 'project_id' => $r->task?->project_id, 'name' => $d['title']], $input, $u);

        return ['ok' => true, 'value' => (string) $res['task']->id];
    }
}
