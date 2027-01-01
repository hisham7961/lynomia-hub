<?php

namespace App\Support\Security;

use App\Models\User;
use App\Support\Documents\Sealing\Sealing;
use App\Support\Access\Recovery\RecoveryTerms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\Ops\Health;
use App\Support\Platform\Audit;
use App\Support\Security\Scanning\FileScans;

/**
 * وضعية الأمان — **ما المكسور الآن ومن يصلحه**، لا كم مستخدماً وكم مقفلاً.
 *
 * كان مركز الأمان ستة أرقامٍ عارية: يُحصي المقفولين ولا يقول إن حارس SSRF
 * مُبطَل، ولا إن كلمة سرّ QuoteFlow ما زالت تلك المكتوبة في شيفرةٍ عامة، ولا
 * إن المالك نفسه بلا تحقّقٍ بخطوتين. كل فحصٍ هنا يردّ: درجته، ولماذا يهمّ،
 * وكم عنصراً يمسّ، و**كيف يُصلَح** — وأين يُصلَح بالضبط.
 *
 * القاعدة: لا فحص إلا إن كان لعدم رؤيته ثمنٌ أمنيّ حقيقي.
 */
class SecurityPosture
{
    /** ترتيب الفحوص — الأسماء وحدها كي تُنفَّذ كلٌّ منها معزولةً عن أخواتها */
    protected const ORDER = ['lockdown', 'maintenance', 'ssrf', 'quoteflowPass', 'twofaPrivileged', 'recoveryByTwo',
                             'recoveryCodes', 'fileScanner', 'filesSealed', 'olderKey', 'twofaCoverage', 'passwordPolicy', 'stalePasswords', 'idleUsers', 'reachAll', 'lockedNow',
                             'vaultRotation', 'apiStale', 'shareOpen', 'auditChain', 'demoMode', 'ownerCount',
                             'defaultPassword', 'debugMode', 'backupFresh',   // v2.399
                             // (WP-9.4 · §7.13) مفتاحا الطوارئ المفصولان: كانا يُقرآن في
                             // ثلاثة مواضع (‏`Health`, `SecurityController`, `Integrations`)
                             // ولا يظهران في وضعيةِ الأمان — فرايةٌ رُفعت في حادثةٍ ونُسيت
                             // مرفوعةً لا تقولها الوضعيةُ ولا تفتح لها نتيجةً في السجل.
                             'freezeExports', 'freezeTokens', 'krSources', 'odooInClear', 'odooKeysThatWrite'];

    /**
     * كل فحص: key · label · tone (ok|wn|bad) · why · n · fix · url
     *
     * **كلٌّ معزول**: ستة عشر فحصاً تقرأ سبعة جداول وثمانية إعدادات، وسقوط
     * واحدٍ منها كان يُسقط اللوحة كلها — ولوحةُ أمانٍ لا تُفتح وقت العطل هي
     * أسوأ ما يمكن أن تكون. الساقط يظهر بطاقةَ تحذيرٍ تحيل إلى مركز الأخطاء،
     * والخمسة عشر الباقية تعمل.
     */
    /**
     * قوائمُ محسوبةٌ مسبقاً لنداء checks() الجاري وحدَه (بوّابة الطور ٤ — ميزانيّة):
     * لوحةُ الأمان تحسب `vault_stale_ids`/`api_stale_parts` لجداولها المصغّرة ثم
     * تمرّرها كي لا يُعيد الفحصان الاستعلامَ نفسَه في الطلب الواحد. تُضبط في أول
     * checks() وتُصفَّر في `finally` — فلا حالةَ تعبر نداءً آخر (ولا اختباراً آخر).
     */
    protected static array $pre = [];

    public static function checks(?array $pre = null): array
    {
        self::$pre = $pre ?? [];
        $out = [];
        try {
            foreach (self::ORDER as $check) {
                try {
                    $row = self::$check();
                    if ($row) $out[] = $row;
                } catch (\Throwable $e) {
                    \App\Support\Ops\ErrorLog::capture('php',
                        "security-posture: سقط فحص {$check} — " . $e->getMessage(), $e->getFile(), $e->getLine());
                    $out[] = self::row($check, 'فحصٌ تعذّر تنفيذه: ' . $check, 'wn',
                        'لم يُنفَّذ هذا الفحص على هذا التنصيب، فحالتُه مجهولة لا سليمة.', 0,
                        'التفصيل مسجَّلٌ في مركز الأخطاء باسم security-posture.', route('errors.index'));
                }
            }
        } finally {
            self::$pre = [];
        }

        return $out;
    }

    /**
     * (WP-4.1) عتباتُ الخمول الثلاث بالأيام (٣٠/٦٠/٩٠) — من الإعدادات لا ثوابتَ
     * منسوخة: كانت الأرقامُ مكرّرةً حرفياً بين القرّاء فيُعدَّل أحدُها ويُنسى أخوه.
     * الفحصُ هنا يقرأ الوسطى (٦٠)، وتستهلك WP-4.3 الدنيا والعليا لتدرّج الهوية.
     */
    public static function idleTiers(): array
    {
        return [
            max(1, (int) setting('security.idle_days_1', 30)),
            max(1, (int) setting('security.idle_days_2', 60)),
            max(1, (int) setting('security.idle_days_3', 90)),
        ];
    }

    /** ملخّصٌ للشريط العلوي: كم مكسور وكم تحذير */
    public static function summary(?array $checks = null): array
    {
        $c = collect($checks ?? self::checks());

        return [
            'bad'   => $c->where('tone', 'bad')->count(),
            'wn'    => $c->where('tone', 'wn')->count(),
            'ok'    => $c->where('tone', 'ok')->count(),
            'score' => $c->count() ? (int) round($c->where('tone', 'ok')->count() / $c->count() * 100) : 100,
        ];
    }

    // ────────────────────────── الفحوص ──────────────────────────

