<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Strategy\Market\PriceBeside;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\SectionAccess;

/** **«أين أسعارُنا من أسعار المنافسين؟»** — مقارنةُ صفحة السوق نفسُها */
final class RivalsTool extends SectionTool
{
    protected const SECTION = SectionAccess::MARKET;

    protected const ABOUT = 'أسعارُ المنافسين كما رآها زملاؤك بيومها، والفرقُ عن سعرنا فيما ربطه إنسانٌ بما نبيعه. **استعملها لكلِّ سؤالٍ عن أسعار المنافسين أو موقع أسعارنا منها.**';

    protected const NOTE = 'السعرُ صحيحٌ في يوم `seen_on` وحدَه: اذكر اليوم. و`price` `null` تعني أنه لم يُسجَّل، لا أنه مجاني. و`against_us` محسوبٌ في Hub: ما له `not_compared` لا تقارنه ولا تحوّل عملتَه. ولا تقترح سعراً.';

    /** أصنافٌ لنا يُذكر وسيطُ أسعارهم مقابلها، الأكثرُ مقارنةً أولاً */
    private const MIDDLES = 8;

    public function key(): string
    {
        return 'hub_rivals';
    }

    protected function read(User $u, CompanyPick $c, array $args): AskToolResult
    {
        ['rows' => $all, 'more' => $more] = RivalBook::items($u, $c->id);
        ['offers' => $offers, 'loose' => $loose] = RivalBook::side($all);
        $sorted = [...array_merge(...array_column($offers, 'items')), ...$loose];
        $ok = array_filter($all, fn (array $r) => $r['beside']['ok'] ?? false);
        $gaps = RivalBook::gaps($all);
        $link = route('market.index', ['company' => $c->id]);
        $measured = [
            self::count('أصنافُ المنافسين المسجَّلة', count(array_filter($all, fn (array $r) => $r['state'] === 'shown')), $link, 'ما يعرضه المنافسون اليوم مما سجّلناه'),
            self::count('ما يُقارن بسعرنا', count($ok), $link, 'مربوطٌ بصنفٍ عندنا، وسعرُه لم يجاوز عمرَه، وبعملةٍ تُقارن'),
            self::count('ما هو أرخصُ من سعرنا', count(array_filter($ok, fn (array $r) => str_starts_with((string) $r['beside']['percent'], '-'))), $link, 'مما يُقارن بسعرنا'),
            self::count('ما سعرُه قديم', $gaps['old'], $link, 'رُئي قبل أكثرَ من العمر المتفق عليه للسعر'),
            self::count('ما لا سعرَ له', $gaps['none'], $link, 'سُجّل الصنفُ ولم يُسجَّل سعرُه'),
            self::count('ما لم يُربط بصنفٍ عندنا', $gaps['loose'], $link, 'لا يُقارن حتى يربطه إنسان'),
        ];
        $middles = array_filter($offers, fn (array $o) => $o['among'] !== null);
        $left = max(0, count($middles) - self::MIDDLES);
        foreach (array_slice($middles, 0, self::MIDDLES) as $o) {
            $middle = $o['among']['middle'];
            $measured[] = new MeasuredValue('وسيطُ أسعارهم مقابل ' . $o['ours']['name'], PriceBeside::plain((string) $middle->amount), 'currency', $middle->currency, $link, 'من ' . $o['compared'] . ' مما يُقارن به', null, today()->toDateString());
        }
        $rows = $refs = [];
        foreach ($sorted as $r) {
            $refs[] = "competitors:{$r['rival_id']}";
            if (isset($r['ours']['key'])) $refs[] = $r['ours']['key'];
            $rows[] = self::row($r);
        }

        return self::told($u, $c, $rows, $measured, $refs, ['services', 'products', 'stock'], [$all === [] ? 'لا صنفَ مسجَّلاً لمنافسٍ تتابعه هذه الشركة.' : RivalBook::sentence($offers), RivalBook::seesPrices($u) ? null : 'أسعارُ المنافسين محجوبةٌ عن دور القارئ: قل ذلك.', $more > 0 ? "ولم يُقرأ {$more} صنفاً لكثرتها." : null,
            $left > 0 ? "ولأصنافٍ أخرى لنا عددُها {$left} وسيطٌ في الشاشة لم يُذكر هنا." : null]);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function row(array $r): array
    {
        $p = $r['price'];
        $percent = $r['beside']['percent'] ?? null;

        return ['rival' => $r['rival'], 'item' => trim($r['name'] . ' ' . $r['size']), 'sold' => $r['state'] === 'shown' ? 'معروض' : 'لم يعد يُعرض',
            'price' => $p === null ? null : PriceBeside::plain((string) $p['money']->amount), 'currency' => $p === null ? null : $p['money']->currency, 'period' => $r['period_label'], 'seen_on' => $p['seen_on'] ?? null,
            'our_item' => $r['ours']['name'] ?? null, 'our_price' => isset($r['ours']['price']) ? RivalBook::money($r['ours']['price']) : null, 'against_us' => $percent === null ? null : RivalBook::say($percent),
            'not_compared' => $r['ours'] === null ? 'لم يُربط بصنفٍ عندنا' : (implode('، ', $r['beside']['why'] ?? []) ?: null), 'before' => $r['moved'] === null ? null : 'كان ' . RivalBook::money($r['moved']['was']) . ' في ' . $r['moved']['was_on']];
    }
}
