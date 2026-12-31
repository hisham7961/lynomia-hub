<?php

namespace App\Support\Fabric\Figures;

use App\Models\Fabric\FabricEntityLink;
use App\Support\Fabric\Authority\Speaks;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use Illuminate\Database\Query\Builder;

/**
 * من الطلبات ما قاله المعتمدون في أيّامهم، **وكلُّ بيعٍ مرّة**: طلبان رُبط بينهما أنهما واحدٌ يُحسب منهما ما قاله الأسبقُ في
 * الاعتماد، ولو كانا في متجرٍ واحد. وما هو سؤالٌ بعدُ يبقى اثنين، ويُقال كم هو (`asked`).
 *
 * وبيعٌ وقعت نسختاه على جانبَي يومٍ تبدّل فيه المتكلم، فلا تُقال أيٌّ منهما في يومها، لا يسقط: تُحسب نسخةٌ يتكلم صاحبُها في يوم
 * الأخرى، وهي هي أيَّ أيّامٍ سُئل عنها.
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
        [$mine, $itsMine] = self::place('fabric_orders', $parts);
        [$other, $itsOther] = self::place('other', $parts);
        $first = static fn (Builder $w) => $w->whereRaw("{$mine} is not null", $itsMine)->whereNotExists(static fn (Builder $q) => self::same($q, 'fabric_orders', 'other')
            ->whereRaw("({$other} < {$mine} or ({$other} = {$mine} and other.id < fabric_orders.id))", [...$itsOther, ...$itsMine, ...$itsOther, ...$itsMine]));
        // متكلمٌ واحدٌ لا يتبدّل: ما لم يقله في يومه لا يُسأل عنه
        if (count(array_filter($parts, static fn (Speaks $one): bool => $one->isAnybody())) < 2) return $orders->where($first);

        [$there, $itsThere] = self::place('fabric_orders', $parts, 'other');
        [$third, $itsThird] = self::place('other', $parts, 'third');

        return $orders->where(static fn (Builder $w) => $w->where($first)->orWhere(static fn (Builder $w) => $w->whereRaw("{$mine} is null", $itsMine)
            ->whereNotExists(static fn (Builder $q) => self::same($q, 'fabric_orders', 'other')->whereRaw("{$other} is not null", $itsOther))
            ->whereExists(static fn (Builder $q) => self::same($q, 'fabric_orders', 'other')->whereRaw("{$there} is not null", $itsThere))
            ->whereNotExists(static fn (Builder $q) => self::same($q, 'fabric_orders', 'other')->whereColumn('other.id', '<', 'fabric_orders.id')
                ->whereExists(static fn (Builder $q) => self::same($q, 'other', 'third')->whereRaw("{$third} is not null", $itsThird)))));
    }

    /**
     * ما يُنتظر فيه جواب: هل هو وطلبٌ آخرُ ممّن يتكلمون بيعٌ واحد؟ كلاهما معدودٌ حتى يُجاب. وسؤالٌ عن أمرِ أودو وحدَه لا
     * يعدّ شيئاً مرّتين.
     *
     * @param  list<Speaks>  $parts
     */
    public static function asked(Builder $orders, array $parts): Builder
    {
        $sources = array_values(array_unique(array_merge([], ...array_map(static fn (Speaks $one): array => $one->sources, $parts))));
        $links = static fn (Builder $q, string $as): Builder => $q->selectRaw('1')->from("fabric_entity_links as {$as}")->whereColumn("{$as}.company_id", 'fabric_orders.company_id')->where("{$as}.kind", 'order');
        $open = static fn (Builder $q): Builder => $links($q, 'q')->where('q.state', FabricEntityLink::PROPOSED)->whereNull('q.valid_to');
        // طلبٌ في متجرٍ يتكلم، قائمٌ على هذا الشيء
        $sold = static fn (string $thing): \Closure => static fn (Builder $q) => $links($q, 'its')->whereColumn('its.fabric_entity_id', $thing)->whereNotNull('its.live_key')->whereIn('its.connect_source_id', $sources);
        $held = static fn (Builder $q): Builder => $links($q, 'held')->whereColumn('held.origin', 'q.origin')->whereColumn('held.live_key', 'q.key');
        $mine = static fn (string $as): \Closure => static fn (Builder $w) => $w->whereColumn("{$as}.connect_source_id", 'fabric_orders.connect_source_id')->whereColumn("{$as}.live_key", 'fabric_orders.key');

        return $orders->where(static fn (Builder $w) => $w
            // المسؤولُ عنه هو، أو ما قام معه على شيءٍ واحد، وفي الجهة الأخرى طلبٌ يُعدّ
            ->whereExists(static fn (Builder $q) => $open($q)->whereExists($sold('q.fabric_entity_id'))->where(static fn (Builder $w) => $w
                ->where(static fn (Builder $w) => $w->whereColumn('q.connect_source_id', 'fabric_orders.connect_source_id')->whereColumn('q.key', 'fabric_orders.key'))
                ->orWhereExists(static fn (Builder $q) => $held($q)->whereExists(static fn (Builder $q) => $links($q, 'me')->whereColumn('me.fabric_entity_id', 'held.fabric_entity_id')->where($mine('me'))))))
            // أو سُئل عن غيره: أهو الشيءُ الذي يقوم عليه؟
            ->orWhereExists(static fn (Builder $q) => $open($q)->whereExists(static fn (Builder $q) => $links($q, 'me')->whereColumn('me.fabric_entity_id', 'q.fabric_entity_id')->where($mine('me')))
                ->where(static fn (Builder $w) => $w->whereIn('q.connect_source_id', $sources)->orWhereExists(static fn (Builder $q) => $held($q)->whereExists($sold('held.fabric_entity_id'))))));
    }

    /** طلبٌ آخرُ رُبط بـ`$of` أنهما بيعٌ واحد، قائمٌ وليس ملغىً ولا تجربة */
    private static function same(Builder $q, string $of, string $as): Builder
    {
        [$mine, $same] = ["{$as}_mine", "{$as}_same"];

        return FactScope::withoutTrials(Datasets::get('orders'), $q, $as)->selectRaw('1')->from("fabric_entity_links as {$mine}")
            ->join("fabric_entity_links as {$same}", static fn ($on) => $on->on("{$same}.fabric_entity_id", '=', "{$mine}.fabric_entity_id")->on("{$same}.company_id", '=', "{$mine}.company_id")->on("{$same}.id", '<>', "{$mine}.id")->whereNotNull("{$same}.live_key"))
            ->join("fabric_orders as {$as}", static fn ($on) => $on->on("{$as}.connect_source_id", '=', "{$same}.connect_source_id")->on("{$as}.key", '=', "{$same}.live_key")->on("{$as}.company_id", '=', "{$same}.company_id"))
            ->whereColumn("{$mine}.company_id", "{$of}.company_id")->where("{$mine}.kind", 'order')->whereColumn("{$mine}.connect_source_id", "{$of}.connect_source_id")->whereColumn("{$mine}.live_key", "{$of}.key")
            ->whereNull("{$as}.gone_at")->whereNotIn("{$as}.state", Ordered::NOT_SOLD);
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
     * @param  ?string  $day  من يومُه يُسأل عنه، إن لم يكن يومَ الصفّ نفسِه
     *
     * @param  list<Speaks>  $parts
     * @return array{0: string, 1: list<string|int>}
     */
    private static function place(string $as, array $parts, ?string $day = null): array
    {
        $day ??= $as;
        [$when, $with] = ['', []];
        foreach ($parts as $part) foreach ($part->sources as $place => $source) {
            $when .= " when {$as}.connect_source_id = ?" . ($part->from === null ? '' : " and {$day}.on_day >= ?") . ($part->to === null ? '' : " and {$day}.on_day <= ?") . " then {$place}";
            array_push($with, $source, ...array_values(array_filter([$part->from, $part->to], static fn (?string $day): bool => $day !== null)));
        }

        return $when === '' ? ['null', []] : ["(case{$when} end)", $with];
    }
}
