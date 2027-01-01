<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\Legal\LawChangesTool;
use App\Support\Ai\Ask\Tools\Legal\LawContractsTool;
use App\Support\Ai\Ask\Tools\Legal\LawEntitiesTool;
use App\Support\Ai\Ask\Tools\Legal\LawFilingsTool;
use App\Support\Ai\Ask\Tools\Legal\LawVerdictsTool;
use App\Support\Platform\Redactor;
use App\Support\Sources\MirrorScope;

/**
 * **سجلُّ الأدواتِ المضافةِ إلى «اسأل Hub»** — فوق أدواتِ `AskTools` الثمانِ لا بدلَها.
 *
 * الإذنُ يُعاد هنا عند **كلِّ نداء** من كتالوجٍ يُبنى الآن: صلاحيّةُ المساعد، ثمّ رؤيةُ كلِّ وحدةٍ تلزم
 * الأداة، ثمّ إتاحتُها لهذا القارئ، ثمّ الوسائط. والوسيطُ غيرُ المُعلَنِ **يُرَدّ ولا يُسقَط صامتاً**:
 * نموذجٌ أُسقط قيدُه يظنّ أنّه ضيّق وهو لم يضيّق.
 *
 * لا أداةَ كاتبة (`AskTools::WRITE_TOOLS` فارغةٌ بقرارِ مالك).
 */
final class AskToolRegistry
{
    /** @var list<class-string<AskTool>> */
    public const BUILT_IN = [SalesChangeTool::class, BooksProfitTool::class, BooksDebtTool::class, StockCoverTool::class, CustomersStoppedTool::class,
        FindReportTool::class, RunReportTool::class,
        PlanStandingTool::class, PlanLateTool::class, DutiesLateTool::class, TopRisksTool::class, RecoveryPlansTool::class,
        SalesForecastTool::class, CashAheadTool::class, WhatIfTool::class,
        WaitingTool::class, ProposalsTool::class, CompetitorsTool::class, ImpactTool::class, DataQualityTool::class, ReadAttachment::class, SourcesHealthTool::class, StoresOrderedTool::class, SourceCasesTool::class,
        RivalsTool::class, WatchedPagesTool::class, MarketEntryTool::class, PresenceTool::class, ImprovementsTool::class, ProcessesTool::class,
        SourceCheckTool::class, BooksFindingsTool::class, CompanyChangesTool::class, ClosedPeriodsTool::class, ExchangeRateTool::class, OfficeKnowledgeTool::class, DecisionMatterTool::class, MeetingMatterTool::class,
        OpportunitiesTool::class, PlanAnalysisTool::class, CompanyFactsTool::class, MetricGuideTool::class, ContractTermsTool::class,
        LawEntitiesTool::class, LawVerdictsTool::class, LawFilingsTool::class, LawContractsTool::class, LawChangesTool::class];

    public const MAX_ARG_CHARS = 120;

    /** @var array<string, AskTool> */
    private array $tools = [];

    /** @param list<AskTool>|null $tools */
    public function __construct(?array $tools = null)
    {
        foreach ($tools ?? array_map(fn (string $c) => app($c), self::BUILT_IN) as $t) {
            $key = $t->key();
            if (preg_match('/^hub_[a-z_]{1,28}$/', $key) !== 1 || isset($this->tools[$key]) || in_array($key, AskTools::TOOLS, true)) {
                throw new \LogicException("مفتاحُ أداةٍ غيرُ صالحٍ أو مكرَّر: {$key}");
            }
            $this->tools[$key] = $t;
        }
    }

