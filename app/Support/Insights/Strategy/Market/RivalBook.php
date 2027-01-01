<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use App\Support\Platform\Modules\ModuleTenancy;
use Illuminate\Support\Collection;

/**
 * المنافسون وأصنافُهم وأسعارُهم كما يراها هذا القارئ: الحقُّ يُسأل عند كلِّ عرض. من حُجب عنه سعرُ المنافسين لا يرى
 * سعراً مسجلاً، ومن حُجب عنه سعرُنا لا يرى الفرقَ ولا نسبتَه: منهما يُستخرج سعرُنا.
 */
final class RivalBook
{
    /** حقولُ السعر في سجل المنافسين: من حُجب عنه أحدُها لا يقرأ ما نسجّله من أسعارهم */
    public const PRICE_FIELDS = ['pricing', 'priceFrom', 'priceTo', 'currency'];

    /** أقصى ما يُقرأ من أصناف شركة. الأعدادُ كلُّها مما قُرئ، فالسقفُ فوق ما يُكتب بيد، وما بقي يُقال عددُه */
    public const MOST = 2000;

    public static function seesPrices(User $u): bool
    {
        foreach (self::PRICE_FIELDS as $f) if (hub_field_mode($u, 'competitors', $f) === 'hide') return false;

        return true;
    }

    /** منافسو الشركة وما لا شركةَ له، كما يراهم القارئ. وما حُجب عنه من حال المنافس وبلده يصل فارغاً */
    public static function rivals(User $u, string $companyId): Collection
    {
        $q = SectionAccess::mayRead(SectionAccess::MARKET, $u, $companyId) ? hub_read('competitors', $u) : null;
        if ($q === null) return collect();
        $rows = ModuleTenancy::within($q, 'competitors', [$companyId])->orderBy('name')->orderBy('id')->get(['id', 'name', 'status', 'market', 'pricing', 'price_from', 'price_to', 'currency', 'billing']);
        foreach (['status', 'market'] as $f) if (hub_field_mode($u, 'competitors', $f) === 'hide') foreach ($rows as $r) $r->{$f} = null;

        return $rows;
    }

    /** المنافسُ لمن يقرؤه في هذه الشركة، أو ٤٠٤ بلا فرقٍ بين غيابه ومنعه */
    public static function rival(User $u, string $companyId, string $id): \stdClass
    {
        $r = self::rivals($u, $companyId)->firstWhere('id', $id);
        if ($r === null) abort(404);

        return $r;
    }

    /** في أيِّ شركات القارئ يُتابَع هذا المنافس، وكم صنفاً له فيها @return array<string, array{name: string, items: int}> */
    public static function followed(User $u, string $id): array
    {
        $out = [];
        foreach (SectionAccess::companies(SectionAccess::MARKET, $u) as $c => $name) {
            if (ModuleTenancy::within(hub_read('competitors', $u) ?? abort(403), 'competitors', [$c])->where('id', $id)->exists()) $out[$c] = ['name' => $name, 'items' => 0];
        }
        $q = CompetitorItem::query()->where('competitor_id', $id)->where('state', '!=', 'dropped');
        foreach ($q->whereIn('company_id', array_keys($out))->selectRaw('company_id, count(*) as n')->groupBy('company_id')->pluck('n', 'company_id') as $c => $n) $out[$c]['items'] = (int) $n;

        return $out;
    }

    public static function name(User $u, ?object $rival): string
    {
        return $rival === null ? 'منافسٌ حُذف' : (hub_field_mode($u, 'competitors', 'name') === 'hide' ? 'منافسٌ اسمُه محجوب' : (string) $rival->name);
    }

    /** ما في السجل من سعرٍ بلا يوم: يُعرض كما كُتب ولا يدخل مقارنة */
    public static function undated(User $u, object $rival): ?string
    {
        if (! self::seesPrices($u)) return null;
        $n = fn ($v) => Money::group(PriceBeside::plain((string) $v));
        $range = $rival->price_from !== null && $rival->price_to !== null ? 'من ' . $n($rival->price_from) . ' إلى ' . $n($rival->price_to)
            : ($rival->price_from !== null ? 'من ' . $n($rival->price_from) : ($rival->price_to !== null ? 'حتى ' . $n($rival->price_to) : null));
        $said = trim(implode(' ', array_filter([$range, $range === null ? null : $rival->currency, $range === null ? null : $rival->billing])));

        return implode('. ', array_filter([$said, trim((string) $rival->pricing)])) ?: null;
    }

