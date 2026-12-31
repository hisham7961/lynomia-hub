<?php

namespace App\Support\Fabric\Figures;

use App\Support\Fabric\Authority\Speaks;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use Illuminate\Database\Query\Builder;

/**
 * من الطلبات ما قاله المعتمدون في أيّامهم، **وكلُّ بيعٍ مرّة**: طلبان رُبط بينهما أنهما واحدٌ يُحسب منهما ما قاله الأسبقُ في
 * الاعتماد. وما هو سؤالٌ بعدُ يبقى اثنين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Told/OnlyOnce.php و`Fabric/Reconcile/SameSale.php`
 */
final class CountedOnce
{
    /** @param list<Speaks> $parts من يتكلم في أيّام السؤال وما حولها */
    public static function approved(Builder $orders, array $parts): Builder
    {
        [$place, $with] = self::place('fabric_orders', $parts);

        return $orders->whereRaw("{$place} is not null", $with);
    }

    /** @param list<Speaks> $parts كلُّ الأيّام لا أيّامُ السؤال وحدها: نظيرُ الطلب قد يكون في يومٍ آخر */
    public static function each(Builder $orders, array $parts): Builder
    {
        $orders = self::approved($orders, $parts);
        if (count(array_unique(array_merge([], ...array_map(static fn (Speaks $one): array => $one->sources, $parts)))) < 2) return $orders;
        [$mine, $itsMine] = self::place('fabric_orders', $parts);
        [$other, $itsOther] = self::place('other', $parts);

        return $orders->whereNotExists(static fn (Builder $q) => FactScope::withoutTrials(Datasets::get('orders'), $q, 'other')->selectRaw('1')->from('fabric_entity_links as mine')
            ->join('fabric_entity_links as same', static fn ($on) => $on->on('same.fabric_entity_id', '=', 'mine.fabric_entity_id')->on('same.company_id', '=', 'mine.company_id')->on('same.id', '<>', 'mine.id')->whereNotNull('same.live_key'))
            ->join('fabric_orders as other', static fn ($on) => $on->on('other.connect_source_id', '=', 'same.connect_source_id')->on('other.key', '=', 'same.live_key')->on('other.company_id', '=', 'same.company_id'))
            ->whereColumn('mine.company_id', 'fabric_orders.company_id')->where('mine.kind', 'order')->whereColumn('mine.connect_source_id', 'fabric_orders.connect_source_id')->whereColumn('mine.live_key', 'fabric_orders.key')
            ->whereNull('other.gone_at')->whereNotIn('other.state', Ordered::NOT_SOLD)
            ->whereRaw("({$other} < {$mine} or ({$other} = {$mine} and other.id < fabric_orders.id))", [...$itsOther, ...$itsMine, ...$itsOther, ...$itsMine]));
    }

    /** أله أمرٌ في أودو رُبط به؟ شرطٌ لا قيم فيه */
    public static function isInBooks(): string
    {
        return "exists (select 1 from fabric_entity_links as mine inner join fabric_entity_links as same on same.fabric_entity_id = mine.fabric_entity_id and same.company_id = mine.company_id
            where mine.company_id = fabric_orders.company_id and mine.kind = 'order' and mine.connect_source_id = fabric_orders.connect_source_id and mine.live_key = fabric_orders.key and same.live_key is not null and same.connect_source_id is null)";
    }

    /**
     * ترتيبُ من قال الصفَّ في يومه، ولا شيءَ لمن لا يتكلم فيه.
     *
     * @param  list<Speaks>  $parts
     * @return array{0: string, 1: list<string|int>}
     */
    private static function place(string $as, array $parts): array
    {
        [$when, $with] = ['', []];
        foreach ($parts as $part) foreach ($part->sources as $place => $source) {
            $when .= " when {$as}.connect_source_id = ?" . ($part->from === null ? '' : " and {$as}.on_day >= ?") . ($part->to === null ? '' : " and {$as}.on_day <= ?") . " then {$place}";
            array_push($with, $source, ...array_values(array_filter([$part->from, $part->to], static fn (?string $day): bool => $day !== null)));
        }

        return $when === '' ? ['null', []] : ["(case{$when} end)", $with];
    }
}
