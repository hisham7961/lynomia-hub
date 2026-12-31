<?php

namespace App\Support\Ai\Research\Law;

use App\Models\LawPack;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LawSourceWatch;
use App\Models\User;
use App\Support\Ai\Ask\AskContext;
use App\Support\Insights\Duties\ContractDuties;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleKinds;
use App\Support\Law\Rules\RuleScope;
use App\Support\Platform\Counted;
use App\Support\Platform\Redactor;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Research/RuleDrafter.php
 *
 * يقترح من آخر نصٍّ قُرئ لصفحةٍ رسميةٍ قواعدَ تُكتب **مسوداتٍ** في سجلّ القواعد نفسِه، باسم من طلبها. كلُّ واحدةٍ بمقطعها حرفاً، وأرقامُها منه،
 * وإلا سقطت. ومتى تنطبق لا يقترحه: يكتبه إنسانٌ مع أمثلتها، فلا تُوقَّع قبله.
 */
final class RuleDrafter
{
    public const MOST = 5;

    private const SYSTEM = 'أنت تقرأ جزءاً من نصٍّ رسميّ وتستخرج منه القواعدَ التي يقولها عن الموضوع المطلوب وحدَه. يقرؤها بعدك مؤهَّلٌ بجانب النصّ. '
        . 'أعِد {"rules":[{"kind":"","title":"","statement":"","quote":"","article":null,"from":null,"outcome":{}}]}. إن لم يقل النصُّ قاعدةً في الموضوع فأعِد قائمةً فارغة. '
        . 'quote مقطعٌ منسوخٌ حرفيّاً من النصّ يُثبت القاعدة، من عشرين حرفاً إلى ستمئة، بلا حذفٍ في وسطه. قل ما يقوله المقطعُ وحدَه: لا رقمَ ولا يومَ ولا شرطَ من مكانٍ آخر ولا ممّا تعرفه عن أيِّ قانون. '
        . 'title اسمٌ قصيرٌ بالعربية بلا أرقام. statement جملةٌ واحدةٌ تُقرأ، وأرقامُها كما كُتبت في المقطع. article رقمُ المادّة كما في النصّ، أو null. from بصيغة YYYY-MM-DD إن كان اليومُ مكتوباً في المقطع، وإلا null. '
        . 'والقيمُ في outcome نصوصٌ لا أرقام. خمسُ قواعدَ على الأكثر. الأنواعُ وحقولُ outcome لكلٍّ منها: ';

    /** @return array{parts: list<string>, why: ?string, watch: ?LawSourceWatch} ما يُقرأ من نصِّ هذا المصدر */
    public static function text(LawSource $s): array
    {
        $w = LawSourceWatch::where('source_id', $s->id)->orderBy('id')->get()->get(0);
        $why = match (true) {
            $w === null || blank($w->text) || $w->url !== $s->url => 'لم يُقرأ نصُّ هذا المصدر بعد. تابِع صفحتَه واقرأها أولاً.',
            $w->doubt !== null => 'لا نعرف أهذا نصُّ المصدر: آخرُ قراءةٍ فيها شكّ.',
            default => null,
        };

        return ['parts' => $why === null ? PageWords::parts((string) $w?->text) : [], 'why' => $why, 'watch' => $w];
    }

