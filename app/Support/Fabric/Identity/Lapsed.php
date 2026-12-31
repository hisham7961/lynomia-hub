<?php

namespace App\Support\Fabric\Identity;

use App\Models\Fabric\FabricEntityLink;
use App\Support\Fabric\Intake\Tables;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * الرابطُ يقوم ما قام دليلُه. رمزٌ صُحّح، أو رقمٌ تبدّل، أو شيءٌ ذهب من مصدره: يُفكّ ما لم يعد يمسكه إلى الباقي شيء.
 *
 * وما قاله شخصٌ يبقى، وما لا نقرؤه الآن لا يُحكم عليه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/Lapsed.php
 */
final class Lapsed
{
    private const AT_ONCE = 300;

    public function __construct(private readonly Tables $tables) {}

    /**
     * @param  Closure(list<string>): array{0: array<string, Said>, 1: array<string, true>}  $told  ما تقوله الآن، وما نعرف أنه ذهب
     * @return int كم رابطاً انفكّ
     */
    public function letGo(string $company, string $kind, Closure $told, ?float $until): int
    {
        [$after, $let] = [0, 0];
        do {
            $things = DB::table('fabric_entity_links')->where('company_id', $company)->where('kind', $kind)->whereNotNull('live_key')->where('fabric_entity_id', '>', $after)
                ->distinct()->orderBy('fabric_entity_id')->limit(self::AT_ONCE)->pluck('fabric_entity_id')->map(intval(...))->all();
            if ($things === []) break;
            $after = $things[count($things) - 1];
            $refs = array_map(Hands::ref(...), Hands::rows($company, static fn (Builder $q) => $q->whereIn('fabric_entity_id', $things)->where('state', FabricEntityLink::LINKED)));
            [$said, $gone] = $told($refs);
            $let += Turn::take($this->tables, $company, $kind, fn (): int => $this->among($company, $things, $said, $gone));
        } while (count($things) === self::AT_ONCE && ($until === null || microtime(true) < $until));

        return $let;
    }

    /**
     * @param  list<int>  $things
     * @param  array<string, Said>  $said
     * @param  array<string, true>  $gone
     */
    private function among(string $company, array $things, array $said, array $gone): int
    {
        $of = [];
        // تُقرأ ثانيةً بعد الدور: ما قرّره أحدٌ للتوّ يُعدّ
        foreach (Hands::rows($company, static fn (Builder $q) => $q->whereIn('fabric_entity_id', $things)->where('state', FabricEntityLink::LINKED)) as $row) $of[(int) $row->fabric_entity_id][] = $row;
        $ended = $moved = [];
        foreach ($of as $thing => $its) {
            $these = count($its) < 2 ? [] : self::apart($its, $said, $gone);
            if ($these !== []) $moved[] = $thing;
            array_push($ended, ...$these);
            foreach ($its as $row) {
                $now = $said[Hands::ref($row)] ?? null;
                if ($now !== null && $now->mark !== $row->mark && ! in_array((int) $row->id, $these, true)) DB::table('fabric_entity_links')->where('company_id', $company)->where('id', $row->id)->update(['mark' => $now->mark]);
            }
        }
        Hands::end($company, $ended, FabricEntityLink::UNDONE, 'evidence_gone');
        Hands::moved($company, $moved);

        return count($ended);
    }

    /**
     * @param  non-empty-list<stdClass>  $its  كلُّ مفاتيحِ شيءٍ واحد
     * @param  array<string, Said>  $said
     * @param  array<string, true>  $gone
     * @return list<int> ما لم يعد يمسكه إلى الباقي شيء
     */
    private static function apart(array $its, array $said, array $gone): array
    {
        $byRef = [];
        foreach ($its as $one) $byRef[Hands::ref($one)] = $one;
        $group = array_combine(array_keys($byRef), array_keys($byRef));
        $join = static function (string $one, string $other) use (&$group): void {
            [$from, $to] = [$group[$one], $group[$other]];
            foreach ($group as $ref => $in) if ($in === $from) $group[$ref] = $to;
        };
        // الأصلُ أوّلُ مفتاحٍ لمصدرٍ ما زال هناك
        $root = null;
        foreach ($byRef as $ref => $one) if (! isset($gone[$ref]) && $one->connect_source_id !== null) $root ??= $ref;
        foreach ($byRef as $ref => $one) if (! isset($gone[$ref])) $root ??= $ref;
        $root ??= array_key_first($byRef);

        $foundBy = [];
        foreach ($byRef as $ref => $one) {
            foreach (array_keys((array) json_decode($one->told, true)) as $other) {
                if (! isset($byRef[$other])) continue;
                $foundBy[$ref] = $foundBy[$other] = true;
                if (! isset($gone[$ref]) && ! isset($gone[$other]) && self::says($said[$ref] ?? null, $said[$other] ?? null) !== false) $join($ref, (string) $other);
            }
        }
        $all = array_keys($byRef);
        foreach ($all as $at => $ref) {
            // لم يُكتب بمن وُجد، أو قاله شخص
            if ($byRef[$ref]->decided_by !== null || (! isset($foundBy[$ref]) && ! isset($gone[$ref]))) $join($ref, $root);
            foreach (array_slice($all, $at + 1) as $other) if (self::says($said[$ref] ?? null, $said[$other] ?? null) === true) $join($ref, $other);
        }

        return array_values(array_map(static fn (string $ref): int => (int) $byRef[$ref]->id, array_filter($all, static fn (string $ref): bool => (isset($said[$ref]) || isset($gone[$ref])) && $group[$ref] !== $group[$root])));
    }

    /** أيقول الاثنان الآن الشيءَ نفسَه؟ نعم، أو لا، أو لا يقولان شيئاً (null) */
    private static function says(?Said $one, ?Said $other): ?bool
    {
        if ($one === null || $other === null) return null;
        // تحويلٌ وحركتُه: أما زال البنكُ يذكر مرجعَه؟
        foreach ([[$one, $other], [$other, $one]] as [$payout, $bank]) if ($bank->words !== null && $payout->code !== null) return Transfers::names($bank, $payout) !== null;
        $pairs = [[$one->code, $other->code], [$one->other, $other->other]];
        if ($one->source() !== null && $other->source() !== null) $pairs = [...$pairs, ...self::named($one, $other), ...self::named($other, $one)];
        $told = array_filter($pairs, static fn (array $two): bool => $two[0] !== null && $two[1] !== null);
        if ($told === []) return null;
        foreach ($told as $two) if ($two[0] === $two[1]) return true;

        return false;
    }

    /** الرقمُ الذي يسمّيه طلبٌ وما يُعرف به الآخر، ولا يعني الأصنافَ: رقمُ عرضها ليس باركوداً @return list<array{0: ?string, 1: ?string}> */
    private static function named(Said $one, Said $other): array
    {
        return $one->article !== null ? [] : [[$one->other, $other->code], [$one->other, mb_strtolower($other->key)]];
    }
}
