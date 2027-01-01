<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Platform\Counted;
use App\Support\Sources\SourceQuality;

/**
 * **«هل البياناتُ محدَّثة؟»** (C-030) — حسابُ شاشة «جودة المصادر» نفسُه بحقِّ السائل: إلى متى اكتمل كلُّ مجالٍ مستورد،
 * وما ينقصه، وهل طابق أودو. وما لم يصل مجهولٌ لا صفر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Tools/Definitions/SyncStatusTool.php و DataQualityTool.php
 */
final class DataQualityTool implements AskTool
{
    /** ما فوقها يُسأل عن واحدةٍ باسمها: ستّةُ صفوفٍ للشركة */
    private const ALL_AT_ONCE = 4;

    private const NOTE = 'هذا حالُ ما استُورد من أودو لا أرقامُه. `complete_through` آخرُ ما وصل كاملاً، وما بعده لم يصل: لا تقل إنه صفر. ولا تقل عن مجالٍ إنه محدَّثٌ أو مكتملٌ إلا إن كانت `state` = «مكتمل». و«غيرُ مفعَّل»: لا يُستورد.';

    public function key(): string
    {
        return 'hub_data_quality';
    }

    public function modules(): array
    {
        return ['fin'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (SourceQuality::companies($u) === []) return null;

        return ['description' => 'حالُ ما استُورد من أودو (أوامر البيع، الفواتير، الدفتر، الدفعات، المخزون، المشتريات، الأصناف، العملاء): آخرُ ما وصل كاملاً، ومن أيّ يومٍ يبدأ، وما ينقصه، وهل طابق أودو. '
            . '**استعملها لكلِّ سؤالٍ عن آخر مزامنةٍ أو حداثةِ البيانات أو اكتمالها.**',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ شركةٍ بعينها؛ وبلاه شركاتُه كلُّها']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $all = SourceQuality::companies($u);
        if (($args['company'] ?? '') !== '' || count($all) > self::ALL_AT_ONCE) {
            $c = CompanyPick::of(array_map('strval', array_keys($all)), $args['company'] ?? '');
            if ($c->ask !== null) return $c->ask;
            $all = [$c->id => $c->name];
        }

        $rows = $measured = [];
        foreach ($all as $id => $name) {
            $parts = SourceQuality::rows($u, (string) $id);
            foreach ($parts as $p) {
                $rows[] = ['company' => $name, 'part' => $p['label'], 'state' => $p['state'], 'complete_through' => $p['through']?->format('Y-m-d H:i'), 'first_day' => $p['since'],
                    'missing' => $p['gaps'] === [] ? null : implode('. ', $p['gaps']), 'match_with_odoo' => $p['on'] ? self::match($p['check']) : null];
            }
            $on = array_filter($parts, fn (array $p) => $p['on']);
            $ok = count(array_filter($on, fn (array $p) => $p['tone'] === 'ok'));
            $bad = count(array_filter($on, fn (array $p) => in_array($p['tone'], ['wn', 'bad'], true)));   // وما لم يُثبَّت في أودو ليس نقصاً
            $link = route('sources.quality', ['company' => (string) $id]);
            $measured[] = new MeasuredValue("{$name}: مجالاتٌ مكتملة", (string) $ok, 'count', null, $link, 'اكتمل استيرادُها ولا نقصَ معروفاً فيها', null, null);
            $measured[] = new MeasuredValue("{$name}: مجالاتٌ تحتاج نظراً", (string) $bad, 'count', null, $link, 'متأخرةٌ أو ناقصةٌ أو لا تطابق أودو', null, null);
        }

        return AskToolResult::ok($rows, $measured, [], self::NOTE, false, ['companies' => array_map('strval', array_keys($all)), 'parts' => SourceQuality::parts($u)]);
    }

    /** أسوأُ ما في مقاييس الجزء كلِّها: مقياسٌ لا يطابق لا يُخفيه سواه @param list<array<string, mixed>>|null $checks */
    private static function match(?array $checks): string
    {
        $done = array_filter($checks ?? [], fn (array $c) => $c['done']);
        $off = array_filter($done, fn (array $c) => $c['differs'] > 0);
        $failed = array_filter($done, fn (array $c) => $c['failed'] > 0);

        return match (true) {
            $done === [] => 'لم تُقارَن بعد',
            $off !== [] => 'لا يطابق: ' . implode('، ', array_map(fn (array $c) => $c['label'] . ($c['now'] ? '' : ' في ' . Counted::of($c['differs'], 'month')), $off)),
            $failed !== [] => 'تعذّرت المقارنةُ في ' . implode('، ', array_column($failed, 'label')),
            count($done) < count((array) $checks) => 'لا فرقَ حقيقيّ فيما قورن، وبقي ما لم يُقارَن',
            default => 'لا فرقَ حقيقيّ',
        };
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && array_diff($ids, array_map('strval', array_keys(SourceQuality::companies($u)))) === []
            && array_diff((array) ($seen['parts'] ?? []), SourceQuality::parts($u)) === [];
    }
}
