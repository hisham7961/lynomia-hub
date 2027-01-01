<?php

namespace App\Support\Sources;

use App\Models\Company;
use App\Models\Mirror\OdooCheck;
use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSyncReject;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\Odoo\RowRejected;
use App\Support\Sources\Odoo\SourceCheck;
use Illuminate\Support\Collection;

/**
 * **هل يُعتمد على ما استُورد؟** لكلِّ شركةٍ ومجال: مفعَّلٌ أم لا، وإلى متى اكتمل، ومن أيّ يومٍ يبدأ،
 * وما رُفض وسببُه، وماذا قالت المطابقةُ مع أودو. ولا يُذكر مجالٌ لمن لا يقرؤه، ولا شركةٌ ليست له.
 */
final class SourceQuality
{
    /** الصفُّ ⇒ مجالُه (null = المبيعات)، ومجموعةُ حداثته، واسمُه، وما يُقارَن منه بأودو */
    private const PARTS = [
        'orders' => [null, 'orders', 'أوامر البيع', ['orders']],
        'invoices' => [null, 'invoices', 'الفواتير', ['invoices']],
        'ledger' => ['books', 'aging', 'الدفتر والتسويات', ['ledger', 'receivable', 'payable']],
        'payments' => ['books', 'payments', 'الدفعات', ['payments']],
        'stock' => ['stock', 'stock', 'المخزون', ['stock']],
        'purchases' => ['purchases', 'purchases', 'المشتريات', ['purchases']],
        'products' => [null, 'products', 'الأصناف', ['products']],
        'customers' => [null, 'customers', 'العملاء', ['partners']],
    ];

    /** ما لا يُقابَل بأودو، وسببُه */
    private const NEVER = ['stock' => 'قيمةُ المخزون لا تُقابَل: الاستيرادُ يجلب الكميّات وحدَها، فلا قيمةَ عندنا تُقارَن بما في أودو'];

    /** الشركاتُ التي يُعرض حالُها: للمالك كلُّ مربوطةٍ ولو لم تُفعَّل، ولغيره ما يقرأ أرقامَه @return array<string, string> */
    public static function companies(?User $u): array
    {
        if (MirrorScope::denied($u) !== null || ! SchemaCache::hasTable('odoo_companies')) return [];
        $ids = MirrorScope::hubCompanies($u);
        if (hub_is_owner($u)) {
            $linked = OdooCompany::query()->whereNull('removed_at')->whereNotNull('company_id')->whereIn('connection_id', \App\Models\OdooConnection::query()->select('id'))
                ->distinct()->orderBy('company_id')->pluck('company_id')->map('strval')->all();
            $ids = [...$linked, ...array_filter($ids, fn (string $id) => ! in_array($id, $linked, true) && RemovedSource::at($id) !== null)];
        }

        return Company::query()->whereIn('id', $ids)->get(['id', 'name_ar', 'name_en'])->sortBy([['name_ar', 'asc'], ['id', 'asc']])
            ->mapWithKeys(fn ($c) => [(string) $c->id => trim((string) ($c->name_ar ?: $c->name_en))])->all();
    }

    /** المجالاتُ التي يقرؤها @return list<string> */
    public static function parts(User $u): array
    {
        return array_keys(array_filter(self::PARTS, fn (array $p) => $p[0] === null || MirrorScope::deniedArea($p[0], $u) === null));
    }

    /**
     * صفوفُ شركةٍ واحدةٍ من `companies()`.
     *
     * @return list<array{key: string, label: string, on: bool, tone: string, state: string, through: ?\Carbon\CarbonImmutable, since: ?string, gaps: list<string>, check: ?list<array<string, mixed>>, open?: ?string}>
     */
    public static function rows(User $u, string $companyId): array
    {
        $out = [];
        $live = MirrorScope::hubCompanies($u, [$companyId]) !== [];
        $figures = SourceMonths::figures($u, $companyId);
        foreach (self::PARTS as $key => [$area, $group, $label, $measures]) {
            if ($area !== null && MirrorScope::deniedArea($area, $u) !== null) continue;
            $sources = $area === null ? MirrorScope::sources($u, [$companyId]) : MirrorScope::areaSources($area, $u, [$companyId]);
            if ($sources->isEmpty()) {
                $waits = $area !== null && ! $live && CompanyFeatures::on(MirrorScope::AREAS[$area]['feature'], $companyId);
                $out[] = ['key' => $key, 'label' => $label, 'on' => false, 'tone' => 'g', 'state' => $waits ? 'متوقّفٌ مع المبيعات' : (RemovedSource::toldTo($u, $companyId, $area) ? RemovedSource::NOTE : 'غيرُ مفعَّل'), 'through' => null, 'since' => null, 'gaps' => [], 'check' => null];
                continue;
            }
            $f = MirrorFreshness::for($sources, $group);
            $check = array_map(fn (string $m) => ['measure' => $m, 'label' => SourceCheck::label($m), 'now' => isset(SourceCheck::AS_NOW[$m])] + self::check($sources, $m, $m !== 'payments' || Books::seesCash($u), Books::seesTax($u)), $measures);
            $twins = $f['state'] === 'never' || $f['absent'] !== [] ? [] : SourceTwins::notes($key, $sources);
            [$tone, $state] = match (true) {
                $f['absent'] !== [] => ['g', 'غيرُ مثبّتٍ في المصدر'],
                $f['state'] === 'never' => ['wn', 'أوّلُ استيرادٍ لم يكتمل'],
                $f['state'] === 'stale' => ['bad', 'توقّف التحديث'],
                $f['unmatched'] !== null => ['bad', 'رُفض تطابقُه مع أودو'],
                array_sum(array_column($check, 'differs')) > 0 => ['bad', 'لا يطابق أودو'],
                $f['held'] > 0 => ['wn', 'ينقصه ما رُفض'],
                $twins !== [] => ['wn', $key === 'products' ? 'فيه رموزٌ مكرّرة' : 'فيه ما لا بنودَ له'],
                default => ['ok', 'مكتمل'],
            };
            $out[] = ['key' => $key, 'label' => $label, 'on' => true, 'tone' => $tone, 'state' => $state, 'through' => $f['complete_through'], 'since' => $f['since_day'],
                'gaps' => [...self::gaps($f, $sources, $group), ...$twins, ...(isset(self::NEVER[$key]) ? [self::NEVER[$key]] : [])], 'check' => $check,
                'open' => isset($figures[$open = SourceMonths::figureOf(collect($check)->firstWhere('differs', '>', 0)['measure'] ?? $measures[0])]) ? $open : null];
        }

        return $out;
    }

