<?php

namespace App\Support\Law\Tax;

use App\Models\EntityTax;
use App\Models\EntityTaxRecord;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Group\Entries;
use App\Support\Group\GroupDesk;
use App\Support\Group\Papers;
use App\Support\Law\EntityScope;
use App\Support\Metrics\Books\Books;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Digits;
use App\Support\Platform\SchemaCache;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Tax/TaxOnRecord.php
 *
 * من يقرأ ضرائبَ كيانٍ ومن يكتبها. يصل من شركةٍ لا من منحة: المنحةُ على الملفّ لا تذكر الضرائب. ويرى مبلغَ الضريبة في المستندات.
 */
final class TaxDesk
{
    public const FEATURE = 'law.tax_standing';

    public const AUDIT = 'ضريبة كيان';

    public static function areReady(): bool
    {
        return SchemaCache::hasTable('entity_taxes') && SchemaCache::hasTable('entity_tax_records');
    }

    public static function denied(?User $u): ?string
    {
        return match (true) {
            ! EntityScope::byCompany($u) => EntityScope::denied($u) ?? 'ضرائبُ الكيان لمن يصل إليه من شركته',
            ! hub_can($u, 'fin', 'v') => 'لا تملك رؤيةَ المستندات الماليّة',
            ! Books::seesTax($u) || hub_field_mode($u, 'fin', 'total') === 'hide' || hub_field_mode($u, 'fin', 'amount') === 'hide' => 'مبالغُ الضريبة محجوبةٌ عن دورك',
            default => null,
        };
    }

    /** الشركاتُ التي يقرأ منها @return list<string> */
    public static function companies(?User $u): array
    {
        return ! self::areReady() || self::denied($u) !== null ? [] : CompanyFeatures::onlyEnabled(self::FEATURE, EntityScope::companyIds($u));
    }

    /** الكياناتُ بأسمائها @return array<string, string> */
    public static function entities(User $u): array
    {
        $mine = self::companies($u);

        return $mine === [] ? [] : EntityScope::query($u)->whereHas('verified', fn ($l) => $l->whereIn('company_id', $mine))->orderBy('name_ar')->orderBy('id')->get()->keyBy('id')->map(fn ($e) => EntityScope::name($u, $e))->all();
    }

    public static function entity(User $u, string $id): LegalEntity
    {
        abort_unless(isset(self::entities($u)[$id]), 404, EntityScope::GONE);

        return LegalEntity::query()->findOrFail($id);
    }

    public static function mayWrite(User $u, LegalEntity $e): bool
    {
        return self::denied($u) === null && EntityScope::mayWrite($u, $e) && EntityScope::throughCompany($u, $e);
    }

    /** @param array<string, mixed> $in @param list<string> $accounts ما يُختار منه */
    public static function open(User $u, LegalEntity $e, array $in, array $accounts): EntityTax
    {
        abort_unless(self::mayWrite($u, $e), 403, 'يكتبها من يكتب ملفَّ هذا الكيان');
        $name = GroupDesk::text($in['name'] ?? null, 'name', 'اكتب اسمَ الضريبة كما تسمّيها جهتُها.', 200);
        $authority = trim((string) ($in['authority'] ?? ''));
        GroupDesk::must(mb_strlen($authority) <= 200, 'authority', 'النصُّ أطولُ من 200 حرف.');
        $currency = CurrencyCode::iso((string) ($in['currency'] ?? ''));
        GroupDesk::must($currency !== null, 'currency', 'اكتب رمزَ العملة، مثل KWD.');

        return DB::transaction(function () use ($u, $e, $name, $authority, $currency, $in, $accounts) {
            LegalEntity::query()->whereKey($e->id)->lockForUpdate()->value('id');
            GroupDesk::must(! EntityTax::query()->where('legal_entity_id', $e->id)->whereNull('closed_at')->where('name', $name)->where(fn ($q) => $authority === '' ? $q->whereNull('authority') : $q->where('authority', $authority))->exists(), 'name', 'هذه الضريبةُ مكتوبةٌ من قبل.');
            $t = EntityTax::query()->create(['legal_entity_id' => $e->id, 'name' => $name, 'authority' => $authority ?: null, 'currency' => $currency, 'accounts' => self::picked($in, $accounts), 'made_by' => $u->id]);
            self::log($t, 'كُتبت');

            return $t;
        });
    }

