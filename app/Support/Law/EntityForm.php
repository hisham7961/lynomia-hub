<?php

namespace App\Support\Law;

use App\Models\LegalEntity;
use App\Models\User;

/** ما يُبنى منه نموذجُ هويّة الكيان، في الويب والجوال معاً: لبدء ملفٍّ (ومن بيانات شركته إن سُمّيت)، ولتعديله */
final class EntityForm
{
    /** @return array<string, mixed> */
    public static function fresh(User $u, string $company): array
    {
        abort_unless(EntityScope::mayCreate($u), 403, 'بدءُ ملفِّ كيانٍ لحامل إذن الكتابة فيه');
        $for = $company !== '' && EntityScope::onCompany($u, $company, EntityScope::WRITE) ? EntityScope::company($u, $company) : null;

        return self::lists($u) + ['e' => null, 'for' => $for, 'forName' => $for === null ? null : EntityPage::companyNames($u, collect([(string) $for->id]))[(string) $for->id] ?? null, 'now' => $for === null ? [] : EntityDesk::fromCompany($u, $for)];
    }

    /** @return array<string, mixed> */
    public static function of(User $u, LegalEntity $e): array
    {
        abort_unless(EntityScope::mayWrite($u, $e), 403, 'كتابةُ الملفِّ القانونيّ لحامل إذنها');

        return self::lists($u) + ['e' => $e, 'name' => EntityScope::name($u, $e), 'for' => null, 'forName' => null, 'now' => array_diff_key(EntityDesk::said($e), array_flip(EntityScope::hidden($u))) + ['notes' => $e->notes]];
    }

    /** @return array{countries: array<string, string>, forms: list<string>, hidden: list<string>} */
    private static function lists(User $u): array
    {
        return ['countries' => Countries::NAMES, 'forms' => array_values(array_diff((array) (collect(hub_mod('companies')['fields'] ?? [])->firstWhere('key', 'type')['options'] ?? []), ['أخرى'])), 'hidden' => EntityScope::hidden($u)];
    }
}
