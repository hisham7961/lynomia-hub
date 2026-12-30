<?php

namespace App\Support\Connect\Shown;

use App\Models\User;

/** أسماءُ من فعل شيئاً، سؤالاً واحداً للصفحة كلِّها. ومن غادر يبقى اسمُه */
final class People
{
    /**
     * @param  iterable<?string>  $ids
     * @return array<string, string>
     */
    public static function of(iterable $ids): array
    {
        $ids = array_values(array_unique(array_filter([...$ids], static fn (?string $one): bool => $one !== null && $one !== '')));

        return $ids === [] ? [] : User::withTrashed()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }
}
