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

    /** نسخٌ مفكوكةٌ وحزمُ تنزيل، تُمحى بعد استعمالها. وما تركه طلبٌ قُتل يمحوه {@see KeptFile::sweep} */
    public const TEMPORARY = 'hub/tmp/';

    /** قطعُ الرفع تُلصق قطعةً بقطعة */
    private const NOT_YET = ['hub/chunks/', self::TEMPORARY];

    /** ملفّاتُ التقارير تُكتب صفحةً صفحة، فلا يختمها القرصُ وهي تُكتب: تُختم حين تكتمل */
    public const REPORTS = 'report-exports/';

    /** مستنداتٌ رُفعت قبل القرص الخاصّ، وما زال `FileController` يقدّمها. ينقلها `hub:privatize-files` ثم تُختم */
    public const PUBLIC_FOLDER = 'public/hub/';

    /** يقدّمه خادمُ الويب لصفحة الدخول */
    private const LOGO = 'public/hub/branding/';

    public const AUDIT_SEALED = 'ختم المستندات المحفوظة';

    public const AUDIT_OPENED = 'فتح المستندات المختومة';

    /** ما عدّه `hub:seal-files` في آخر ليلة: لا تُقرأ أوائلُ الملفات كلِّها لتُفتح صفحة */
    private const LAST = 'sealed-files:last';

    public static function on(): bool
    {
        return (string) setting('files.sealed', '0') === '1';
    }

    /** أيختمه القرصُ وهو يُكتب؟ @param string $path من جذر القرص الخاص */
    public static function covers(string $path): bool
    {
        return Str::startsWith($path, self::FOLDERS) && ! Str::startsWith($path, self::NOT_YET);
    }

    /** أقد يكون مختوماً؟ وما عداه يُقرأ كما هو: قطعةُ رفعٍ أو ملفُّ استيرادٍ أوّلُه كأوّل المختوم لا يُفكّ لمن رفعه */
    public static function mayHold(string $path): bool
    {
        return self::covers($path) || Str::startsWith($path, self::REPORTS);
    }

    /** مستندٌ في المجلّد العامّ، لا شعار */
    public static function inPublicFolder(string $path): bool
    {
        return Str::startsWith($path, self::PUBLIC_FOLDER) && ! Str::startsWith($path, self::LOGO);
    }

    /** @param array{plain: int, broken: int, unread: int, public: int} $n */
    public static function remember(array $n): void
    {
        Cache::put(self::LAST, $n, now()->addHours(26));
    }

    /** @return array{plain: int, broken: int, unread: int, public: int}|null لم يُعدّ في يومه */
    public static function last(): ?array
    {
        return Cache::get(self::LAST);
    }
}
