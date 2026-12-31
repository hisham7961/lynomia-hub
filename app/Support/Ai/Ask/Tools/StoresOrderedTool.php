<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Fabric\Figures\Ordered;
use App\Support\Fabric\Figures\StoreSales;
use App\Support\Fabric\Lineage\Together;
use App\Support\Fabric\Lineage\Voice;
use App\Support\Insights\Sales\SalesScreen;

/**
 * **«كم طُلب في متاجرنا؟»** — رقمُ شاشة «المطلوب في المتاجر» نفسُه (`StoreSales`). يُجمع حيث اعتمد المالكُ من يتكلم،
 * وإلا فلكلِّ متجرٍ رقمُه ولا مجموعَ يُقال: ما لم يُقَس يسقط في `FigureCheck`.
 */
final class StoresOrderedTool implements AskTool
{
    private const NOTE = 'هذا ما طلبه العملاء، لا ما فُوتر ولا ما دُفع: لا تُسمِّه إيراداً، ولا تجمعه مع مبيعات أودو، فالطلبُ وأمرُه في أودو بيعٌ واحد. ولا تجمع عملتين. '
        . '`place` مكانُ المتجر من المجموع. وفراغُ `ordered` و`orders` معاً يعني غيرَ معلوم: لم يُقرأ لهذه الأيّام كلِّها، فلا تقل صفراً.';

    public function __construct(private readonly StoreSales $sales) {}

