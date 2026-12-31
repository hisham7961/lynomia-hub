<?php

namespace App\Support\Law;

use App\Models\LegalCase;
use App\Models\LegalCaseCost;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Cases/CaseFile.php
 *
 * ما لا يصحّ في قضية. يُسأل عند كلِّ حفظ، فلا يلتفّ عليه استيرادٌ ولا سحبُ بطاقةٍ ولا استعادةُ نسخة. ولا مدّةَ قانونيّةً هنا: المهلةُ
 * يكتبها من بلّغته الجهة.
 */
final class CaseRules
{
    /** سلسلةُ «يعترض على» لا تطول إلى غير حدّ */
    private const CHAIN = 24;

    public static function check(LegalCase $c): void
    {
        $company = (string) $c->company_id;
        $was = $c->exists ? (string) $c->getOriginal('company_id') : null;
        $today = today()->toDateString();
        [$filed, $hearing, $decided] = [$c->filed_on?->toDateString(), $c->next_hearing?->toDateString(), $c->decided_on?->toDateString()];
        $money = $c->isDirty(['claimed', 'currency']) && filled($c->claimed);

        $wrong = array_filter([
            'companyId' => match (true) {
                $company === '' => 'اختر الشركةَ صاحبةَ القضية.',
                $was === $company => null,
                ! CompanyFeatures::on(EntityScope::FEATURE, $company) => 'القضايا غيرُ مفعَّلةٍ لهذه الشركة.',
                $was !== null && self::isBound($c) => 'لهذه القضية كلفةٌ أو قضيةٌ تعترض عليها، فلا تُنقل إلى شركةٍ أخرى.',
                default => null,
            },
            'filedOn' => $filed > $today ? 'يومُ القيد لم يأتِ بعد. اكتبه يومَ تُقيَّد.' : null,
            'nextHearing' => $filed !== null && $hearing !== null && $hearing < $filed ? 'الجلسةُ قبل يوم القيد.' : null,
            'decidedOn' => match (true) {
                $decided > $today => 'يومُ الحكم لم يأتِ بعد.',
                $filed !== null && $decided !== null && $decided < $filed => 'الحكمُ قبل يوم القيد.',
                default => null,
            },
            'claimed' => $money && BigDecimal::of((string) $c->claimed)->isNegative() ? 'المبلغُ المطالَب به لا يكون سالباً.' : null,
            'currency' => $money && blank($c->currency) ? 'اكتب عملةَ المبلغ.' : null,
            'outcome' => filled($c->outcome) && ! $c->hasEnded() ? 'النتيجةُ لقضيةٍ انتهت. امسحها، أو اكتب كيف انتهت في «الحالة».' : null,
            'aboutId' => $c->isDirty(['about_id', 'company_id']) ? self::about($c, $company) : null,
        ]);
        if ($wrong !== []) throw ValidationException::withMessages($wrong);
    }

    /** ما عليه كلفةٌ أو يعترض عليه غيرُه لا يُحذف: تُغيَّر حالُه */
    public static function mayDelete(LegalCase $c): void
    {
        $why = match (true) {
            LegalCaseCost::live()->where('legal_case_id', $c->id)->exists() => 'على القضية كلفةٌ مسجَّلة. أزل سطورَها بسببها أولاً، أو غيّر حالَ القضية.',
            LegalCase::where('about_id', $c->id)->exists() => 'تعترض على هذه القضية قضيةٌ أخرى، فلا تُحذف.',
            default => null,
        };
        if ($why !== null) throw ValidationException::withMessages(['title' => $why]);
    }

    private static function isBound(LegalCase $c): bool
    {
        return LegalCaseCost::live()->where('legal_case_id', $c->id)->exists() || LegalCase::where('about_id', $c->id)->exists();
    }

    /** الاعتراضُ على قضيةٍ من الشركة نفسِها، ولا يعود إليه */
    private static function about(LegalCase $c, string $company): ?string
    {
        $seen = [(string) $c->id => true];
        for ($id = (string) $c->about_id; $id !== ''; $id = (string) $row->about_id) {
            $row = LegalCase::withTrashed()->find($id);
            if (count($seen) === 1 && ($row === null || $row->trashed() || $row->company_id !== $company)) return 'اختر قضيةً من الشركة نفسِها.';
            if ($row === null) return null;
            if (isset($seen[$id]) || count($seen) > self::CHAIN) return 'لا تعترض قضيةٌ على نفسها، ولا على ما يعترض عليها.';
            $seen[$id] = true;
        }

        return null;
    }
}