    protected static function lockdown(): array
    {
        $on = (bool) setting('security.lockdown', false);

        return self::row('lockdown', 'قفل الطوارئ', $on ? 'wn' : 'ok',
            'حين يكون مرفوعاً يُمنع كل من ليس مالكاً من الدخول وتُصدّ الجلسات القائمة.',
            $on ? 1 : 0,
            $on ? 'النظام مقفلٌ الآن — ارفع القفل متى انتهى السبب، فلا مؤقّت ينهيه ذاتياً.' : '',
            route('security.index'));
    }

    protected static function maintenance(): array
    {
        $on = (bool) setting('maintenance.on', false);

        return self::row('maintenance', 'وضع الصيانة', $on ? 'wn' : 'ok',
            'صفحة الصيانة تُردّ لكل من ليس مالكاً — بما فيهم عملاءُ فُتحت لهم روابط توقيعٍ أو مشاركة، ونبضةُ الصحة الخارجية.',
            $on ? 1 : 0,
            $on ? 'مفعَّلٌ الآن ولا شيء ينهيه تلقائياً — أطفئه من لوحة التشغيل حالما ينتهي العمل.' : '',
            route('ops.index'));
    }

    /**
     * (WP-9.4 · §7.13) تجميدُ التصدير — مفتاحُ طوارئٍ مفصول. مرفوعاً يُصَدّ كلُّ
     * تصديرِ قائمةٍ وتصديرُ الإعدادات برمز ٤٢٣ حتى للمالك. حالةٌ **مقصودةٌ**
     * تستحق الانتباه لا الذعر: مرفوعٌ ونُسي = بابُ تشغيلٍ مغلقٌ بلا سبب.
     */
    protected static function freezeExports(): array
    {
        $on = (string) setting('security.freeze_exports', '0') === '1';

        return self::row('freeze_exports', 'تجميد التصدير', $on ? 'wn' : 'ok',
            'مرفوعاً يُردّ كلُّ تصديرٍ (قوائمُ الوحدات وتصديرُ الإعدادات) برمز ٤٢٣ حتى للمالك — يوقف سحبَ البيانات الجماعيّ لحظةَ الاشتباه دون قفلٍ كامل.',
            $on ? 1 : 0,
            $on ? 'مرفوعٌ الآن ولا مؤقّت يُنزله — أنزِله من مركز الأمان متى انتهى سببُه، وإلا فكلُّ تصديرٍ مشروعٍ مصدودٌ بصمت.' : '',
            route('security.index'));
    }

    /** (WP-9.4 · §7.13) تجميدُ سكّ الرموز — الإبطالُ يبقى متاحاً، والسكُّ وحده مصدود */
    protected static function freezeTokens(): array
    {
        $on = (string) setting('security.freeze_tokens', '0') === '1';

        return self::row('freeze_tokens', 'تجميد سكّ مفاتيح API', $on ? 'wn' : 'ok',
            'مرفوعاً يُمنَع سكُّ مفاتيح API الجديدة وتدويرُها (والإبطالُ يبقى متاحاً) — يوقف فتحَ قنواتِ وصولٍ برمجيّةٍ جديدةٍ أثناء الحادثة.',
            $on ? 1 : 0,
            $on ? 'مرفوعٌ الآن — أنزِله من مركز الأمان بعد الحادثة، وإلا فكلُّ تكاملٍ جديدٍ يقف بلا سببٍ ظاهر.' : '',
            route('security.index'));
    }

    protected static function ssrf(): array
    {
        $on = (bool) setting('monitor.allow_private');

        return self::row('ssrf', 'حارس العناوين الداخلية (SSRF)', $on ? 'bad' : 'ok',
            'مع «السماح بمراقبة عناوين داخلية» يسقط رفضُ الأسماء المحلية والعناوين الخاصة وعنوان بيانات السحابة — ويصير النظام مِجَسّاً على شبكتك لمن يملك تعديل السيرفرات أو المواقع.',
            $on ? 1 : 0,
            $on ? 'أطفئ «السماح بمراقبة عناوين داخلية» من الإعدادات ما لم تكن على شبكةٍ معزولة ولوقتٍ محدود.' : '',
            route('settings.edit'));
    }

