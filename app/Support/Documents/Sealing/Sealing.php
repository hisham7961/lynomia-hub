<?php

namespace App\Support\Documents\Sealing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * **أيُختم ما يُحفظ من ملفات؟** مغلقٌ حتى يُفعَّل: من فقد مفتاحَ التطبيق بعد التفعيل فقد الملفات، فيُحفظ المفتاحُ
 * خارج الخادم أوّلاً (`docs/RUNBOOKS.md` §١٧). وإطفاؤه لا يُغلق ملفّاً: ما خُتم يُعرف من أوّله ويُفتح.
 */
final class Sealing
{
    /**
     * ما يُرفع وما يُولَّد من مستندات. ولا تُختم حزمُ الوكيل (تُنزَّل كما وُقّعت)، ولا ملفُّ استيرادٍ يُمحى بعد
     * الاستيراد، ولا النسخُ الاحتياطيّة (لها تعميتُها)، ولا شعارُ المنشأة وهو عامّ.
     */
    public const FOLDERS = ['hub/', 'dataroom/'];

    /** قطعُ الرفع تُلصق قطعةً بقطعة، وحزمُ التنزيل تُمحى بعد إرسالها */
    private const NOT_YET = ['hub/chunks/', 'hub/tmp/'];

    public const AUDIT_SEALED = 'ختم المستندات المحفوظة';

    public const AUDIT_OPENED = 'فتح المستندات المختومة';

    /** ما عدّه `hub:seal-files` في آخر ليلة: لا تُقرأ أوائلُ الملفات كلِّها لتُفتح صفحة */
    private const LAST = 'sealed-files:last';

    public static function on(): bool
    {
        return (string) setting('files.sealed', '0') === '1';
    }

    /** @param string $path من جذر القرص الخاص */
    public static function covers(string $path): bool
    {
        return Str::startsWith($path, self::FOLDERS) && ! Str::startsWith($path, self::NOT_YET);
    }

    public static function remember(int $plain, int $broken): void
    {
        Cache::put(self::LAST, ['plain' => $plain, 'broken' => $broken], now()->addHours(26));
    }

    /** @return array{plain: int, broken: int}|null لم يُعدّ في يومه */
    public static function last(): ?array
    {
        return Cache::get(self::LAST);
    }
}
