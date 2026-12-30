<?php

namespace App\Support\Insights\Duties;

use App\Models\EvidenceLink;
use App\Models\Issue;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\RecordCompany;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Risk/RiskClosure.php
 *
 * **لا يُغلق خطرٌ بلا دليلٍ قائم.** الحارسُ في `Issue::save` نفسِه، فيسري على كلِّ بابٍ يكتب الحالة ولو حفظ بلا أحداث
 * (مساراتُ العمل). ومن حوّل الخطرَ «مشكلةً» في الحفظة نفسِها لم يخرج من الحكم، ومن أغلقه خارج الحكم ثم أعاده إليه (نوعاً أو
 * شركةً) يُسأل عن دليله يومَ يعود. وما أُعيد فتحُه لا يُغلقه دليلُ إغلاقه الأوّل.
 */
final class RiskClosure
{
    public const RISK = 'خطر';

    public const CLOSED = ['محلولة', 'مغلقة'];

    public const WHY = 'لا يُغلق خطرٌ بلا دليل. أسنِد في صفحته ما يثبت أنّه زال أو خفّ، ثم أغلقه.';

    public const AGAIN = 'أُعيد فتحُ هذا الخطر بعد دليله. أسنِد في صفحته ما يثبت أنّه عولج هذه المرّة، ثم أغلقه.';

    /** متى أُعيد فتحُه، في `issues.meta` */
    private const REOPENED = 'risk_reopened_at';

    public static function guard(Issue $i): void
    {
        $now = in_array((string) $i->status, self::CLOSED, true);
        $was = $i->exists && in_array((string) $i->getOriginal('status'), self::CLOSED, true);
        if (! $now) {
            if ($was && EvidenceLink::where('module', Issue::MODULE)->where('record_id', $i->getKey())->exists()) $i->meta = [self::REOPENED => now()->toDateTimeString()] + (array) $i->meta;

            return;
        }
        if ($was && ! $i->isDirty(['kind', 'company_id', 'project_id', 'client_id'])) return;
        $had = $i->exists && self::governs((object) $i->getRawOriginal());
        if (($was && $had) || (! $had && ! self::governs($i))) return;
        if ($i->exists && Proof::stands(Issue::MODULE, (string) $i->getKey(), self::reopened($i))) return;

        throw ValidationException::withMessages(['status' => self::reopened($i) === null ? self::WHY : self::AGAIN]);
    }

    private static function governs(object $i): bool
    {
        return (string) ($i->kind ?? '') === self::RISK && CompanyFeatures::on(DutyBook::FEATURE, RecordCompany::of(Issue::MODULE, $i));
    }

    public static function reopened(Issue $i): ?string
    {
        $at = ((array) $i->meta)[self::REOPENED] ?? null;

        return is_string($at) ? $at : null;
    }

    /** خطرٌ مغلقٌ لا يقوم إغلاقُه إلا على هذا الدليل */
    public static function rests(Issue $i, string $evidence): bool
    {
        if (! in_array((string) $i->status, self::CLOSED, true) || ! self::governs($i)) return false;
        $since = self::reopened($i);

        return Proof::stands(Issue::MODULE, (string) $i->getKey(), $since) && ! Proof::stands(Issue::MODULE, (string) $i->getKey(), $since, $evidence);
    }
}
