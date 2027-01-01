<?php

use Illuminate\Support\Facades\Schedule;

/*
| الأتمتة اليومية: توليد المتكررات + تقييم قواعد التنبيه.
| يتطلب cron واحداً على السيرفر:
|   * * * * * cd /path/to/hub && php artisan schedule:run >> /dev/null 2>&1
*/
/*
| withoutOverlapping على كل أمرٍ كاتب: تشغيلٌ يدويّ أثناء الكرون، أو تشغيلةٌ
| بطيئة تتجاوز التالية، كانا يجعلان خطوتَي التوليد تقرآن الصفوف نفسها وتكتبان —
| فواتير وإشعاراتٌ وصادرٌ مكرّر. المزلاج يمنع التداخل على نفس العقدة (وonOneServer
| يُضاف عند تعدّد العُقد). القراءة المحضة (uptime) لا تحتاجه لكنه لا يضرّها.
| ومزلاجٌ بلا مدّةٍ يبقى ٢٤ ساعة إن قُتل التشغيل (v2.399): مدّةٌ صريحة — ٢٠ دقيقةً
| لمهامّ الخمس دقائق و٤ ساعاتٍ لليوميّة — فلا يُحبَس الصادرُ يوماً كاملاً.
*/
Schedule::command('hub:automation')->dailyAt('06:00')->withoutOverlapping(240)
    ->onFailure(fn () => hub_schedule_failed('hub:automation', 'QUEUE', 'ERROR'));
Schedule::command('hub:outbox')->everyFiveMinutes()->withoutOverlapping(20)
    ->onFailure(fn () => hub_schedule_failed('hub:outbox', 'QUEUE', 'ERROR'));
/*
| ملخّصُ تقارير المشروع **كلَّ ساعة** حين يختاره المالك (`reports.project_digest_frequency=hourly`) — وإلّا
| فهو خطوةٌ في hub:automation اليوميّة. `when` يُقرأ عند كلِّ دقّةٍ لا عند الإقلاع: تغييرُ الإعداد يسري فوراً،
| ومطفأٌ أو يوميٌّ ⇒ لا يجري. والجولةُ نفسُها تزايديّة: لا جديد ⇒ لا نداء.
*/
Schedule::command('hub:report-digest')->hourly()->withoutOverlapping(50)
    ->when(fn () => \App\Support\Ai\Reports\ProjectReportDigest::hourly() && \App\Support\Ai\Reports\ProjectReportDigest::enabled())
    ->onFailure(fn () => hub_schedule_failed('hub:report-digest', 'QUEUE', 'ERROR'));
/*
| المتابِع (docs/ai-hub/47 §العمود ب) — مرّتين في ساعات العمل حين يُفعَّل: استخراجٌ وإغلاقٌ بالدليل وسؤال.
| سؤالان في اليوم على الأكثر لكلِّ موظّف — والجدولةُ مرّتان فلا يتجاوزهما.
*/
Schedule::command('hub:followup')->dailyAt('10:05')->withoutOverlapping(60)
    ->when(fn () => \App\Support\Ai\FollowUp\FollowUp::enabled())
    ->onFailure(fn () => hub_schedule_failed('hub:followup', 'QUEUE', 'ERROR'));
Schedule::command('hub:followup')->dailyAt('14:05')->withoutOverlapping(60)
    ->when(fn () => \App\Support\Ai\FollowUp\FollowUp::enabled())
    ->onFailure(fn () => hub_schedule_failed('hub:followup', 'QUEUE', 'ERROR'));
// موجزُ الأسبوع للمالك (docs/ai-hub/47 §العمود و) — صباحَ الأحد، أوّلَ أسبوع العمل
Schedule::command('hub:exec-brief')->weeklyOn(0, '07:40')->withoutOverlapping(60)
    ->when(fn () => \App\Support\Ai\Brief\ExecBrief::enabled())
    ->onFailure(fn () => hub_schedule_failed('hub:exec-brief', 'QUEUE', 'ERROR'));
// ما حُفظ قبل وصل فاحص الملفات، وما مضى على فحصه شهر. بلا فاحصٍ لا يفعل شيئاً
Schedule::command('hub:scan-files')->dailyAt('02:20')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:scan-files', 'QUEUE', 'ERROR'));
// ما حُفظ قبل تشغيل الختم، وما عُمّي بمفتاحٍ سابق: لمن لا طرفيةَ له على خادمه. ويفشل ما دام شيءٌ لم يُنقل
Schedule::command('hub:seal-files --write')->dailyAt('02:52')->withoutOverlapping(240)
    ->when(fn () => \App\Support\Documents\Sealing\Sealing::on())
    ->onFailure(fn () => hub_schedule_failed('hub:seal-files', 'SECURITY', 'ERROR'));
