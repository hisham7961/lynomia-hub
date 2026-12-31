<?php

namespace Tests;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * قاعدة الاختبارات: قاعدة sqlite بالذاكرة تُبنى من الهجرات لكل اختبار،
 * مع ثلاثة حسابات جاهزة: مالك، موظف (بلا حذف)، مشاهد (عرض فقط).
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;
    use Concerns\MirrorReadsKeepTheirCompany;

    protected User $owner;
    protected User $employee;
    protected User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        // عزلُ خبيئةِ الإعدادات بين الاختبارات: خبيئةُ `array` تبقى في الذاكرةِ عبرَ الاختبارات
        // في العمليّة الواحدة، بينما تُرجِعُ RefreshDatabase جدولَ الإعدادات فقط — فكان
        // `custom.fields` (وسواه) من اختبارٍ سابقٍ يبقى مخبوءاً فيقرؤه اختبارٌ لا يُصفّرها،
        // فتتسرّبُ حقولٌ/قيمٌ بترتيبِ التشغيل (قرعةٌ بين المحرّكين). إسقاطُها هنا يجعلُ كلَّ
        // اختبارٍ يبدأُ بخبيئةٍ باردةٍ يُعيدُ ملأها من قاعدته هو — حتميّةٌ لا ترتيبيّة.
        \Illuminate\Support\Facades\Cache::forget('settings:all');

        // وعزلُ خريطةِ الأعمدة (PERF-05): ذاكرتُها ساكنةٌ تعبر الاختبارات في العمليّة الواحدة،
        // واختبارٌ سابقٌ أسقط عموداً أو أعاده لا يُورِث التالي جوابَه.
        \App\Support\Platform\SchemaCache::flush();

        // وعزلُ حالةِ سجلّ القدرات: `FeatureRegistry::\$resolved` ساكنٌ يعبر الاختبارات، فقدرةٌ
        // أطفأها اختبارٌ سابق (`collab.presence`) كانت تبقى مُطفأةً للصنف التالي — قرعةٌ بالترتيب.
        \App\Support\Platform\FeatureRegistry::flush();

        // وعزلُ أسعارِ الصرف: ذاكرتُها ساكنةٌ كذلك، وسعرُ «USD» من اختبارٍ سابقٍ يحوّل «دولار» في التالي.
        \App\Support\Finance\Currency::flush();

        // وميزانيّةُ وقت البحث السريع: جهازٌ مزدحمٌ يجاوزها فتأتي النتائجُ جزئيّة، فيسقط اختبارٌ ليس عن
        // الوقت (٥٩ استعلاماً بدل ٩٤). يضبطها `SearchBudgetTest` وحدَه.
        \App\Http\Controllers\Web\SearchController::$miniBudgetMs = PHP_INT_MAX;

        // وحساباتُ الاختبارات بلا شركةٍ مكتوبة حساباتٌ قائمة تُقرأ كما كانت يومَها (كلُّ الشركات). والإغلاقُ الافتراضيّ
        // لما يُفتح اليوم يختبره `CompanyReachTest` بالقيمة التي يعمل بها النظام.
        \App\Support\Access\CompanyReach::$unstated = null;
        // `JSON_LIKE_MYSQL8=1`: تُقرأ أعمدةُ JSON بترتيب MySQL 8 لمفاتيحها (الأقصرُ أوّلاً) على أيِّ محرّك، فتظهر
        // قرعةُ الترتيب هنا قبل CI
        if (getenv('JSON_LIKE_MYSQL8') === '1') \Illuminate\Database\Eloquent\Casts\Json::decodeUsing(static fn ($v, bool $assoc = true) => $assoc ? self::keysLikeMySql(json_decode((string) $v, true)) : json_decode((string) $v));

        // وعزلُ مهلةِ التنفيذ: متحكّماتٌ تطلب `set_time_limit(300)` (النسخُ والهجرةُ من
        // الواجهة) فتبقى سقفاً على **بقيّة العمليّة** — فكانت الحزمةُ في عمليّةٍ واحدة تموت
        // «Maximum execution time» قربَ ذيلها على جهازٍ مشغول. كلُّ اختبارٍ يبدأ بلا سقف.
        @set_time_limit(0);

        // مُحلِّل أسماءٍ افتراضيّ للاختبارات: أيُّ مضيفٍ يُحلّ لعنوانٍ عامّ، فبواباتُ
        // SSRF (hub_outbound_ok) للمسارات الصادرة (المسبار/الويبهوك/أودو) تمرّ
        // افتراضاً بأسماءٍ وهميّة — واختباراتُ الرفض تُبدّله لعنوانٍ خاصّ صراحةً.
        if (! $this->app->bound('hub.dns')) {
            $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        }

        $this->watchMirrorReads();
    }

    /**
     * **تأكيدُ غيابِ قيمةٍ محجوبةٍ عن مخرجٍ كامل — دون قرعةِ المعرّفات.**
     *
     * حارسُ الحجب يسأل: هل ظهر «7777» في الصفحة؟ والصفحةُ تحمل — عدا محتواها —
     * بصماتِ الجلسة: معرّفاتُ UUID اثنتان وثلاثون خانةً ست عشريّة، فاحتمالُ أن
     * يحوي معرّفٌ واحدٌ أربعَ خاناتٍ بعينها ≈ 1/2200، وفي الصفحة معرّفاتٌ عدّة
     * (القارئُ في `data-uid`، والسجلّاتُ في روابطها). فالتأكيدُ قرعةٌ: يخضرّ
     * محليّاً ويسقط على CI بلا خللٍ حقيقيّ — وهكذا سقطت دفعةُ v2.540.0 على
     * `PHP 8.2 · sqlite` وحدَها: معرّفُ القارئ خرج `…e09787777c2c` فحوى «7777»
     * بينما الحقلُ المحجوب مطبوعٌ صفراً كما يجب.
     *
     * والقرعةُ لا تُحتمل هنا خاصّةً: هذه حرّاسُ تسرّبٍ أمنيّ، وسقوطٌ كاذبٌ
     * يُعلّم القارئَ أن يُعيد التشغيل بدل أن يقرأ — فيمرّ التسرّبُ الحقيقيّ يوماً
     * بالعادة نفسِها. فتُطرح البصماتُ المُعتِمة قبل التأكيد: ما بقي نصُّ الصفحة
     * لا هويّاتُها. والقيمةُ المحجوبةُ حين تتسرّب تتسرّب **نصّاً** لا داخلَ UUID،
     * فالحارسُ لا يفقد شيئاً — يُثبت ذلك وجهُ الاختبار الثاني في
     * `ScopeLeakAuditTest::test_the_masked_field_guard_still_sees_the_number_when_it_is_not_masked`.
     */
    /**
     * **جسمُ الطلبِ كما يُرسَل لا كما بُنيَ.**
     *
     * ── **المصيدةُ التي يُغلقها هذا المُساعِد** ──
     *
     * حمولاتُ البوّابةِ تحمل **خرائطَ حرّةً** تُبنى كائناتٍ في الشيفرة، لأنّ
     * العقدَ يرفض `[]` ويقبل `{}` — وفي PHP لا فرقَ بينهما. و`$req->data()`
     * تُعيد ما **بُنيَ** (فيه `stdClass`) لا ما **يُرسَل** (نصُّ JSON):
     * فيسقط `$req->data()['litellm_params']['model']` بـ«لا يمكن استعمالُ
     * كائنٍ مصفوفةً»، أو — وهو الأسوأ — **يمرّ تأكيدٌ على شكلٍ غيرِ الذي
     * يبلغ الشبكةَ**.
     *
     * فالتأكيدُ يقع على **المتنِ الخامِّ** دائماً: هو وحدَه ما تراه البوّابة.
     */
    protected function sentBody(mixed $request): array
    {
        return (array) json_decode((string) $request->body(), true);
    }

    protected function assertMaskedValueAbsent(string $haystack, string $needle, string $message = ''): void
    {
        $this->assertStringNotContainsString($needle, static::withoutOpaqueIds($haystack), $message);
    }

    /** طرحُ البصماتِ المُعتِمة من مخرجٍ: معرّفاتُ UUID ورمزُ CSRF — لا محتوى */
    public static function withoutOpaqueIds(string $s): string
    {
        // UUID بأي حالةِ أحرف (وبلا حدودِ كلمةٍ: قد يقع داخل رابطٍ أو سمة)
        $s = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', 'OPAQUE-ID', $s);
        // رمزُ CSRF: في الوسم `<meta name="csrf-token" content="…">` وفي حقل `_token` المخفي
        $s = (string) preg_replace('/(name="(?:csrf-token|_token)"[^>]*?(?:content|value)=")[^"]*/i', '$1', $s);

        return $s;
    }

    /** ضبط إعداد نظام مع إسقاط خبيئة الإعدادات — للاختبارات */
    protected function hubSetting(string $key, string $value): void
    {
        \App\Models\Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        \Illuminate\Support\Facades\Cache::forget('settings:all');
    }

    /** أكّد صاحبُ الجلسة هويّتَه قبل قليل: ما يعتمد رسمياً يطلب ذلك */
    protected function identityConfirmed(): static
    {
        return $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    protected function seedCore(): void
    {
        // نظام ساعات العمل يُطفأ افتراضياً في الاختبارات — الحزمة تعمل بأي توقيت
        // فلا تتقلب النتائج بساعة الخادم. اختباراتُه تفعّله صراحةً بـhubSetting.
        $this->hubSetting('sec.hours_on', '0');
        // وتأكيدُ كلمة المرور قبل سكّ الاعتماد (v2.399) يُطفأ كذلك — اختباراتُه تفعّله صراحةً
        $this->hubSetting('security.stepup_credentials', '0');
        $this->hubSetting('security.stepup_ops', '0');       // v2.399 — اختباراتُه تفعّله صراحةً
        $this->hubSetting('ops.watchdog', '0');              // مفتاحُ الرجل الميّت — اختباراتُه تفعّله صراحةً
        // و«طلبٌ بطيء»: جهازٌ مزدحمٌ يجاوز الثانيةَ فيُكتب عطلٌ ويُشعَر المالكُ ويزيد الاستعلام، فيسقط اختبارٌ ليس عن
        // الوقت. اختباراتُه تضبط عتبتَها.
        $this->hubSetting('ops.slow_ms', '600000');
        $modules = array_keys(config('hub.modules'));
        $full = collect($modules)->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all();
        $edit = collect($modules)->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 0]])->all();
        $view = collect($modules)->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 0, 'e' => 0, 'd' => 0]])->all();

        $ownerRole = Role::create(['name' => 'مالك', 'is_owner' => true, 'scope' => 'all',
            'flags' => ['secrets' => 1, 'approve' => 1, 'users' => 1, 'audit' => 1, 'exp' => 1, 'monitor' => 1],
            'matrix' => $full]);
        $empRole = Role::create(['name' => 'موظف', 'scope' => 'all', 'flags' => [], 'matrix' => $edit]);
        $viewRole = Role::create(['name' => 'مشاهد', 'scope' => 'all', 'flags' => [], 'matrix' => $view]);

        $this->owner = User::create(['name' => 'المالك', 'email' => 'owner@test.local',
            'password' => 'Secret!2026x', 'role_id' => $ownerRole->id, 'status' => 'نشط',
            'password_changed_at' => now()]);
        $this->employee = User::create(['name' => 'موظفة', 'email' => 'emp@test.local',
            'password' => 'Secret!2026x', 'role_id' => $empRole->id, 'status' => 'نشط',
            'password_changed_at' => now()]);
        $this->viewer = User::create(['name' => 'مشاهد', 'email' => 'view@test.local',
            'password' => 'Secret!2026x', 'role_id' => $viewRole->id, 'status' => 'نشط',
            'password_changed_at' => now()]);
    }

    /** مفتاح API لمستخدم — يعيد النص الصريح */
    protected function apiToken(User $u, ?string $scopes = null, ?string $ips = null, $expires = null): string
    {
        $plain = 'lyn_' . \Illuminate\Support\Str::random(44);
        \App\Models\ApiToken::create([
            'user_id' => $u->id, 'name' => 'اختبار', 'token_hash' => hash('sha256', $plain),
            'scopes' => $scopes, 'allowed_ips' => $ips, 'expires_at' => $expires, 'created_at' => now(),
        ]);

        return $plain;
    }

    /** يؤكّد القيمَ والأنواعَ مفتاحاً مفتاحاً، ولا يؤكّد ترتيبَ المفاتيح: MySQL 8 يعيد ترتيبَها في عمود JSON. وترتيبُ القوائم يبقى */
    protected static function assertSameByKey(mixed $expected, mixed $actual, string $message = ''): void
    {
        self::assertSame(self::keysLikeMySql($expected), self::keysLikeMySql($actual), $message);
    }

    private static function keysLikeMySql(mixed $v): mixed
    {
        if (! is_array($v)) return $v;
        $v = array_map(self::keysLikeMySql(...), $v);
        if (! array_is_list($v)) uksort($v, static fn ($a, $b): int => [strlen((string) $a), (string) $a] <=> [strlen((string) $b), (string) $b]);

        return $v;
    }
}
