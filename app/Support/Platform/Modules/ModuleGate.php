<?php

namespace App\Support\Platform\Modules;

use App\Models\Document;
use App\Models\User;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Metrics\Commerce\PerRequest;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;

/**
 * وحدةُ سجلٍّ وراء قدرة: `'feature' => …` في تعريفها. المطفأةُ لشركةٍ لا تُقرأ سجلّاتُها من أيِّ باب (`within` داخل `hub_scope`)،
 * ولا تظهر الوحدةُ لمن ليس في شركاته شركةٌ مفعَّلة (`isOn`). والسجلُّ يبقى كما هو، فيعود عند التفعيل.
 *
 * ووحدةٌ خاصّة: `'also' => [وحدة، مفتاح]`، فلا صلاحيةَ عليها بلا ذلك المفتاح أيضاً (`hub_can`)، ولا يُقرأ منها صفٌّ بلا صلاحيتها.
 *
 * ووحدةٌ على مستوى الشركة: `'whole' => true`. لا عمودَ فيها لمشروعٍ ولا عميلٍ يُضيَّق به، فلا صلاحيةَ عليها لمن قُيِّد بهما (`hub_can`).
 *
 * ووثيقةٌ سريةٌ مهنياً ليست في سجلّات `files` لمن لا يحمل إذنَها (`DocumentPolicy::known`)، ولا طلبُ موافقةٍ عليها.
 */
final class ModuleGate
{
    public static function feature(string $module): ?string
    {
        $f = hub_mod($module)['feature'] ?? null;

        return is_string($f) && $f !== '' ? $f : null;
    }

    /** لا يُرسل ما فيها إلى نموذجٍ، ولا يُكتب في طلبٍ يقرؤه من لا يقرؤها */
    public static function isPrivate(string $module): bool
    {
        return isset(hub_mod($module)['also']);
    }

    /** ما فوق صلاحية الوحدة نفسِها: مفتاحُ الخاصّة، وأن لا يكون الحسابُ مقيَّداً دون الشركة @param array<string, mixed> $matrix */
    public static function admits(User $u, string $module, array $matrix): bool
    {
        $def = hub_mod($module) ?? [];

        return (! isset($def['also']) || ! empty($matrix[$def['also'][0]][$def['also'][1]])) && (empty($def['whole']) || self::isWhole($u));
    }

    /** أيقرأ شركاتِه كلَّها، لا مشاريعَ أو عملاءَ منها؟ */
    public static function isWhole(User $u): bool
    {
        $ask = fn () => ! hub_is_client($u) && ! hub_scoped($u) && hub_client_ids($u) === null;

        // ما لم يُحفظ لا معرّفَ له يفرّقه عن غيره، ومن يُسأل عنه بدورٍ مقترحٍ ليس كما هو بدوره
        return ! $u->exists ? $ask() : PerRequest::once('law.whole.' . $u->id . ':' . md5((string) json_encode([$u->role?->is_owner, $u->role?->scope, $u->clients, $u->account_type])), $ask);
    }

    /** الشركاتُ المفعَّلةُ لهذه الوحدة، أو null لوحدةٍ بلا قدرة @return list<string>|null */
    public static function companies(string $module): ?array
    {
        return ($f = self::feature($module)) === null ? null : self::on($f);
    }

    /** شركاتُ القدرة، تُسأل مرّةً للطلب كلِّه: كلُّ صفحةٍ تعدّ الوحداتِ والروابطَ مراراً @return list<string> */
    public static function on(string $feature): array
    {
        return PerRequest::stamped('module.' . $feature, ['company_features'], fn () => CompanyFeatures::onlyEnabled($feature));
    }

    /** أفي شركات هذا الحساب شركةٌ مفعَّلة؟ عرضٌ لا تخويل: الصلاحيةُ في `hub_can` */
    public static function isOn($user, string $module): bool
    {
        if (($on = self::companies($module)) === null) return true;
        $mine = hub_company_ids($user);

        return $on !== [] && ($mine === null || array_intersect($on, $mine) !== []);
    }

    /** سجلّاتُ الشركات المفعَّلة وحدَها، وللمالك أيضاً. وسجلٌّ بلا شركةٍ خارجٌ عنها */
    public static function within($q, string $module, $user)
    {
        if (self::isPrivate($module) && ! hub_can($user, $module)) $q->whereRaw('1 = 0');
        if ($module === Document::MODULE) DocumentPolicy::known($q, $user, 'documents');
        if ($module === 'approvals') self::requests(Privilege::requests($q, $user), $user);

        return self::enabled($q, $module);
    }

    /** طلبُ موافقةٍ يسمّي سجلَّه في عنوانه: لا يُقرأ عن سجلٍّ أُطفئت قدرتُه لشركته، ولا عمّا هو على مستوى الشركة لمن قُيِّد دونها */
    public static function requests($q, ?User $u)
    {
        foreach (hub_modules() as $m => $def) {
            if (($on = self::companies((string) $m)) === null || ! SchemaCache::hasTable((string) $def['table'])) continue;
            $shut = $u !== null && ! empty($def['whole']) && ! self::isWhole($u);
            $q->where(fn ($w) => $w->whereNull('approvals.mod')->orWhere('approvals.mod', '!=', $m)->when(! $shut, fn ($x) => $x->orWhereNotExists(fn ($r) => $r->selectRaw('1')
                ->from($def['table'] . ' as gated_on')->whereColumn('gated_on.id', 'approvals.record_id')->whereNotIn('gated_on.' . hub_company_col((string) $m), $on))));
        }

        return $q;
    }

    /** سجلّاتُ الشركات المفعَّلة، بلا قارئ: رقمٌ يُحفظ للجميع */
    public static function enabled($q, string $module)
    {
        return ($on = self::companies($module)) === null ? $q : $q->whereIn(hub_company_col($module), $on);
    }
}
