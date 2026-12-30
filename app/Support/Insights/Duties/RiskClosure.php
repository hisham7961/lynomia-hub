<?php

namespace App\Support\Insights\Duties;

use App\Models\Issue;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\RecordCompany;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Risk/RiskClosure.php
 *
 * **لا يُغلق خطرٌ بلا دليلٍ قائم.** الحارسُ على النموذج لا على الشاشة، فيسري على كلِّ بابٍ يكتب الحالة. ومن حوّل الخطرَ
 * «مشكلةً» في الحفظة نفسِها لم يخرج من الحكم.
 */
final class RiskClosure
{
    public const RISK = 'خطر';

    public const CLOSED = ['محلولة', 'مغلقة'];

    public const WHY = 'لا يُغلق خطرٌ بلا دليل. أسنِد في صفحته ما يثبت أنّه زال أو خفّ، ثم أغلقه.';

    public static function guard(Issue $i): void
    {
        $now = in_array((string) $i->status, self::CLOSED, true);
        $was = $i->exists && in_array((string) $i->getOriginal('status'), self::CLOSED, true);
        if (! $now || $was || ! in_array(self::RISK, [(string) $i->kind, (string) $i->getOriginal('kind')], true)) return;
        if (! CompanyFeatures::on(DutyBook::FEATURE, RecordCompany::of('issues', $i))) return;
        if ($i->exists && Proof::stands('issues', (string) $i->getKey())) return;

        throw ValidationException::withMessages(['status' => self::WHY]);
    }
}
