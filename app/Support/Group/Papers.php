<?php

namespace App\Support\Group;

use App\Models\User;

/** المستندُ دليلاً: من ملفّات شركاتٍ بعينها ممّا يقرؤه الكاتب. ومن لا يقرؤه يعرف أن ثَمّ مستنداً، لا اسمَه */
final class Papers
{
    /** @param list<string> $companies @return array<string, string> الأحدثُ أوّلاً */
    public static function options(User $u, array $companies): array
    {
        $q = hub_field_mode($u, 'files', (string) hub_mod('files')['display']) === 'hide' ? null : hub_read('files', $u);

        return $q === null ? [] : $q->whereIn('company_id', $companies)->orderByDesc('created_at')->orderBy('id')->limit(200)->pluck(hub_display_col('files'), 'id')->map(fn ($n) => hub_fit((string) $n, 90) ?? '')->all();
    }

    /** @param list<string> $ids @return array<string, string> ما يقرؤه منها بعنوانه */
    public static function named(User $u, array $ids): array
    {
        $q = $ids === [] || hub_field_mode($u, 'files', (string) hub_mod('files')['display']) === 'hide' ? null : hub_read('files', $u);

        return $q === null ? [] : $q->whereIn('id', $ids)->orderBy('id')->pluck(hub_display_col('files'), 'id')->map('strval')->all();
    }
}