    /** حساباتُها في الدفاتر @param array<string, mixed> $in @param list<string> $accounts */
    public static function accounts(User $u, LegalEntity $e, string $id, array $in, array $accounts): void
    {
        self::change($u, $e, $id, function (EntityTax $t) use ($in, $accounts) {
            // ما لا يراه الكاتبُ من حساباتها يبقى كما هو
            $t->update(['accounts' => array_values(array_unique([...array_diff($t->accounts, $accounts), ...self::picked($in, $accounts)]))]);
            self::log($t, 'تبدّلت حساباتُها');
        });
    }

    /** @param array<string, mixed> $in @param list<string> $companies شركاتُ الكيان التي يصلها الكاتب */
    public static function record(User $u, LegalEntity $e, string $id, array $in, array $companies): void
    {
        $kind = (string) ($in['kind'] ?? '');
        GroupDesk::must(isset(Claim::KINDS[$kind]), 'kind', 'اختر ما تكتبه: مستحقٌّ أم إقرارٌ أم دفعةٌ أم مخصَّص.');
        $from = GroupDesk::day($in['from'] ?? null, 'from', 'اكتب أوّلَ يومٍ في الفترة.');
        $to = GroupDesk::day($in['to'] ?? null, 'to', 'اكتب آخرَ يومٍ في الفترة.');
        GroupDesk::must($to >= $from, 'to', 'آخرُ الفترة قبل أوّلها.');
        $on = GroupDesk::day($in['on'] ?? null, 'on', 'اكتب ' . Claim::KINDS[$kind][1] . '.');
        GroupDesk::must($kind === Claim::DUE || $on <= now()->toDateString(), 'on', 'هذا يومٌ لم يأتِ بعد.');
        $source = GroupDesk::text($in['source'] ?? null, 'source', 'اكتب من أين هذا: رقمُ الإقرار أو الإيصال أو من قاله.', 500);
        GroupDesk::must($kind === Claim::FILED || ! blank($in['amount'] ?? null), 'amount', 'اكتب المبلغ.');
        $document = trim((string) ($in['document'] ?? ''));
        GroupDesk::must($document === '' || isset(Papers::options($u, $companies)[$document]), 'document', 'اختر المستندَ من القائمة.');
        self::change($u, $e, $id, function (EntityTax $t) use ($u, $in, $kind, $from, $to, $on, $source, $document) {
            GroupDesk::must($t->closed_at === null, 'kind', 'أُغلقت هذه الضريبة.');
            $amount = blank($in['amount'] ?? null) ? null : (string) Entries::amount($in['amount'], CurrencyCode::decimals($t->currency), 'amount');
            $many = in_array($kind, Claim::MANY, true);
            GroupDesk::must(! $many || ($amount !== null && ! BigDecimal::of($amount)->isZero()), 'amount', 'اكتب المبلغ.');
            $mine = EntityTaxRecord::query()->where('tax_id', $t->id)->whereNull('withdrawn_at');
            // فترتان تتقاطعان تُحسب أيّامُهما مرّتين
            GroupDesk::must(! (clone $mine)->whereDate('from_day', '<=', $to)->whereDate('to_day', '>=', $from)->where(fn ($q) => $q->whereDate('from_day', '!=', $from)->orWhereDate('to_day', '!=', $to))->exists(), 'from', 'تتقاطع هذه الفترةُ مع فترةٍ مكتوبةٍ لهذه الضريبة. اكتب الفترةَ نفسَها أو اسحب تلك.');
            GroupDesk::must($many || ! (clone $mine)->where('kind', $kind)->whereDate('from_day', $from)->whereDate('to_day', $to)->exists(), 'kind', 'لهذه الفترة ' . Claim::KINDS[$kind][0] . ' مكتوبٌ من قبل. اسحبه أوّلاً.');
            // الإيصالُ الواحدُ دفعةٌ واحدة، ولو نُقر «اكتب» مرّتين أو كُتب لفترةٍ أخرى
            GroupDesk::must(! $many || ! (clone $mine)->where('kind', $kind)->whereDate('on_day', $on)->orderBy('id')->get()->contains(fn (object $r) => $r instanceof EntityTaxRecord && BigDecimal::of((string) $r->amount)->isEqualTo((string) $amount) && self::plain($r->source) === self::plain($source)), 'source', 'هذه مكتوبةٌ من قبل: اليومُ والمبلغُ والمصدرُ أنفسُها. وإن كانت غيرَها فاكتب في المصدر ما يميّزها.');
            EntityTaxRecord::query()->create(['tax_id' => $t->id, 'kind' => $kind, 'from_day' => $from, 'to_day' => $to, 'on_day' => $on, 'amount' => $amount, 'source' => $source, 'document_id' => $document ?: null, 'made_by' => $u->id]);
            self::log($t, 'كُتب: ' . Claim::KINDS[$kind][0]);
        });
    }

