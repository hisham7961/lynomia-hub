<?php

namespace App\Support\Law\Sources;

use App\Models\LawPack;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Models\User;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Platform\Counted;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ما يقوله إنسانٌ عن صفحةٍ لا يعرفه قارئُها: أنّ سطراً فيها ساعةٌ أو رقمُ جلسةٍ يتغيّر كلَّ مرّة، وأنّ ما قُرئ من صفحةٍ أخرى أو بنصٍّ
 * غيرِ المعروف هو النصُّ حقّاً. ظاهرٌ عند المصدر باسم من قاله، والسطرُ يعود إلى القياس بضغطة.
 */
final class SourceMarks
{
    private const MOST = 10;

    /** كم تبدُّلاً يُحفظ لكلِّ سطر */
    private const KEPT = 5;

    private const NEAR = 3;

    /** سطرٌ يبدأ مادّةً أو باباً */
    private const HEADING = '/^\W*(?:ال)?(?:مادة|مادّة|بند|فصل|باب|فقرة|article|section|clause|chapter)(?![\p{L}])/u';

    /** سطرٌ رُصد في تغيُّرٍ يُعلَّم: شكلُه لا يُقاس عليه من الآن. ولا يُعلَّم شكلٌ لأكثرَ من سطر، فقد يكون أحدُها مادّة */
    public static function skip(User $by, LawSourceChange $c, int $at): LawSourceWatch
    {
        self::may($by);
        $line = (string) (((array) $c->added)[$at][1] ?? '');
        $shape = LawText::shape($line);
        self::refuse($line === '' || str_ends_with($line, '…') || $shape === null, 'line', 'لا يُعلَّم إلا سطرٌ فيه رقمٌ أو تاريخٌ أو رمزٌ يتبدّل.');

        return self::onWatch($c->source_id, function (LawSourceWatch $w, LawSource $s) use ($by, $line, $shape): void {
            $had = (array) $w->skips;
            self::refuse(in_array($shape, array_column($had, 'shape'), true), 'line', 'عُلّم من قبل.');
            self::refuse(count($had) >= self::MOST, 'line', 'عشرةُ أسطرٍ تكفي. إن كان في الصفحة أكثرُ فاختر لها عنواناً أصفى.');
            self::refuse(count(LawText::shaped((string) $w->text, $shape)) > 1, 'line', 'في النصّ أكثرُ من سطرٍ بهذا الشكل، فلا نعرف أيُّها يتغيّر من نفسه.');
            $w->update(['skips' => [...$had, ['id' => Str::lower(Str::random(8)), 'shape' => $shape, 'line' => hub_fit($line, 300), 'by' => (string) $by->id, 'on' => today()->toDateString()]]]);
            RuleDesk::log("سطرٌ يتغيّر كلَّ مرّةٍ في صفحة {$s->title}، فلا يُقاس عليه", $line);
        });
    }

    /** أيُّ القواعد يمسّها تعليمُ أسطرٍ في هذا المصدر؟ يُقال لمن يعلّم قبل أن يضغط وبعده */
    public static function warning(int $rules): string
    {
        return 'تستند إلى هذا المصدر ' . Counted::of($rules, 'rule') . '. إن كان السطرُ من مادّةٍ فلا تعلّمه: تغيُّرُ رقمه لا يُنبَّه به، وتوسم القاعدةُ وحدَها حين يكون السطرُ في مادّتها أو قربَها.';
    }

    public static function citing(LawSource $s): int
    {
        return RuleDesk::citing($s)->pluck('rule_id')->unique()->count();
    }

    /**
     * ما تبدّل من الأسطر المُعلَّمة بين قراءتين: يُحفظ ما كان وما صار بلا تنبيه، والقاعدةُ التي مادّتُها هنا تحتاج نظراً
     *
     * @internal تحت قفل الدولة
     */
    public static function moved(LawSource $s, LawSourceWatch $w, string $was, string $is): bool
    {
        $skips = (array) $w->skips;
        $moved = array_filter(LawText::steady($was, $is, array_column($skips, 'shape')), fn (array $x) => LawText::plain($x['was']) !== LawText::plain($x['now']));
        if ($moved === []) return false;
        $rules = RuleDesk::citing($s);
        foreach ($skips as $i => $one) {
            if (! isset($moved[$one['shape']])) continue;
            $x = $moved[$one['shape']];
            $hit = $rules->filter(fn (LawRuleVersion $v) => self::near($is, $x['no'], $x['now'], array_filter((array) $v->cites, fn (array $c) => $c['source'] === (string) $s->id)))->values();
            foreach ($hit as $v) if ($v->review_at === null) RuleDesk::flag($v, "تغيّر رقمٌ في سطرٍ مُعلَّمٍ من «{$s->title}»، في المادة التي تستند إليها أو قربَها. كان: " . Str::limit($x['was'], 150) . ' وصار: ' . Str::limit($x['now'], 150));
            $skips[$i]['seen'] = array_slice([['was' => hub_fit($x['was'], LawText::LINE), 'now' => hub_fit($x['now'], LawText::LINE), 'at' => now()->toDateTimeString(), 'hit' => $hit->pluck('id')->all()], ...($one['seen'] ?? [])], 0, self::KEPT);
        }
        $w->update(['skips' => $skips]);

        return true;
    }