    /** قيمة إعدادٍ نصّاً دائماً — عمود القيم مصبوبٌ array فقد تعود مركّبة */
    protected static function str(string $key, string $def = ''): string
    {
        $v = setting($key, $def);

        return is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    protected static function quoteflowPass(): array
    {
        $v = self::str('quoteflow.pass');
        $weak = $v === '' || $v === '1998';

        return self::row('qf_pass', 'كلمة سرّ QuoteFlow', $weak ? 'bad' : 'ok',
            'البوابة الثانية لتطبيق العروض والفواتير والمخزون. افتراضيها مكتوبٌ صراحةً في شيفرةٍ عامة، فما لم تُبدَّل فهي بلا قيمةٍ أمنية.',
            $weak ? 1 : 0,
            $weak ? 'اضبط «كلمة سرّ QuoteFlow» في الإعدادات بقيمةٍ حقيقية — الفراغ يعيدها للافتراضي المكشوف.' : '',
            route('settings.edit'));
    }

    /**
     * (WP-4.1 · critic #25) معرّفاتُ المميّزين بلا تحقّقٍ بخطوتين — **المصدرُ الواحد**:
     * الفحصُ أدناه يَعُدّها بـcount() فلا يتفرّع المنطق، وتستهلكها WP-4.3/4.5 كياناتٍ.
     */
    public static function privilegedNoMfaIds(): array
    {
        // تعريفُ «المميَّز» الواحد (WP-4.5): مصدرُه ApiTokens::privilegedRoleIds —
        // مركزُ الرموز يقرؤه أيضاً لعمود الامتياز، فلا تعريفين للراية الخطرة
        $risky = ApiTokens::privilegedRoleIds();

        return $risky ? DB::table('users')->whereNull('deleted_at')->where('status', '!=', 'موقوف')
            ->whereIn('role_id', $risky)->where('totp_enabled', 0)
            ->orderBy('id')->pluck('id')->all() : [];
    }

    /** رايات الصلاحيات الخطرة: من يديرها بلا تحقّقٍ بخطوتين ثغرةٌ بحسابٍ واحد */
    protected static function twofaPrivileged(): array
    {
        $n = count(self::privilegedNoMfaIds());

        return self::row('twofa_priv', 'التحقق بخطوتين لأصحاب الصلاحيات الخطرة', $n ? 'bad' : 'ok',
            'من يملك إدارة المستخدمين أو الأسرار أو التصدير أو التدقيق — وكل مالك — يفتح النظام كله بحسابٍ واحد. كلمةُ مرورٍ وحدها لا تكفي هنا.',
            $n, $n ? "{$n} حساباً بصلاحيةٍ خطرة بلا تحقّقٍ بخطوتين — فعّله لهم من ملفاتهم قبل أي شيءٍ آخر." : '',
            route('users.index'));
    }

    /** أصحابُ الصلاحيات الخطرة ممّن فعّلوا التحقّقَ ولا رمزَ استردادٍ لهم: هاتفٌ يضيع يقفل البابَ على صاحبه */
    /** أيفكّ شخصٌ واحدٌ الخطوتين عن حسابٍ ذي صلاحية؟ يُقترح لمنشأةٍ فيها من يوافق غيرُ من يفتح */
    protected static function recoveryByTwo(): ?array
    {
        if (! RecoveryTerms::ready()) return null;
        $on = RecoveryTerms::on() || count(hub_user_admins()) < 3;   // ودون الثلاثة لا شخصَ ثانياً لأحدهم، فلا يُقترح

        return self::row('recovery_two', 'استرداد الحسابات ذات الصلاحية بشخصين', $on ? 'ok' : 'wn',
            'من يدير المستخدمين يفكّ وحدَه التحقق بخطوتين عن حسابٍ بصلاحيته، ويضع له كلمةً جديدة، فيدخل باسمه.',
            $on ? 0 : 1, $on ? '' : 'فعّله من الإعدادات: يفتح الاستردادَ واحدٌ ويوافق عليه ثانٍ.', route('settings.edit'));
    }

    protected static function recoveryCodes(): array
    {
        /** @var \Illuminate\Support\Collection<int, User> $held */
        $held = User::query()->with('role')->where('status', '!=', 'موقوف')->whereIn('role_id', ApiTokens::privilegedRoleIds())->where('totp_enabled', true)->orderBy('id')->get();
        $without = $held->filter(fn (User $u) => RecoveryCodes::left($u) === 0);
        [$n, $owners] = [$without->count(), $without->filter(fn (User $u) => hub_is_owner($u))->count()];

        return self::row('recovery_codes', 'رموز الاسترداد لأصحاب الصلاحيات الخطرة', $n ? 'wn' : 'ok',
            'من فقد هاتفَه ولا رمزَ استردادٍ له لا يدخل حتى يُطفئ له غيرُه تحقّقَه. ومالكٌ وحيدٌ لا أحدَ يعلوه ليفعل.',
            $n, $n ? "حساباتٌ بلا رموز: {$n}" . ($owners ? "، منها حساباتُ مالك: {$owners}" : '') . '. يُصدرها كلُّ واحدٍ من ملفّه الشخصيّ.' : '',
            route('users.index', ['twofa' => 'on']));
    }

    /** بلا فاحصٍ يُقال إن الملفات لا تُفحص، ولا يُدّعى غيرُه */
    protected static function fileScanner(): array
    {
        $s = FileScans::standing();
        $fix = match (true) {
            $s === null => 'لا تُفحص الملفات اليوم. ثبّت ClamAV على الخادم واكتب عنوانه في الإعدادات.',
            ! $s['answers'], $s['old'], $s['hides'] => 'الفاحص ' . FileScans::says($s) . '.',
            default => '',
        };

        return self::row('file_scanner', 'فحص الملفات المرفوعة', $s === null ? 'wn' : (! $s['answers'] ? 'bad' : ($fix !== '' ? 'wn' : 'ok')),
            'ملف مرفوع قد يحمل برنامجاً خبيثاً يفتحه زميل. منع الامتدادات التنفيذية لا يكشف ما في داخل مستند.',
            $s === null || $fix !== '' ? 1 : 0, $fix, route('settings.edit'), $s === null ? 'غير موصول' : null);
    }

    protected static function filesSealed(): array
    {
        [$on, $last] = [Sealing::on(), Sealing::last()];
        // ومن أطفأ الختمَ وفي قرصه مختومٌ لا يعدّه له إلا `hub:rekey`
        $broken = $last['broken'] ?? KeyRotation::last()['files'] ?? 0;
        [$plain, $unread, $public] = $on ? [$last['plain'] ?? 0, $last['unread'] ?? 0, $last['public'] ?? 0] : [0, 0, 0];
        $fix = match (true) {
            $broken > 0 => "ملفات لا تُفتح بمفتاح على هذا الخادم: {$broken}. إن بُدّل مفتاح التطبيق فاذكر السابق في APP_PREVIOUS_KEYS، وإلا فأعدها من نسخة. والأمر hub:seal-files على الخادم يقول أيها هي.",
            ! $on => 'من وصل إلى القرص أو إلى نسخة منه يقرأ كل مستند. احفظ مفتاح التطبيق خارج الخادم، ثم شغّل الختم من الإعدادات.',
            $last === null => 'ما حُفظ قبل التشغيل يُختم هذه الليلة.',
            $unread > 0 => "ملفات لا يقرؤها مستخدم الأمر، فلا يُعرف أمختومة هي: {$unread}. أصلح ملكيتها لمستخدم خادم الويب.",
            $public > 0 => "مستندات قديمة في المجلد العام بلا ختم: {$public}. شغّل hub:privatize-files على الخادم، ثم تُختم في ليلتها.",
            $plain > 0 => "ملفات بلا ختم: {$plain}. تُختم كل ليلة حتى تكتمل. إن لم ينقص العدد فليست ملكاً لمستخدم خادم الويب.",
            default => '',
        };

        return self::row('files_sealed', 'ختم الملفات على القرص', $broken > 0 ? 'bad' : ($fix === '' ? 'ok' : 'wn'),
            'العقود والهويات والمرفقات ملفات على القرص. المختوم منها لا يُقرأ بلا مفتاح التطبيق، ولو سُرقت نسخة القرص.',
            $broken + $plain + $unread + $public ?: ($fix === '' ? 0 : 1), $fix, route('settings.edit'), $on ? null : 'مطفأ');
    }

    /**
     * مفتاحٌ بُدّل يفتح كلَّ ما عُمّي به ما دام على الخادم: لم يُستفد من تبديله بعد. ومن نزعه قبل أوانه لا يُقال له «سليم».
     * ولا يُقال «احذفه» بعدِّ أمس: قد تُستعاد بعده نسخةٌ قديمة. فالحذفُ بقول الأمر حين يُشغَّل.
     */
    protected static function olderKey(): array
    {
        $last = KeyRotation::last();
        [$left, $secrets] = [$last['left'] ?? 0, $last['secrets'] ?? 0];
        [$tone, $n, $fix] = match (true) {
            KeyRotation::hasOlderKey() => match (true) {
                ! ($last['same'] ?? false) => ['wn', 1, 'ما حُفظ بالمفتاح السابق تُعاد تعميته هذه الليلة. لا تحذف السابق قبل ذلك.'],
                $left > 0 => ['wn', $left, "ما لم يُنقل إلى المفتاح القائم: {$left}. لا تحذف السابق، والأمر hub:rekey على الخادم يقول أين هو."],
                default => ['wn', 1, 'شغّل hub:rekey على الخادم الآن. إن قال إن كل ما حُفظ بالمفتاح القائم فاحذف السابق من ملف البيئة.'],
            },
            $last !== null && ! $last['same'] => ['bad', 1, 'بُدّل مفتاح التطبيق ولم يُذكر السابق، فلا يُفتح ما حُفظ به من أسرار. اكتبه في APP_PREVIOUS_KEYS.'],
            $secrets > 0 => ['bad', $secrets, "أسرار لا يفتحها المفتاح القائم: {$secrets}. أعد السابق إلى APP_PREVIOUS_KEYS، وإن ضاع فأعد إدخالها في أماكنها. والأمر hub:rekey على الخادم يقول أين هي."],
            default => ['ok', 0, ''],
        };

        return self::row('older_key', 'تبديل مفتاح التطبيق', $tone,
            'مفتاح التطبيق يفتح الأسرار المحفوظة والملفات المختومة. ومن بدّله لأنه تسرّب لا يأمن حتى يُنزع السابق.',
            $n, $fix, route('ops.runbooks'));
    }

    protected static function twofaCoverage(): array
    {
        $all = DB::table('users')->whereNull('deleted_at')->where('status', '!=', 'موقوف')->count();
        $on  = DB::table('users')->whereNull('deleted_at')->where('status', '!=', 'موقوف')->where('totp_enabled', 1)->count();
        $pct = $all ? (int) round($on / $all * 100) : 100;

        return self::row('twofa_all', 'تغطية التحقق بخطوتين', $pct >= 80 ? 'ok' : ($pct >= 40 ? 'wn' : 'bad'),
            'النسبة الكلية بين الحسابات النشطة.', $all - $on,
            $pct >= 80 ? '' : "التغطية {$pct}٪ — " . ($all - $on) . ' حساباً بلا تحقّقٍ بخطوتين.',
            route('users.index'), $pct . '٪');
    }

    protected static function passwordPolicy(): array
    {
        $min = (int) self::str('auth.pw_min', '10');
        $tone = $min >= 12 ? 'ok' : ($min >= 10 ? 'wn' : 'bad');

        return self::row('pw_min', 'سياسة كلمة المرور', $tone,
            'الحدّ الأدنى للطول. لا أثر رجعي: من لم يغيّر كلمته لا تمسّه القاعدة الجديدة، ولا آلية إجبارٍ على التجديد في النظام.',
            $min, $tone === 'ok' ? '' : "الحدّ {$min} خانة — ارفعه إلى ١٢ فأكثر من الإعدادات، ثم اطلب من الفريق التجديد يدوياً.",
            route('settings.edit'), $min . ' خانة');
    }

    protected static function stalePasswords(): array
    {
        $n = DB::table('users')->whereNull('deleted_at')->where('status', '!=', 'موقوف')
            ->where(fn ($w) => $w->whereNull('password_changed_at')
                ->orWhere('password_changed_at', '<', now()->subDays(365)))->count();

        return self::row('pw_stale', 'كلمات مرور لم تُجدَّد منذ سنة', $n ? ($n > 3 ? 'bad' : 'wn') : 'ok',
            'كلمةٌ عمرها سنةٌ كاملة كانت في متناول كل جهازٍ استُعملت عليه وكل تسريبٍ وقع في تلك المدة.',
            $n, $n ? "{$n} حساباً — اطلب تجديدها من ملف كل مستخدم." : '', route('users.index'));
    }

    protected static function idleUsers(): array
    {
        // العتبةُ الوسطى (افتراضياً ٦٠) من الإعدادات — لا ثابتاً مكرّراً (WP-4.1)
        [, $idleDays] = self::idleTiers();
        $n = DB::table('users')->whereNull('deleted_at')->where('status', '!=', 'موقوف')
            ->where(fn ($w) => $w->whereNull('last_login_at')
                ->orWhere('last_login_at', '<', now()->subDays($idleDays)))->count();

        // **والوسمُ يقول العتبةَ التي عُدَّ بها** (#٣٥أ): كان نصّاً ثابتاً «٦٠ يوماً»
        // بينما العدُّ يجري بالمضبوطة — فمن خفضها قرأ رقمَ ثلاثين تحت عنوانِ ستّين.
        return self::row('idle', "حسابات نشطة بلا دخولٍ {$idleDays} يوماً", $n ? ($n > 2 ? 'bad' : 'wn') : 'ok',
            'حسابٌ لا يستعمله صاحبه يبقى صلاحيةً حيّةً بلا رقيب — وأول ما يُجرَّب في أي تسريبٍ لكلمات المرور.',
            $n, $n ? "{$n} حساباً — أوقفها أو احذفها، وأعِدها عند الحاجة." : '', route('users.index'));
    }

    /** من يرى كلَّ الشركات بلا قولٍ من مالك: كان ذلك يُفهم من فراغ قائمته */
    protected static function reachAll(): ?array
    {
        if (! \App\Support\Access\CompanyReach::ready()) return null;
        $n = \App\Support\Access\CompanyReach::waiting();

        return self::row('reach_all', 'يرون كل الشركات ولم يؤكّدهم مالك', $n ? 'wn' : 'ok',
            'حسابٌ بلا قائمة شركات كان يرى الشركات كلَّها، فقد يكون فراغُها سهواً لا قراراً.',
            $n, $n ? "{$n} حساباً. أكّد كلَّ واحدٍ أو احصره في شركاته." : '', route('users.wide'));
    }

    protected static function lockedNow(): array
    {
        $n = DB::table('users')->whereNull('deleted_at')
            ->whereNotNull('locked_until')->where('locked_until', '>', now())->count();

        return self::row('locked', 'حسابات مقفولة الآن', $n ? 'wn' : 'ok',
            'القفل مربوطٌ بالبريد لا بعنوان الشبكة، فقفلٌ متكرّر قد يكون تخميناً على الحساب — أو إقفالاً متعمَّداً لصاحبه.',
            $n, $n ? 'راجع المحاولات الفاشلة أدناه: عنوانٌ واحد يطرق حساباتٍ عدة يعني هجوماً لا نسياناً.' : '',
            route('security.index'));
    }

    /**
     * (WP-4.1 · critic #25) معرّفاتُ الأسرار البائتة — المصدرُ الواحد: الفحصُ يعدّها
     * والذيولُ اللاحقة (WP-4.3) تستهلكها كياناتٍ. العتبةُ من الإعدادات (افتراضياً ١٨٠).
     */
    public static function vaultStaleIds(): array
    {
        if (! Schema::hasTable('vault_secrets')) return [];
        $staleDays = max(1, (int) setting('security.secret_stale_days', 180));
        $cut = now()->subDays($staleDays);
        $q = DB::table('vault_secrets')->whereNull('deleted_at');

        // (WP-4.5) العمرُ من آخر **تدويرٍ فعليّ** لا من updated_at: تعديلُ ملاحظةٍ كان
        // «يجدّد» السرَّ زوراً فيسقط من الفحص وهو بائت. من لم يُدوَّر قطُّ (rotated_at
        // فارغ) عمرُه من إنشائه — بلا اختلاقِ تاريخٍ رجعيّ. الحارسُ للنشر قبل الهجرة.
        if (hub_has_col('vault_secrets', 'rotated_at')) {
            $q->whereRaw('COALESCE(rotated_at, created_at) < ?', [$cut->toDateTimeString()]);
        } else {
            $q->where('updated_at', '<', $cut);
        }

        return $q->orderBy('id')->pluck('id')->all();
    }

    protected static function vaultRotation(): array
    {
        if (! Schema::hasTable('vault_secrets')) return [];
        // القائمةُ الممرَّرة من اللوحة إن وُجدت — وإلا فالمصدرُ الواحد نفسُه
        $n = count(array_key_exists('vault_stale_ids', self::$pre)
            ? (array) self::$pre['vault_stale_ids'] : self::vaultStaleIds());

        return self::row('vault_stale', 'أسرار لم تُدوَّر منذ ٦ أشهر', $n ? ($n > 5 ? 'bad' : 'wn') : 'ok',
            'كل سرٍّ يمرّ عليه ستة أشهر رآه كل من دخل الخزنة في تلك المدة، ومن غادر الفريق فيها.',
            $n, $n ? "{$n} سرّاً — دوّرها في مصدرها ثم حدّثها في الخزنة." : '', route('m.index', 'vault'));
    }

    /**
     * (WP-4.1 · critic #25) رموزُ API الخطرة بقسمَيها — المصدرُ الواحد للاستعلام:
     * `idle` لم تُستعمل منذ عتبة `security.token_unused_days` (افتراضياً ٩٠)،
     * و`noexp` بلا تاريخ انتهاء — كلاهما بين غير المنتهية. الفحصُ أدناه يعدّهما،
     * وتستهلكهما WP-4.5 كياناتٍ فلا يتفرّع المنطق.
     */
    protected static function apiStaleParts(): array
    {
        // (WP-4.5) تفويضٌ للتصنيف الواحد: العتبةُ والاستعلامُ في ApiTokens::staleParts
        // وحدَها — مركزُ الرموز وذيلُ النتائج يقرآن المصدرَ نفسَه فلا عتبتين.
        // والقائمةُ الممرَّرة من اللوحة إن وُجدت تُغني عن إعادة الاستعلام في الطلب نفسه
        if (array_key_exists('api_stale_parts', self::$pre)) {
            $p = (array) self::$pre['api_stale_parts'];

            return ['idle' => (array) ($p['idle'] ?? []), 'noexp' => (array) ($p['noexp'] ?? [])];
        }

        return ApiTokens::staleParts();
    }

    /** معرّفاتُ الرموز الخطرة موحَّدةً (خاملة أو بلا انتهاء) — كيانُ نتيجةٍ لكل رمز */
    public static function apiStaleIds(): array
    {
        $p = self::apiStaleParts();

        return array_values(array_unique(array_merge($p['idle'], $p['noexp'])));
    }

    protected static function apiStale(): array
    {
        if (! Schema::hasTable('api_tokens')) return [];
        $p = self::apiStaleParts();
        $n = count($p['idle']);
        $noExp = count($p['noexp']);

        return self::row('api_stale', 'مفاتيح API خاملة أو بلا انتهاء', ($n || $noExp) ? ($n > 2 ? 'bad' : 'wn') : 'ok',
            'مفتاحٌ لم يُستعمل تسعين يوماً غالباً منسيّ في سكربتٍ أو جهازٍ قديم، ومفتاحٌ بلا انتهاء يبقى صالحاً للأبد.',
            $n + $noExp,
            ($n || $noExp) ? "{$n} خاملاً و{$noExp} بلا تاريخ انتهاء — ألغِ ما لا تعرف صاحبه." : '',
            route('profile.edit'));
    }

    protected static function shareOpen(): array
    {
        if (! Schema::hasTable('share_links')) return [];
        $n = DB::table('share_links')->where('revoked', false)->whereNull('expires_at')->count();
        $noPw = DB::table('share_links')->where('revoked', false)->whereNull('password_hash')
            ->where(fn ($w) => $w->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count();

        return self::row('share_open', 'روابط مشاركة عامة بلا انتهاء', $n ? ($n > 3 ? 'bad' : 'wn') : 'ok',
            'رابط المشاركة يفتح الملف لمن يملك عنوانه بلا تسجيل دخول — فبلا تاريخ انتهاء يبقى مفتوحاً بعد انتهاء سببه بسنوات.',
            $n, $n ? "{$n} رابطاً بلا انتهاء ({$noPw} بلا كلمة مرور) — ألغِ ما انتهى غرضه من غرفة البيانات." : '',
            route('dataroom.index'));
    }

    /**
     * **وثالثةٌ بين الأخضر والأحمر: «غيرُ متحقَّق»** (الجولة ٣ · V5). كان الصفُّ
     * ثنائيَّ اللون (`ok ? 'ok' : 'bad'`) على ناتجٍ يفشل مفتوحاً — فتعذُّرُ الفحص
     * يُصبَغ أخضرَ ويُقرأ شهادةَ سلامة. وهو المنطقُ المكتوبُ في `checks()` نفسِها
     * لفحصٍ يسقط: «حالتُه مجهولة لا سليمة» — معمَّماً هنا على تعذُّرٍ **داخل** الفحص.
     */
    protected static function auditChain(): array
    {
        try {
            if (! Schema::hasTable('audits')) return [];   // تنصيبٌ بلا سجلّ تدقيق: لا صفَّ أصلاً
        } catch (\Throwable $e) {
            // وتعذُّرُ السؤال عن وجود الجدول ليس جواباً بـ«لا جدول»: يُمضى إلى
            // الفحص ليردّ حالتَه الثالثة، فيبقى الصفُّ ظاهراً بمفتاحه لا يختفي.
        }

        $chain = Audit::verifyTail();
        $state = Audit::chainState($chain);

        $tone = ['ok' => 'ok', 'bad' => 'bad', 'unknown' => 'wn'][$state];
        $fix = match ($state) {
            'bad'     => $chain['why'] . ' — شغّل `php artisan hub:audit-verify` لتحديد مدى الضرر.',
            'unknown' => $chain['why'],
            default   => '',
        };
        // وعدَدُ المكسور صفرٌ عند التعذُّر — و«٠» تحت وسمِ تحذيرٍ تُقرأ سلامة،
        // فيُعدّ البندُ نفسُه واحداً: ضمانٌ واحدٌ بلا فاحصٍ يعمل.
        $n = $state === 'unknown' ? 1 : (int) $chain['broken'];

        return self::row('audit_chain', 'سلسلة بصمات التدقيق', $tone,
            'كل قيدٍ مختومٌ ببصمةٍ تعتمد على ما قبله، فأي تعديلٍ مباشر على القاعدة يكسر السلسلة.'
            . ($state === 'unknown' ? ' وفحصٌ لم يجرِ لا يقول شيئاً عن السلامة.' : ''),
            $n, $fix, route('audit.index'), $chain['label']);
    }

    protected static function demoMode(): array
    {
        $on = (bool) setting('demo.on');

        return self::row('demo', 'الوضع التجريبي', $on ? 'wn' : 'ok',
            'بياناتٌ مولَّدة تختلط بالحقيقية في كل لوحةٍ وتقرير.',
            $on ? 1 : 0, $on ? 'مفعَّل — صفّره أو أنهه من الشريط العلوي قبل الاعتماد على أي رقم.' : '',
            route('ops.index'));
    }

    protected static function ownerCount(): array
    {
        $ids = DB::table('roles')->where('is_owner', 1)->pluck('id')->all();
        $n = $ids ? DB::table('users')->whereNull('deleted_at')->where('status', '!=', 'موقوف')
            ->whereIn('role_id', $ids)->count() : 0;

        return self::row('owners', 'عدد المالكين', $n === 0 ? 'bad' : ($n > 3 ? 'wn' : 'ok'),
            'المالك يتجاوز كل مصفوفة صلاحيات ويرى كل شيء. واحدٌ فقط خطرُ فقدانِ وصول، وكثرتهم توسيعٌ لسطح الهجوم.',
            $n,
            $n === 0 ? 'لا مالك نشط — لا أحد يفتح مركز الأمان ولا الإعدادات.'
                     : ($n > 3 ? "{$n} مالكين — أنزِل من لا يحتاج الملكية إلى دورٍ برايات محدَّدة." : ''),
            route('users.index'));
    }

    /** كلمةُ المرور المنشورة في README ما زالت حيّة على حساب مالك (CFG-05) */
    protected static function defaultPassword(): array
    {
        $n = 0;
        $owners = \App\Models\User::with('role')->whereNull('deleted_at')->where('status', '!=', 'موقوف')->get()
            ->filter(fn ($u) => $u->role?->is_owner);
        foreach ($owners as $u) {
            if ($u->password && \Illuminate\Support\Facades\Hash::check('ChangeMe!2026', $u->password)) $n++;
        }

        return self::row('default_pw', 'كلمة المرور الافتراضية للمالك', $n ? 'bad' : 'ok',
            'كلمةُ المرور التي يبذرها المنصِّب منشورةٌ في التوثيق — بقاؤها حيّةً يعني أن أيَّ قارئٍ للتوثيق مالكٌ.',
            $n, $n ? "{$n} حساب مالكٍ ما زال على ChangeMe!2026 — غيّرها الآن من ملف المستخدم." : '', route('users.index'));
    }

    /** APP_DEBUG في الإنتاج يكشف المكدّس والاستعلامات، والبيئةُ غيرُ الإنتاجية تعني إعداداتٍ متساهلة (CFG-12) */
    protected static function debugMode(): array
    {
        $debug = (bool) config('app.debug');
        $env = (string) config('app.env');
        if ($debug && $env === 'production') $tone = 'bad';
        elseif ($debug || $env !== 'production') $tone = 'wn';
        else $tone = 'ok';
        $why = 'APP_DEBUG يطبع المكدّسَ والاستعلامَ وقيمَ البيئة لكل زائرٍ يقع على خطأ؛ وبيئةٌ غير production تُطفئ حرّاساً وتُبقي بياناتِ عرض.';
        $fix = $tone === 'ok' ? '' : "الحالي: APP_ENV={$env}، APP_DEBUG=" . ($debug ? 'true' : 'false') . " — اضبطهما في .env ثم optimize:clear.";

        return self::row('debug_mode', 'وضعُ التصحيح والبيئة', $tone, $why, $tone === 'ok' ? 0 : 1, $fix, route('ops.index'));
    }

    /**
     * آخرُ نسخةٍ احتياطية ناجحة: لا تعافٍ بدونها (CFG-02/12).
     * (WP-2.1) العتبتان **هما نافذتا Health::JOBS['backup']** نفساهما (٢٦/٥٠ ساعة بمعامل
     * التأخّر) — كان الفحصان يختلفان (٣٠/٧٢ هنا) فيقول مركزُ الأمان «سليم» ومركزُ
     * التشغيل «متأخّرة» عن النبضة الواحدة.
     */
    protected static function backupFresh(): array
    {
        $at = setting('heartbeat.backup');
        $ageMin = $at ? (int) \Illuminate\Support\Carbon::parse($at)->diffInMinutes(now()) : null;
        $age = $ageMin === null ? null : intdiv($ageMin, 60);
        [$late, $dead] = Health::jobWindows('backup');
        $tone = $ageMin === null ? 'wn' : ($ageMin > $dead ? 'bad' : ($ageMin > $late ? 'wn' : 'ok'));
        $fix = $ageMin === null ? 'لم تُؤخذ نسخةٌ قطّ — فعّل سطر cron أو اضغط «نسخة الآن» في مركز التشغيل.'
            : ($tone === 'ok' ? '' : "آخر نسخة منذ {$age} ساعة — راجع نبضة hub:backup في مركز التشغيل.");

        /*
         * **النبضةُ تقول «نجحتُ» ولا تقول «ثمّة ما يُستعاد»** (مجلس الخبراء · ت-٣).
         *
         * كان هذا الفحصُ يسأل الختمَ وحدَه، فقال «✅ حداثةُ النسخة» بينما
         * `storage/app/backups` **فارغٌ تماماً** — وأيُّ سببٍ لفقدِ الأثر (تدويرٌ
         * معطوب · تنظيفُ قرص · تغيّرُ مسارٍ بعد نشر · حذفٌ يدويّ) كان يترك الشاشةَ
         * مطمئنّةً على ما لا رجعةَ فيه. **والأثرُ يُقرأ الآن من السلطةِ الواحدةِ**
         * (`hub_backup_artifacts`) التي يقرؤها مركزُ التشغيلِ نفسُه — فلا تعريفان.
         *
         * **ولا قدرةَ تُنزع:** الصفُّ باقٍ وعدّادُ مركزِ التشغيلِ باقٍ — يضيق
         * تعريفُ «سليم» ليصدق فقط.
         */
        $art = hub_backup_artifacts();
        // **الكذبُ المستهدَفُ بدقّة:** نبضةٌ تقول «أُخذت» وقرصٌ لا يحمل شيئاً.
        // أمّا «لم تُؤخذ قطّ» (`$ageMin === null`) فالشاشةُ تحذّر منها أصلاً
        // **وهي صادقة** — فلا تُصعَّد، ولا يُغيَّر سلوكُ تنصيبٍ جديدٍ لم يبدأ بعد.
        if ($ageMin !== null && $art['count'] < 1) {
            $tone = 'bad';
            $fix = 'النبضةُ تقول إنّ النسخةَ أُخذت، و**لا ملفَّ نسخةٍ واحداً** في '
                 . 'storage/app/backups — فلا شيءَ يُستعاد. افحص التدوير وصلاحيّاتِ '
                 . 'المجلّد ومساحةَ القرص، ثمّ اضغط «نسخة الآن» في مركز التشغيل وتأكّد '
                 . 'من ظهور الملفّ.';
        }

        // القيمةُ تحمل شاهدَها: «٣ ملفّات» أو «٠ ملفّ» — فالعلامةُ العاريةُ لا تُكذَّب
        $value = $art['count'] . ' ملفّ' . ($art['count'] === 1 ? '' : 'اً');

        return self::row('backup_fresh', 'حداثةُ النسخة الاحتياطية', $tone,
            'نسخةٌ يوميةٌ حيّة هي كلُّ ما يفصل بين عطلٍ في القرص وفقدِ المنشأة — وتحتفظ محلياً فقط؛ انسخها خارج الخادم (كتيّب التشغيل).',
            $tone === 'ok' ? 0 : 1, $fix, route('ops.index'), $value);
    }

    /**
     * نتائجُ رئيسيةٌ تُقاس آليّاً من مصدرٍ لا يراه كاتبُها. منذ v2.635.3 لا يربطها إلا من يراه، وما رُبط قبلها
     * باقٍ يُحدَّث كلَّ ليلة: يُعرض هنا ليُقرَّر، ولا يُوقَف وحدَه. والأسماءُ لمن يرى النتائج، والعددُ لغيره.
     */
    protected static function krSources(): array
    {
        if (! Schema::hasTable('key_results') || ! Schema::hasColumn('key_results', 'source')) return [];
        $rows = \App\Support\Insights\KrSource::unseenByAuthor();
        $n = $rows->count();
        $u = auth()->user();
        $mine = $n && $u && hub_can($u, 'krs', 'v')
            ? hub_scope(\App\Models\KeyResult::query(), 'krs', $u)->whereKey($rows->pluck('id')->all())->orderBy('title')->orderBy('id')->limit(5)->pluck('title')->all()
            : [];

        return self::row('kr_source', 'نتائج رئيسية تقيس ما لا يراه كاتبها', $n ? 'wn' : 'ok',
            'قيمة النتيجة الآلية تُعرض لكل من يرى النتيجة. فمن ربطها بوحدة أو حقل ليس في صلاحيته يقرأ فيها ما حُجب عنه.',
            $n, $n ? "عددها {$n}" . ($mine ? ': «' . implode('»، «', $mine) . '»' . ($n > count($mine) ? ' وغيرها' : '') : '')
                . '. أبقِ ما أردت إعلانه، وحوّل الباقي إلى مصدر «يدوي».' : '',
            route('m.index', 'krs'));
    }

    /** اتصالُ أودو يعمل بـhttp إلى الإنترنت: القائمُ لا يُقطع، ولا يُحفظ جديدٌ مثلُه */
    protected static function odooInClear(): array
    {
        if (! Schema::hasTable('odoo_connections')) return [];
        $names = [];
        $own = \App\Support\Ops\Odoo::for(null);
        if ($own->ready() && \App\Support\Sources\Odoo\OdooAddress::inClear('default', $own->host()) !== null) $names[] = \App\Support\Sources\Odoo\DefaultConnection::NAME;
        foreach (\App\Models\OdooConnection::servers()->where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'url']) as $c) {
            if (\App\Support\Sources\Odoo\OdooAddress::inClear((string) $c->id, $c->url) !== null) $names[] = (string) $c->name;
        }

        return self::row('odoo_http', 'مفتاحُ أودو على اتصالٍ بلا تشفير', $names ? 'bad' : 'ok',
            'رابطٌ يبدأ بـhttp:// إلى خادمٍ على الإنترنت يُخرج مفتاحَ أودو واسمَ المستخدم مكشوفَين مع كلِّ نداء.',
            count($names), $names ? 'فعّل https على الخادم وغيّر الرابط، ثم أبطِل المفتاحَ من أودو وأصدِر غيرَه' . self::odooNames($names) . '.' : '',
            route('integrations.odoo'));
    }

