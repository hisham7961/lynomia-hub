<?php

namespace App\Support\Insights\Duties;

use App\Models\User;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;

/** مهمّةٌ واحدةٌ لما تأخّر من التزامات الشركة ومخاطرها، بقرار إنسان. ونصُّها أعدادٌ لا عناوين: قد تُسند إلى من لا يرى السجلّ */
class DutyFollowUp extends CaseFollowUp
{
    public function watch(): CaseWatch
    {
        return new DutyWatch();
    }

    protected function remedy(): string
    {
        return 'compliance';
    }

    protected function words(string $companyId, array $cases): ?array
    {
        $n = fn (string $end) => count(array_filter(array_keys($cases), fn ($k) => str_ends_with((string) $k, $end)));
        $parts = array_filter(['التزاماتٌ متأخّرة' => $n(':late'), 'التزاماتٌ يقترب موعدُها بلا دليل' => $n(':due'), 'التزاماتٌ ينتهي دليلُها أو يقترب موعدُها' => $n(':soon'), 'مخاطرُ تحتاج مراجعةً أو ضابطاً' => $n(':risk')]);
        if ($parts === [] && ! isset($cases['unproven'])) return null;
        $lines = array_map(fn (string $k, int $v) => "- {$k}: {$v}", array_keys($parts), $parts);
        if (isset($cases['unproven'])) $lines[] = '- التزاماتٌ مكتوبٌ أنّها سليمةٌ بلا دليل';

        return ['title' => 'التزاماتٌ ومخاطرُ تحتاج عملاً في ' . self::company($companyId), 'body' => implode("\n", $lines) . "\n\nالتفاصيلُ في شاشة الامتثال. المتأخّرُ يُجدَّد ثم يُسند دليلُه بتاريخ سريانه."];
    }

    protected function seen(User $u, string $companyId): array
    {
        $out = [];
        foreach (DutyBook::forReader($u, $companyId) as $d) {
            if (in_array($d['state'], [DutyJudge::LATE, DutyJudge::SOON], true)) $out[] = $d['key'] . ':' . $d['state'];
            elseif (DutyWatch::unproven($d)) $out[] = $d['key'] . ':due';
        }
        foreach (RiskBook::forReader($u, $companyId) as $r) if ($r['urgent']) $out[] = $r['key'] . ':risk';

        return $out;
    }

    protected function about(string $companyId, array $new): array
    {
        return (new DutyWatch())->every($companyId);
    }

    protected function screen(string $companyId, bool $absolute = true): string
    {
        return route('compliance.board', ['company' => $companyId], $absolute);
    }

    public function mayDecide(?User $u, string $companyId): bool
    {
        return $u !== null && hub_can($u, 'tasks', 'a') && ! hub_needs_approval($u, 'tasks', 'a') && DutyBook::companies($u, [$companyId]) !== [];
    }
}