// وبلا مفتاحٍ سابقٍ مذكورٍ لا يكتب، ويعدّ ما لا يفتحه القائم. وذلك يقوله مركزُ الأمان، فلا إنذارَ كلَّ ليلة
Schedule::command('hub:rekey --write')->dailyAt('03:12')->withoutOverlapping(240)
    ->onFailure(function () {
        if (\App\Support\Security\KeyRotation::hasOlderKey()) hub_schedule_failed('hub:rekey', 'SECURITY', 'ERROR');
    });
Schedule::command('hub:backup')->dailyAt('03:30')->withoutOverlapping(240)
    ->onFailure(fn () => hub_schedule_failed('hub:backup', 'QUEUE', 'HIGH'));
Schedule::command('hub:digest')->weeklyOn(6, '07:00')->withoutOverlapping(240)   // تقرير تنفيذي أسبوعي (السبت ٧ صباحاً)
    ->onFailure(fn () => hub_schedule_failed('hub:digest', 'QUEUE', 'ERROR'));
Schedule::command('hub:metrics-snapshot')->dailyAt('23:45')->withoutOverlapping(240)   // لقطة الأرقام المتحرّكة قبل انقضاء اليوم
    ->onFailure(fn () => hub_schedule_failed('hub:metrics-snapshot', 'QUEUE', 'ERROR'));
Schedule::command('hub:uptime-check')->everyFiveMinutes()->withoutOverlapping(20)      // فحص حيّ للسيرفرات والمواقع المراقَبة
    ->onFailure(fn () => hub_schedule_failed('hub:uptime-check', 'QUEUE', 'ERROR'));
Schedule::command('hub:quality-snapshot')->dailyAt('23:50')->withoutOverlapping(240)   // درجة جودة البيانات — بها يُقاس ما أُصلح
    ->onFailure(fn () => hub_schedule_failed('hub:quality-snapshot', 'QUEUE', 'ERROR'));
/*
| **وفاحصُ سلسلة التدقيق** (v2.336): كان الفاحصُ الوحيدُ لضمانِ عدم العبث بلا
| جدولةٍ ولا زرّ — يُرشَد إليه بسطر طرفيةٍ لا يملكها صاحبُ استضافةٍ مشتركة.
| فالسلسلةُ مختومةٌ ولا يفحصها شيء، والعبثُ يبقى غيرَ مكتشَفٍ إلى أن يخطر
| لأحدٍ أن يسأل — وهو ما لا يقع. أسبوعيّاً قبل الفجر، وزرٌّ في مركز التشغيل.
*/
$auditT0 = null;   // (WP-2.3) يلتقطه before ويقرؤه onSuccess — الإغلاقان يتشاركان المرجع
Schedule::command('hub:audit-verify')->weeklyOn(0, '04:30')->withoutOverlapping(240)
    ->before(function () use (&$auditT0) { $auditT0 = microtime(true); })
    // نبضةُ الفاحص من المجدول نفسِه: نجاحٌ أو فشلٌ يُقرأ في نموذج الصحّة (v2.399)،
    // وبمدّتها الحقيقية (WP-2.3) — فاتّجاهُ مدّة الفحص يُرسم في جدول المجدولات
    ->onSuccess(function () use (&$auditT0) {
        \App\Support\Ops\Health::beat('audit', $auditT0 !== null ? (int) round((microtime(true) - $auditT0) * 1000) : null);
    })
    ->onFailure(fn () => hub_schedule_failed('hub:audit-verify', 'SECURITY', 'HIGH'));   // نبضة fail + خطأ + حادثة أمنية

// ── Control Plane: Phase 2 ──
/*
| لقطةُ التشغيل (WP-2.3): كلَّ ٥ دقائق تُكتب رتبةُ الجاهزية وموارد الخادم في
| metric_points — رخيصةٌ عمداً (critic #38)، والعدّاداتُ الثقيلةُ يوميّاً خلف حارس.
| مفتاحُ نبضتها 'ops' وقائمةُ اشتقاق hub_schedule_failed (طور ١، لا تُحرَّر هنا)
| لا تعرفه — فتُكتب نتيجةُ الفشل تحت المفتاح الصحيح صراحةً كي يراها نموذجُ الصحّة.
*/
// حجوزاتُ ميزانيّةِ الذكاء التي مات مسارُها: يُفرَج عنها بعد مهلتها بدقائق لا عند فجر الغد
Schedule::command('hub:ai-holds')->everyFiveMinutes()->withoutOverlapping(20)
    ->onFailure(fn () => hub_schedule_failed('hub:ai-holds', 'QUEUE', 'ERROR'));
