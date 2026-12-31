<?php

namespace App\Support\Law;

use App\Models\LegalDividendPayment;
use App\Models\LegalEntityFact;
use App\Support\Law\Facts\Ownership;
use Illuminate\Support\Collection;

/**
 * لمن هذه الدفعةُ من ملّاك يوم القرار كما هم مكتوبون الآن؟ تتبع صاحبَها بسلسلةٍ مكتوبةٍ وحدَها: الحصّةُ نفسُها إن صُحّحت أو أُعيد تأريخُها،
 * أو كيانُه، أو رقمُ هويّته كما كانا يومَ دُفعت. ولا تتبعه باسمه أبداً. فإن لم تنتهِ إلى مالكٍ واحدٍ فلا صاحبَ لها حتى يقول شخصٌ لمن هي.
 */
final class Payee
{
    /**
     * قولُ الشخص يعلو على ما تبع الحصّةَ باسمها، ولا يعلو على الكيان ورقم الهويّة والحصّةِ نفسِها إن وصلت إلى مالكٍ بعد قوله.
     *
     * @param  Collection<string, LegalEntityFact>  $held  حصصُ الكيان كلُّها بمعرّفاتها
     * @param  array<string, string>  $today  حصصُ يوم القرار: الحصّةُ ⇒ مالكُها
     * @return array{row: ?string, none: bool, weak: bool, sure: bool} الحصّةُ القائمة، أو فراغٌ لما لا يُعرف صاحبُه. و`none`: قال شخصٌ إنه ليس منهم. و`weak`: تبعت الحصّةَ وليس عليها ما يُثبت صاحبَها إلا اسمُه. و`sure`: يُثبته الملفُّ، فلا يُقال فيه قول
     */
    public static function of(LegalDividendPayment $p, Collection $held, array $today): array
    {
        $was = $held->get((string) $p->holding_id);
        $paid = array_filter(['holder_entity_id' => $p->paid_entity_id, 'identifier' => $p->numbered()]) + ($was?->said() ?? []);
        [$first, $weak] = self::follow((string) $p->holding_id, $paid, $held, $today);
        if ($p->said_at === null || ($first !== null && ! $weak)) return ['row' => $first, 'none' => false, 'weak' => $weak, 'sure' => $first !== null && ! $weak];
        if ($p->said_holding_id === null) return ['row' => null, 'none' => true, 'weak' => false, 'sure' => false];
        $id = (string) $p->said_holding_id;
        [$row, $weak] = self::follow($id, $held->get($id)?->said() ?? [], $held, $today);

        return ['row' => $row, 'none' => false, 'weak' => $weak, 'sure' => false];
    }

    /**
     * المالكُ الواحدُ بكيانه أو برقم هويّته، ومن لا يُعرف له هذا ولا ذاك فكلُّ حصّةٍ مالك، ولو تشابه الاسمان.
     *
     * @param  list<LegalEntityFact>  $rows
     * @return array<string, string> الحصّةُ ⇒ أولى حصص مالكها
     */
    public static function owners(array $rows): array
    {
        $of = [];
        foreach ($rows as $i => $f) {
            $of[(string) $f->id] = (string) $f->id;
            foreach (array_slice($rows, 0, $i) as $x) {
                if (! Ownership::isSameHolder($x->said(), $f->said())) continue;
                // وحصّةٌ تجمع بين اثنتين تجمع ما قبلهما
                [$keep, $goes] = [$of[(string) $x->id], $of[(string) $f->id]];
                foreach ($of as $id => $o) if ($o === $goes) $of[$id] = $keep;
            }
        }

        return $of;
    }

