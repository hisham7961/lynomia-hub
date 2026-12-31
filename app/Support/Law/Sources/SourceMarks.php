<?php

namespace App\Support\Law\Sources;

use App\Models\LawPack;
use App\Models\LawRuleVersion;
use App\Models\LawSource;
use App\Models\LawSourceChange;
use App\Models\LawSourceMove;
use App\Models\LawSourceText;
use App\Models\LawSourceWatch;
use App\Models\User;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use App\Support\Platform\Counted;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ما يقوله إنسانٌ عن صفحةٍ لا يعرفه قارئُها: أنّ سطراً فيها ساعةٌ أو رقمُ جلسةٍ يتغيّر كلَّ مرّة، وأنّ ما قُرئ من صفحةٍ أخرى أو بنصٍّ
 * غيرِ المعروف هو النصُّ حقّاً. ظاهرٌ عند المصدر باسم من قاله، والسطرُ يعود إلى التنبيه بضغطة.
 * **والعلامةُ لا تغيّر إلا التنبيه:** ما قاله المصدرُ يبقى مكتوباً، وما وُقّع عليه يُقابَل بالنصّ كلِّه.
 */
final class SourceMarks
{
    private const MOST = 10;

    /** كم تبدُّلاً يُعرض لكلِّ مصدر. وتبقى كلُّها */
    private const SHOWN = 5;

    private const NEAR = 3;

    /** سطرٌ يبدأ بكلمة «مادة» كيف كُتبت بعدها */
    private const ARTICLE = '/^\W*(?:ال)?(?:ماد[ةه]|article)(?!\p{L})/u';

    /** عنوانُ مادّةٍ لا لبسَ فيه: الكلمةُ ورقمٌ، ثم ينتهي السطرُ أو يأتي فاصل. و«المادة 5.» وحدَها قد تكون آخرَ جملةٍ قبلها */
    private const HEADING = '/^\W*(?:ال)?(?:ماد[ةه]|article)\s*\(?\s*(\d+)\s*\)?\s*(?:$|:\s*$|[:.\-–—]\s*[^\d\s])/u';

    private const CITED = '/^(?:ال)?(?:ماد[ةه]|article)\s*\(?\s*(\d+)\s*\)?$/u';

    /** سطرٌ رُصد في تغيُّرٍ يُعلَّم: شكلُه لا يُنبَّه به من الآن. ولا يُعلَّم شكلٌ لأكثرَ من سطر، فقد يكون أحدُها مادّة */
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
        return 'تستند إلى هذا المصدر ' . Counted::of($rules, 'rule') . '. إن كان السطرُ من مادّةٍ فلا تعلّمه: تغيُّرُ رقمه لا يُنبَّه به، وتوسم القاعدةُ وحدَها ما لم نتيقّن أنه من مادّةٍ أخرى.';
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
        foreach ($skips as $one) {
            if (! isset($moved[$one['shape']])) continue;
            $x = $moved[$one['shape']];
            $hit = $rules->filter(fn (LawRuleVersion $v) => self::touches($is, $x['no'], array_filter((array) $v->cites, fn (array $c) => $c['source'] === (string) $s->id)))->values();
            foreach ($hit as $v) if ($v->review_at === null) RuleDesk::flag($v, "تغيّر رقمٌ في سطرٍ مُعلَّمٍ من «{$s->title}» قد يكون من المادة التي تستند إليها. كان: " . Str::limit($x['was'], 150) . ' وصار: ' . Str::limit($x['now'], 150));
            LawSourceMove::create(['source_id' => $s->id, 'was' => $x['was'], 'now' => $x['now'], 'seen_at' => now(), 'rules' => $hit->pluck('id')->all()]);
        }

