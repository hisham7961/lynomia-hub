<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use App\Models\User;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Money\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Rivals/{Recorder,ItemMatches}.php
 *
 * الكتابةُ في أصناف المنافسين وأسعارهم. السعرُ يُكتب بيومه ورابطه وعملته ومن كتبه هو من رآه، ولا يُعدَّل بعدها.
 * والربطُ بصنفٍ لنا قولُ إنسان: لا يقترحه النظامُ من تشابه الاسم.
 */
final class RivalDesk
{
    public const AUDIT_ACTION = 'متابعة المنافسين';

    /** عملاتُ السعر كما يُختار منها */
    public const CURRENCIES = ['KWD', 'USD', 'SAR', 'AED', 'QAR', 'BHD', 'OMR', 'EGP', 'JOD', 'EUR', 'GBP'];

    /** @param array<string, mixed> $in الاسمُ والحجمُ والمدةُ والبلدُ والرابط، ومعه سعرٌ أولُ إن كُتب */
    public static function add(User $u, string $companyId, string $competitorId, array $in): CompetitorItem
    {
        self::mayWrite($u, $companyId);
        $rival = RivalBook::rival($u, $companyId, $competitorId);

        return DB::transaction(function () use ($u, $companyId, $rival, $in) {
            $of = array_intersect_key($in, array_flip(['name', 'size', 'period', 'country', 'url'])) + ['period' => 'once'];
            try {
                $i = CompetitorItem::query()->create($of + ['company_id' => $companyId, 'competitor_id' => $rival->id, 'created_by' => $u->id]);
            } catch (UniqueConstraintViolationException) {
                throw self::no('هذا الصنفُ مسجلٌ لهذا المنافس بالحجم والمدة والبلد نفسِها. أضف السعرَ إليه.', 'name');
            }
            self::log($i, 'إضافة صنف');
            if (filled($in['amount'] ?? null)) self::write($u, $i, $in);

            return $i;
        });
    }

    /** @param array<string, mixed> $in */
    public static function edit(User $u, CompetitorItem $i, array $in): void
    {
        self::locked($u, $i, function (CompetitorItem $i) use ($in) {
            $i->fill(array_intersect_key($in, array_flip(['name', 'size', 'period', 'country', 'url'])));
            $was = array_intersect_key($i->getOriginal(), $i->getDirty());
            if ($was === []) return;
            try {
                $i->save();
            } catch (UniqueConstraintViolationException) {
                throw self::no('للمنافس صنفٌ آخرُ بهذا الاسم والحجم والمدة والبلد.', 'name');
            }
            self::log($i, 'تعديل صنف', ['before' => $was, 'after' => array_intersect_key($i->getAttributes(), $was)]);
        });
    }

    /** @param array<string, mixed> $in */
    public static function price(User $u, CompetitorItem $i, array $in): CompetitorPrice
    {
        return self::locked($u, $i, fn (CompetitorItem $i) => self::write($u, $i, $in));
    }

    public static function withdraw(User $u, CompetitorItem $i, int $priceId, string $why): void
    {
        self::locked($u, $i, function (CompetitorItem $i) use ($u, $priceId, $why) {
            self::seesPrices($u);
            $p = CompetitorPrice::query()->where('item_id', $i->id)->findOrFail($priceId);
            self::refuse($p->withdrawn_at !== null, 'سُحب هذا السعرُ من قبل.');
            $p->update(['withdrawn_at' => now(), 'withdrawn_by' => $u->id, 'withdrawn_why' => $why]);
            self::log($i, 'سحب سعر', ['reason' => hub_fit($why, 300), 'after' => ['price' => $p->id, 'seen_on' => $p->seen_on->toDateString()]]);
            MarketWatch::settleMoves($i->id);
        });
    }

    /**
     * يربط صنفَهم بما نبيعه. `$seen` بصمةُ صنفهم كما عُرض على من يربط: ما تغيّر بعدها يُقرأ أولاً.
     *
     * @param  array{our_qty?: ?string, their_qty?: ?string, unit?: ?string, link_note?: ?string}  $in
     */
    public static function link(User $u, CompetitorItem $i, string $key, array $in, string $seen): void
    {
        self::locked($u, $i, function (CompetitorItem $i) use ($u, $key, $in, $seen) {
            self::refuse(! hash_equals(PriceBeside::theirPrint($i), $seen), 'تغيّر الصنفُ بعد أن فتحت الصفحة. اقرأه كما هو الآن ثم اربطه.', 'ours');
            $ours = isset(OurOffer::options($u, $i->company_id)[$key]) ? OurOffer::of($i->company_id, [$key])[$key] ?? null : null;
            if ($ours === null) throw self::no('اختر صنفاً من أصناف هذه الشركة.', 'ours');
            [$our, $their] = [$in['our_qty'] ?? null, $in['their_qty'] ?? null];
            self::refuse(filled($our) !== filled($their), 'اكتب الكميتين معاً، أو اتركهما إن كانت العبوتان متساويتين.', 'our_qty');
            self::refuse(filled($our) && blank($in['unit'] ?? null), 'اكتب وحدةَ الكمية، مثل مل أو قطعة.', 'unit');
            $i->fill(['our_module' => $ours->module, 'our_id' => $ours->id, 'our_qty' => filled($our) ? $our : null, 'their_qty' => filled($our) ? $their : null, 'unit' => filled($our) ? $in['unit'] : null,
                'link_note' => $in['link_note'] ?? null, 'link_print' => PriceBeside::print($ours, $i), 'linked_by' => $u->id, 'linked_at' => now()])->save();
            self::log($i, 'ربط بصنفٍ لنا', ['after' => ['ours' => $key, 'our_qty' => $i->our_qty, 'their_qty' => $i->their_qty, 'unit' => $i->unit]]);
        });
    }