// كلفةُ نداءٍ لم تصل مع جوابه (مهلةٌ أو مسارٌ مات) تُقرأ من سجلِّ إنفاق البوّابة — ولا اتّصالَ إن لم ينتظرها نداء
Schedule::command('hub:ai-bills')->hourlyAt(20)->withoutOverlapping(20)
    ->onFailure(fn () => hub_schedule_failed('hub:ai-bills', 'QUEUE', 'ERROR'));
// عملُ الموظفين الرقميين: خطوةً خطوةً بعقد إيجار (`Ai\Workforce\Runner`) — لا عمل بلا قدرةٍ مفعَّلةٍ وشروطٍ معتمدة
Schedule::command('hub:workforce')->everyMinute()->withoutOverlapping(20)
    ->onFailure(fn () => hub_schedule_failed('hub:workforce', 'QUEUE', 'ERROR'));
Schedule::command('hub:ops-snapshot')->everyFiveMinutes()->withoutOverlapping(20)
    ->onFailure(function () {
        hub_schedule_failed('hub:ops-snapshot', 'QUEUE', 'ERROR');
        try {
            \App\Models\Setting::updateOrCreate(['key' => 'heartbeat.ops.meta'],
                ['value' => ['ms' => null, 'result' => 'fail', 'note' => 'فشل التشغيل المجدول', 'at' => now()->toIso8601String()]]);
            \Illuminate\Support\Facades\Cache::forget('settings:all');
        } catch (\Throwable $e) {
        }
    });

// ── Control Plane: Phase 4 ──
/*
| لقطةُ الوضعية الأمنية اليومية (WP-4.2): درجةُ SecurityPosture واتجاهُها في
| metric_points ثم تسويةُ النتائج (security_findings). قبل منتصف الليل بثلثِ
| ساعةٍ كي تلحق باليوم الذي تقيسه. مفتاحُ نبضتها 'security' وقائمةُ اشتقاق
| hub_schedule_failed (طور ١، لا تُحرَّر هنا) لا تعرفه — فتُكتب نتيجةُ الفشل
| تحت المفتاح الصحيح صراحةً كي يراها نموذجُ الصحّة (نمطُ hub:ops-snapshot نفسُه).
*/
Schedule::command('hub:security-snapshot')->dailyAt('23:40')->withoutOverlapping(240)
    ->onFailure(function () {
        hub_schedule_failed('hub:security-snapshot', 'SECURITY', 'ERROR');
        try {
            \App\Models\Setting::updateOrCreate(['key' => 'heartbeat.security.meta'],
                ['value' => ['ms' => null, 'result' => 'fail', 'note' => 'فشل التشغيل المجدول', 'at' => now()->toIso8601String()]]);
            \Illuminate\Support\Facades\Cache::forget('settings:all');
        } catch (\Throwable $e) {
        }
    });

// ── Control Plane: Phase 6 ──
/*
| تقييمُ التنبيهات النافذية (WP-6.3 · §9.1/§3.9): كلَّ ٥ دقائق تُقيَّم قواعدُ
| «X خلال Y دقيقة» وتُكشف الحوادثُ التشغيلية (ops:*) ببصماتها. مفتاحُ نبضته
| 'alerts' وقائمةُ اشتقاق hub_schedule_failed (طور ١، لا تُحرَّر هنا) لا تعرفه —
| فتُكتب نتيجةُ الفشل تحت المفتاح الصحيح صراحةً كي يراها نموذجُ الصحّة
| (نمطُ hub:ops-snapshot نفسُه).
*/
Schedule::command('hub:alerts-evaluate')->everyFiveMinutes()->withoutOverlapping(20)
    ->onFailure(function () {
        hub_schedule_failed('hub:alerts-evaluate', 'QUEUE', 'ERROR');
        try {
            \App\Models\Setting::updateOrCreate(['key' => 'heartbeat.alerts.meta'],
                ['value' => ['ms' => null, 'result' => 'fail', 'note' => 'فشل التشغيل المجدول', 'at' => now()->toIso8601String()]]);
            \Illuminate\Support\Facades\Cache::forget('settings:all');
        } catch (\Throwable $e) {
        }
    });

