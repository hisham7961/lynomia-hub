<?php

namespace App\Support\Group;

use App\Models\Company;
use App\Models\Group\Arrangement;
use App\Models\User;
use App\Support\Access\OneCompany;
use App\Support\Law\EntityScope;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/CrossBorder/{IntercompanyRegister,IntercompanyRules}.php
 *
 * **اتفاقاتُ الشركات بينها.** لا يقرأ الاتفاقَ إلا من يصل إلى طرفيه: لا يُقال لمن يرى شركةً واحدةً إن لها اتفاقاً مع أخرى لا
 * يراها. وليس هنا نصُّ معاهدةٍ ولا نسبةُ ضريبةٍ ولا حكمٌ في السعر: يُكتب كيف حُدِّد، ويراجعه مختصّ.
 */
final class Arrangements
{
    public const FEATURE = 'law.intercompany';

    public const AUDIT = 'اتفاق بين شركتين';

    public const KINDS = ['services' => 'خدمات', 'goods' => 'بضاعة', 'loan' => 'قرض', 'licence' => 'ترخيصُ علامةٍ أو برنامج', 'rent' => 'إيجار', 'cost_share' => 'تقاسمُ تكلفة', 'other' => 'غيرُ ذلك'];

    public const PRICES = ['cost' => 'بالتكلفة', 'cost_plus' => 'التكلفةُ وزيادة', 'market' => 'كسعر السوق', 'fixed' => 'مبلغٌ متّفقٌ عليه', 'other' => 'أساسٌ آخر'];

    public const PER = ['month' => 'كلَّ شهر', 'year' => 'كلَّ سنة', 'once' => 'مرّةً واحدة'];

