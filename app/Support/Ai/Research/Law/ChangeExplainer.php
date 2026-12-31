<?php

namespace App\Support\Ai\Research\Law;

use App\Models\LawSourceChange;
use App\Models\User;
use App\Support\Ai\Ask\AskContext;
use App\Support\Platform\Redactor;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Research/ChangeExplainer.php
 *
 * يصف ما تغيّر في كلام النصّ من الأسطر التي ذهبت وجدّت وحدَها. كلُّ نقطةٍ بمقطعٍ متّصلٍ منها حرفاً. لا يقول من يلزمه شيء، ولا يُحفظ، ولا يُغلق به تغيُّر.
 */
final class ChangeExplainer
{
    private const CHARS = 12000;

    private const MOST = 4;

    private const SYSTEM = 'تتسلّم الأسطرَ التي ذهبت من نصٍّ رسميّ («old») والتي جدّت فيه («new»). صف ما تغيّر في الكلام وحدَه. '
        . 'أعِد {"points":[{"says":"","quote":""}]}. says جملةٌ قصيرةٌ بالعربية. quote مقطعٌ منسوخٌ حرفيّاً من الأسطر يُثبتها، من عشرين حرفاً إلى ستمئة. '
        . 'لا تقل من يلزمه شيء، ولا تنصح، ولا تذكر متى يسري إلا إن قالته الأسطر، ولا تُضف ما ليس فيها. أربعُ نقاطٍ على الأكثر.';

    /** @return array{ok: bool, message: string, points: list<array{says: string, quote: string, side: string}>} */
    public static function explain(User $u, LawSourceChange $c): array
    {
        $no = fn (string $why) => ['ok' => false, 'message' => $why, 'points' => []];
        $side = function (?array $lines) use (&$orders): string {
            [$t, $n] = PageWords::passages((array) $lines);
            $orders += $n;

            return AskContext::neutralize(Redactor::text($t));
        };
        $orders = 0;
        [$old, $new] = [$side($c->removed), $side($c->added)];
        if (trim($old . $new) === '') return $no('لا أسطرَ تُشرح في هذا التغيُّر.' . LawDrafting::dropped($orders, 0));
        if (mb_strlen($old) + mb_strlen($new) > self::CHARS) return $no('الفرقُ أطولُ من أن يُشرح. اقرأ الصفحة.');
        $said = LawDrafting::ask($u, self::SYSTEM, ['old' => $old, 'new' => $new], 1200, 'change');
        if (! $said['ok']) return $no($said['message']);
        $all = array_slice(array_values(array_filter((array) ($said['json']['points'] ?? []), 'is_array')), 0, 12);
        $points = self::proven($all, $old, $new);
        $partial = $c->added_count > count((array) $c->added) || $c->removed_count > count((array) $c->removed) ? ' ولم يُحفظ من التغيُّر إلا بعضُ أسطره، فالوصفُ لبعضه.' : '';
        $tail = LawDrafting::dropped($orders, count($all) - count($points)) . $partial;

        return $points === [] ? $no('لم يُقل شيءٌ له سطرٌ يُثبته.' . $tail) : ['ok' => true, 'message' => 'وصفٌ لكلام النصّ كتبه الذكاء، لا لأثره عليكم، ولم يُحفظ.' . $tail, 'points' => $points];
    }

    /** @param list<array<array-key, mixed>> $points @return list<array{says: string, quote: string, side: string}> */
    public static function proven(array $points, string $old, string $new): array
    {
        $out = [];
        foreach ($points as $p) {
            $says = is_string($p['says'] ?? null) ? mb_substr(trim($p['says']), 0, 400) : '';
            // ما في الجديد يُقابَل به أولاً: سطرٌ بقي بعضُه يُقرأ كما صار
            $side = ($q = PageWords::within($p['quote'] ?? null, $new)) !== null ? 'جدّ' : (($q = PageWords::within($p['quote'] ?? null, $old)) !== null ? 'ذهب' : null);
            if ($says === '' || $q === null || $side === null) continue;
            // «من ثلاثين إلى ستين» يذكر الرقمين: ما في مقطعه، وما في الجانب الآخر. ورقمٌ من سطرٍ آخر في جانبه ليس له
            if (! PageWords::figuresHold($says, $q . "\n" . ($side === 'جدّ' ? $old : $new))) continue;
            $out[] = ['says' => $says, 'quote' => $q, 'side' => $side];
            if (count($out) === self::MOST) break;
        }

        return $out;
    }
}
