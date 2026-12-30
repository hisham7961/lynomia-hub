<?php

namespace App\Support\Platform\Modules;

use Illuminate\Database\Eloquent\Model;

/**
 * الحجبُ عند القراءة — الأداةُ الواحدة لكلِّ شاشةٍ تقرأ جدولَ وحدةٍ وتطبع منه مباشرةً.
 *
 * محرّكُ الوحدات يحترم حجبَ الحقول من نفسه (`hub_visible_fields`)، أمّا الشاشاتُ المتخصّصة
 * فكانت تقرأ الصفَّ وتطبع القيمة لمن حُجبت عنه. فكلُّ شاشةٍ منها تسأل واحداً من ثلاثة:
 *
 *   `hidden('fin', ['total', 'paid'])` — أيُحجَب واحدٌ منها؟ فالمشتقُّ من حقلين (متبقٍّ، نسبة،
 *       مجموع) محجوبٌ إن حُجب أحدُهما.
 *   `rows('fin', $rows)` — الصفوفُ نفسُها بلا قيم المحجوب، بقرارٍ واحدٍ للمجموعة لا لكلِّ صفّ.
 *   `text('fin', 'total', $shown)` — ما يُكتب موضعَ القيمة: هي، أو «محجوب عن دورك».
 *
 * **والقراءةُ فقط (`ro`) ليست حجباً**: صاحبُها يرى القيمةَ ولا يعدّلها.
 * وبلا مستخدمٍ (طرفيّةٌ ومهمّةٌ مجدولة) لا حجب — كما في `hub_field_mode`.
 */
final class FieldMask
{
    public const TEXT = 'محجوب عن دورك';

    /** أيُحجَب عن القارئ واحدٌ من هذه الحقول؟ @param string|list<string> $keys */
    public static function hidden(string $module, string|array $keys, $user = null): bool
    {
        foreach ((array) $keys as $key) {
            if (hub_field_mode($user, $module, $key) === 'hide') return true;
        }

        return false;
    }

    /** ما يُكتب موضعَ القيمة: القيمةُ نفسُها، أو «محجوب عن دورك» @param string|list<string> $keys */
    public static function text(string $module, string|array $keys, mixed $shown, $user = null): mixed
    {
        return self::hidden($module, $keys, $user) ? self::TEXT : $shown;
    }

    /** اسمُ السجلّ كما يُعرض: حقلُ عنوانه، أو «محجوب عن دورك» إن حُجب العنوانُ نفسُه */
    public static function title(string $module, ?object $row, $user = null): string
    {
        $col = hub_display_col($module);

        return in_array($col, self::columns($module, $user), true) ? self::TEXT : (string) ($row->{$col} ?? '');
    }

    /** اسمُ سجلٍّ محفوظٌ خارجَ جدوله (قيدُ تدقيقٍ، تنبيهٌ، مدخلُ سجلّ): يُحجب بحجبِ حقلِ العنوان نفسِه */
    public static function named(?string $module, ?string $text, $user = null): string
    {
        $def = $module ? hub_mod($module) : null;

        return $def ? (string) self::text($module, (string) ($def['display'] ?? 'name'), (string) $text, $user) : (string) $text;
    }

    /** أعمدةُ الوحدة المحجوبةُ عن القارئ @return list<string> */
    public static function columns(string $module, $user = null): array
    {
        $out = [];
        foreach (hub_mod($module)['fields'] ?? [] as $f) {
            if (self::hidden($module, (string) $f['key'], $user)) $out[] = (string) ($f['col'] ?? $f['key']);
        }

        return $out;
    }

    /**
     * الصفوفُ بلا قيم المحجوب: نماذجُ Eloquent، أو صفوفُ `DB::table`، أو صفٌّ واحد.
     *
     * وتُفرَّغ الكائناتُ في مكانها. فاستدعِها على ما يُعرَض، بعد أن يفرغ منه كلُّ حسابٍ داخليّ.
     *
     * @template T
     * @param  T  $rows
     * @return T
     */
    public static function rows(string $module, mixed $rows, $user = null): mixed
    {
        $cols = self::columns($module, $user);
        if ($cols && $rows) {
            foreach ($rows instanceof Model || $rows instanceof \stdClass ? [$rows] : $rows as $row) self::blank($row, $cols);
        }

        return $rows;
    }

    /**
     * والنموذجُ يُنزَع منه العمودُ **من القيم ومن أصلها معاً**، لا يُكتب فيه فراغ: فلو حُفظ بعدها
     * لم يُعَدَّ الحقلُ معدَّلاً فلا يُمحى في القاعدة، ولم يدخل لقطةَ الإصدار فراغاً تُعيده الاستعادة.
     *
     * @param  list<string>  $cols
     */
    private static function blank(object $row, array $cols): void
    {
        if ($row instanceof Model) {
            $drop = array_flip($cols);
            $now = array_diff_key($row->getAttributes(), $drop);
            $row->setRawAttributes(array_diff_key($row->getRawOriginal(), $drop), true);
            $row->setRawAttributes($now);

            return;
        }
        foreach ($cols as $c) if (property_exists($row, $c)) $row->{$c} = null;
    }
}