    public static function unlink(User $u, CompetitorItem $i): void
    {
        self::locked($u, $i, function (CompetitorItem $i) {
            self::refuse($i->our_id === null, 'لا ربطَ لهذا الصنف.');
            $was = ['ours' => $i->our_module . ':' . $i->our_id];
            $i->fill(array_fill_keys(['our_module', 'our_id', 'our_qty', 'their_qty', 'unit', 'link_note', 'link_print', 'linked_by', 'linked_at'], null))->save();
            self::log($i, 'فك الربط', ['before' => $was]);
        });
    }

    /** @param 'shown'|'gone'|'dropped' $state معروضٌ عندهم، أو اختفى، أو لم نعد نتابعه */
    public static function state(User $u, CompetitorItem $i, string $state): void
    {
        self::locked($u, $i, function (CompetitorItem $i) use ($state) {
            if ($i->state === $state) return;
            $i->update(['state' => $state, 'state_on' => $state === 'shown' ? null : today()->toDateString()]);
            if ($state !== 'shown') MarketWatch::settleMoves($i->id);
            self::log($i, ['shown' => 'عاد معروضاً', 'gone' => 'لم يعد معروضاً', 'dropped' => 'إيقاف المتابعة'][$state]);
        });
    }

    /** الصنفُ لمن يقرأ منافسَه في شركته، أو ٤٠٤ */
    public static function item(User $u, string $id): CompetitorItem
    {
        $i = CompetitorItem::query()->find($id);
        abort_if($i === null || $i->state === 'dropped' || ! RivalBook::rivals($u, $i->company_id)->contains('id', $i->competitor_id), 404);

        return $i;
    }

    /** @param array<string, mixed> $in */
    private static function write(User $u, CompetitorItem $i, array $in): CompetitorPrice
    {
        self::seesPrices($u);
        $of = ['amount' => (string) Money::of($in['amount'], $in['currency'])->amount->toScale(3), 'currency' => $in['currency'], 'kind' => $in['kind'] ?? 'list', 'tax' => $in['tax'] ?? 'unknown', 'seen_on' => $in['seen_on'], 'url' => $in['price_url'] ?? $in['url'] ?? null,
            'starts_on' => $in['starts_on'] ?? null, 'ends_on' => $in['ends_on'] ?? null, 'note' => $in['note'] ?? null];
        self::refuse(blank($of['url']), 'اكتب رابطَ الصفحة التي رأيت فيها السعر.', 'price_url');
        // ضغطتان على «احفظ»: السعرُ نفسُه في اليوم نفسِه وفي الرابط نفسِه سعرٌ واحد
        $q = CompetitorPrice::query()->where('item_id', $i->id);
        $q->whereNull('withdrawn_at')->whereDate('seen_on', $of['seen_on'])->where('url', $of['url'])->where('currency', $of['currency'])->where('kind', $of['kind'])->where('amount', $of['amount'])->orderByDesc('id');
        $same = $q->first();
        if ($same !== null) return $same;
        $p = CompetitorPrice::query()->create($of + ['item_id' => $i->id, 'company_id' => $i->company_id, 'seen_by' => $u->id]);
        if ($i->state === 'gone' && $p->seen_on->toDateString() >= (string) $i->state_on?->toDateString()) $i->update(['state' => 'shown', 'state_on' => null]);
        // المبلغُ لا يُكتب في التدقيق: يقرؤه من حُجب عنه السعر
        self::log($i, 'تسجيل سعر', ['after' => ['price' => $p->id, 'seen_on' => $p->seen_on->toDateString()]]);
        MarketWatch::moved($i, $p);

        return $p;
    }

    /** يُقفل الصنفَ قبل قراءته، والحقُّ يُسأل من جديد @template T @param callable(CompetitorItem): T $do @return T */
    private static function locked(User $u, CompetitorItem $i, callable $do): mixed
    {
        self::mayWrite($u, $i->company_id);
        self::item($u, $i->id);

        return DB::transaction(fn () => $do(CompetitorItem::query()->whereKey($i->id)->lockForUpdate()->firstOrFail()));
    }

    private static function mayWrite(User $u, string $companyId): void
    {
        abort_unless(SectionAccess::mayRead(SectionAccess::MARKET, $u, $companyId), 404);
        abort_unless(SectionAccess::mayWrite(SectionAccess::MARKET, $u, $companyId), 403, 'الكتابةُ هنا لمن يعدّل المنافسين في هذه الشركة');
    }

    /** لا يكتب سعراً من حُجب عنه حقلُ السعر أو كان له للقراءة */
    private static function seesPrices(User $u): void
    {
        abort_unless(self::writesPrices($u), 403, 'أسعارُ المنافسين محجوبةٌ عن دورك أو للقراءة فقط');
    }

    public static function writesPrices(User $u): bool
    {
        foreach (RivalBook::PRICE_FIELDS as $f) if (hub_field_mode($u, 'competitors', $f) !== '') return false;

        return true;
    }

    private static function refuse(bool $when, string $why, string $field = 'item'): void
    {
        if ($when) throw self::no($why, $field);
    }

    private static function no(string $why, string $field): ValidationException
    {
        return ValidationException::withMessages([$field => $why]);
    }

    /** @param array<string, mixed> $extra */
    private static function log(CompetitorItem $i, string $what, array $extra = []): void
    {
        hub_audit(self::AUDIT_ACTION, 'competitors', $i->competitor_id, hub_fit("{$what}: {$i->name}", 300), ['company_id' => $i->company_id] + $extra);
    }
}
