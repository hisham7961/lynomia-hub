<?php

namespace App\Support\Law\Terms;

use App\Models\Attachment;
use App\Models\Company;
use App\Models\Contract;
use App\Models\ContractTerm;
use App\Models\User;
use App\Support\Access\CompanyAuthority;
use App\Support\Documents\DocumentPolicy;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;

/**
 * **من يقرأ بنودَ العقد ومن يكتبها.** يقرؤها من يقرأ العقدَ ومبلغَه، ولكلِّ بندٍ بابُ ملفِّه: من لا يفتح الورقةَ لا يعرف أنّ
 * بنداً أُخذ منها. والورقةُ السريةُ مهنياً لا يعرف بنودَها إلا من له `lawPrivileged`.
 */
final class TermScope
{
    public const FEATURE = 'contracts.terms';

    /** من حُجب عنه واحدٌ منها حُجبت عنه البنود: المقطعُ نفسُه يقول المبلغ */
    private const MONEY = ['value', 'currency'];

    /** لماذا لا يفتح هذا القسم؟ */
    public static function denied(?User $u): ?string
    {
        return match (true) {
            $u === null || hub_is_client($u) => 'هذا القسمُ لفريق المنشأة',
            ! hub_can($u, 'contracts', 'v') => 'لا تملك رؤيةَ العقود',
            array_filter(self::MONEY, fn (string $f) => hub_field_mode($u, 'contracts', $f) === 'hide') !== [] => 'مبالغُ العقود محجوبةٌ عن حسابك',
            default => null,
        };
    }

    /** @return array<string, string> */
    public static function companies(?User $u): array
    {
        if ($u === null || self::denied($u) !== null || ! SchemaCache::hasTable('contract_invoices')) return [];
        $on = CompanyFeatures::onlyEnabled(self::FEATURE, hub_company_ids($u));

        return $on === [] ? [] : Company::query()->whereIn('id', $on)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->map('strval')->all();
    }

    /** العقدُ كما يصله هذا الحساب، أو null: غائبٌ أو خارج نطاقه أو لم تُفعَّل القدرةُ لشركته */
    public static function contract(?User $u, string $id): ?Contract
    {
        $on = array_keys(self::companies($u));

        return $on === [] ? null : hub_scope(Contract::query(), 'contracts', $u)->whereIn('company_id', $on)->find($id);
    }

    /** يكتبها ويتحقّق منها من يعدّل العقدَ ومبلغَه في شركته بلا موافقةٍ مسبقة. وبلا شركةٍ: في واحدةٍ على الأقلّ */
    public static function mayWrite(User $u, ?string $company = null): bool
    {
        return self::denied($u) === null && CompanyAuthority::inAny($u, 'contracts', 'e', $company) && ! hub_needs_approval($u, 'contracts', 'e')
            && array_filter(self::MONEY, fn (string $f) => hub_field_mode($u, 'contracts', $f) !== '') === [];
    }

    /**
     * البنودُ التي يفتح ملفَّها، السعرُ فالدفعاتُ بمواعيدها ثم الباقي. وما لا يفتحه لا يُقال إنّه موجود.
     *
     * @param  list<string>  $contracts
     * @return array<string, list<array{term: ContractTerm, file: Attachment}>>
     */
    public static function terms(User $u, array $contracts): array
    {
        if ($contracts === []) return [];
        $rows = ContractTerm::query()->tap(fn ($q) => $q->whereIn('contract_id', $contracts)->orderBy('created_at')->orderBy('id'))->get()->all();
        $kind = array_flip(array_keys(TermDesk::KINDS));
        usort($rows, fn (ContractTerm $x, ContractTerm $y) => [$kind[$x->kind] ?? 9, $x->due_on?->toDateString() ?? '9', (string) $x->created_at, (string) $x->id] <=> [$kind[$y->kind] ?? 9, $y->due_on?->toDateString() ?? '9', (string) $y->created_at, (string) $y->id]);
        $files = self::open($u, DocumentPolicy::known(Attachment::query(), $u, 'attachments')->withTrashed()->where('module', 'contracts')->whereIn('id', array_values(array_unique(array_map(fn (ContractTerm $t) => (string) $t->attachment_id, $rows)))));
        $out = [];
        foreach ($rows as $t) {
            $a = $files[(string) $t->attachment_id] ?? null;
            // ومرفقٌ نُقل إلى سجلٍّ آخر ليس من هذا العقد
            if ($a !== null && (string) $a->record_id === (string) $t->contract_id) $out[(string) $t->contract_id][] = ['term' => $t, 'file' => $a];
        }

        return $out;
    }

    /** ما يفتحه منها @param \Illuminate\Database\Eloquent\Builder<Attachment> $q @return array<string, Attachment> */
    private static function open(User $u, $q): array
    {
        $out = [];
        $all = $q->tap(fn ($x) => $x->orderByDesc('created_at')->orderBy('id'))->get();
        DocumentPolicy::primeMemo($all->pluck('id'));
        /** @var Attachment $a */
        foreach ($all as $a) if (DocumentPolicy::allows($u, $a, 'preview')) $out[(string) $a->getKey()] = $a;

        return $out;
    }

    /** ملفّاتُ العقد التي يفتحها، فيُستشهد بها @return array<string, Attachment> */
    public static function papers(User $u, Contract $c): array
    {
        return self::open($u, DocumentPolicy::known(Attachment::query(), $u, 'attachments')->where('module', 'contracts')->where('record_id', $c->getKey())
            ->where(fn ($w) => $w->whereNull('av_status')->orWhere('av_status', '!=', 'infected'))->limit(60));
    }
}
