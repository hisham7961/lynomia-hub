<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\RivalAnswer;
use App\Models\User;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Metrics\Planning\History;
use App\Support\Money\Money;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * **الردُّ على سعر منافس**: قائمةٌ ثابتةٌ فيها ما يُتّقى من كلِّ ردٍّ وكيف يُعرف أنه نجح، و«لا تفعل شيئاً» منها دائماً. يختار
 * إنسانٌ ويعود إليه في يومٍ يكتبه. لا يقترح النظامُ سعراً ولا يغيّره، ولا يقول إن الردَّ سببُ ما رُئي بعده.
 *
 * ما يُقرأ هنا وما يُكتب بحقِّ أسعار المنافسين: الردُّ يقول عنها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Rivals/{Responses,ResponseDesk}.php
 */
final class RivalAnswers
{
    use Refuses;

    public const AUDIT = 'ردٌّ على منافس';

    /** الردُّ ⇒ [اسمُه، ما هو، ما يُتّقى منه، كيف نعرف أنه نجح] */
    public const ALL = [
        'nothing' => ['لا تفعل شيئاً', 'اترك كلَّ شيءٍ كما هو.', 'إن انتقل العملاءُ فعلاً لُوحظ ذلك متأخراً.', 'تبقى المبيعاتُ والهامشُ على حالهما.'],
        'watch' => ['راقب عن قرب', 'سجّل سعرَه وراجع مبيعاتك كلَّ أسبوع.', 'يأخذ وقتاً ولا يغيّر شيئاً بنفسه.', 'تعرف في أسابيع هل تغيّر شيء.'],
        'differ' => ['أبرز ما يميّزك', 'قل ما في عرضك وليس في عرضهم، وهو صحيحٌ ويُثبت.', 'عملٌ على النصوص والصور، وأثرُه بطيء.', 'يشتري عددٌ أكبرُ ممن يرون العرضَ بالسعر نفسِه.'],
        'improve' => ['حسّن العرض', 'حسّن العبوةَ أو الخدمةَ أو صفحةَ العرض.', 'يكلّف قبل أن يعود بشيء.', 'تزيد المبيعاتُ أو الطلباتُ المتكررة بلا خفض السعر.'],
        'stock' => ['راجع المخزون والطلبات', 'انظر أيناسب الطلبُ القادمُ ما قد يُباع.', 'تقليلُ الطلب قد يُنفد المخزونَ إن لم يتغيّر شيء.', 'يكفي المخزونُ مدّتَه بلا فائض.'],
        'try' => ['جرّب شيئاً صغيراً', 'غيّر شيئاً واحداً لمجموعةٍ محدودةٍ ومدّةٍ محدودة، وقارنها بالباقي.', 'يلزمه عددٌ كافٍ من الطلبات وأسابيع.', 'تسبق المجموعةُ غيرَها بما يجاوز الصدفة.'],
        'place' => ['أعد النظر في موقعك', 'لمن هذا العرض؟ وأيُّ مستوىً من السعر يُقصد؟', 'تغييرُ الموقع بطيءٌ ويصعب الرجوعُ عنه.', 'يُكتب لمن العرض، ويثبت الهامش.'],
    ];

    /** ما يصحّ حين لا شيءَ يُردّ عليه بعد: لا توقعَ ولا تحرّكَ رُئي */
    private const WAITING = ['nothing', 'watch'];

    public const STATES = ['chosen' => 'اختير', 'done' => 'نُفّذ', 'looked' => 'رُوجع', 'dropped' => 'تُرك'];