    public static function withdraw(User $u, LegalEntity $e, string $id, string $record, mixed $reason): void
    {
        $why = GroupDesk::text($reason, 'reason', 'اكتب لماذا يُسحب.');
        self::change($u, $e, $id, function (EntityTax $t) use ($u, $record, $why) {
            $r = EntityTaxRecord::query()->findOr($record, fn () => abort(404, EntityScope::GONE));
            abort_unless((string) $r->tax_id === (string) $t->id, 404, EntityScope::GONE);
            GroupDesk::must($r->withdrawn_at === null, 'reason', 'سُحب من قبل.');
            $r->update(['withdrawn_by' => $u->id, 'withdrawn_at' => now(), 'withdraw_reason' => $why]);
            self::log($t, 'سُحب: ' . Claim::KINDS[$r->kind][0]);
        });
    }

    public static function close(User $u, LegalEntity $e, string $id, bool $close): void
    {
        self::change($u, $e, $id, function (EntityTax $t) use ($u, $close) {
            $t->update(['closed_by' => $close ? $u->id : null, 'closed_at' => $close ? now() : null]);
            self::log($t, $close ? 'أُغلقت' : 'أُعيد فتحُها');
        });
    }

    /** @param callable(EntityTax): void $do */
    private static function change(User $u, LegalEntity $e, string $id, callable $do): void
    {
        abort_unless(self::mayWrite($u, $e), 403, 'يكتبها من يكتب ملفَّ هذا الكيان');
        DB::transaction(function () use ($e, $id, $do) {
            EntityTax::query()->whereKey($id)->lockForUpdate()->value('id');
            $t = EntityTax::query()->findOr($id, fn () => abort(404, EntityScope::GONE));
            abort_unless((string) $t->legal_entity_id === (string) $e->id, 404, EntityScope::GONE);
            $do($t);
        }, 3);
    }

    private static function plain(string $v): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim(Digits::latin($v))));
    }

    /** @param array<string, mixed> $in @param list<string> $accounts @return list<string> */
    private static function picked(array $in, array $accounts): array
    {
        $said = array_map(fn ($v) => is_string($v) ? $v : '', array_values((array) ($in['accounts'] ?? [])));
        GroupDesk::must(array_diff($said, $accounts) === [], 'accounts', 'اختر الحسابات من القائمة.');

        return array_values(array_unique($said));
    }

    /** بلا مبلغٍ ولا اسم: القيدُ يقرؤه من لا يرى الضريبة */
    private static function log(EntityTax $t, string $did): void
    {
        hub_audit(self::AUDIT, 'companies', null, $did, ['reason' => null, 'after' => ['entity' => (string) $t->legal_entity_id, 'tax' => (string) $t->id]]);
    }
}