    public function key(): string
    {
        return 'hub_stores_ordered';
    }

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return Ordered::companies($u) === [] ? null : [
            'description' => 'كم طلب العملاءُ في المتاجر الإلكترونيّة والأسواق المتصلة بشركةٍ في مدّة: المجموعُ إن اعتُمد من يتكلم، وما قاله كلُّ متجرٍ وحدَه، وإلى أين قُرئ. '
                . '**استعملها لكلِّ سؤالٍ عن طلبات متجرٍ أو سوقٍ إلكترونيّ.** وللمفوتر والمؤكَّد في أودو أداةٌ أخرى. بلا مدّةٍ تقرأ آخرَ ٣٠ يوماً.',
            'properties' => [
                'period' => ['type' => 'string', 'enum' => array_values(array_diff(array_keys(SalesScreen::PERIODS), ['custom'])), 'description' => 'كلُّها تنتهي أمس'],
                'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD — ومعه `to`، بدلَ `period`'],
                'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
            ],
        ];
    }

    public function check(array $args): ?string
    {
        if (isset($args['from']) !== isset($args['to'])) return '`from` و`to` معاً أو لا هذا ولا ذاك';
        if (! isset($args['from'])) return null;
        if (isset($args['period'])) return 'إمّا `period` وإمّا `from` و`to`';

        return self::days($args, '')['bad'] ?? null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(Ordered::companies($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $f = self::days($args, $c->id)['f'] ?? null;
        $t = $f === null ? null : $this->sales->of($u, $c->id, $f['from'], $f['to'], size: 1);
        if ($t === null || $t['total'] === null) return AskToolResult::unavailable('الرقمُ غيرُ متاح');

        $isTold = $t['total']['state'] === Together::TOLD;
        $rows = [];
        foreach ($t['voices'] as $v) foreach ($v['amounts'] === [] ? [null] : $v['amounts'] as $nth => $a) {
            // عددُ الطلبات للمتجر كلِّه لا لكلِّ عملة، فيُقال مرّةً
            $rows[] = ['store' => $v['name'], 'ordered' => $a['amount'] ?? null, 'currency' => $a['currency'] ?? null, 'orders' => $nth === 0 && ! $v['is_unknown'] ? $v['orders'] : null, 'place' => $v['standing_label'], 'read' => $v['reach']['text']];
        }
        $more = count($rows) - AskPolicy::MAX_ROWS_PER_TOOL;
        $note = implode(' ', array_filter(['الشركة: ' . $c->name . '.', 'التعريف: ' . $t['definition'],
            $isTold ? 'المعتمَد: ' . implode('، ', array_unique(array_merge(...array_column($t['total']['speaks'], 'sources')))) . '.' : 'لا مجموعَ هنا: ' . $t['total']['why'] . '. قل رقمَ كلِّ متجرٍ باسمه وحدَه، وقل إنّ من يتكلم عن المطلوب يعتمده المالك. ولا تجمع الأرقام.',
            ! $isTold || $t['total']['orders'] > 0 ? null : ($t['missing'] === [] && $t['unsure'] === [] ? 'لم يُطلب شيءٌ في هذه الأيّام، وقُرئت كلُّها.' : 'المطلوبُ في هذه الأيّام غيرُ معلوم: لا طلبَ فيما قُرئ منها، ولم تُقرأ كلُّها. لا تقل صفراً ولا إنه لم يُطلب شيء.'),
            $t['missing'] === [] ? null : ($t['total']['orders'] > 0 ? 'الرقمُ أقلُّ ممّا طُلب: ' : '') . $t['lacks'] . '. قل ذلك مع الرقم.',
            $t['unsure'] === [] ? null : 'ولا يُعرف إلى أين قُرئ ' . implode('، و', $t['unsure']) . ': قل إنّ الطلبَ قد يكون أكثر.',
            $isTold && $t['total']['asked'] > 0 ? 'وفي الرقم ' . $t['total']['asked'] . ' طلباً ينتظر جواباً: أهو وآخرُ فيه بيعٌ واحد؟ فقد يكون بيعٌ معدوداً مرّتين. قل ذلك مع الرقم، ولا تقل إنّ كلَّ بيعٍ عُدّ مرّة.' : null,
            $more > 0 ? 'والمتاجرُ أكثرُ من المعروض: قل إن القائمةَ جزءٌ.' : null, self::NOTE]));

        return AskToolResult::ok(array_slice($rows, 0, AskPolicy::MAX_ROWS_PER_TOOL), self::measured($t, $isTold), [], $note, $more > 0, ['companies' => [$c->id]]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && array_diff($ids, Ordered::companies($u)) === [];
    }

    /** @param array<string, mixed> $args @return array{f: array{company: string, period: string, from: string, to: string, source: string}, bad: ?string}|null */
    private static function days(array $args, string $company): ?array
    {
        return StoreSales::filters(isset($args['from']) ? ['period' => 'custom', 'from' => $args['from'], 'to' => $args['to']] : ['period' => $args['period'] ?? 'days30'], [$company => ''], $company);
    }

    /** المجموعُ حيث اعتُمد من يتكلم، وإلا فرقمُ كلِّ متجرٍ باسمه @param array<string, mixed> $t @return list<MeasuredValue> */
    private static function measured(array $t, bool $isTold): array
    {
        $link = route('storesales.index', ['company' => $t['company'], 'period' => 'custom', 'from' => $t['from'], 'to' => $t['to']]);
        $days = ['from' => $t['from'], 'to' => $t['to']];
        $until = static fn (array $voices): string => in_array(null, $its = array_column(array_column($voices, 'reach'), 'until'), true) || $its === [] ? 'غيرُ معلوم' : min($its);
        // عددٌ لا يُعرف لا يُقاس: صفرٌ هنا يُقال صفراً
        $of = static fn (string $label, array $amounts, ?int $orders, string $means, string $asOf): array => [
            ...array_map(static fn (array $a): MeasuredValue => new MeasuredValue($label, $a['amount'], 'currency', $a['currency'], $link, $means, $days, $asOf), $amounts),
            ...$orders === null ? [] : [new MeasuredValue($label . ' — عددُ الطلبات', (string) $orders, 'count', null, $link, $means, $days, $asOf)],
        ];
        if (! $isTold) return array_merge([], ...array_map(static fn (array $v): array => $of('المطلوب في ' . $v['name'] . ' وحدَه', $v['amounts'], $v['is_unknown'] ? null : $v['orders'], $t['definition'], $until([$v])), $t['voices']));

        $counted = array_filter($t['voices'], static fn (array $v): bool => in_array($v['standing'], [Voice::SPEAKS, Voice::PARTLY], true));
        $its = $of('المطلوب في المتاجر', $t['total']['amounts'], $t['total']['orders'] === 0 && ($t['missing'] !== [] || $t['unsure'] !== []) ? null : $t['total']['orders'], $t['definition'], $until($counted));
        if ($t['total']['again'] > 0) $its[] = new MeasuredValue('طلباتٌ ذكرها متجرٌ آخر', (string) $t['total']['again'], 'count', null, $link, 'هي نفسُها في متجرٍ معتمدٍ أسبق، فلم تُعدّ ثانية', $days, $until($counted));

        return $its;
    }
}
