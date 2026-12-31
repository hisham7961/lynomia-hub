<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        /*
         * **منفذُ التوليدِ يُختار بحالةِ النظامِ لا بسطرٍ يُحرَّر** (جاهزيّةُ الإنتاج).
         *
         * كان هنا ربطٌ ثابتٌ بمولِّدٍ فارغ، وكان «التشغيلُ الحقيقيُّ» يعني
         * **تعديلَ هذا السطرِ ودفعةً ونشراً**. والمطلوبُ أن يُشغّله المالكُ من
         * مركزِ الذكاء وحدَه — فصار القرارُ إلى `AskGeneratorFactory` يقرأ
         * جاهزيّةَ البوّابةِ والغرضِ والقدرةِ حيّةً عند كلِّ طلب.
         *
         * **وربطٌ جديدٌ لكلِّ استدعاءٍ لا مفردةٌ مشتركة**: المولِّدُ الحيُّ يحمل
         * حالةَ طلبٍ واحد (رحلةُ التوجيهِ وعدُّ النداءاتِ وأزواجُ الرسائل)،
         * ومشاركتُها بين طلبين تُسرّب حوارَ سائلٍ إلى آخر.
         *
         * **وفي الاختبارِ يبقى الفارغُ دائماً** ما لم يُحقَن مولِّدٌ صراحةً:
         * فحزمةٌ تُهيّئ البوّابةَ لغرضٍ آخرَ لا تطرق منفذاً من حيث لا تدري.
         * وقرارُ المصنعِ نفسُه مقيسٌ مباشرةً، فلا فرعَ يفلت من القياس.
         */
        $this->app->bind(\App\Contracts\AskGenerator::class, static function ($app) {
            return $app->runningUnitTests()
                ? new \App\Support\Ai\Ask\NullAskGenerator()
                : \App\Support\Ai\Ask\AskGeneratorFactory::make();
        });

        // القرصُ الخاصّ: يختم المستندات على القرص إن شُغّل الختم، ويقرأ المختومَ والمقروء
        $this->callAfterResolving('filesystem', fn ($files) => $files->extend('sealed', \App\Support\Documents\Sealing\SealedDisk::build(...)));
        // منحُ الشركات المؤرَّخة: تُقرأ مرّةً في الطلب، وتُنسى مع كلِّ طلبٍ وكلِّ عملٍ في الطابور
        $this->app->scoped(\App\Support\Access\CompanyGrants::class);
        $this->app->scoped(\App\Support\Access\OneCompany::class);
        $this->app->scoped(\App\Support\Access\CompanyAuthority::class);
        // وتفضيلاتُ من تصلهم الإشعارات كذلك
        $this->app->scoped(\App\Support\Collaboration\NotificationChannels::class);
        // وما عُرض من سجلّاتٍ يُسجَّل من قرأها، حتى يكتمل الردّ
        $this->app->scoped('hub.record_reads', fn () => (object) ['on' => null, 'seen' => []]);

        // حداثةُ مرآة المصادر للمؤشّرات
        $this->app->bind(\App\Support\Metrics\SourceFreshness::class, \App\Support\Metrics\MirrorSourceFreshness::class);

        // «ليش انخفضت المبيعات؟» يجيب من الحساب نفسِه الذي تعرضه الشاشةُ ويقيس به الراصد
        $this->app->bind(\App\Support\Ai\Ask\Tools\SalesComparison::class, fn () => new class implements \App\Support\Ai\Ask\Tools\SalesComparison {
            public function compare(\App\Models\User $u, array $question): array
            {
                return \App\Support\Metrics\SalesMetrics::compare($u, new \App\Support\Metrics\SalesQuestion(...$question))->toArray();
            }
        });
    }

    public function boot(): void
    {
        /*
         * **حارسُ القاعدة**: الأمرُ الهادم يُحجَب بأمرٍ يحمل اسمَه نفسه فيحلّ
         * محلَّه — فالشيفرةُ الهادمة **لا تُحمَّل أصلاً**. وهذا أوثق من اعتراض
         * حدثٍ قد لا يُطلَق في كل مسار. والإذنُ الصريح يرفع الحجب فيعود الأصل.
         */
        // تُستثنى الحزمةُ نفسها: أداةُ الاختبار تُعيد بناء قاعدةٍ مؤقتة بحقّ،
        // ولا بياناتٍ فيها تُفقد. والاختبارُ الذي يفحص الحاجز يستدعيه صراحةً.
        if (! $this->app->runningUnitTests()) \App\Support\Ops\SchemaGuard::shield();

        // دلالةُ القراءة القافلة التي بُنيت عليها حرّاسُ التزامن — على MariaDB 11 أيضاً
        // (قبل أوّل استعلام: `setting()` أدناه أوّلُ من يفتح الاتّصال)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class,
            fn ($e) => \App\Support\Ops\SnapshotIsolation::apply($e->connection));
        foreach (\Illuminate\Support\Facades\DB::getConnections() as $c) \App\Support\Ops\SnapshotIsolation::apply($c);

        // قيودُ القراءة تُكتب بعد أن يكتمل الردُّ وقبل أن يُرسل: لا تُسجَّل صفحةٌ سقطت، ولا يخرج سجلٌّ بلا قيد
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class,
            fn ($e) => \App\Support\Access\RecordReads::settle($e->response));

        // عملُ الطابور لا يعمل باسم أحد: لا يبقى فيه من دخل قبله. وما يُنفَّذ في الطلب نفسِه (sync) يبقى باسم صاحبه، فلا بابَ به
        \Illuminate\Support\Facades\Queue::before(fn ($e) => $e->connectionName === 'sync' ? null : \Illuminate\Support\Facades\Auth::forgetUser());

        // خريطةُ الأعمدة المخبوءة تُفرَّغ مع كلِّ DDL ومع نهاية الهجرات (PERF-05) — لا تكذب بعد migrate
        \App\Support\Platform\SchemaCache::register();
        \App\Support\Finance\Closing\PeriodLock::register();

        // `@cspNonce` ⇐ `nonce="…"` بـnonce هذا الطلب (بند الدَّين #12 · FE-03): كلُّ
        // `<script>` مضمَّنٍ في قالبٍ يحمله، وإلا حجبته السياسةُ المفروضة. والمصدرُ
        // واحد (`ContentSecurity::nonce()`) فما يطبعه القالب هو ما تكتبه الترويسة.
        \Illuminate\Support\Facades\Blade::directive('cspNonce',
            fn () => '<?php echo \'nonce="\' . e(\App\Support\Security\ContentSecurity::nonce()) . \'"\'; ?>');

        // `@money($مبلغ, $عملة, $لماذا؟)` ⇐ الرقمُ بمنازل عملته معزولَ الاتجاه، والمجهولُ بسببه لا صفراً (`Money\Figure`)
        \Illuminate\Support\Facades\Blade::directive('money',
            fn (string $e) => "<?php echo \\App\\Support\\Money\\Figure::amount({$e})->toHtml(); ?>");
        // `@card(…)` بالوسائط نفسِها، للبطاقة وحدَها: المبلغُ مختصراً وكاملُه تحته
        \Illuminate\Support\Facades\Blade::directive('card',
            fn (string $e) => "<?php echo \\App\\Support\\Money\\Figure::amount({$e})->card()->toHtml(); ?>");

        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // مدة الجلسة من إعدادات النظام (بدون مبرمج) — محصّن قبل تجهيز القاعدة
        try {
            if ($min = (int) setting('auth.session_min', 0)) {
                config(['session.lifetime' => max(5, $min)]);
            }
        } catch (\Throwable $e) {
        }

        // «قبل اليوم» لا «قبل today» في رسائل التحقّق كلِّها
        \App\Support\Platform\DateWords::register();

        // بريد SMTP من حقول مركز المراسلة — تغلب .env إن مُلئت، محصّنة مثلها
        \App\Support\Platform\MailSettings::apply();

        /*
         * حدُّ معدّل API: ١٢٠ بالدقيقة لكل مفتاح — **وسقفٌ للعنوان لا يُفلَت منه**.
         *
         * الفرزُ بالرمز وحده كان يُلغي الحدَّ عمليّاً: الرمزُ نصٌّ يرسله الطالب،
         * فيُدوّره كل ١٢٠ طلباً ويبدأ حصّةً جديدة بلا نهاية. والرمزُ الباطل يُردّ
         * بـ401 لكن بعد إقلاعِ الإطار واستعلامِ قاعدةٍ للتحقق منه — فالطوفانُ
         * يبلغ القاعدةَ بلا سقف. السقفُ الثاني مفروزٌ بما **لا** يملكه الطالب.
         */
        RateLimiter::for('api', function ($request) {
            $tok = (string) $request->bearerToken();
            $limits = [Limit::perMinute(300)->by('api-ip:' . $request->ip())];
            if ($tok !== '') $limits[] = Limit::perMinute(120)->by('api-key:' . hash('sha256', $tok));

            return $limits;
        });

        /*
         * (الجولة 1 · F35) **خانقُ الدخول بالبريد والعنوان معاً.**
         *
         * كان `throttle:10,1` بالعنوان وحدَه — فمكتبٌ كاملٌ خلف NAT واحدٍ
         * (محاكاةُ البشر: وكيلان اصطدما بـ٤٢٩ بعد دخولَين) يتقاسم حصّةً واحدة،
         * ودورةُ فريقٍ صباحيّةٌ تستنفدها قبل ثالثِ زميل. الفرزُ الآن على
         * (بريد، عنوان): عشرُ محاولاتٍ بالدقيقة لكلِّ حسابٍ من كلِّ عنوان —
         * كبحُ التخمين على الحسابِ الواحدِ باقٍ بكامله، وقفلُ الحساب
         * (`AccountLockout`) فوقَه. وسقفٌ ثانٍ أوسعُ على العنوان وحدَه يصدّ
         * إغراقاً يدوّر البريدَ في كل طلب — الحمايةُ تُعاد فرزاً لا تُطفأ.
         */
        RateLimiter::for('login', function ($request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(10)->by('login:' . sha1($email) . '|' . $request->ip()),
                Limit::perMinute(60)->by('login-ip:' . $request->ip()),
            ];
        });

        // (بندُ الدَّين #15 · AUTH-09) الاستعادةُ الذاتيّة: سقفٌ على البريد نفسِه (وُجد أم لم
        // يوجد — فالسقفُ لا يصير أوراكلَ تعداد) يمنع إغراقَ صندوقِ ضحيّةٍ بالروابط،
        // وسقفٌ على العنوان يصدّ المسحَ على قوائم بريد. والوسيطُ يقع قبل المتحكّم.
        RateLimiter::for('password-reset', function ($request) {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return [
                Limit::perHour(5)->by('pwreset:' . sha1($email)),
                Limit::perMinute(5)->by('pwreset-ip:' . $request->ip()),
            ];
        });

        /**
         * ختمُ تغيّر الجداول: كل كتابةٍ ترفع عدّاد جدولها، ومفاتيح الشاشات
         * المحسوبة تحمل الختم — فتُبطَل خبيئتُها لحظةَ تتغيّر بياناتها لا بعد
         * مهلتها. بلا هذا تعرض الشاشة رقماً قديماً فيُعاد التعديل ظنّاً أنه ضاع.
         */
        foreach (['eloquent.saved: *', 'eloquent.deleted: *', 'eloquent.restored: *'] as $ev) {
            Event::listen($ev, function ($event, $payload) {
                $m = is_array($payload) ? ($payload[0] ?? null) : $payload;
                if ($m instanceof \Illuminate\Database\Eloquent\Model) hub_data_bump($m->getTable());
            });
        }

        // كلُّ حفظٍ يعتمد سجلاً يسأل من هو، من أيِّ بابٍ جاء، حين يُشغَّل `approval.stepup`
        \App\Support\Platform\Approvals\ApprovingWrite::watch();

        /** صلاحية وحدة: Gate::allows('mod', [$moduleKey, 'v|a|e|d']) — المالك مسموح له كل شيء */
        Gate::define('mod', function (User $user, string $module, string $op = 'v') {
            return hub_can($user, $module, $op);
        });
    }
}
