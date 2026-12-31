<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Sales\SalesScreen;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SalesQuestion;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportDefinition;
use App\Support\Reports\ReportRun;
use App\Support\Sources\MirrorScope;

/** **«شغّل تقريرَ الأعمار للشركة»** — تقريرُ الكتالوج نفسُه: أرقامُه أرقامُ شاشته، ورابطُه يفتحها */
final class RunReportTool implements AskTool
{
    private const ROWS = 15;

    /** قوائمُ فيها رصيدُ الضريبة لمن يراها */
    private const TAXED = ['profit', 'expense_kinds', 'income_kinds', 'balance', 'trial', 'cashflow'];

    /** أنواعُ أعمدة التقرير بوحدات الأرقام المقيسة */
    private const UNITS = ['money' => 'currency', 'count' => 'count', 'percent' => 'percent', 'number' => 'quantity'];

    public function key(): string
    {
        return 'hub_run_report';
    }

    public function modules(): array
    {
        return [];
    }

    public function schema(User $u, array $catalog): ?array
    {
        $of = ReportCatalogue::runnableFor($u);
        if ($of === []) return null;

        return [
            'description' => 'يشغّل تقريراً من كتالوج Hub لشركةٍ وفترة ويعيد رقمَه الأوّلَ ومقارنتَه وأوّلَ صفوفه. استعملها حين يُسمّي السائلُ تقريراً أو حين لا أداةَ أخصُّ بالسؤال. المفاتيح: '
                . implode('، ', array_map(fn (ReportDefinition $d) => "{$d->key} = {$d->title}", $of)) . '.',
            'properties' => [
                'report' => ['type' => 'string', 'enum' => array_values(array_map(fn (ReportDefinition $d) => $d->key, $of))],
                'company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
                'period' => ['type' => 'string', 'enum' => array_values(array_diff(array_keys(SalesScreen::PERIODS), ['custom'])), 'description' => 'month = الشهرُ حتى أمس، last_month = الشهرُ الماضي كاملاً'],
                'compare' => ['type' => 'string', 'enum' => array_keys(DateRange::MODES)],
                'by' => ['type' => 'string', 'enum' => array_keys(SalesQuestion::BY), 'description' => 'للمبيعات وحدَها'],
            ],
            'required' => ['report'],
        ];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $d = ReportCatalogue::find($u, (string) $args['report']);
        if ($d === null) return AskToolResult::unavailable('تقريرٌ غيرُ متاحٍ لك');
        $pick = CompanyPick::of(array_map('strval', array_keys(ReportCatalogue::companies($u, $d))), $args['company'] ?? null);
        if ($pick->ask !== null) return $pick->ask;
        $run = ReportRun::open($u, $d->key, ['company' => $pick->id] + array_intersect_key($args, ['period' => 1, 'compare' => 1, 'by' => 1]));
        if ($run === null) return AskToolResult::unavailable('تقريرٌ غيرُ متاحٍ لك');
        $a = $run->answer();
        if (! $run->ok() || $a['headline'] === null) return AskToolResult::unavailable((string) ($a['reason'] ?? 'الرقمُ غيرُ متاح'));

        $source = $d->url($run->filters->link(), false);
        $days = fn (?array $p) => $p === null ? null : ['from' => (string) $p['from'], 'to' => (string) $p['to']];
        $period = $a['as_of'] !== null ? ['from' => (string) $a['as_of'], 'to' => (string) $a['as_of']] : $days($a['period']);
        // كلُّ رقمٍ بفترته هو: رقمُ المقارنة لأيّامها لا لأيّام السؤال
        $m = fn (string $label, ?string $v, string $type, ?array $of = null) => $v === null || ! isset(self::UNITS[$type]) ? null : new MeasuredValue($label, $v, self::UNITS[$type], $type === 'money' ? (string) $a['currency'] : null, $source,
            (string) ($a['definition'] ?? $d->question), $of ?? $period, (string) ($a['complete_through'] ?? 'غيرُ معلوم'));
        $h = $a['headline'];
        $measured = [$m($h['label'], $h['value'], $h['type']), $m($h['label'] . '، الفترةُ المقابلة', $h['previous'], $h['type'], $days($a['comparison'])), $m('الفرقُ في ' . $h['label'], $h['delta'], $h['type']), $m('نسبةُ التغيّر في ' . $h['label'], $h['pct'], 'percent'),
            ...array_map(fn (array $x) => $m($x['label'], $x['value'], $x['type']), $a['measures'])];
        [$lines, $total] = $run->rows(1, self::ROWS);
        $rows = array_map(fn (array $r) => array_filter($r['cells'], fn (?string $v) => $v !== null), array_values(array_filter($lines, fn (array $r) => $r['level'] !== 'heading')));
        $more = $total > count($lines);
        $part = 'الصفوفُ هنا ' . count($rows) . "، وسطورُ التقرير {$total}" . (count($rows) < count($lines) ? ' بعناوين أقسامه' : '') . ': قل إنها جزءٌ منه.';

        return AskToolResult::ok($rows, array_values(array_filter($measured)), [], implode(' ', array_filter(["التقرير: {$d->title}. الشركة: {$pick->name}. {$run->when()}.",
            'الأعمدة: ' . implode('، ', array_map(fn (array $c) => "{$c['key']} = {$c['label']}", $a['columns'])) . '.', $a['complete'] ? null : 'المصدرُ لم يصل كاملاً لهذه الفترة: قل ذلك مع الرقم.',
            $h['previous'] === null || $run->against() === null ? null : "المقابلة: {$run->against()}.", $a['comparison_reason'] === null ? null : "بلا مقارنة: {$a['comparison_reason']}.",
            ...$a['gaps'], ...$a['notes'], $more ? $part : null])),
            $more, ['report' => $d->key, 'company' => $pick->id, 'names' => MirrorScope::seesCustomers($u), 'tax' => Books::seesTax($u)]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        // قائمةُ شركاتٍ بلا أرقام (`CompanyPick`)
        if (! isset($seen['report'])) return ($ids = (array) ($seen['companies'] ?? [])) !== [] && array_diff($ids, MirrorScope::hubCompanies($u)) === [];
        $d = ReportCatalogue::find($u, (string) $seen['report']);

        return $d !== null && isset(ReportCatalogue::companies($u, $d)[(string) ($seen['company'] ?? '')]) && (($seen['names'] ?? true) === false || MirrorScope::seesCustomers($u))
            && (! in_array($d->key, self::TAXED, true) || ($seen['tax'] ?? true) === false || Books::seesTax($u));
    }
}