    /**
     * أصنافُ منافسي الشركة بأسعارها وما يقابلها عندنا. و`$only` صنفٌ بعينه
     *
     * @return array{rows: list<array<string, mixed>>, more: int}
     */
    public static function items(User $u, string $companyId, ?string $competitorId = null, ?string $only = null): array
    {
        $rivals = self::rivals($u, $companyId)->keyBy('id');
        if ($competitorId !== null) $rivals = $rivals->only([$competitorId]);
        $q = CompetitorItem::query()->where('company_id', $companyId)->where('state', '!=', 'dropped');
        $q->whereIn('competitor_id', $rivals->keys()->all());
        if ($only !== null) $q->where('id', $only);
        $total = (clone $q)->count();
        // المربوطُ بما نبيعه أولاً: إن طالت القائمةُ فهو ما لا يُطوى
        $q->orderByRaw('case when our_id is null then 1 else 0 end')->orderBy('name')->orderBy('id')->limit(self::MOST);
        $items = $q->with('prices')->get();

        $ours = OurOffer::of($companyId, array_values(array_unique($items->filter(fn (CompetitorItem $i) => $i->our_id !== null)->map(fn (CompetitorItem $i) => $i->our_module . ':' . $i->our_id)->all())));
        $open = [];
        foreach (array_keys(OurOffer::MODULES) as $m) {
            $ids = array_map(fn (OurOffer $o) => $o->id, array_filter($ours, fn (OurOffer $o) => $o->module === $m));
            $open[$m] = ['ids' => $ids === [] ? [] : (hub_read($m, $u)?->whereIn('id', $ids)->pluck('id')->flip()->all() ?? []), 'name' => hub_field_mode($u, $m, 'name') !== 'hide'];
        }
        $people = User::withTrashed()->whereIn('id', $items->flatMap(fn (CompetitorItem $i) => [$i->linked_by, ...$i->prices->map(fn (CompetitorPrice $p) => $p->seen_by)->all()])->filter()->unique()->all())->pluck('name', 'id')->all();
        $see = ['prices' => self::seesPrices($u), 'open' => $open, 'people' => $people];
        $fx = new CurrencyConverter(new HubExchangeRates());
        $rows = [];
        foreach ($items as $i) $rows[] = self::row($u, $i, self::name($u, $rivals[$i->competitor_id] ?? null), $i->our_id === null ? null : ($ours[$i->our_module . ':' . $i->our_id] ?? false), $see, $fx);

        return ['rows' => $rows, 'more' => $total - count($rows)];
    }

