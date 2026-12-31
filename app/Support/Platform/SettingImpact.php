<?php

namespace App\Support\Platform;

use App\Support\Ai\Ask\AskMemory;

/**
 * **ما يمحوه تغييرُ إعدادٍ، بعدده وقبل حفظه** (C-024). يُعرض في المعاينة، ويُلزِم بها إن مُحي به شيء، ويُكتب العددُ في قيد التدقيق.
 */
final class SettingImpact
{
    /** @return array{count: int, text: string}|null null = لا يمحو هذا المفتاحُ شيئاً */
    public static function of(string $key, mixed $value): ?array
    {
        if ($key !== 'ask.memory_days') return null;
        $to = AskMemory::clamp(is_scalar($value) && trim((string) $value) !== '' ? (int) $value : 30);
        // ما حلّ أجلُه بالمدّة الحاليّة لا يُنسب إلى التغيير
        $more = max(0, AskMemory::expired($to) - AskMemory::expired(AskMemory::days()));

        return ['count' => $more, 'text' => ($more === 0 ? 'لا تُمحى بهذا التغيير أيُّ محادثة' : 'تُمحى به ' . Counted::of($more, 'conversation') . ' في الدورة اليومية القادمة، ولا تعود')];
    }

    /** أيُمحى شيءٌ بما سيُكتب من هذه الخطّة؟ @param array<string, mixed> $map */
    public static function erases(array $map): bool
    {
        foreach (array_column(Settings::diff($map), 'impact') as $i) if (($i['count'] ?? 0) > 0) return true;

        return false;
    }
}
