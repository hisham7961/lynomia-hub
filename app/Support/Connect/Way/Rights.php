<?php

namespace App\Support\Connect\Way;

use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;
use Illuminate\Support\Arr;

/**
 * ما يبلغه حقٌّ كما يقوله المزوّد، يُقاس بما يطلبه البيانُ وبما يرفضه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Rights.php
 */
final class Rights
{
    /** @return list<string>|null ما قيل، أو null حيث لم يُقل شيء */
    public static function told(mixed $scopes): ?array
    {
        if (is_string($scopes)) {
            $scopes = preg_split('/[\s,]+/', trim($scopes), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        return is_array($scopes) ? array_values(array_unique(array_map(strval(...), array_filter($scopes, is_scalar(...))))) : null;
    }

    /**
     * حقوقٌ تستطيع أن تغيّر شيئاً وليست ممّا يطلبه البيان: ما يسمّيه، وما يقول اسمُه ذلك، لأنّ أحداً لا يعدّ كلَّ كلمات
     * مزوّد. وحيث يقول البيانُ لماذا يطلب حقّاً قد يكتب يُحسب ما يسمّيه وحده.
     *
     * @param  list<string>|null  $told
     * @return list<string>
     */
    public static function tooWide(Manifest $manifest, ?array $told): array
    {
        $refuses = array_map(strval(...), (array) ($manifest->auth['refuses'] ?? []));

        return array_values(array_filter($told ?? [], static fn (string $right): bool => ! in_array($right, $manifest->auth['reads'], true)
            && (Arr::some($refuses, static fn (string $pattern): bool => fnmatch($pattern, $right, FNM_CASEFOLD | FNM_NOESCAPE))
                || (! isset($manifest->auth['wide']) && ManifestCheck::isWide($right) && preg_match('/read[_.-]?only$/i', $right) !== 1))));
    }

    /**
     * ما جاء زيادةً على المطلوب، أو على ما وافق عليه شخص. ومن يطلب عبر صفحة المزوّد يأخذ ما طلب أو لا شيء.
     *
     * @param  list<string>|null  $told
     * @param  list<string>|null  $allowed  ما وافق عليه شخصٌ لهذا الحساب؛ وnull لما يطلبه البيان
     * @return list<string>
     */
    public static function beyond(Manifest $manifest, ?array $told, ?array $allowed = null): array
    {
        return array_values(array_diff($told ?? [], $allowed ?? $manifest->auth['reads'], (array) ($manifest->auth['consent']['harmless'] ?? [])));
    }

    /**
     * ما طُلب ولم يأتِ.
     *
     * @param  list<string>|null  $told
     * @return list<string>
     */
    public static function missing(Manifest $manifest, ?array $told): array
    {
        return $told === null ? [] : array_values(array_diff($manifest->auth['reads'], $told));
    }

    /** هل يستطيع أحدٌ أن يقول إلى أين يبلغ حقُّ هذا المزوّد. */
    public static function canBeTold(Manifest $manifest): bool
    {
        return isset($manifest->auth['granted']) || isset($manifest->auth['gives']['scopes']) || isset($manifest->auth['consent']['gives']['scopes']);
    }
}