    /** @return array{ok: bool, message: string, made: list<string>} معرّفاتُ المسودات */
    public static function draft(User $u, LawSource $s, string $about, int $part): array
    {
        $no = fn (string $why) => ['ok' => false, 'message' => $why, 'made' => []];
        if (($why = LawDrafting::denied($u)) !== null) return $no($why);
        $about = mb_substr(trim($about), 0, 120);
        if (mb_strlen($about) < 3) return $no('اكتب الموضوعَ الذي تبحث عن قواعده.');
        $of = self::text($s);
        $words = $of['parts'][$part] ?? null;
        if ($words === null) return $no($of['why'] ?? 'لا جزءَ بهذا الرقم في النصّ.');
        [$words, $orders] = PageWords::withoutOrders($words);
        $sent = AskContext::neutralize(Redactor::text($words));

        $said = LawDrafting::ask($u, self::SYSTEM . self::kinds(), ['subject' => AskContext::neutralize(Redactor::text($about)), 'text' => $sent], 3000, 'rules');
        if (! $said['ok']) return $no($said['message']);
        $all = array_slice(array_values(array_filter((array) ($said['json']['rules'] ?? []), 'is_array')), 0, 20);
        $kept = self::proven($all, $sent, (string) $of['watch']?->text);
        $tail = LawDrafting::dropped($orders, count($all) - count($kept));
        if ($kept === []) return $no('لم يُقترح ما له مقطعٌ في النصّ يُستشهد به.' . $tail);

        $made = DB::transaction(function () use ($u, $s, $of, $kept) {
            // النداءُ بطيء: ما قُرئ منه يبقى هو ما يُستشهد به
            $now = LawSourceWatch::where('source_id', $s->id)->lockForUpdate()->orderBy('id')->get()->get(0);
            if ($now === null || $now->text !== $of['watch']?->text || ! RuleScope::writes(User::find($u->id))) return null;
            $pack = LawPack::findOrFail($s->pack_id);
            $ids = [];
            foreach ($kept as $r) {
                $v = RuleDesk::start($u, $pack, $r['kind']);
                $v = RuleDesk::write($u, $v, ['title' => $r['title'], 'statement' => $r['statement'], 'expression' => null, 'inputs' => [], 'outcome' => $r['outcome'], 'cites' => [['source' => (string) $s->id, 'article' => $r['article'], 'quote' => $r['quote']]], 'from' => $r['from'] ?? '', 'to' => '']);
                $v->forceFill(['drafted' => ['source' => (string) $s->id, 'read_on' => $now->read_at?->toDateString()]])->save();
                $ids[] = (string) $v->id;
            }

            return $ids;
        });
        if ($made === null) return $no('تغيّر نصُّ الصفحة أثناء القراءة. أعد المحاولة.');

        return ['ok' => true, 'message' => 'كُتبت ' . Counted::of(count($made), 'rule') . ' مسودةً باسمك. قابِل كلَّ واحدةٍ بمقطعها، واكتب متى تنطبق وأمثلتَها.' . $tail, 'made' => $made];
    }

    /**
     * ما ثبت وحدَه: مقطعُه في النصّ حرفاً، وأرقامُ عنوانه وجملته وما يقوله في المقطع، وحقولُه تصحّ لنوعه.
     *
     * @param  list<array<array-key, mixed>>  $rules
     * @return list<array{kind: string, title: string, statement: string, quote: string, article: string, from: ?string, outcome: array<string, string>}>
     */
    public static function proven(array $rules, string $sent, string $page): array
    {
        $out = [];
        foreach ($rules as $r) {
            $s = fn (string $k): string => is_string($r[$k] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $r[$k])) : '';
            [$kind, $title, $statement] = [$s('kind'), $s('title'), $s('statement')];
            $quote = PageWords::quote($r['quote'] ?? null, $sent);
            if ($quote === null || $kind === RuleKinds::COVERAGE || ! isset(RuleKinds::KINDS[$kind]) || $title === '' || $statement === '' || mb_strlen($title) > 200 || mb_strlen($statement) > 1000 || isset($out[$key = $kind . sha1($quote)])) continue;
            $fields = array_filter(array_intersect_key(is_array($r['outcome'] ?? null) ? $r['outcome'] : [], RuleKinds::KINDS[$kind]['fields']), fn ($x) => is_string($x) || is_int($x));
            [$outcome, $wrong] = RuleKinds::outcome($kind, array_map(strval(...), $fields));
            if ($wrong !== [] || ! PageWords::figuresHold(implode(' . ', [$title, $statement, ...array_values($outcome)]), $quote)) continue;
            $article = $s('article');
            $line = PageWords::lineOf($quote, $page);
            // وهو في الصفحة نفسِها لا في ما حُجب منها قبل الإرسال
            if ($line === null || PageWords::quote($quote, $page) === null) continue;
            [$from, $unsure] = ContractDuties::written($r['from'] ?? null, $quote);
            $out[$key] = ['kind' => $kind, 'title' => $title, 'statement' => $statement, 'quote' => $quote, 'article' => $article !== '' && mb_strlen($article) <= 60 && mb_strlen($article) >= 3 && str_contains($sent, $article) ? $article : 'سطر ' . $line . ' من الصفحة',
                'from' => $unsure === null ? $from : null, 'outcome' => $outcome];
            if (count($out) === self::MOST) break;
        }

        return array_values($out);
    }

    private static function kinds(): string
    {
        $out = [];
        foreach (array_diff_key(RuleKinds::KINDS, [RuleKinds::COVERAGE => 1]) as $k => $x) $out[] = $k . ' (' . $x['label'] . '): ' . implode('، ', array_map(fn (string $f, array $d) => $f . ' = ' . $d[1] . ($d[2] ? '' : ' إن ذُكر'), array_keys($x['fields']), $x['fields']));

        return implode('؛ ', $out) . '.';
    }
}
