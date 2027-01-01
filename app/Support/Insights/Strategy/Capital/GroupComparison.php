<?php

namespace App\Support\Insights\Strategy\Capital;

use App\Models\Group\CompanyGroup;
use App\Models\Group\GroupRun;
use App\Models\User;
use App\Support\Group\Groups;
use App\Support\Group\Runs;
use App\Support\Group\Statement;
use App\Support\Insights\Strategy\SectionAccess;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Group/Performance.php
 *
 * شركاتُ مجموعةٍ بعضُها بجانب بعض، من **آخر قوائم اعتُمدت** لا من دفاتر اليوم. وأرقامُ كلِّ شركةٍ قبل استبعاد ما بينها.
 * يراها من يقرأ القوائمَ نفسَها؛ ومن لا يرى شركةً منها لا يرى المقارنةَ ولا أن ثَمّ مجموعة.
 */
final class GroupComparison
{
    private const LINES = ['income' => ['income', 'مجموعُ الإيرادات'], 'profit' => ['income', 'ربحُ الفترة'], 'assets' => ['balance', 'مجموعُ الأصول'], 'equity' => ['balance', 'مجموعُ حقوق الملكيّة']];

    /** @return list<array<string, mixed>> */
    public static function of(User $u): array
    {
        if (! Runs::areReady() || Statement::denied($u) !== null) return [];
        $on = SectionAccess::companyIds(SectionAccess::GROUP, $u);
        $runs = Runs::of($u, null, 60)->filter(fn (object $r) => $r instanceof GroupRun && $r->state === 'approved' && $r->replaced_at === null && array_diff(Runs::companiesOf($r), $on) === []);
        $names = CompanyGroup::query()->whereIn('id', $runs->pluck('group_id')->unique()->all())->whereNull('archived_at')->orderBy('id')->pluck('name', 'id');
        $out = [];
        foreach ($runs->groupBy('group_id') as $g => $some) {
            $r = $some->first();
            if (! $r instanceof GroupRun || ! isset($names[$g])) continue;
            $out[] = self::row($u, (string) $names[$g], $r, self::yearAgo($some, $r));
        }
        usort($out, fn (array $a, array $b) => strcmp($a['group'], $b['group']) ?: strcmp((string) $a['run']->id, (string) $b['run']->id));

        return $out;
    }

    /** المعتمدةُ للأشهر نفسِها من السنة الماضية @param Collection<int, GroupRun> $some */
    private static function yearAgo(Collection $some, GroupRun $r): ?GroupRun
    {
        $at = fn (string $d, bool $end) => ($x = CarbonImmutable::parse($d)->startOfMonth()->subYear()) && $end ? $x->endOfMonth()->toDateString() : $x->toDateString();
        [$from, $to] = [$at($r->from(), false), $at($r->to(), true)];

        return $some->first(fn (object $x) => $x instanceof GroupRun && $x->from() === $from && $x->to() === $to);
    }

    /** @return array<string, mixed> */
    private static function row(User $u, string $group, GroupRun $r, ?GroupRun $before): array
    {
        $c = $r->frozen();
        $was = $before?->frozen();
        $names = Groups::names($u, Runs::companiesOf($r));
        [$now, $then] = [self::figures($c), $was !== null && $was['currency'] === $c['currency'] ? self::figures($was) : null];
        $rows = [];
        foreach ([...array_keys($names), 'total'] as $k) {
            $x = $now[$k];
            $old = $was !== null && self::isAlike((string) $k, $c, $was) ? $then[$k]['income'] ?? null : null;
            $rows[] = ['key' => $k, 'name' => $k === 'total' ? 'المجموعة، بعد استبعاد ما بينها' : $names[$k], 'figures' => $x, 'margin' => self::percent($x['profit'], $x['income']),
                'grew' => $old === null ? null : self::percent((string) BigDecimal::of($x['income'])->minus($old), $old)];
        }

        return ['group' => $group, 'run' => $r, 'touched' => Runs::touched($u, $r), 'touched_before' => $then === null || $before === null ? [] : Runs::touched($u, $before), 'currency' => $c['currency'], 'rows' => $rows, 'before' => $then === null ? null : $before];
    }

    /**
     * أتُقارن بنفسها؟ نموُّ شركةٍ دخلت أو خرجت بين السنتين، أو كانت في إحداهما بعضَ الأشهر، ليس نموّاً. والمجموعةُ بشركاتها كلِّها.
     *
     * @param  array<string, mixed>  $now
     * @param  array<string, mixed>  $was
     */
    public static function isAlike(string $k, array $now, array $was): bool
    {
        [$a, $b] = [self::whole($now), self::whole($was)];
        if ($k !== 'total') return in_array($k, $a, true) && in_array($k, $b, true);
        $all = fn (array $c) => collect($c['members'])->pluck('company')->sort()->values()->all();

        return $a === $b && $a === $all($now) && $b === $all($was);
    }

    /** من كانت فيها من أوّل يوم @param array<string, mixed> $c @return list<string> */
    public static function whole(array $c): array
    {
        return array_values(collect($c['members'])->where('from', $c['period']['from'])->pluck('company')->sort()->values()->all());
    }

    /** @param array<string, mixed> $c @return array<string, array{income: string, profit: string, assets: string, equity: string}> */
    private static function figures(array $c): array
    {
        $sheet = Statement::sheet($c, false);
        $out = [];
        foreach (self::LINES as $what => [$of, $label]) foreach ($sheet[$of] as $row) if ($row['level'] === 'total' && $row['label'] === $label) {
            foreach ($row['cells'] as $k => $v) if (! in_array($k, [Statement::OUT, Statement::ENTRIES], true)) $out[$k][$what] = $v;
            $out['total'][$what] = $row['total'];
        }

        return $out;
    }

    private static function percent(string $of, string $over): ?string
    {
        return BigDecimal::of($over)->isLessThanOrEqualTo(0) ? null : (string) BigDecimal::of($of)->multipliedBy(100)->dividedBy($over, 1, RoundingMode::HalfUp);
    }
}