    public const DOES = ['end', 'withdraw', 'paper'];

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('intercompany_arrangements') && SchemaCache::hasTable('intercompany_contacts');
    }

    /** الشركاتُ التي يقرأ اتفاقاتِها: يصل ملفَّها القانونيَّ والقدرةُ مفعَّلةٌ لها @return list<string> */
    public static function reach(?User $u): array
    {
        return $u === null || ! self::areReady() || ! OneCompany::combines($u) ? [] : CompanyFeatures::onlyEnabled(self::FEATURE, EntityScope::companyIds($u));
    }

    /** @param list<string> $mine ناتجُ `reach` */
    public static function query(array $mine)
    {
        return Arrangement::query()->whereIn('provider_id', $mine)->whereIn('receiver_id', $mine);
    }

    /** @param list<string> $companies */
    public static function mayWrite(User $u, array $companies): bool
    {
        return ! EntityScope::isQueued($u) && hub_can($u, 'companies', EntityScope::WRITE) && array_diff($companies, self::reach($u)) === [];
    }

    /** مبلغُ الاتفاق كقيمة العقد */
    public static function seesAmount(User $u): bool
    {
        return hub_field_mode($u, 'contracts', 'value') !== 'hide';
    }

    /** @param array<string, mixed> $in */
    public static function write(User $u, array $in): Arrangement
    {
        [$a, $b] = [(string) ($in['provider'] ?? ''), (string) ($in['receiver'] ?? '')];
        GroupDesk::must($a !== '' && $b !== '' && self::mayWrite($u, [$a, $b]), 'provider', 'اختر الطرفين من الشركات المعروضة.');
        GroupDesk::must($a !== $b, 'receiver', 'الطرفان شركةٌ واحدة.');
        [$kind, $price] = [(string) ($in['kind'] ?? ''), (string) ($in['price_kind'] ?? '')];
        GroupDesk::must(isset(self::KINDS[$kind]), 'kind', 'اختر ما يُقدَّم.');
        GroupDesk::must(isset(self::PRICES[$price]), 'price_kind', 'اختر أساسَ السعر.');
        $title = GroupDesk::text($in['title'] ?? null, 'title', 'اكتب ما الاتفاق.', 200);
        $basis = GroupDesk::text($in['price_basis'] ?? null, 'price_basis', 'اكتب كيف حُدِّد السعر.', 500);
        $from = GroupDesk::day($in['starts'] ?? null, 'starts', 'اكتب أوّلَ يومٍ في الاتفاق.');
        $to = blank($in['ends'] ?? null) ? null : GroupDesk::day($in['ends'], 'ends', 'اكتب آخرَ يومٍ في الاتفاق.');
        GroupDesk::must($to === null || $to >= $from, 'ends', 'آخرُ يومٍ قبل أوّله.');
        $note = trim((string) ($in['note'] ?? ''));
        GroupDesk::must(mb_strlen($note) <= 1000, 'note', 'النصُّ أطولُ من 1000 حرف.');
        $currency = $amount = $per = null;
        if (! blank($in['amount'] ?? null)) {
            GroupDesk::must(self::seesAmount($u), 'amount', 'مبالغُ العقود محجوبةٌ عن دورك.');
            $currency = CurrencyCode::iso((string) ($in['currency'] ?? ''));
            GroupDesk::must($currency !== null, 'currency', 'اكتب رمزَ العملة، مثل KWD.');
            $per = (string) ($in['per'] ?? '');
            GroupDesk::must(isset(self::PER[$per]), 'per', 'أيُدفع كلَّ شهرٍ أم كلَّ سنة؟');
            $amount = (string) Entries::amount($in['amount'], CurrencyCode::decimals($currency), 'amount');
        }
        $document = self::document($u, [$a, $b], $in['document'] ?? null, false);

        return DB::transaction(function () use ($u, $a, $b, $kind, $title, $from, $to, $price, $basis, $currency, $amount, $per, $document, $note) {
            // نقرتان لا تكتبان الاتفاقَ مرّتين، فيُحسب المتّفقُ عليه ضعفَه
            Company::query()->whereIn('id', [$a, $b])->orderBy('id')->lockForUpdate()->pluck('id');
            GroupDesk::must(! Arrangement::query()->where('provider_id', $a)->where('receiver_id', $b)->whereNull('withdrawn_at')->where('kind', $kind)->where('title', $title)->whereDate('starts_on', $from)->exists(), 'title', 'هذا الاتفاقُ مكتوبٌ من قبل.');
            $x = Arrangement::query()->create(['provider_id' => $a, 'receiver_id' => $b, 'kind' => $kind, 'title' => $title, 'starts_on' => $from, 'ends_on' => $to, 'price_kind' => $price, 'price_basis' => $basis, 'currency' => $currency, 'amount' => $amount, 'per' => $per,
                'document_id' => $document, 'note' => $note ?: null, 'made_by' => $u->id]);
            self::log($x, 'كُتب');

            return $x;
        });
    }

    /** @param array<string, mixed> $in */
    public static function act(User $u, string $id, string $do, array $in): string
    {
        abort_unless(in_array($do, self::DOES, true), 404);

        return DB::transaction(function () use ($u, $id, $do, $in) {
            Arrangement::query()->whereKey($id)->lockForUpdate()->value('id');
            $x = self::query(self::reach($u))->findOr($id, fn () => abort(404, EntityScope::GONE));
            abort_unless(self::mayWrite($u, [(string) $x->provider_id, (string) $x->receiver_id]), 403, 'يكتبه من يكتب الملفَّ القانونيَّ للشركتين');
            GroupDesk::must($x->withdrawn_at === null, 'do', 'سُحب هذا الاتفاقُ من قبل.');
            if ($do === 'end') {
                $to = GroupDesk::day($in['ends'] ?? null, 'ends', 'اكتب آخرَ يومٍ في الاتفاق.');
                GroupDesk::must($to >= $x->from(), 'ends', 'بدأ في ' . $x->from() . '. اكتب ذلك اليومَ أو بعده.');
                GroupDesk::must($x->to() === null || $to < $x->to(), 'ends', 'ينتهي في ' . $x->to() . '. وما بعده اتفاقٌ جديد.');
                $x->update(['ends_on' => $to, 'ended_by' => $u->id, 'ended_at' => now(), 'end_reason' => GroupDesk::text($in['reason'] ?? null, 'reason', 'اكتب لماذا ينتهي.')]);
            } elseif ($do === 'withdraw') {
                $x->update(['withdrawn_by' => $u->id, 'withdrawn_at' => now(), 'withdraw_reason' => GroupDesk::text($in['reason'] ?? null, 'reason', 'اكتب لماذا يُسحب.')]);
            } else {
                GroupDesk::must($x->document_id === null, 'document', 'له مستندٌ من قبل.');
                $x->update(['document_id' => self::document($u, [(string) $x->provider_id, (string) $x->receiver_id], $in['document'] ?? null, true)]);
            }
            self::log($x, $said = ['end' => 'أُنهي', 'withdraw' => 'سُحب', 'paper' => 'أُضيف مستندُه'][$do]);

            return $said;
        }, 3);
    }

    /** @param list<string> $companies */
    private static function document(User $u, array $companies, mixed $v, bool $needed): ?string
    {
        $v = trim(is_string($v) ? $v : '');
        GroupDesk::must($v !== '' || ! $needed, 'document', 'اختر المستند.');
        GroupDesk::must($v === '' || isset(Papers::options($u, $companies)[$v]), 'document', 'اختر المستندَ من القائمة.');

        return $v === '' ? null : $v;
    }

    /** بلا `company_id` ولا اسمِ شركة: قيدٌ يذكر طرفاً لا يصل من يرى الطرفَ الآخر وحدَه */
    private static function log(Arrangement $x, string $did): void
    {
        hub_audit(self::AUDIT, 'companies', null, $did, ['reason' => null, 'after' => ['arrangement' => (string) $x->id]]);
    }
}