    /** مفاتيحُ أودو التي أجاب أودو أنها تكتب. وما لم يُجب عنه لا يُقال إنه سليم */
    protected static function odooKeysThatWrite(): array
    {
        if (! Schema::hasTable('odoo_connections') || ! \App\Models\OdooConnection::extended()) return [];
        // اتصالُ الإعدادات بعد أن فُرّغت لا يُسأل عنه شيء، فلا يحجب جهلُ حقوقه الجوابَ عن غيره
        $adopted = \App\Models\OdooConnection::adopted();
        $idle = $adopted !== null && $adopted->rights === null && \App\Support\Sources\Odoo\DefaultConnection::stopped($adopted) ? [$adopted->id] : [];
        $rows = \App\Models\OdooConnection::query()->where('active', true)->whereNotIn('id', $idle)->orderBy('name')->orderBy('id')->get(['name', 'rights']);
        $names = $rows->where('rights', \App\Support\Sources\Odoo\KeyRights::MAY_WRITE)->pluck('name')->map('strval')->all();
        if ($names === [] && $rows->where('rights', '!=', \App\Support\Sources\Odoo\KeyRights::READ_ONLY)->isNotEmpty()) return [];

        return self::row('odoo_key_writes', 'مفتاحُ أودو يملك الكتابة', $names ? 'wn' : 'ok',
            'النظامُ يقرأ من أودو ولا يكتب فيه، لكنّ من وصل إلى المفتاح يفعل به كلَّ ما يملكه صاحبُه.',
            count($names), $names ? 'أنشئ في أودو مستخدماً للقراءة وحدَها، وضع مفتاحَه مكانَ القائم' . self::odooNames($names) . '.' : '',
            route('integrations.odoo'));
    }

    /** أسماءُ الاتصالات للمالك وحدَه كشاشتها، ولغيره عددُها @param list<string> $names */
    private static function odooNames(array $names): string
    {
        return hub_is_owner(auth()->user()) ? '. الاتصالات: «' . implode('»، «', array_slice($names, 0, 5)) . '»' . (count($names) > 5 ? ' وغيرها' : '') : '. عددُ الاتصالات: ' . count($names);
    }

    protected static function row(string $key, string $label, string $tone, string $why,
                                  int $n, string $fix, string $url, ?string $value = null): array
    {
        return compact('key', 'label', 'tone', 'why', 'n', 'fix', 'url') + ['value' => $value];
    }
}