    public static function current(): self
    {
        return app(self::class);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->tools);
    }

    public function has(string $key): bool
    {
        return isset($this->tools[$key]);
    }

    /** وحداتٌ تلزم رؤيتُها كلُّها. وأداةٌ غيرُ قائمةٍ لا وحداتِ لها @return list<string> */
    public function modules(string $key): array
    {
        return isset($this->tools[$key]) ? $this->tools[$key]->modules() : [];
    }

    /**
     * وصفُ المتاحِ لهذا القارئِ بشكلِ البوّابة. وما في `$without`، أو ليس في `$only`، لا يُسأل أهو متاح: سؤالُه قد يقرأ القاعدة.
     *
     * @param  list<string>  $without
     * @param  list<string>|null  $only  `null` = كلُّها
     * @return array<string, array<string, mixed>> بمفتاحِ الأداة
     */
    public function offered(mixed $u, array $catalog, array $without = [], ?array $only = null): array
    {
        // أكثرُ الأدوات يسأل عن شركات القارئ نفسِها: يُجاب مرّةً في هذه الحلقة
        return MirrorScope::during(function () use ($u, $catalog, $without, $only) {
            $out = [];
            foreach ($only === null ? $this->tools : array_intersect_key($this->tools, array_flip($only)) as $key => $t) {
                $s = $u instanceof User && ! in_array($key, $without, true) ? $this->schemaFor($t, $u, $catalog) : null;
                if ($s === null) continue;
                $params = ['type' => 'object', 'properties' => $s['properties'] === [] ? new \stdClass() : $s['properties']];
                if (($s['required'] ?? []) !== []) $params['required'] = array_values($s['required'] ?? []);
                $out[$key] = ['type' => 'function', 'function' => ['name' => $key, 'description' => $s['description'], 'parameters' => $params]];
            }

            return $out;
        });
    }

    /** لماذا لا يُنفَّذ هذا الطلبُ الآن؟ `null` = يجوز. و«غيرُ متاحة» لا «ممنوعة» */
    public function refusal(string $key, array $args, mixed $u): ?string
    {
        $t = $this->tools[$key] ?? null;
        if ($t === null) return 'أداةٌ غيرُ معروفة';
        if (! $u instanceof User || ! AskPolicy::canAsk($u)) return 'لا صلاحيّةَ لاستعمالِ المساعد';
        $schema = $this->schemaFor($t, $u, AskTools::catalog($u));
        if ($schema === null) return 'أداةٌ غيرُ متاحةٍ لك';

        return self::badArgs($schema, $args) ?? $t->check($args);
    }

    /** شكلُ `AskTools::run` ومعه `measured` و`note` و`refs` و`seen` @return array<string, mixed> */
    public function run(string $key, array $args, mixed $u): array
    {
        $why = $this->refusal($key, $args, $u);
        $t = $this->tools[$key] ?? null;
        $res = $why !== null || $t === null || ! $u instanceof User ? AskToolResult::unavailable((string) $why) : $t->run($u, $args);

        return $t === null ? $res->toArray($key, null) : self::shape($t, $res);
    }

    /** ناتجُ الأداةِ كما يدخل السياق، ولو قرأها الخادمُ بنفسِه قبل أن تُطلب @return array<string, mixed> */
    public static function shape(AskTool $t, AskToolResult $res): array
    {
        return ($t instanceof AskOwnInput ? ['label' => $t->label(), 'whole' => true] : []) + $res->toArray($t->key(), $t->modules()[0] ?? null);
    }

    /** أمدخلُ السائلِ نفسِه تقرأ هذه الأداة؟ فلا نطاقَ يُحفظ لجوابِها */
    public function readsOwnInput(string $key): bool
    {
        return ($this->tools[$key] ?? null) instanceof AskOwnInput;
    }

    /** حقولُ وحداتِ الأداةِ كما يراها القارئُ الآن — تُحفظ مع الجوابِ ليُعرَف ما حُجب بعده @return array<string, list<string>> */
    public function fieldsSeen(string $key, array $catalog): array
    {
        $out = [];
        foreach (($this->tools[$key] ?? null)?->modules() ?? [] as $m) $out[$m] = $catalog[$m]['fields'] ?? [];

        return $out;
    }

    /** جوابٌ محفوظٌ بُني على هذه الأداة: أيُعرَض **الآن**؟ وأداةٌ أُزيلت من السجلِّ لا يُتحقَّق منها فيُحجَب */
    public function stillVisible(User $u, string $key, array $fields, array $seen): bool
    {
        $t = $this->tools[$key] ?? null;
        if ($t === null) return false;
        if ($t instanceof AskOwnInput) return $t->stillVisible($u, $seen);
        $catalog = AskTools::catalog($u);
        if ($t instanceof AskOnlyDigital ? array_diff($t->modules(), array_keys($catalog)) !== [] : $this->schemaFor($t, $u, $catalog) === null) return false;
        foreach ($t->modules() as $m) {
            if (array_diff((array) ($fields[$m] ?? []), $catalog[$m]['fields'] ?? []) !== []) return false;
        }

        return $t->stillVisible($u, $seen);
    }

    /** @return array{description:string, properties:array<string, array<string, mixed>>, required?:list<string>}|null */
    private function schemaFor(AskTool $t, User $u, array $catalog): ?array
    {
        $seen = array_filter($t->modules(), fn (string $m) => isset($catalog[$m]));
        if ($t instanceof AskAnyModule ? $seen === [] : count($seen) < count($t->modules())) return null;

        return $t->schema($u, $catalog);
    }

    private static function badArgs(array $schema, array $args): ?string
    {
        $props = $schema['properties'];
        foreach ($args as $k => $v) {
            $p = $props[$k] ?? null;
            if ($p === null) return 'وسيطٌ غيرُ مُعلَن: ' . Redactor::text(mb_substr((string) $k, 0, 40));
            $fits = match ($p['type'] ?? 'string') {
                'integer' => is_int($v) || (is_string($v) && preg_match('/^-?\d{1,9}$/', $v) === 1),
                'boolean' => is_bool($v),
                default   => is_string($v) && mb_strlen($v) <= self::MAX_ARG_CHARS,
            };
            if (! $fits) return 'وسيطٌ غيرُ صالح: ' . $k;
            if (isset($p['enum']) && ! in_array($v, $p['enum'], true)) return "قيمةٌ خارجَ المتاحِ لـ{$k}: " . implode(' · ', $p['enum']);
        }
        foreach ($schema['required'] ?? [] as $k) if (! array_key_exists($k, $args)) return 'وسيطٌ لازمٌ ناقص: ' . $k;

        return null;
    }
}