    /** @param OurOffer|false|null $ours false = حُذف سجلُّنا أو خرج من الشركة @param array<string, mixed> $see @return array<string, mixed> */
    private static function row(User $u, CompetitorItem $i, string $rival, OurOffer|false|null $ours, array $see, CurrencyConverter $fx): array
    {
        $day = today()->toDateString();
        $now = PriceBeside::current($i->prices, $day);
        $row = ['id' => $i->id, 'name' => $i->name, 'size' => $i->size, 'period' => $i->period, 'period_label' => PriceBeside::PERIODS[$i->period], 'country' => $i->country, 'url' => $i->url, 'state' => $i->state, 'state_on' => $i->state_on?->toDateString(),
            'rival_id' => $i->competitor_id, 'rival' => $rival, 'print' => PriceBeside::theirPrint($i), 'hidden' => ! $see['prices'], 'price' => null, 'history' => [], 'moved' => null, 'ours' => null, 'beside' => null, 'ahead' => null];
        if ($see['prices']) {
            $row['price'] = $now === null ? null : self::price($now, $see['people'], $day);
            $row['history'] = $i->prices->map(fn (CompetitorPrice $p) => self::price($p, $see['people'], $day))->values()->all();
            $row['moved'] = $now === null ? null : self::moved($i->prices, $now);
            $row['ahead'] = $i->state === 'shown' ? PriceAhead::of($i->prices, $day) : null;   // ما لم يعد معروضاً لا سعرَ قادماً له
        }
        if ($ours === null) return $row;
        if ($ours === false) return ['ours' => ['gone' => true], 'beside' => ['ok' => false, 'why' => ['صنفُنا المربوط لم يعد في سجل الشركة']] + self::NONE] + $row;
        if (! isset($see['open'][$ours->module]['ids'][$ours->id])) return ['ours' => ['hidden' => true], 'beside' => ['ok' => false, 'why' => ['مربوطٌ بصنفٍ لنا لا يظهر لحسابك']] + self::NONE] + $row;

        [$mine, $terms] = [$ours->priceReadableBy($u), $ours->termsReadableBy($u)];
        $row['ours'] = ['module' => $ours->module, 'id' => $ours->id, 'key' => "{$ours->module}:{$ours->id}", 'name' => $see['open'][$ours->module]['name'] ? $ours->name : 'صنفٌ اسمُه محجوب', 'link' => route('m.show', [$ours->module, $ours->id]), 'price' => $mine ? $ours->price : null, 'why' => $mine ? $ours->why : 'سعرُنا محجوبٌ عن دورك',
            'period_label' => $ours->period === null || ! $terms ? null : PriceBeside::PERIODS[$ours->period], 'our_qty' => $i->our_qty === null ? null : PriceBeside::plain($i->our_qty), 'their_qty' => $i->their_qty === null ? null : PriceBeside::plain($i->their_qty), 'unit' => $i->unit,
            'note' => $i->link_note, 'by' => $see['people'][$i->linked_by] ?? null, 'on' => $i->linked_at?->toDateString()];
        $row['beside'] = $mine && $terms && $see['prices'] ? PriceBeside::of($ours, $i, $now, $day, $fx) : ['ok' => false, 'why' => [match (true) { ! $see['prices'] => 'أسعارُ المنافسين محجوبةٌ عن دورك', ! $mine => 'سعرُنا محجوبٌ عن دورك', default => 'مدّةُ سعرنا أو وحدتُه محجوبةٌ عن دورك' }]] + self::NONE;

        return $row;
    }

    private const NONE = ['ok' => false, 'why' => [], 'notes' => [], 'ours' => null, 'theirs' => null, 'percent' => null];

    /** @param array<string, string> $people @return array<string, mixed> */
    private static function price(CompetitorPrice $p, array $people, string $day): array
    {
        return ['id' => $p->id, 'money' => Money::of($p->amount, $p->currency), 'kind' => $p->kind, 'kind_label' => PriceBeside::KINDS[$p->kind] ?? $p->kind, 'tax' => $p->tax, 'tax_label' => PriceBeside::TAXES[$p->tax] ?? '', 'seen_on' => $p->seen_on->toDateString(), 'age' => PriceBeside::age($p, $day),
            'starts_on' => $p->starts_on?->toDateString(), 'ends_on' => $p->ends_on?->toDateString(), 'url' => $p->url, 'note' => $p->note, 'by' => $people[$p->seen_by] ?? 'حسابٌ حُذف', 'not_now' => PriceBeside::whyNot($p, $day), 'withdrawn' => $p->withdrawn_at === null ? null : (string) $p->withdrawn_why];
    }

    /**
     * كيف تحرّك السعرُ منذ آخر قيمةٍ غيرِه: ما كان يُطلب يومَها بما يُطلب الآن، بالعملة نفسها. و«يبدأ من» لا يُقارن بسعر صنف
     *
     * @param  iterable<CompetitorPrice>  $prices  الأحدثُ أولاً
     * @return array{was: Money, was_on: string, on: string, percent: ?string}|null
     */
    public static function moved(iterable $prices, CompetitorPrice $now): ?array
    {
        $on = $now->seen_on->toDateString();
        $days = [];
        foreach ($prices as $p) {
            if ($p->withdrawn_at === null && $p->currency === $now->currency && ($p->kind === 'from') === ($now->kind === 'from') && $p->seen_on->toDateString() < $on) $days[$p->seen_on->toDateString()][] = $p;
        }
        $to = Money::of($now->amount, $now->currency);
        foreach ($days as $day => $seen) {
            $p = PriceBeside::current($seen, $day);
            if ($p === null) continue;
            $was = Money::of($p->amount, $p->currency);
            if (! $was->amount->isEqualTo($to->amount)) return ['was' => $was, 'was_on' => $day, 'on' => $on, 'percent' => PriceBeside::percent($was, $to)];
            $on = $day;
        }

        return null;
    }

