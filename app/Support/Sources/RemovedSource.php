<?php

namespace App\Support\Sources;

use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Metrics\Commerce\PerRequest;
use App\Support\Metrics\Unavailable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * **كان لهذه الشركة مصدرٌ وحُذف** — فما بُني عليه يقول ذلك، ولا يصير صفراً ولا «تعافى» ولا «لم يُربط بعد».
 *
 * لا يصدُق إلا لشركةٍ لم يبقَ لها مصدرٌ مربوط: من رُبطت بغيره بعد الحذف عادت أرقامُها منه.
 */
final class RemovedSource
{
    /** في التنبيه والمهمّة */
    public const NOTE = 'المصدرُ حُذف';

    /** متى حُذف آخرُ مصدرٍ لها؟ null = لها مصدرٌ الآن، أو لم يُحذف لها مصدر */
    public static function at(string $companyId): ?CarbonImmutable
    {
        return PerRequest::once("removed:{$companyId}", function () use ($companyId) {
            if (MirrorScope::linkedIds($companyId) !== []) return null;
            // مُسحت بياناتُه بالخطوة الصريحة: صفُّه يحفظ أسماءَ شركاته بعد أن مُحيت صفوفُها
            $at = OdooConnection::extended()
                ? OdooConnection::onlyTrashed()->whereNotNull('purge_at')->where('purged_companies', 'like', '%"' . addcslashes($companyId, '%_\\') . '"%')->max('purge_at') : null;
            // أو حُذف قبل وجود تلك الخطوة وبقيت صفوفُه
            $old = OdooCompany::query()->where('company_id', $companyId)->join('odoo_connections as c', 'c.id', '=', 'odoo_companies.connection_id')->whereNotNull('c.deleted_at')->max('c.deleted_at');
            $last = max((string) $at, (string) $old);

            return $last === '' ? null : CarbonImmutable::parse($last);
        });
    }

    /** شركاتٌ يقرأ أرقامَها هذا القارئ، حُذف مصدرُها ولم تُربط بغيره @return list<string> */
    public static function companies(?User $u): array
    {
        $left = array_diff(MirrorScope::hubCompanies($u), MirrorScope::sources($u)->pluck('company_id')->all());

        return array_values(array_filter($left, fn (string $id) => self::at($id) !== null));
    }

    /** نصُّ إغلاق ما بُني على مصدرٍ حُذف، أو null حيث لم يُحذف شيء */
    public static function note(string $companyId): ?string
    {
        return self::at($companyId) === null ? null : self::NOTE;
    }

    /** أيُقال لهذا القارئ إن مصدرَ هذه الشركة حُذف؟ لمن يقرأ أرقامَها وحدَه @param ?string $area مجالٌ فوق المبيعات (`MirrorScope::AREAS`) */
    public static function toldTo(?User $u, string $companyId, ?string $area = null): bool
    {
        return ($area === null ? MirrorScope::hubCompanies($u, [$companyId]) : MirrorScope::areaCompanies($area, $u, [$companyId])) !== [] && self::at($companyId) !== null;
    }

    /**
     * رمزُ «لا رقم» لهذا القارئ حين لا مصدرَ له.
     *
     * @param  Collection<int, OdooCompany>  $sources  ما أعاده `MirrorScope` له: ما دام فيه شيءٌ لا يُسأل عن حذف
     * @param  string  $else  ما يُقال حين لم يُحذف شيء
     */
    public static function codeFor(?User $u, string $companyId, Collection $sources, string $else, ?string $area = null): string
    {
        return $sources->isNotEmpty() || ! self::toldTo($u, $companyId, $area) ? $else : Unavailable::SOURCE_REMOVED;
    }

    /** للعمل المجدول بلا قارئ، كما في `MirrorScope::forCompany` @param Collection<int, OdooCompany> $sources */
    public static function code(string $companyId, Collection $sources, string $else): string
    {
        return $sources->isNotEmpty() || self::at($companyId) === null ? $else : Unavailable::SOURCE_REMOVED;
    }
}