// ── دمج Premier: المصادر ──
/*
| استيرادُ مبيعات أودو: أربعُ دقائقَ على الأكثر كلَّ ربع ساعة، ويستأنف من مؤشّره المحفوظ. بلا شركةٍ مفعَّلة
| (`CompanyFeatures`) لا ينادي أودو أصلاً، ويبقى ينبض كي تُعرف حالُ الجدولة. ومفتاحُ نبضته `odoo-sync` هو ما
| تشتقّه `hub_schedule_failed` من اسم الأمر.
*/
Schedule::command('hub:odoo-sync')->everyFifteenMinutes()->withoutOverlapping(20)
    ->onFailure(fn () => hub_schedule_failed('hub:odoo-sync', 'QUEUE', 'ERROR'));
// مقارنةُ شهورٍ مغلقةٍ بما يقوله أودو: قبل دوام القارئ، وثلاثُ دقائقَ على الأكثر، وما بقي في الغد
Schedule::command('hub:odoo-check')->dailyAt('05:40')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:odoo-check', 'QUEUE', 'ERROR'));
// بعد أن يكتمل استيرادُ أمسِ كلِّه (`SalesWatch`)
Schedule::command('hub:sales-watch')->dailyAt('08:10')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:sales-watch', 'QUEUE', 'ERROR'));
Schedule::command('hub:books-watch')->dailyAt('08:20')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:books-watch', 'QUEUE', 'ERROR'));
// بعد رصد الدفاتر: فحوصُها كلُّها سنةً سنة، وخمسُ دقائقَ للشركة على الأكثر، وما بقي في الغد
Schedule::command('hub:books-audit')->dailyAt('08:30')->withoutOverlapping(120)
    ->onFailure(fn () => hub_schedule_failed('hub:books-audit', 'QUEUE', 'ERROR'));
// بعد رصد المبيعات: يقرأ المخزونَ والمشتريات التي اكتمل استيرادُها حتى أمس
Schedule::command('hub:commerce-watch')->dailyAt('08:25')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:commerce-watch', 'QUEUE', 'ERROR'));
// التقاريرُ المجدولة وملفّاتُها: الدورُ يحين بساعته، وصفُّ الإرسال فريدٌ فتشغيلان إرسالٌ واحد
Schedule::command('hub:reports')->everyMinute()->withoutOverlapping(10)
    ->onFailure(fn () => hub_schedule_failed('hub:reports', 'QUEUE', 'ERROR'));
Schedule::command('hub:plan-watch')->dailyAt('08:35')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:plan-watch', 'QUEUE', 'ERROR'));
Schedule::command('hub:presence-watch')->cron('3-59/10 * * * *')->withoutOverlapping(20)   // بعد فحص المواقع بدقائق
    ->onFailure(fn () => hub_schedule_failed('hub:presence-watch', 'QUEUE', 'ERROR'));
Schedule::command('hub:page-watch')->hourlyAt(37)->withoutOverlapping(30)
    ->onFailure(fn () => hub_schedule_failed('hub:page-watch', 'QUEUE', 'ERROR'));
// إحصاءاتٌ رسميةٌ طلبها الناسُ لبلاد أسواقهم: تعمل حيث أذن المالكُ بالموقع
Schedule::command('hub:official-numbers')->hourlyAt(48)->withoutOverlapping(30)
    ->onFailure(fn () => hub_schedule_failed('hub:official-numbers', 'QUEUE', 'ERROR'));
// تسجيلٌ صوتيٌّ مات طلبُه قبل أن يمحوه
Schedule::command('hub:voice-sweep')->hourlyAt(9)->withoutOverlapping(20)
    ->onFailure(fn () => hub_schedule_failed('hub:voice-sweep', 'QUEUE', 'ERROR'));
Schedule::command('hub:law-sources')->hourlyAt(47)->withoutOverlapping(30)
    ->onFailure(fn () => hub_schedule_failed('hub:law-sources', 'QUEUE', 'ERROR'));
