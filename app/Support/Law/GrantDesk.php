<?php

namespace App\Support\Law;

use App\Models\LegalEntity;
use App\Models\LegalEntityGrant;
use App\Models\User;
use App\Support\Law\Facts\FactShape;
use App\Support\Security\StepUp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/LegalEntityAccessDesk.php
 *
 * الوصولُ إلى كيانٍ باسم الشخص، لمن لا يصله من شركته: كيانٌ بلا شركةٍ هنا، أو مخطَّطٌ له. لا يعطي أحدٌ أكثرَ ممّا عنده، ولا
 * أطولَ منه، ولا لنفسه. والمنحةُ الجديدةُ تحلّ محلَّ القائمة، والقديمةُ تبقى بجانبها.
 */
final class GrantDesk
{
    public const GIVEN = 'منح وصول إلى كيان قانوني';

    public const TAKEN = 'سحب وصول إلى كيان قانوني';

    /** @param array{user: string, purpose: string, from?: ?string, until?: ?string, areas?: list<string>} $in */
    public static function give(User $by, LegalEntity $e, array $in): LegalEntityGrant
    {
        abort_unless(EntityScope::mayGrant($by, $e), 403, 'منحُ الوصول لحامل إذنه');
        $areas = array_values(array_intersect(array_keys(LegalEntityGrant::AREAS), $in['areas'] ?? []));
        $from = ($in['from'] ?? null) ?: today()->toDateString();
        $until = ($in['until'] ?? null) ?: null;
        self::refuse(mb_strlen(trim($in['purpose'])) < 10, 'purpose', 'اكتب لماذا يحتاج الوصول، في عشرة أحرفٍ على الأقل.');
        self::refuse(! FactShape::isDay($from) || $from < today()->toDateString(), 'from', 'البدايةُ اليومَ أو بعده.');
        self::refuse($until !== null && (! FactShape::isDay($until) || $until < $from), 'until', 'النهايةُ قبل البداية.');
        // لا أكثرَ ممّا عنده، ولا أطول
        self::refuse(in_array('private', $areas, true) && ! EntityScope::seesPrivate($by, $e), 'areas', 'لا تقرأ الخاصَّ في هذا الكيان، فلا تمنحه.');
        self::refuse(in_array('write', $areas, true) && ! EntityScope::mayWrite($by, $e), 'areas', 'لا تكتب في هذا الكيان، فلا تمنح الكتابة.');
        $own = self::until($by, $e);
        self::refuse($own !== null && ($until === null || $until > $own), 'until', "ينتهي وصولُك أنت في {$own}، فلا تمنح ما هو أطول.");
        $to = self::receivers($by, $e)->firstWhere('id', $in['user']);
        self::refuse($to === null, 'user', 'اختر شخصاً من القائمة: له حسابٌ نشط، ولا يصل إلى الكيان من شركته.');
        foreach (['private' => EntityScope::PRIVATE, 'write' => EntityScope::WRITE] as $area => $key) self::refuse(in_array($area, $areas, true) && ! hub_can($to, 'companies', $key), 'areas', '«' . LegalEntityGrant::AREAS[$area] . '»: دورُه لا يحمل هذا الإذن، فلا تنفعه المنحة. أضفه إلى دوره أولاً أو امنحه القراءةَ وحدها.');

        return DB::transaction(function () use ($by, $e, $to, $in, $areas, $from, $until) {
            User::whereKey($to->id)->lockForUpdate()->value('id');
            $was = LegalEntityGrant::where('live_key', $e->id . ':' . $to->id)->orderBy('id')->get()->get(0);
            self::refuse($was !== null && $was->stands() && $from > today()->toDateString(), 'from', 'له وصولٌ قائم، فلو بدأ الجديدُ لاحقاً لانقطع ما بينهما. ابدأه اليوم.');
            self::refuse($was !== null && ! $was->ends_on?->lt(today()) && self::isWider($by, $e, $was), 'user', 'له وصولٌ أوسعُ ممّا تملك أن تعطيه أو أطول، قائمٌ أو يبدأ لاحقاً، فلا تستبدله. يغيّره المالكُ أو من يحمل مثلَه.');
            StepUp::demand('action:law:give');
            $was?->update(['revoked_at' => now(), 'revoked_by' => $by->id, 'revoked_reason' => 'حلّت محلَّها منحةٌ جديدة: ' . hub_fit(trim($in['purpose']), 400)]);
            $g = LegalEntityGrant::create(['legal_entity_id' => $e->id, 'user_id' => $to->id, 'areas' => $areas, 'purpose' => hub_fit(trim($in['purpose']), 500), 'starts_on' => $from, 'ends_on' => $until, 'granted_by' => $by->id, 'replaces_id' => $was?->id]);
            LawLog::write(self::GIVEN, $e, $to->name . '، من ' . $from . ($until === null ? ' بلا نهاية' : ' إلى ' . $until) . ($areas === [] ? '' : '، ' . implode('، ', array_map(fn ($a) => LegalEntityGrant::AREAS[$a], $areas))), ['reason' => hub_fit(trim($in['purpose']), 300)]);

            return $g;
        });
    }