    /** رقمٌ تغيّر في سطرٍ مُعلَّمٍ عند مادّتها بعد أن وُقّعت @param list<string> $sources */
    public static function movedSince(LawRuleVersion $v, array $sources): ?string
    {
        if (! hub_has_col('law_source_watches', 'skips')) return null;
        foreach (LawSourceWatch::query()->where(fn ($q) => $q->whereIn('source_id', $sources))->whereNotNull('skips')->oldest('id')->get(['id', 'skips']) as $w) {
            foreach ((array) $w->skips as $one) foreach ($one['seen'] ?? [] as $x) {
                if (in_array((string) $v->id, $x['hit'], true) && $v->signed_at?->lte($x['at'])) return 'تغيّر رقمٌ في مادّتها أو قربَها بعد توقيعها، من «' . Str::limit($x['was'], 100) . '» إلى «' . Str::limit($x['now'], 100) . '». تُعاد، ويوقّعها المؤهَّلُ على النصّ كما صار.';
            }
        }

        return null;
    }

    /**
     * أهذا السطرُ من المادّة المُستنَد إليها أو قربَها؟ منها: هو نصُّها المنقول، أو أقربُ عنوانِ مادّةٍ فوقه عنوانُها. وقربَها: بينهما ثلاثةُ
     * أسطر. ومادّةٌ لا نجدها في الصفحة لا نعرف أين هي، فيُحسب منها
     *
     * @param  array<array-key, array<string, mixed>>  $cites
     */
    private static function near(string $text, int $no, string $line, array $cites): bool
    {
        $lines = array_map(LawText::plain(...), explode("\n", $text));
        $line = LawText::plain($line);
        foreach ($cites as $c) {
            $quote = trim(LawText::plain((string) ($c['quote'] ?? '')));
            $article = trim(LawText::plain((string) ($c['article'] ?? '')));
            if ($quote !== '' && (str_contains($line, $quote) || str_contains($quote, $line))) return true;
            $is = '/(?<![\p{L}\p{N}])' . preg_quote($article, '/') . '(?![\p{L}\p{N}])/u';
            $at = $article === '' ? [] : array_keys(array_filter($lines, fn (string $l) => preg_match($is, $l) === 1 || ($quote !== '' && str_contains($l, $quote))));
            if ($at === []) return true;
            foreach ($at as $i) {
                if (abs($i - ($no - 1)) <= self::NEAR) return true;
                if ($i < $no - 1 && preg_grep(self::HEADING, array_slice($lines, $i + 1, $no - 1 - $i)) === []) return true;
            }
        }

        return false;
    }

    public static function unskip(User $by, LawSource $s, string $id): LawSourceWatch
    {
        self::may($by);

        return self::onWatch($s->id, function (LawSourceWatch $w, LawSource $s) use ($id): void {
            $one = collect((array) $w->skips)->firstWhere('id', $id);
            self::refuse($one === null, 'line', 'ليس بين ما عُلّم.');
            $w->update(['skips' => array_values(array_filter((array) $w->skips, fn (array $x) => $x['id'] !== $id))]);
            RuleDesk::log("سطرٌ عاد إلى القياس في صفحة {$s->title}", (string) $one['line']);
        });
    }

    /** قرأ إنسانٌ ما شككنا فيه وقال إنه النصّ: يُحفظ ويُقال فرقُه عن المعروف، ولا يُسأل عن المكان نفسِه مرّةً أخرى */
    public static function accept(User $by, LawSource $s, string $seen): string
    {
        self::may($by);
        $said = '';
        self::onWatch($s->id, function (LawSourceWatch $w, LawSource $s) use ($seen, &$said): void {
            self::refuse($w->state !== 'on' || $w->url !== $s->url, 'source', 'متابعتُه موقوفة.');
            self::refuse($w->doubt === null || ! hash_equals(self::print($w), $seen), 'source', 'تغيّر ما قُرئ منذ فتحتَ الصفحة. اقرأه كما هو الآن.');
            $text = (string) $w->doubt;
            $w->fill(['landed_ok' => $w->landed ?? $w->landed_ok]);
            RuleDesk::log("ما قُرئ من صفحة {$s->title} هو النصّ" . ($w->landed === null ? '' : '، من ' . $w->landed));
            $said = SourceWatch::read($s, $w, $text);
        });

        return $said;
    }

    /** بصمةُ ما عُرض على من يقرّر */
    public static function print(LawSourceWatch $w): string
    {
        return hash('sha256', $w->landed . '|' . $w->doubt);
    }

    /** أوّلُ ما قُرئ، ليعرف القارئُ أهو النصّ @return list<string> */
    public static function glance(LawSourceWatch $w): array
    {
        return array_map(fn (string $l) => Str::limit($l, 300), array_slice(explode("\n", (string) $w->doubt), 0, 8));
    }

    private static function may(User $by): void
    {
        abort_unless(RuleScope::writes($by), 403, RuleScope::denied($by) ?? 'متابعةُ النصوص لمن يكتب القواعد');
    }

    /** @param callable(LawSourceWatch, LawSource): void $do */
    private static function onWatch(string $source, callable $do): LawSourceWatch
    {
        $s = LawSource::findOrFail($source);

        return RuleDesk::locked(LawPack::findOrFail($s->pack_id), function () use ($s, $do) {
            $w = LawSourceWatch::query()->where('source_id', $s->id)->oldest('id')->first() ?? abort(404);
            $do($w, LawSource::findOrFail($s->id));

            return $w;
        });
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
