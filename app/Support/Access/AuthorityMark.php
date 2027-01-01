<?php

namespace App\Support\Access;

use App\Models\User;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;

/**
 * **بصمةُ ما يحقّ لقارئٍ أن يراه الآن** — لعملٍ يبدأ بحقٍّ وينتهي بعد دقائق: تُؤخذ عند الطلب وتُقابَل بما هو قائمٌ أثناءه
 * وعند التسليم. لا تقول ما تغيّر، وتغيُّرُ أيِّ حقٍّ يوقف العمل: إعادتُه أرخصُ من ملفٍّ خرج بحقٍّ زال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/AuthorityMark.php
 */
final class AuthorityMark
{
    public static function of(User $u): string
    {
        $role = $u->role;
        $mine = OneCompany::reach($u);   // لا الشركةُ المقروءة الآن: تُقابَل في طلبٍ آخر
        $what = [(string) $u->id, $role === null ? null : [(string) $role->id, (bool) $role->is_owner, (string) ($role->scope ?? 'all'), self::sorted($role->matrix), self::sorted($role->flags), self::sorted($role->field_rules)],
            self::list($mine), self::list(hub_client_ids($u)), hub_scoped($u) ? self::list($u->visibleProjectIds()) : null,
            // قدراتُ شركاته وحدَها: ما يُفعَّل لشركةٍ لا يراها لا يغيّر حقَّه
            ! SchemaCache::hasTable('company_features') ? [] : CompanyFeatures::standing()->when($mine !== null, fn ($q) => $q->whereIn('company_id', $mine))->orderBy('company_id')->orderBy('feature_key')->get(['company_id', 'feature_key'])->map(fn ($f) => $f->company_id . ':' . $f->feature_key)->all()];

        return substr(hash_hmac('sha256', (string) json_encode($what), (string) config('app.key')), 0, 40);
    }

    /** القارئُ كما هو في القاعدة الآن إن بقي حسابُه قائماً وحقُّه كما كان، وإلا null */
    public static function standing(string $mark, string $userId): ?User
    {
        $u = User::query()->with('role')->find($userId);

        return $u !== null && $u->isActive() && hash_equals($mark, self::of($u)) ? $u : null;
    }

    /** @param array<array-key, mixed>|null $ids @return list<string>|null */
    private static function list(?array $ids): ?array
    {
        if ($ids === null) return null;
        $ids = array_values(array_unique(array_map('strval', $ids)));
        sort($ids);

        return $ids;
    }

    /** مفاتيحُ JSON لا ترتيبَ لها في القاعدة، فتُرتَّب قبل البصمة */
    private static function sorted(mixed $v): mixed
    {
        if (is_string($v)) $v = json_decode($v, true) ?? $v;
        if (! is_array($v)) return $v;
        ksort($v);

        return array_map([self::class, 'sorted'], $v);
    }
}