    /**
     * صفحةُ السوق: ما نبيعه وبجانبه أسعارُهم، ثم ما لم يُربط
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{offers: list<array<string, mixed>>, loose: list<array<string, mixed>>}
     */
    public static function side(array $rows): array
    {
        $offers = $loose = [];
        foreach ($rows as $r) {
            if (! isset($r['ours']['key'])) {
                $loose[] = $r;
                continue;
            }
            $offers[$r['ours']['key']] ??= ['ours' => $r['ours'], 'items' => []];
            $offers[$r['ours']['key']]['items'][] = $r;
        }
        foreach ($offers as $k => $o) {
            $ok = array_values(array_filter($o['items'], fn ($r) => $r['beside']['ok']));
            usort($ok, fn ($a, $b) => $a['beside']['theirs']->amount->compareTo($b['beside']['theirs']->amount));
            // الأرخصُ أولاً، وما لا يُقارن بعدها
            $offers[$k]['items'] = [...$ok, ...array_values(array_filter($o['items'], fn ($r) => ! $r['beside']['ok']))];
            $offers[$k]['among'] = PriceBeside::among(array_map(fn ($r) => $r['beside']['theirs'], $ok));
            $offers[$k]['compared'] = count($ok);
            // أعلى رقمٍ في المجموعة عرضُ الشريط كلِّه
            $offers[$k]['top'] = array_reduce($ok, fn (?Money $m, $r) => $m === null || $r['beside']['theirs']->amount->isGreaterThan($m->amount) ? $r['beside']['theirs'] : $m, $o['ours']['price']);
        }
        uasort($offers, fn ($a, $b) => [$b['compared'], $a['ours']['name']] <=> [$a['compared'], $b['ours']['name']]);

        return ['offers' => array_values($offers), 'loose' => $loose];
    }

    /** ما يُقال عن الفرق */
    public static function say(string $percent): string
    {
        return match (true) {
            str_starts_with($percent, '-') => 'أرخص منا بـ' . substr($percent, 1) . '٪',
            trim($percent, '0.') === '' => 'مثلُ سعرنا',
            default => 'أغلى منا بـ' . $percent . '٪',
        };
    }

    /** المالُ للعين بعملته */
    public static function money(Money $m): string
    {
        return $m->forHumans() . ' ' . CurrencyCode::label($m->currency);
    }

    /** ما ينقص الشركةَ لتُقارن، بالعدد @param list<array<string, mixed>> $rows @return array<string, int> */
    public static function gaps(array $rows): array
    {
        $shown = array_filter($rows, fn ($r) => $r['state'] === 'shown');

        return ['loose' => count(array_filter($shown, fn ($r) => $r['ours'] === null)), 'old' => count(array_filter($shown, fn ($r) => ($r['price']['age'] ?? 0) > PriceBeside::maxAge())),
            'none' => count(array_filter($shown, fn ($r) => ! $r['hidden'] && $r['price'] === null)), 'again' => count(array_filter($shown, fn ($r) => str_starts_with((string) ($r['beside']['why'][0] ?? ''), 'تغيّر أحدُ')))];
    }

    /** جملةُ الصفحة الأولى @param list<array<string, mixed>> $offers */
    public static function sentence(array $offers): string
    {
        $all = $cheaper = 0;
        foreach ($offers as $o) foreach ($o['items'] as $r) {
            if (! $r['beside']['ok'] || $r['beside']['percent'] === null) continue;
            $all++;
            if (str_starts_with($r['beside']['percent'], '-')) $cheaper++;
        }

        return match (true) {
            $all === 0 => 'لا سعرَ يُقارن اليوم.',
            $all === 1 => 'السعرُ المقارَن اليوم ' . ($cheaper ? 'أرخصُ من سعرنا.' : 'ليس أرخصَ من سعرنا.'),
            $cheaper === 0 => "لا أحدَ من {$all} أرخصُ من سعرنا.",
            default => "{$cheaper} من {$all} أرخصُ من سعرنا.",
        };
    }
}