    /**
     * الحصّةُ نفسُها أو كيانُه أو رقمُه أولاً، ثم ما صارت إليه الحصّةُ وهي باسمه ولا يخالفه رقمٌ ولا كيان. وإن قال رقمُه مالكاً وقالت حصّتُه غيرَه فلا يُعرف لمن هي.
     *
     * @param  array<string, string>  $paid  من دُفع له كما كُتب
     * @param  Collection<string, LegalEntityFact>  $held
     * @param  array<string, string>  $today
     * @return array{0: ?string, 1: bool} والثاني: لا يُثبته إلا اسمُه
     */
    private static function follow(string $id, array $paid, Collection $held, array $today): array
    {
        if (isset($today[$id])) return [$id, false];
        $said = fn (string $t) => $held->get($t)?->said() ?? [];
        $sure = array_values(array_filter(array_map(strval(...), array_keys($today)), fn (string $t) => Ownership::isSameHolder($paid, $said($t))));
        $chain = self::chain($id, $held, $today);
        $found = $sure !== [] ? [...$sure, ...$chain] : array_values(array_filter($chain, fn (string $t) => ! Ownership::isAnotherHolder($paid, $said($t))));

        return count(array_unique(array_map(fn (string $t) => $today[$t], $found))) === 1 ? [$found[0], $sure === []] : [null, false];
    }

    /** الحصّةُ كما صُحّحت آخرَ مرّة: باسمها يُقال ما لا يُعرف صاحبُه @param Collection<string, LegalEntityFact> $held */
    public static function last(string $id, Collection $held): string
    {
        for ($seen = []; ! isset($seen[$id]); $id = (string) $after->id) {
            $seen[$id] = true;
            $f = $held->get($id);
            $after = $held->get((string) $f?->superseded_by_id);
            if ($f === null || $after === null || ! self::isCorrected($f, $after) || self::isAnother($f->said(), $after->said())) break;
        }

        return $id;
    }

    /** ما تنتهي إليه الحصّةُ نفسُها من حصص يوم القرار @param Collection<string, LegalEntityFact> $held @param array<string, string> $today @return list<string> */
    private static function chain(string $id, Collection $held, array $today): array
    {
        $held = $held->reject(fn (LegalEntityFact $f) => $f->provenance === LegalEntityFact::PROPOSED);
        [$next, $seen, $found] = [[$id], [], []];
        while (($id = array_shift($next)) !== null) {
            if (isset($seen[$id]) || ($f = $held->get($id)) === null) continue;
            $seen[$id] = true;
            if (isset($today[$id])) {
                $found[] = $id;

                continue;
            }
            $after = $held->get((string) $f->superseded_by_id);
            if ($after !== null && (self::isCorrected($f, $after) ? ! self::isAnother($f->said(), $after->said()) : self::isKept($f->said(), $after->said()))) $next[] = (string) $after->id;
            // وما كانت عليه قبل هذا التغيير: صُحّح يومُه فصار بعد يوم القرار
            $before = $held->filter(fn (LegalEntityFact $x) => $x->withdrawn_at === null && (string) $x->superseded_by_id === (string) $f->id && self::isKept($x->said(), $f->said()));
            array_push($next, ...$before->map(fn (LegalEntityFact $x) => (string) $x->id)->values()->all());
        }

        return $found;
    }

    /** أتصحيحٌ لها أم ما جاء بعدها؟ البيعُ ينهيها قبل يومه، فإن سُحبت بعده بقي المشتري مشترياً */
    private static function isCorrected(LegalEntityFact $f, LegalEntityFact $after): bool
    {
        return $f->withdrawn_at !== null && ($f->to() === null || $after->from() <= $f->to());
    }

    /** تغييرٌ من يومٍ أبقى الحصّةَ لصاحبها؟ بكيانه أو رقمه، وإلا فباسمه كما هو على الحصّة نفسِها. وما عداه قد يكون بيعاً @param array<string, string> $a @param array<string, string> $b */
    private static function isKept(array $a, array $b): bool
    {
        return Ownership::isSameHolder($a, $b) || (! Ownership::isAnotherHolder($a, $b) && self::name($a) !== '' && self::name($a) === self::name($b));
    }

    /** تصحيحٌ بدّل الاسمَ والرقمَ معاً: لا يُقال إنهما واحد @param array<string, string> $a @param array<string, string> $b */
    private static function isAnother(array $a, array $b): bool
    {
        return Ownership::isAnotherHolder($a, $b) && self::name($a) !== self::name($b);
    }

    /** @param array<string, string> $v */
    private static function name(array $v): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $v['name'] ?? ''));
    }
}