    /** تحرّكٌ مضى عليه أكثرُ من هذا صار حالاً قائمة */
    private const MOVED_DAYS = 90;

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('rival_answers');
    }

    /** ما يصحّ اختيارُه الآن لهذا الصنف @param array<string, mixed> $row من `RivalBook::items` @return list<string> */
    public static function open(array $row): array
    {
        if ($row['hidden'] || $row['state'] !== 'shown' || $row['price'] === null) return [];
        $moved = $row['moved'] !== null && $row['moved']['on'] >= today()->subDays(self::MOVED_DAYS)->toDateString();

        return $moved || ($row['ahead']['state'] ?? null) === 'ok' ? array_keys(self::ALL) : self::WAITING;
    }

    /** بصمةُ ما يراه من يختار: السعرُ الآن وتحرّكُه وما يُتوقَّع @param array<string, mixed> $row */
    public static function print(array $row): string
    {
        return sha1(implode('|', [$row['price'] === null ? '' : $row['price']['id'] . $row['price']['money']->toString(), $row['moved']['on'] ?? '', $row['ahead']['print'] ?? '']));
    }

    /**
     * ما كُتب من ردودٍ على هذه الأصناف، الأحدثُ أولاً. فارغٌ لمن حُجبت عنه أسعارُهم
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, list<array<string, mixed>>>
     */
    public static function of(User $u, array $rows): array
    {
        $by = array_column($rows, null, 'id');
        if ($by === [] || ! self::areReady() || ! RivalBook::seesPrices($u)) return [];
        $q = RivalAnswer::query();
        $q->whereIn('item_id', array_keys($by))->orderByDesc('created_at')->orderByDesc('id');
        $all = $q->get();
        $people = User::withTrashed()->whereIn('id', $all->flatMap(fn (RivalAnswer $a) => [$a->chosen_by, $a->closed_by])->filter()->unique()->all())->pluck('name', 'id')->all();
        $out = [];
        foreach ($all as $a) $out[$a->item_id][] = self::row($a, $by[$a->item_id], $people);

        return $out;
    }

    /** @param array{answer: string, why: string, look_on: string, read: string} $in */
    public static function choose(User $u, CompetitorItem $i, array $in): RivalAnswer
    {
        self::demand($u, $i);

        return DB::transaction(function () use ($u, $i, $in) {
            $i = self::held($i->id);
            self::refuse(RivalAnswer::query()->where('item_id', $i->id)->whereIn('state', RivalAnswer::OPEN)->exists(), 'لهذا الصنف ردٌّ قائم. أغلقه ثم اختر غيرَه.', 'answer');
            $row = RivalBook::items($u, $i->company_id, $i->competitor_id, $i->id)['rows'][0] ?? abort(404);
            self::refuse(! hash_equals(self::print($row), $in['read']), 'تغيّر السعرُ أو ما يُتوقَّع منه بعد أن فتحت الصفحة. اقرأه ثم اختر.', 'answer');
            self::refuse(! in_array($in['answer'], self::open($row), true), 'لا توقعَ لهذا السعر ولا تحرّكَ قريباً يُردّ عليه بهذا.', 'answer');
            $a = RivalAnswer::query()->create(['company_id' => $i->company_id, 'item_id' => $i->id, 'answer' => $in['answer'], 'why' => $in['why'], 'look_on' => $in['look_on'], 'chosen_by' => $u->id,
                'stood' => ['price' => $row['price']['money']->toString(), 'currency' => $row['price']['money']->currency, 'kind' => $row['price']['kind'], 'seen_on' => $row['price']['seen_on'], 'said' => $row['ahead']['said'] ?? null, 'basis' => $row['ahead']['basis'] ?? null,
                    'months' => array_map(fn (array $m) => ['month' => $m['month'], 'value' => $m['value']->toString(), 'low' => $m['low']->toString(), 'high' => $m['high']->toString(), 'currency' => $m['value']->currency, 'tax' => $m['tax']], $row['ahead']['months'] ?? [])]]);
            self::log($a, $i, 'اختيار: ' . self::ALL[$a->answer][0]);

            return $a;
        });
    }

    /** نُفّذ، أو رُوجع بعد تنفيذه، أو تُرك @param 'done'|'looked'|'dropped' $to */
    public static function turn(User $u, CompetitorItem $i, string $answerId, string $to, ?string $outcome): void
    {
        self::demand($u, $i);
        DB::transaction(function () use ($u, $i, $answerId, $to, $outcome) {
            $i = self::held($i->id);
            $a = RivalAnswer::query()->where('item_id', $i->id)->findOrFail($answerId);
            if ($a->state === $to) return;
            self::refuse(! in_array($a->state, RivalAnswer::OPEN, true), 'أُغلق هذا الردُّ من قبل.', 'outcome');
            self::refuse($to !== 'done' && blank($outcome), $to === 'looked' ? 'اكتب ما رأيتَه بعده.' : 'اكتب لماذا تُرك.', 'outcome');
            self::refuse($to === 'looked' && $a->state !== 'done' && ! in_array($a->answer, self::WAITING, true), 'سجّل تنفيذَه أولاً، ثم راجعه.', 'outcome');
            $a->update($to === 'done' ? ['state' => 'done', 'done_on' => today()->toDateString(), 'done_by' => $u->id] : ['state' => $to, 'outcome' => $outcome, 'closed_by' => $u->id, 'closed_at' => now()]);
            self::log($a, $i, self::STATES[$to]);
            if ($to !== 'done') AlertEngine::settle(self::key($a->id));
        });
    }

    /** ردٌّ حان أن يُعاد إليه: تنبيهٌ لمن اختاره، بلا سعر @return 'off'|'fine'|'raised'|'updated'|'reopened'|'unavailable' */
    public static function check(string $id): string
    {
        $a = RivalAnswer::query()->find($id);
        $i = $a === null ? null : CompetitorItem::query()->find($a->item_id);
        if ($a === null || $i === null || ! in_array($a->state, RivalAnswer::OPEN, true) || $i->state === 'dropped' || $a->look_on->isFuture() || ! CompanyFeatures::on(SectionAccess::MARKET, $a->company_id)) {
            AlertEngine::settle(self::key($id));

            return 'fine';
        }

        return AlertEngine::raise(self::key($id), ['title' => "حان أن تعود إلى ردِّك على «{$i->name}»", 'body' => 'اخترت: ' . self::ALL[$a->answer][0] . ". اكتب ما رأيتَه بعده.", 'module' => 'competitors', 'record_id' => $i->competitor_id, 'company_id' => $a->company_id, 'severity' => 'low', 'domain' => MarketWatch::DOMAIN,
            'subject' => 'answer:' . $a->id, 'link' => route('market.rival', ['id' => $i->competitor_id, 'company' => $a->company_id], false) . '#i-' . $i->id, 'recipients' => [$a->chosen_by], 'fields' => [...RivalBook::PRICE_FIELDS, 'name'], 'reopen_after_min' => 7 * 1440])['outcome'];
    }

    /** ما حان موعدُه، وما بقي له تنبيهٌ مفتوح @return list<string> */
    public static function due(): array
    {
        if (! self::areReady()) return [];
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', MarketWatch::DOMAIN)->where('dedup_key', 'like', self::key('%'))->where('status', '!=', 'resolved')->orderBy('id')->pluck('subject')->map(fn ($s) => substr((string) $s, 7));

        return array_values(array_unique([...RivalAnswer::query()->whereIn('state', RivalAnswer::OPEN)->whereDate('look_on', '<=', today()->toDateString())->orderBy('id')->pluck('id')->map('strval')->all(), ...$open->all()]));
    }

    private static function key(string $id): string
    {
        return MarketWatch::DOMAIN . ':answer:' . $id;
    }

    /** @param array<string, mixed> $item @param array<string, string> $people @return array<string, mixed> */
    private static function row(RivalAnswer $a, array $item, array $people): array
    {
        $s = $a->stood;
        $was = Money::of($s['price'], $s['currency']);

        return ['id' => $a->id, 'answer' => $a->answer, 'name' => self::ALL[$a->answer][0], 'why' => $a->why, 'beware' => self::ALL[$a->answer][2], 'success' => self::ALL[$a->answer][3], 'state' => $a->state, 'state_label' => self::STATES[$a->state], 'by' => $people[$a->chosen_by] ?? 'حسابٌ حُذف', 'on' => $a->created_at?->toDateString(),
            'look_on' => $a->look_on->toDateString(), 'due' => in_array($a->state, RivalAnswer::OPEN, true) && ! $a->look_on->isFuture(), 'done_on' => $a->done_on?->toDateString(), 'outcome' => $a->outcome, 'closed_by' => $a->closed_by === null ? null : ($people[$a->closed_by] ?? 'حسابٌ حُذف'), 'closed_on' => $a->closed_at?->toDateString(),
            'looks' => in_array($a->state, RivalAnswer::OPEN, true) && ($a->state === 'done' || in_array($a->answer, self::WAITING, true)),
            'was' => $was, 'was_on' => $s['seen_on'], 'came' => array_values(array_filter(array_map(fn (array $m) => self::came($m, $item['history']), $s['months'])))];
    }

    /**
     * ما كان متوقَّعاً لشهرٍ انتهى، وما رُئي فيه: آخرُ سعرٍ معلنٍ بالعملة نفسها. وشهرٌ لم يسجّل فيه أحدٌ يُقال إنه لا يُعرف
     *
     * @param  array{month: string, value: string, low: string, high: string, currency: string, tax: string}  $m
     * @param  list<array<string, mixed>>  $history  الأحدثُ أولاً
     * @return array{month: string, said: Money, low: Money, high: Money, seen: ?Money, within: ?bool}|null
     */
    private static function came(array $m, array $history): ?array
    {
        if ($m['month'] . '-' . History::daysIn($m['month']) >= today()->toDateString()) return null;
        $seen = null;
        foreach ($history as $h) if ($h['withdrawn'] === null && $h['kind'] === 'list' && $h['money']->currency === $m['currency'] && $h['tax'] === $m['tax'] && str_starts_with($h['seen_on'], $m['month'])) {
            $seen = $h['money'];
            break;
        }
        $of = fn (string $v) => Money::of($v, $m['currency']);
        [$low, $high] = [$of($m['low']), $of($m['high'])];

        return ['month' => $m['month'], 'said' => $of($m['value']), 'low' => $low, 'high' => $high, 'seen' => $seen, 'within' => $seen === null ? null : $seen->amount->isGreaterThanOrEqualTo($low->amount) && $seen->amount->isLessThanOrEqualTo($high->amount)];
    }

    private static function demand(User $u, CompetitorItem $i): void
    {
        SectionAccess::demandWrite(SectionAccess::MARKET, $u, $i->company_id);
        RivalDesk::item($u, $i->id);
        abort_unless(self::areReady(), 404);
        abort_unless(RivalDesk::writesPrices($u), 403, 'الردُّ يُبنى على أسعار المنافسين، وهي محجوبةٌ عن دورك أو للقراءة فقط');
    }

    private static function held(string $id): CompetitorItem
    {
        $q = CompetitorItem::query()->whereKey($id);
        $q->lockForUpdate();

        return $q->firstOrFail();
    }

    private static function log(RivalAnswer $a, CompetitorItem $i, string $what): void
    {
        hub_audit(self::AUDIT, 'competitors', null, hub_fit("{$what}: {$i->name}", 300), ['company_id' => $a->company_id, 'after' => ['item' => $i->id, 'answer' => $a->id]]);
    }
}
