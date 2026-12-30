<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\SourceMonths;

/** **«هل يطابق رقمُنا أودو؟»** — ما حفظته المطابقةُ اليوميّة شهراً شهراً (`SourceMonths`)، بلا سؤالٍ لأودو */
final class SourceCheckTool implements AskTool
{
    private const STATES = ['agrees' => 'مطابق', 'differs' => 'مختلف', 'moved' => 'تبدّل في أودو بعد آخر استيراد (ليس خطأً)', 'unavailable' => 'لم يُقابَل', 'pending' => 'لم يُقابَل بعد'];

    public function key(): string
    {
        return 'hub_source_check';
    }

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        $figures = [];
        foreach (MirrorScope::hubCompanies($u) as $id) $figures += SourceMonths::figures($u, $id);
        if ($figures === []) return null;

        return ['description' => 'هل يطابق ما استُورد من أودو ما يقوله أودو؟ رقمٌ واحدٌ لشركةٍ شهراً شهراً: ما في أودو وما عندنا والفرق. **استعملها لكلِّ سؤالٍ عن صحّة الاستيراد أو المطابقة مع أودو.** بلا `figure` تقرأ المفوتر.',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة'],
                'figure' => ['type' => 'string', 'enum' => array_keys($figures), 'description' => implode(' · ', array_map(fn ($k, $n) => "{$k}: {$n}", array_keys($figures), $figures))]]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(MirrorScope::hubCompanies($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $figure = (string) ($args['figure'] ?? 'invoiced');
        $m = SourceMonths::of($u, $c->id, $figure);
        if ($m === null) return AskToolResult::unavailable('هذا الرقمُ لا يُقرأ لهذا القارئ في هذه الشركة');
        if ($m['rows'] === []) return AskToolResult::unavailable('لم تُقارَن هذه الأرقامُ بأودو بعد');

        $source = route('sources.months', ['company' => $c->id, 'figure' => $figure], false);
        $at = max(array_map(fn (array $r) => $r['at']->format('Y-m-d H:i'), $m['rows']));
        $amount = fn (?string $v) => $v === null ? null : ($m['money'] ? Money::group($v) : $v);
        $rows = array_map(fn (array $r) => ['month' => $m['now'] ? null : substr($r['day'], 0, 7), 'currency' => $r['currency'], 'in_odoo' => $amount($r['source']), 'ours' => $amount($r['mirror']), 'difference' => $amount($r['diff']),
            'state' => self::STATES[$r['state']], 'why' => $r['text']], array_slice($m['rows'], 0, AskPolicy::MAX_ROWS_PER_TOOL));
        $n = fn (string $label, int $v, string $means) => new MeasuredValue($m['label'] . ' — ' . $label, (string) $v, 'count', null, $source, $means, null, $at);
        $measured = [$n('ما قورن', count($m['rows']), $m['now'] ? 'مقارنةٌ واحدةٌ كما هو الآن' : 'شهورٌ مغلقةٌ قورنت، ولكلِّ عملةٍ شهرُها'), $n('ما لا يطابق', $m['off'], 'فرقٌ بقي بعد استبعاد ما تبدّل في أودو بعد آخر استيراد')];
        foreach (array_slice($m['rows'], 0, 1) as $r) {
            if (! $m['money'] || $r['currency'] === null || CurrencyCode::iso($r['currency']) === null) continue;
            foreach (['source' => 'في أودو', 'mirror' => 'عندنا', 'diff' => 'الفرق'] as $k => $name) {
                if ($r[$k] !== null) $measured[] = new MeasuredValue($m['label'] . ' — ' . $name, $r[$k], 'currency', $r['currency'], $source, 'أحدثُ ما قورن', $m['now'] ? null : ['from' => $r['day'], 'to' => (string) \Carbon\CarbonImmutable::parse($r['day'])->endOfMonth()->toDateString()], $at);
            }
        }

        return AskToolResult::ok($rows, $measured, [], "الشركة: {$c->name}. الفرقُ = عندنا ناقص أودو. " . ($m['now'] ? 'لا يحفظ أودو تاريخاً لهذا الرقم، فالجانبان كما هما ساعةَ المقارنة. ' : '')
            . 'لا تقل أيُّ الجانبين الصحيح، ولا تقترح تعديلَ الدفتر: ما اختلف يُراجَع في أودو.', count($m['rows']) > count($rows), ['companies' => [$c->id], 'figure' => $figure]);
    }

    /** الشركاتُ نفسُها، والرقمُ نفسُه ما زال يُقرأ له */
    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));
        if ($ids === [] || array_diff($ids, MirrorScope::hubCompanies($u)) !== []) return false;
        foreach (isset($seen['figure']) ? $ids : [] as $id) if (! isset(SourceMonths::figures($u, $id)[$seen['figure']])) return false;

        return true;
    }
}
