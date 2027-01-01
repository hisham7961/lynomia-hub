<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\KpiDef;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Insights\KpiCentre;
use App\Support\Insights\KpiMath;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Tax\RecordedTax;
use App\Support\Metrics\MetricRegistry;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\MirrorScope;

/**
 * **«كيف تُحسب المبيعات عندنا؟»** (C-028) — تعريفُ كلِّ رقمٍ يقرؤه السائل: ما يدخله وما لا يدخله، ومن أين، ومتى تغيّرت قاعدتُه.
 * تعريفاتٌ لا أرقام: والرقمُ من أداته.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Tools/Definitions/MetricCatalogueTool.php
 */
final class MetricGuideTool implements AskTool
{
    private const DIMENSIONS = ['product' => 'المنتج', 'channel' => 'القناة', 'customer' => 'العميل'];

    public function key(): string
    {
        return 'hub_metric_guide';
    }

    public function modules(): array
    {
        return [];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (array_filter(self::doors($u)) === []) return null;

        return ['description' => 'كيف يُحسب كلُّ رقمٍ في النظام: ما يدخله وما لا يدخله، ومصدرُه، وبمَ يُفصَّل، ومتى تغيّرت قاعدتُه. يعيد التعريفَ لا الرقم. **استعملها حين يُسأل عن معنى مؤشرٍ أو كيف حُسب أو ما الفرقُ بين رقمين.**',
            'properties' => ['find' => ['type' => 'string', 'description' => 'كلمةٌ من اسم المؤشر أو تعريفه؛ وبلا كلمةٍ تعود المؤشراتُ كلُّها']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $on = self::doors($u);
        $rows = [];
        if ($on['sales']) foreach (MetricRegistry::all() as $m) {
            $by = array_values(array_intersect_key(self::DIMENSIONS, array_flip($m->dimensionsFor(MirrorScope::seesCustomers($u)))));
            $rows[] = ['name' => $m->label, 'means' => $m->definition, 'source' => $m->documents . ' المنقولةُ من أودو', 'split_by' => implode('، ', $by), 'rule_since' => null, 'page' => route('companysales.index', ['metric' => $m->key])];
        }
        if ($on['books']) foreach (Books::NAMES as $k => [$label, $means]) {
            if ($k !== RecordedTax::SHEET || $on['tax']) $rows[] = ['name' => $label, 'means' => $means, 'source' => 'القيودُ المرحّلةُ المنقولةُ من أودو', 'split_by' => null, 'rule_since' => null, 'page' => route('companybooks.index')];
        }
        $ids = [];
        foreach ($on['kpis'] ? self::defs($u) : [] as $k) {
            $r = KpiCentre::rule($k, $u);
            $ids[] = (string) $k->id;
            $rows[] = ['name' => (string) $k->name, 'means' => $r['words'], 'source' => implode('، ', array_unique(array_column($r['sources'], 'label'))) . '، من سجلات النظام', 'split_by' => null,
                'rule_since' => $r['since'] === null ? null : "النسخة {$r['version']} منذ " . substr((string) $r['since'], 0, 10), 'page' => route('kpis.index')];
        }
        $ask = hub_ar_norm((string) ($args['find'] ?? ''));
        $all = count($rows);
        if ($ask !== '') $rows = array_values(array_filter($rows, fn (array $r) => str_contains(hub_ar_norm($r['name'] . ' ' . $r['means']), $ask)));
        $n = count($rows);
        $shown = array_slice($rows, 0, AskPolicy::MAX_ROWS_PER_TOOL);

        return AskToolResult::ok($shown, [], [], implode(' ', array_filter([$n === 0 ? "لا مؤشرَ من {$all} بهذه الكلمة: قل إنه ليس معرَّفاً، ولا تعرّفه من عندك." : null, $n > count($shown) ? 'وبقي ' . ($n - count($shown)) . ' غيرَ معروض: قل إن القائمةَ جزءٌ.' : null,
            'هذه تعريفاتٌ لا أرقام: إن سُئلت عن الرقم فاقرأه بأداته. ولا تزد على التعريف ما ليس فيه.'])), $n > count($shown), ['doors' => $on, 'kpis' => $ids]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $now = self::doors($u);
        foreach ((array) ($seen['doors'] ?? ['sales' => true]) as $k => $was) if ($was && ! ($now[$k] ?? false)) return false;
        $ids = (array) ($seen['kpis'] ?? []);

        return $ids === [] || array_diff($ids, array_map(fn (KpiDef $k) => (string) $k->id, self::defs($u))) === [];
    }

    /** ما يقرأ أرقامَه الآن: تعريفُ ما لا يقرؤه لا يُعرض عليه @return array{sales: bool, books: bool, tax: bool, kpis: bool} */
    private static function doors(User $u): array
    {
        $books = MirrorScope::areaCompanies(Books::AREA, $u) !== [];

        return ['sales' => MirrorScope::hubCompanies($u) !== [], 'books' => $books, 'tax' => $books && Books::seesTax($u), 'kpis' => ! hub_is_client($u) && hub_monitor_group('opsAnalytics', $u) && SchemaCache::hasTable('kpi_defs')];
    }

    /** ومؤشرٌ من وحدةٍ أو حقلٍ لا يراه لا يُذكر @return list<KpiDef> */
    private static function defs(User $u): array
    {
        $q = KpiDef::query();
        if (SchemaCache::hasColumn('kpi_defs', 'active')) $q->where('active', true);
        $out = [];
        foreach ($q->orderBy('sort')->orderBy('id')->get() as $k) if (KpiMath::bars((array) $k->formula, $u) === []) $out[] = $k;

        return $out;
    }
}
