<?php

namespace App\Support\Law;

use App\Models\Company;
use App\Models\LegalEntity;
use App\Models\LegalEntityCompany;
use App\Models\LegalEntityGrant;
use App\Models\User;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\TwoPeople;
use App\Support\Security\StepUp;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/LegalEntityDirectory.php
 *
 * الربطُ بين الكيان وشركةٍ من شركات Hub. اقتراحُه لا يفتح شيئاً، والتحقُّقُ منه يفتح الملفَّ لمن يقرأ ملفَّ تلك الشركة، فيحسمه
 * غيرُ من اقترحه. وللشركة كيانٌ حيٌّ واحد: `live_key` فريدٌ في القاعدة، والقفلُ على صفِّ الشركة قبل القراءة.
 */
final class LinkDesk
{
    public const AUDIT = 'ربط كيان قانوني بشركة';

    /** ما يُقابَل عند التحقق. ومن حُجب عنه واحدٌ منها لا يتحقّق */
    public const COMPARED = ['name_ar', 'country', 'registration_no'];

    /** ما في صفحة الشركة من هويّتها: من غيّره والربطُ ينتظر لا يتحقّق منه */
    public const OF_COMPANY = ['name_ar', 'name_en', 'country', 'type', 'reg_no', 'tax_no'];