        return true;
    }

    // ── ما وُقّع عليه، وما صار ──

    /** يُحفظ نصُّ كلِّ مصدرٍ تستند إليه كما هو ساعةَ التوقيع @return array<string, ?string> المصدرُ ⇒ بصمتُه، أو null: لم تُقرأ صفحتُه */
    public static function keep(LawRuleVersion $v): array
    {
        $out = array_fill_keys(array_column((array) $v->cites, 'source'), null);
        if ($out === [] || ! hub_has_col('law_source_texts', 'digest')) return [];
        foreach (self::texts($v) as $id => $text) {
            $out[$id] = hash('sha256', $text);
            if (LawSourceText::where('source_id', $id)->where('digest', $out[$id])->doesntExist()) LawSourceText::create(['source_id' => $id, 'digest' => $out[$id], 'text' => $text]);
        }

        return $out;
    }

    /**
     * النصُّ كلُّه ساعةَ التوقيع والنصُّ كلُّه الآن. والعلامةُ لا تُسقط فرقاً: تقول وحدَها أيُؤكَّد عند الاعتماد أم يلزمه توقيعٌ جديد
     *
     * @return array{other: ?string, marked: list<array{title: string, was: string, now: string}>} `other` عنوانُ مصدرٍ تغيّر فيه غيرُ المُعلَّم، أو لا نعرف ما وُقّع عليه
     */
    public static function since(LawRuleVersion $v): array
    {
        $out = ['other' => null, 'marked' => []];
        $kept = array_filter((array) $v->signed_texts);
        if ($v->state !== 'signed' || $kept === []) return $out;
        $now = self::texts($v);
        $then = LawSourceText::query()->where(fn ($q) => $q->whereIn('digest', array_values($kept)))->oldest('id')->get()->keyBy(fn (LawSourceText $t) => $t->source_id . $t->digest);
        $titles = LawSource::query()->where(fn ($q) => $q->whereIn('id', array_keys($kept)))->oldest('id')->pluck('title', 'id');
        $skips = LawSourceWatch::query()->where(fn ($q) => $q->whereIn('source_id', array_keys($kept)))->oldest('id')->get(['source_id', 'skips'])->pluck('skips', 'source_id');
        foreach ($kept as $id => $digest) {
            $is = $now[$id] ?? null;
            if ($is !== null && hash('sha256', $is) === $digest) continue;
            $was = $then->get($id . $digest)?->text;
            $shapes = array_column((array) $skips->get($id), 'shape');
            $d = $was === null || $is === null ? null : LawText::diff($was, $is, $shapes);
            if ($d === null || $d['added_count'] + $d['removed_count'] > 0) return ['other' => (string) $titles->get($id), 'marked' => []];
            foreach (LawText::steady((string) $was, (string) $is, $shapes) as $x) if (LawText::plain($x['was']) !== LawText::plain($x['now'])) $out['marked'][] = ['title' => (string) $titles->get($id), 'was' => $x['was'], 'now' => $x['now']];
        }

        return $out;
    }

    /** بصمةُ الأسطر التي عُرضت على من يعتمد @param list<array{title: string, was: string, now: string}> $marked */
    public static function confirms(array $marked): string
    {
        return $marked === [] ? '' : hash('sha256', (string) json_encode(array_map(array_values(...), $marked), JSON_UNESCAPED_UNICODE));
    }

    /** بصماتُ نصوص مصادرها الآن @return array<string, string> */
    public static function prints(LawRuleVersion $v): array
    {
        $out = array_map(fn (string $t) => hash('sha256', $t), self::texts($v));
        ksort($out);

        return $out;
    }

    /** @return array<string, string> المصدرُ ⇒ آخرُ ما قُرئ من صفحته */
    private static function texts(LawRuleVersion $v): array
    {
        $ids = array_column((array) $v->cites, 'source');
        if ($ids === [] || ! hub_has_col('law_source_watches', 'skips')) return [];

        return LawSourceWatch::query()->where(fn ($q) => $q->whereIn('source_id', $ids))->whereNotNull('text')->oldest('id')->pluck('text', 'source_id')->all();
    }

    /** آخرُ ما تبدّل من الأسطر المُعلَّمة، لكلِّ مصدر @param list<string> $ids @return array<string, list<LawSourceMove>> */
    public static function moves(array $ids): array
    {
        if (! hub_has_col('law_source_moves', 'was')) return [];
        $q = LawSourceMove::query()->where(fn ($q) => $q->whereIn('source_id', $ids))->latest('seen_at')->latest('id');
        $q->limit(200);
        $out = [];
        foreach ($q->get() as $m) if (count($out[$m->source_id] ?? []) < self::SHOWN) $out[$m->source_id][] = $m;

        return $out;
    }

    /**
     * أيمسّ هذا السطرُ مادّةً تستند إليها؟ **نعم ما لم نتيقّن أنه من غيرها:** المُستنَدُ إليه «مادة» برقمٍ وحدَه، وعنوانُها في الصفحة مرّةً
     * واحدة، والسطرُ بعيدٌ عنه، وأقربُ عنوانٍ فوق السطر عنوانٌ لا لبسَ فيه لمادّةٍ برقمٍ آخر، ولم يرد هو أيضاً إلا مرّة، والعناوينُ متتالية
     *
     * @param  array<array-key, array<string, mixed>>  $cites
     */
    private static function touches(string $text, int $no, array $cites): bool
    {
        $lines = array_map(self::bare(...), explode("\n", $text));
        $line = $lines[$no - 1] ?? '';
        $above = null;
        for ($i = $no - 1; $i >= 0 && $above === null; $i--) if (preg_match(self::ARTICLE, $lines[$i]) === 1) $above = preg_match(self::HEADING, $lines[$i], $m) === 1 ? $m[1] : '';
        $heads = fn (string $n): array => array_keys(array_filter($lines, fn (string $l) => preg_match(self::HEADING, $l, $m) === 1 && $m[1] === $n));
        if ($above === null || $above === '' || count($heads($above)) !== 1) return true;
        // وعناوينُ الصفحة متتاليةٌ واحداً بعد واحد: عنوانٌ يقفز أو يرجع قد يكون نصَّ مادّةٍ من قانونٍ آخر تنقله مادّةٌ هنا
        $last = null;
        foreach ($lines as $l) if (preg_match(self::HEADING, $l, $m) === 1) {
            if ($last !== null && (int) $m[1] !== $last + 1) return true;
            $last = (int) $m[1];
        }
        foreach ($cites as $c) {
            $quote = self::bare((string) ($c['quote'] ?? ''));
            if ($quote !== '' && (str_contains($line, $quote) || str_contains($quote, $line))) return true;
            if (preg_match(self::CITED, self::bare((string) ($c['article'] ?? '')), $mine) !== 1 || $mine[1] === $above) return true;
            $at = $heads($mine[1]);
            if (count($at) !== 1 || abs($at[0] - ($no - 1)) <= self::NEAR) return true;
        }

        return false;
    }

    /** بلا تشكيلٍ ولا تطويل (والتطويلُ وحدَه شرطة)، وأرقامُه لاتينيةٌ بلا أصفارٍ قبلها */
    private static function bare(string $line): string
    {
        return trim((string) preg_replace(['/(?<!\p{L})ـ+(?!\p{L})/u', '/[\p{Mn}ـ]+/u', '/(?<!\d)0+(?=\d)/', '/\s+/u'], ['-', '', '', ' '], LawText::plain($line)));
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
