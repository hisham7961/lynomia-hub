<?php

namespace App\Support\Law\Sources;

use App\Models\LawPack;
use App\Models\LawSource;
use App\Models\LawSourceChange;
use App\Models\LawSourceWatch;
use App\Models\User;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Law\Rules\RuleScope;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ما يقوله إنسانٌ عن صفحةٍ لا يعرفه قارئُها: أنّ سطراً فيها ساعةٌ أو رقمُ جلسةٍ يتغيّر كلَّ مرّة، وأنّ ما قُرئ من صفحةٍ أخرى أو بنصٍّ
 * غيرِ المعروف هو النصُّ حقّاً. ظاهرٌ عند المصدر باسم من قاله، والسطرُ يعود إلى القياس بضغطة.
 */
final class SourceMarks
{
    private const MOST = 10;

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
