<?php

namespace App\Support\Sources\Odoo;

/**
 * **القراءةُ فقط وقتَ التشغيل** — كلُّ نداءٍ إلى أودو يمرّ من هنا قبل فتح أيِّ اتصال.
 *
 * قائمةٌ صريحة: لا أنماطَ ولا مفتاحَ إعدادٍ يوسّعها. وإضافةُ طريقةٍ إليها تغييرٌ يُراجَع.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/MethodAllowlist.php
 */
final class MethodAllowlist
{
    /** طرقٌ لا أثرَ لها في أودو. و`context_get` يقول لمن المفتاح: لا «دخولَ» في JSON-2 يقوله */
    public const READ_ONLY = ['search', 'search_read', 'search_count', 'read', 'read_group', 'formatted_read_group',
        'fields_get', 'name_search', 'has_access', 'check_access_rights', 'context_get'];

    /** خدمةُ الدخول والإصدار — لا تمسّ سجلّاً */
    private const COMMON = ['version', 'authenticate'];

    /** @throws OdooFailure */
    public static function assertCall(string $service, string $method, array $args): void
    {
        if ($service === 'common' && in_array($method, self::COMMON, true)) return;
        if ($service !== 'object' || $method !== 'execute_kw') throw self::refuse($service . '.' . $method);

        $asked = is_string($args[4] ?? null) ? $args[4] : '؟';
        if (! in_array($asked, self::READ_ONLY, true)) throw self::refuse((is_string($args[3] ?? null) ? $args[3] : '؟') . '.' . $asked);
        self::walk([$args[5] ?? [], $args[6] ?? []]);
    }

    /**
     * الطريقةُ المسموحة قد تحمل في سياقها طريقةً أخرى (`force_method`). تُفحص **المفاتيحُ** التي تسمّي
     * طريقةً لا القيم: `['state','=','cancel']` مرشِّحٌ عاديّ.
     */
    private static function walk(array $node): void
    {
        foreach ($node as $key => $value) {
            if (is_string($key) && is_string($value) && preg_match('/(^|_)(method|func|call|action|callback|procedure)$/i', $key) === 1
                && ! in_array($value, self::READ_ONLY, true)) {
                throw self::refuse($value);
            }
            if (is_array($value)) self::walk($value);
        }
    }

    private static function refuse(string $what): OdooFailure
    {
        return new OdooFailure(OdooFailure::FORBIDDEN, 'رُفض النداء «' . $what . '»: الاتصالُ بأودو قراءةٌ فقط');
    }
}