    /** @param bool $asks بدءُ ملفٍّ من شركته لا يُسأل عنه: لا يفتح شيئاً لأحد */
    public static function propose(User $by, LegalEntity $e, string $companyId, ?string $basis = null, bool $asks = true): LegalEntityCompany
    {
        abort_unless(EntityScope::mayWrite($by, $e), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');
        self::refuse(! EntityScope::onCompany($by, $companyId, EntityScope::WRITE), 'company', 'اختر شركةً تكتب ملفَّها القانونيّ.');

        return DB::transaction(function () use ($by, $e, $companyId, $basis, $asks) {
            Company::whereKey($companyId)->lockForUpdate()->value('id');
            $live = LegalEntityCompany::where('live_key', $companyId)->orderBy('id')->get()->get(0);
            self::refuse($live !== null && $live->legal_entity_id === $e->id, 'company', 'هذه الشركةُ مربوطةٌ به، أو ينتظر ربطُها التحقق.');
            self::refuse($live !== null, 'company', 'لهذه الشركة كيانٌ آخر. أنهِ ربطَه أولاً.');
            self::refuse(LegalEntity::whereKey($e->id)->value('status') === 'dissolved', 'company', 'الكيانُ منحلّ، فلا تُربط به شركةٌ جديدة.');
            if ($asks) StepUp::demand('action:law:propose');
            $l = LegalEntityCompany::create(['legal_entity_id' => $e->id, 'company_id' => $companyId, 'basis' => hub_fit(trim((string) $basis) ?: null, 500), 'created_by' => $by->id] + (hub_has_col('legal_entity_companies', 'company_said') ? ['company_said' => self::identity(Company::findOrFail($companyId))] : []));
            self::log($l, $e, 'اقتراح');

            return $l;
        });
    }

    /** @param string $seen بصمةُ ما عُرض على من يتحقّق، فلا يتحقّق أحدٌ من غير ما رآه */
    public static function verify(User $by, LegalEntity $e, string $linkId, string $seen): LegalEntityCompany
    {
        return self::decide($by, $e, $linkId, function (LegalEntityCompany $l) use ($by, $e, $seen) {
            self::refuse(($why = self::unverifiable($by, $l)) !== null, 'link', (string) $why);
            self::refuse(! hash_equals(self::seen($l), $seen), 'link', 'تغيّر الكيانُ أو الشركةُ منذ فتحتَ الصفحة. راجعهما من جديد ثم تحقّق.');
            StepUp::demand('action:law:verify');
            $l->update(['state' => 'verified', 'verified_by' => $by->id, 'verified_at' => now()]);
            // خرج الملفُّ من المسودة: صار ما تقرؤه الشركة. والمخطَّطُ له يبقى مخطَّطاً
            LegalEntity::whereKey($e->id)->where('status', 'draft')->where('kind', 'registered')->update(['status' => 'active']);
            // فتحته شركتُه، فانتهت منحةُ من بدأه
            foreach (LegalEntityGrant::where('legal_entity_id', $e->id)->where('kind', 'creator')->whereNull('revoked_at')->orderBy('id')->get() as $g) $g->update(['revoked_at' => now(), 'revoked_by' => $by->id, 'revoked_reason' => 'رُبط الكيانُ بشركته، فيصله من يقرأ ملفَّها.']);
            self::log($l, $e, 'تحقُّق');
            LawLog::ownerDecidedOwn($by, $l, $e, 'تحقُّق من الربط بـ' . (string) $l->company?->getAttribute('name_ar'), Hands::onLink($l));

            return $l;
        });
    }

    /** يُردّ ما اقتُرح، أو يُنهى ما تُحقِّق منه. وكلاهما يبقى بسببه */
    public static function end(User $by, LegalEntity $e, string $linkId, string $reason): LegalEntityCompany
    {
        return self::decide($by, $e, $linkId, function (LegalEntityCompany $l) use ($by, $e, $reason) {
            self::refuse(! in_array($l->state, ['proposed', 'verified'], true), 'link', 'انتهى هذا الربطُ من قبل.');
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            $was = $l->state;
            // إنهاءُ ربطٍ متحقَّقٍ يغلق الملفَّ عن أهله، وردُّ الاقتراح لا يغلق شيئاً
            if ($was === 'verified') StepUp::demand('action:law:unlink');
            // القيدُ قبل الإنهاء: بعدَه لا شركةَ تُعرف منها جهةُ العزل
            self::log($l, $e, $was === 'proposed' ? 'ردّ الاقتراح' : 'إنهاء', $reason);
            $l->update(['state' => $was === 'proposed' ? 'refused' : 'ended', 'ended_by' => $by->id, 'ended_at' => now(), 'end_reason' => hub_fit(trim($reason), 500)]);

            return $l;
        });
    }

    /** بصمةُ هويّةِ الكيان وهويّةِ الشركة كما هما الآن */
    public static function seen(LegalEntityCompany $l): string
    {
        $c = Company::withTrashed()->findOrFail($l->company_id);
        $e = $l->entity()->firstOrFail();

        return hash_hmac('sha256', json_encode([(string) $l->id, array_values(EntityDesk::said($e)), array_values(self::identity($c))], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** هويّةُ الشركة كما في صفحتها @return array<string, ?string> */
    public static function identity(Company $c): array
    {
        return array_combine(self::OF_COMPANY, array_map(fn (string $f) => $c->getAttribute($f) === null ? null : (string) $c->getAttribute($f), self::OF_COMPANY));
    }

    /** لماذا لا يتحقّق هذا الشخصُ من هذا الربط؟ null = يتحقّق */
    public static function unverifiable(User $by, LegalEntityCompany $l): ?string
    {
        return match (true) {
            $l->state !== 'proposed' => 'حُسم هذا الربطُ من قبل.',
            ! EntityScope::onCompany($by, (string) $l->company_id, EntityScope::WRITE) => 'يتحقّق من الربط من يكتب الملفَّ القانونيّ لهذه الشركة.',
            array_intersect(self::COMPARED, EntityScope::hidden($by)) !== [] => 'الاسمُ أو الدولةُ أو رقمُ السجل محجوبٌ عن دورك، فلا تُقابل به ولا تتحقّق منه.',
            ! TwoPeople::isPerson($by) || TwoPeople::blocks($by, $l) => 'اقترحتَ هذا الربطَ أنت، فيتحقّق منه غيرُك.',
            ! hub_is_owner($by) && in_array((string) $by->id, $hands = Hands::onLink($l), true) => 'كتبتَ من هويّة الكيان أو الشركة ما يُقابَل هنا، فيتحقّق من تطابقهما غيرُك.',
            default => ($one = TwoPeople::oneOf($by, $hands ?? [])) === null ? null : ApprovalWords::of($one),
        };
    }

    /** @param callable(LegalEntityCompany): LegalEntityCompany $work */
    private static function decide(User $by, LegalEntity $e, string $linkId, callable $work): LegalEntityCompany
    {
        abort_unless(EntityScope::mayWrite($by, $e), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');
        $company = $e->links()->whereKey($linkId)->value('company_id');
        abort_if($company === null, 404);

        return DB::transaction(function () use ($e, $linkId, $company, $work) {
            Company::withTrashed()->whereKey($company)->lockForUpdate()->value('id');

            return $work(LegalEntityCompany::where('legal_entity_id', $e->id)->whereKey($linkId)->firstOrFail());
        });
    }

    private static function log(LegalEntityCompany $l, LegalEntity $e, string $did, ?string $reason = null): void
    {
        LawLog::write(self::AUDIT, $e, $did . '، ' . (string) Company::withTrashed()->whereKey($l->company_id)->value('name_ar'), ['company_id' => $l->company_id] + ($reason === null ? [] : ['reason' => hub_fit($reason, 300)]));
    }

    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