    /** @param Collection<int, OdooCompany> $sources @return list<string> */
    private static function gaps(array $f, Collection $sources, string $group): array
    {
        $say = [];
        if ($f['absent'] !== []) $say[] = 'ليس في أودو «' . implode('» ولا «', $f['absent']) . '»: التطبيقُ غيرُ مثبّت، والرقمُ مجهولٌ لا صفر';
        elseif ($f['state'] === 'never') $say[] = 'لا يُعرض رقمٌ منه حتى يكتمل أوّلُ استيراد';
        if ($f['state'] === 'stale') $say[] = 'ما حدث في أودو بعد هذا الوقت لم يصل';
        if ($f['unmatched'] !== null) array_push($say, ...MirrorFreshness::unmatchedNote($f['unmatched']));
        $why = OdooSyncReject::query()->whereIn('connection_id', $sources->pluck('connection_id')->unique()->all())->whereIn('entity', MirrorFreshness::entities($group))
            ->where(fn ($q) => $q->whereNull('odoo_company_id')->orWhereIn('odoo_company_id', $sources->pluck('id')->all()))
            ->groupBy('code')->orderBy('code')->selectRaw('code, count(*) as n')->pluck('n', 'code');
        foreach ($why as $code => $n) $say[] = "لم يُحفظ {$n}: " . (RowRejected::LABELS[$code] ?? $code) . '. تُعاد المحاولةُ مع كلِّ استيراد';

        return $say;
    }

    /**
     * @param  Collection<int, OdooCompany>  $sources
     * @param  bool  $amounts  false = المبالغُ محجوبةٌ عن هذا القارئ، ويبقى العددُ والحال
     * @param  bool  $taxes  false = مبلغُ الضريبة وحدَه محجوب
     * @return array{done: bool, differs: int, moved: int, agrees: int, failed: int, from: ?string, to: ?string, at: ?\Carbon\CarbonImmutable, amounts: bool, months: list<array{month: ?string, words: string, reason: ?string, totals: array<int, array{key: string, source: string, mirror: string}>}>}
     */
    private static function check(Collection $sources, string $measure, bool $amounts, bool $taxes): array
    {
        $rows = OdooCheck::query()->whereIn('odoo_company_id', $sources->pluck('id')->all())->where('measure', $measure)->get()->sortBy([['from_day', 'desc'], ['id', 'asc']]);
        $n = $rows->countBy('status');
        $month = fn (mixed $day) => $day === null || isset(SourceCheck::AS_NOW[$measure]) ? null : substr((string) $day, 0, 7);

        return ['done' => $rows->isNotEmpty(), 'differs' => (int) ($n['differs'] ?? 0), 'moved' => (int) ($n['moved'] ?? 0), 'agrees' => (int) ($n['agrees'] ?? 0), 'failed' => (int) ($n['unavailable'] ?? 0),
            'from' => $month($rows->min('from_day')), 'to' => $month($rows->max('from_day')),
            'at' => $rows->isEmpty() ? null : \Carbon\CarbonImmutable::parse((string) $rows->max('checked_at'), (string) config('app.timezone')), 'amounts' => $amounts,
            'months' => $rows->where('status', 'differs')->take(12)->map(fn ($r) => ['month' => $month($r->from_day), 'words' => SourceCheck::words((int) $r->missing, (int) $r->extra, (int) $r->changed), 'reason' => $r->reason,
                'totals' => $amounts ? array_map(fn (array $t) => ['source' => SourceMonths::written($t['source'], strtok($t['key'], '|')), 'mirror' => SourceMonths::written($t['mirror'], strtok($t['key'], '|'))] + $t,
                    array_values(array_filter($r->totals ?? [], fn (array $t) => ! SourceCheck::close($t['source'], $t['mirror']) && ($taxes || ! str_ends_with($t['key'], '|amount_tax'))))) : []])->values()->all()];
    }
}
