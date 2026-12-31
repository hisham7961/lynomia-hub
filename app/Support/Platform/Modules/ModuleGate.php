<?php

namespace App\Support\Platform\Modules;

use App\Models\Document;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Metrics\Commerce\PerRequest;
use App\Support\Platform\CompanyFeatures;

/**
 * وحدةُ سجلٍّ وراء قدرة: `'feature' => …` في تعريفها. المطفأةُ لشركةٍ لا تُقرأ سجلّاتُها من أيِّ باب (`within` داخل `hub_scope`)،
 * ولا تظهر الوحدةُ لمن ليس في شركاته شركةٌ مفعَّلة (`isOn`). والسجلُّ يبقى كما هو، فيعود عند التفعيل.
 *
 * ووحدةٌ خاصّة: `'also' => [وحدة، مفتاح]`، فلا صلاحيةَ عليها بلا ذلك المفتاح أيضاً (`hub_can`)، ولا يُقرأ منها صفٌّ بلا صلاحيتها.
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
        if ($module === 'approvals') Privilege::requests($q, $user);

        return ($on = self::companies($module)) === null ? $q : $q->whereIn(hub_company_col($module), $on);
    }
}