Schedule::command('hub:strategy-watch')->dailyAt('08:25')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:strategy-watch', 'QUEUE', 'ERROR'));
Schedule::command('hub:compliance-watch')->dailyAt('08:45')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:compliance-watch', 'QUEUE', 'ERROR'));
// بعد رصد الدفاتر: يقرأ ما اكتمل حتى أمس ويتوقع منه
Schedule::command('hub:outlook-watch')->dailyAt('08:50')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:outlook-watch', 'QUEUE', 'ERROR'));
// حقائقُ المصادر التي انتهت مدّةُ حفظها: لا يعمل إلا حيث اختار المالكُ مدّة
Schedule::command('hub:fabric-clear')->dailyAt('03:52')->withoutOverlapping(60)
    ->when(fn () => \App\Support\Fabric\Keep\Clearing::due() !== [])
    ->onFailure(fn () => hub_schedule_failed('hub:fabric-clear', 'QUEUE', 'ERROR'));
// ما هو شيءٌ واحدٌ بين المتاجر وأودو: ما جدّ من الطلبات كلَّ ساعة، والكلُّ ليلاً بعد استيراد الليل. ولا يعمل بلا مصدرٍ مفعَّل، ونبضةُ الساعة غيرُ نبضة الليل فلا تمحو تعذُّرَه
Schedule::command('hub:fabric-match --new')->hourlyAt(17)->withoutOverlapping(20)
    ->when(fn () => \App\Support\Fabric\Identity\Matcher::due() !== [])
    ->onFailure(fn () => hub_schedule_failed('hub:fabric-match-new', 'QUEUE', 'ERROR'));
Schedule::command('hub:fabric-match')->dailyAt('04:24')->withoutOverlapping(60)
    ->when(fn () => \App\Support\Fabric\Identity\Matcher::due() !== [])
    ->onFailure(fn () => hub_schedule_failed('hub:fabric-match', 'QUEUE', 'ERROR'));
// ما لا يتّفق بينها، وتنبيهُ من يقرّر: بعد الربط بعشر دقائق، فيُقارَن ما رُبط. والليلةُ تعيد النظرَ في أربعة أشهرٍ وفي كلِّ ما لم يُغلق
Schedule::command('hub:fabric-reconcile --new')->hourlyAt(27)->withoutOverlapping(20)
    ->when(fn () => \App\Support\Fabric\Reconcile\Reconciling::due() !== [] || \App\Support\Fabric\Reconcile\ReviewWatch::isDue())
    ->onFailure(fn () => hub_schedule_failed('hub:fabric-reconcile-new', 'QUEUE', 'ERROR'));
Schedule::command('hub:fabric-reconcile')->dailyAt('04:50')->withoutOverlapping(60)
    ->when(fn () => \App\Support\Fabric\Reconcile\Reconciling::due() !== [])
    ->onFailure(fn () => hub_schedule_failed('hub:fabric-reconcile', 'QUEUE', 'ERROR'));
// قراءةُ مصادر الشركات (`Connect\Runs\Shift`): شرائحُ بإيجارٍ ومؤشّر، ولا شريحةَ بعد الثانية ٣٥. وبلا شركةٍ مفعَّلةٍ ينبض فقط
Schedule::command('hub:connect')->everyMinute()->withoutOverlapping(10)
    ->onFailure(fn () => hub_schedule_failed('hub:connect', 'QUEUE', 'ERROR'));
// ملفّاتُ المصادر التي لم يتّسع لها طلبُ صاحبها (`Connect\Files\Takes`): تُكمَل من حيث بلغت، ويُمحى ما انتهى وقتُه منها
Schedule::command('hub:connect-files')->everyMinute()->withoutOverlapping(10)
    ->onFailure(fn () => hub_schedule_failed('hub:connect-files', 'QUEUE', 'ERROR'));
// قياسُ النماذج: دفعةُ أسئلةٍ من الجولةِ التي بدأها المالك، ولا شيءَ بلا جولة. آخرَ القائمة لأنّ دفعتَه تأخذ دقائق فلا تؤخّر ما سواها
Schedule::command('hub:ai-benchmark')->everyFiveMinutes()->withoutOverlapping(20)
    ->onFailure(fn () => hub_schedule_failed('hub:ai-benchmark', 'QUEUE', 'ERROR'));
// آخرَ الرصد: يقرأ الدفاترَ والمبيعاتِ والمشترياتِ التي اكتمل استيرادُها حتى أمس
Schedule::command('hub:changes-watch')->dailyAt('08:55')->withoutOverlapping(60)
    ->onFailure(fn () => hub_schedule_failed('hub:changes-watch', 'QUEUE', 'ERROR'));
