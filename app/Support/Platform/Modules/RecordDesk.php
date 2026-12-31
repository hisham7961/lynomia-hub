<?php

namespace App\Support\Platform\Modules;

use Illuminate\Validation\ValidationException;

/**
 * سجلٌّ تُكتب حالُه من صفحته بفعلٍ مسمّى: حقلُها `locked` فلا يكتبه نموذجٌ ولا سحبُ بطاقةٍ ولا استيراد، إلا مكتبُه وهو يعمل (`writing`).
 * وما بلغ حالاً في `settled` من تعريف وحدته لا يُعدّل ولا يُحذف: يمنعه صنفُ السجلّ، والشاشاتُ تسأل هنا فلا تعرض ما يُردّ.
 */
final class RecordDesk
{
    /** @var list<array{0: string, 1: string}> */
    private static array $at = [];

    /**
     * @template T
     *
     * @param  callable(): T  $do
     * @return T
     */
    public static function writing(string $module, string $id, callable $do): mixed
    {
        self::$at[] = [$module, $id];
        try {
            return $do();
        } finally {
            array_pop(self::$at);
        }
    }

    /** أيعمل مكتبُ هذه الوحدة الآن، وعلى هذا السجلّ إن ذُكر؟ */
    public static function writes(string $module, ?string $id = null): bool
    {
        $now = self::$at[count(self::$at) - 1] ?? null;

        return $now !== null && $now[0] === $module && ($id === null || $now[1] === $id);
    }

    /** أيُقفَل السجلُّ على هذا القارئ؟ ومن حُجبت عنه الحالُ يُقفَل عليه: لو فُتح له بعضُها لعرفها من زرِّ التعديل */
    public static function settled(string $module, object $row): bool
    {
        $in = (array) (hub_mod($module)['settled'] ?? []);

        return $in !== [] && (self::blind($module) || in_array((string) ($row->{hub_status_col($module)} ?? ''), $in, true));
    }

    /** أحُجبت حالُ هذه الوحدة عمّن يسأل؟ */
    public static function blind(string $module): bool
    {
        $f = hub_status_field($module);

        return $f !== null && ($u = auth()->user()) !== null && hub_field_mode($u, $module, (string) $f['key']) === 'hide';
    }

    /** الصفحةُ التي يُحسم منها هذا الطلب، أو null لما يُحسم من شاشة الموافقات */
    public static function pageOf(object $approval): ?string
    {
        return filled($approval->mod) && filled($approval->record_id) && self::reserves((string) $approval->mod, (array) $approval->payload) ? route('m.show', [$approval->mod, $approval->record_id]) : null;
    }

    /** طلبٌ فيه حالٌ يكتبها مكتبُها لا يُنفَّذ من بابٍ آخر: من اعتمده هناك لم يقرأ السجلّ @param array<string, mixed> $payload */
    public static function guard(string $module, string $id, array $payload): void
    {
        if (! self::reserves($module, $payload) || self::writes($module, $id)) return;
        throw ValidationException::withMessages(['approval' => 'هذا الطلبُ يُحسم من صفحة سجلِّه في «' . (hub_mod($module)['label'] ?? $module) . '». افتحه واقرأه، ثم احسمه منها.']);
    }

    /** أفي الحمولة حالٌ لا يكتبها إلا مكتبُها؟ @param array<string, mixed> $payload */
    private static function reserves(string $module, array $payload): bool
    {
        $f = isset(hub_mod($module)['settled']) ? hub_status_field($module) : null;

        return ! empty($f['locked']) && array_key_exists((string) $f['key'], $payload);
    }
}