    /** @return list<string> من أعطاهم صاحبُ المنحة المسحوبة، ووصولُهم باقٍ */
    public static function takeBack(User $by, LegalEntity $e, string $id, string $reason): array
    {
        abort_unless(EntityScope::mayGrant($by, $e), 403, 'سحبُ الوصول لحامل إذنه');

        return DB::transaction(function () use ($by, $e, $id, $reason) {
            $g = LegalEntityGrant::where('legal_entity_id', $e->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            self::refuse(mb_strlen(trim($reason)) < 5, 'reason', 'اكتب السبب.');
            self::refuse($g->revoked_at !== null, 'grant', 'سُحبت من قبل.');
            self::refuse(self::isWider($by, $e, $g), 'grant', 'هذا الوصولُ أوسعُ ممّا تملك أن تعطيه أو أطول، فلا تسحبه. يسحبه المالكُ أو من يحمل مثلَه.');
            StepUp::demand('action:law:take');
            $g->update(['revoked_at' => now(), 'revoked_by' => $by->id, 'revoked_reason' => hub_fit(trim($reason), 500)]);
            LawLog::write(self::TAKEN, $e, (string) $g->user?->name, ['reason' => hub_fit(trim($reason), 300)]);

            return LegalEntityGrant::standing()->where('legal_entity_id', $e->id)->where('granted_by', $g->user_id)->with('user')->orderBy('created_at')->orderBy('id')->get()->map(fn (LegalEntityGrant $x) => (string) $x->user?->name)->all();
        });
    }

    /** آخرُ يومٍ لوصول المانح نفسِه. null = بلا نهاية */
    private static function until(User $by, LegalEntity $e): ?string
    {
        return hub_is_owner($by) || EntityScope::throughCompany($by, $e) ? null : EntityScope::grantOf($by, $e)?->ends_on?->toDateString();
    }

    /** أهذه المنحةُ فوق ما يقدر هذا الشخصُ أن يعطيه؟ فلا يضيّقها ولا ينهيها من لا يقدر أن يعيدها */
    private static function isWider(User $by, LegalEntity $e, LegalEntityGrant $g): bool
    {
        $areas = (array) $g->areas;
        $own = self::until($by, $e);

        return (in_array('private', $areas, true) && ! EntityScope::seesPrivate($by, $e)) || (in_array('write', $areas, true) && ! EntityScope::mayWrite($by, $e))
            || ($own !== null && ($g->ends_on === null || $g->ends_on->toDateString() > $own));
    }

    /** من يصلح أن يُعطى: حسابٌ نشطٌ من الفريق، ليس المالكَ ولا المانحَ ولا من يصله من شركته @return Collection<int, User> */
    public static function receivers(User $by, LegalEntity $e): Collection
    {
        $companies = EntityScope::openCompanies($e);

        return User::whereIn('id', array_keys(hub_ref_options_scoped('users', null, $by)))->with('role')->where('status', User::STATUS_ACTIVE)->whereKeyNot($by->id)->orderBy('name')->orderBy('id')->get()
            ->reject(fn (User $x) => hub_is_owner($x) || hub_is_client($x) || EntityScope::opensBy($x, $companies))->values()->toBase();
    }

    /** من يصله من شركةٍ مربوطة @return Collection<int, User> */
    public static function throughCompanies(LegalEntity $e): Collection
    {
        $companies = EntityScope::openCompanies($e);

        return $companies === [] ? collect() : User::where('status', User::STATUS_ACTIVE)->with('role')->orderBy('name')->orderBy('id')->get()
            ->filter(fn (User $x) => ! hub_is_owner($x) && EntityScope::opensBy($x, $companies))->values()->toBase();
    }

    /** @phpstan-assert false $when */
    private static function refuse(bool $when, string $field, string $why): void
    {
        if ($when) throw ValidationException::withMessages([$field => $why]);
    }
}
