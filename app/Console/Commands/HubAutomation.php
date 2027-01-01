<?php

namespace App\Console\Commands;

use App\Models\AlertRule;
use App\Models\FinDocument;
use App\Models\HubNotification;
use App\Models\OutboxMessage;
use App\Models\RecurringDoc;
use App\Models\User;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * محرك الأتمتة اليومي:
 *  1) المصروفات المتكررة: يولّد مستندات مالية عند حلول «التوليد القادم» ويُقدّم الموعد حسب الدورة.
 *  2) قواعد التنبيه: يقيّم القواعد المفعّلة وينشئ إشعارات داخلية + رسائل outbox (تلجرام/بريد) حسب القنوات.
 */
class HubAutomation extends Command
{
    protected $signature = 'hub:automation {--dry : عرض ما سيحدث دون كتابة}';

    /**
     * ختمُ الغياب ليوم أمس: يومُ عملٍ مجدولٌ بلا حضورٍ ولا إجازةٍ معتمدة =
     * غياب — **يختمه الكنسُ لا لحظةُ التقييم**، فمن سجّل متأخراً لم يُظلَم.
     * (غيابُ التقرير وحدَه ليس غياباً أبداً — حالتُه «حاضر — بلا تقرير».)
     */
    protected function workdayClose(): int
    {
        if ($this->dry || ! \Illuminate\Support\Facades\Schema::hasTable('attendance')) return 0;
        try {
            return \App\Support\Workforce\Workday::close();
        } catch (\Throwable $e) {
            report($e);
            return 0;
        }
    }
    /**
     * مصالحةُ تقارير الحضور (§52): شبكةُ أمانٍ يوميّةٌ فوق الاشتقاقِ الحيّ — تُشعِر
     * بالتقريرِ الناقصِ بعد المهلة مرّةً واحدةً (§39). معزولةُ الفشلِ كسائرِ الخطوات.
     */
    protected function reconcileReports(): int
    {
        if ($this->dry || ! \Illuminate\Support\Facades\Schema::hasTable('attendance')) return 0;
        try {
            // الأمرُ يطبع سطرَه المفصَّل؛ نعيد ٠/١ لعدّادِ السطرِ الملخَّص فقط
            return \Illuminate\Support\Facades\Artisan::call('attendance:reconcile-reports') === self::SUCCESS ? 1 : 0;
        } catch (\Throwable $e) {
            report($e);
            return 0;
        }
    }

    protected $description = 'توليد المستندات المتكررة وتقييم قواعد التنبيه';

    protected bool $dry = false;

    public function handle(): int
    {
        $t0 = microtime(true);
        $this->monitorUsers = null;   // ذاكرة المستلمين تصلح لتشغيلةٍ واحدة
        $this->dry = (bool) $this->option('dry');
        if ($this->dry) $this->warn('وضع المعاينة — لن يُكتب شيء');

        // استدراكُ ختمِ تدقيقٍ ضاع بعد الالتزام (AUD-07) — أوّلاً، معزولاً كسائر الخطوات
        if (! $this->dry) {
            try {
                \App\Models\AuditEntry::sealPending();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $g = $this->recurring();
        // عزلُ الفشل كسائر الخطوات (v2.399): قاعدةٌ واحدة ترمي كانت تُسقط التذكيرات والعقود والنبضة
        try {
            $a = $this->alertRules();
        } catch (\Throwable $e) {
            report($e);
            $a = ['hits' => 0, 'rules' => 0, 'esc' => 0, 'outbox' => 0];
        }
        $e = $this->esignReminders();
        $c = $this->contractsAuto();
        $b = $this->budgetsAuto();
        $o = $this->obligationsAuto();
        $p = $this->pruneNotifications();
        $k = $this->okrRefresh();
        $w = $this->workdayClose();
        $rr = $this->reconcileReports();
        $s = $this->signalsPrune();
        $m = $this->marginSnapshot();
        $au = $this->auditorRun();
        $br = $this->brainIndex();
        $rd = $this->reportDigest();
        $ci = $this->custodyInsights();
        $pf = $this->employeePerformance();
        $px = $this->proposalsExpire();
        $al = $this->approvalsLife();
        $ps = $this->projectSources();
        $pu = $this->understanding();
        $ki = $this->kpiInsights();
        $re = $this->requestEstimates();

        $this->info("المتكررات: {$g['docs']} مستند مولّد، {$g['manual']} تذكير يدوي · القواعد: {$a['hits']} تنبيه ({$a['rules']} قاعدة)، {$a['esc']} مُتصاعد، {$a['outbox']} رسالة صادرة · توقيعات: {$e} تذكير · عقود: {$c['expired']} انتهاء، {$c['drafts']} مسودة تجديد · ميزانيات: {$b} تنبيه · التزامات: {$o} متأخر · إشعارات: {$p} مُقلَّم · أهداف: {$k} محدَّث · حضور: {$w} غياب مختوم · تقارير: {$rr} تنبيهُ نقص · إشارات: {$s} تصرّفٌ يتيمٌ مُشذَّب · هوامش: {$m} لقطة · المدقّق: {$au['opened']} نتيجةٌ جديدة، {$au['resolved']} زال شرطُها · العقلُ الثاني: {$br} مقطعاً مُضمَّناً · ملخّصاتُ المشاريع: {$rd} محدَّثاً · تحليلُ العهد: {$ci} صنفاً · تقاريرُ الأداء: {$pf} مولَّداً · اقتراحاتٌ منتهية: {$px} · طلباتُ موافقةٍ انتهت مهلتُها: {$al['expired']}، تنتهي اليوم: {$al['today']} · مصادرُ المشاريع: {$ps['files']} ملفّاً و{$ps['sites']} موقعاً · ملفّاتُ الفهم: {$pu} مبنيّاً · تحليلُ المؤشّرات: {$ki} · تقديراتُ الطلبات: {$re}");

        if (! $this->dry) \App\Support\Ops\Health::beat('automation', (int) round((microtime(true) - $t0) * 1000));
        return self::SUCCESS;
    }

    /**
     * لقطةُ هامشِ المشاريع اليوميّة — بها وحدها يصير للهامش **تاريخ** (v2.398).
     *
     * `hub_project_pl` يحسب هامشَ اللحظة من الفواتير والساعات والسيرفرات، ولا يحفظ
     * شيئاً — فلا سبيلَ لقول «الهامشُ يتدهور» بلا سلسلةٍ زمنية. تُكتب نقطةٌ واحدةٌ
     * في اليوم لكلِّ مشروعٍ غيرِ مغلق في `metric_points` القائم (وحدة `projects`،
     * مقياس `pl_margin`، مصدر `auto`) — لا مخزنَ جديد، والمفتاحُ الفريد يُحدّث لا
     * يُكرّر إن أُعيد التشغيل في اليوم نفسه، والتقليمُ السنويّ أدناه يشمله.
     * مشروعٌ بلا إيرادٍ هامشُه `null` فلا يُكتب — «لا قياس» ليس صفراً.
     * تُقرأ في `hub_recommendations` (١٤: تدهورُ الهامش) — وفي سياق النظام بلا
     * مستخدمٍ فتكون النقطةُ واحدةً صادقةً للجميع، كما okrRefresh.
     */
    protected function marginSnapshot(): int
    {
        if ($this->dry || ! \Illuminate\Support\Facades\Schema::hasTable('metric_points')) return 0;
        try {
            $ids = DB::table('projects')->whereNull('deleted_at')
                ->where(fn ($w) => $w->whereNull('status')->orWhereNotIn('status', hub_closed_states()))
                ->orderBy('id')->pluck('id');
            $n = 0;
            $day = now()->startOfDay();
            foreach ($ids as $id) {
                $pl = hub_project_pl((string) $id, true);
                if (! $pl || ($pl['margin'] ?? null) === null) continue;
                hub_metric_put('projects', (string) $id, 'pl_margin', (float) $pl['margin'], $day, 'auto',
                    ['profit' => (float) ($pl['profit'] ?? 0), 'revenue' => (float) ($pl['revenue']['invoiced'] ?? 0)]);
                $n++;
            }

            return $n;
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * **المدقّق** (docs/ai-hub/46-ai-roadmap.md §٣) — خطوةٌ في الدورة اليوميّة لا أمرُ
     * جدولةٍ منفصل («لا أمرَ جدولةٍ لكلِّ مسح» — INTELLIGENCE_MAP). ومعزولُ الفشل كسائر
     * الخطوات: كاشفٌ يرمي لا يُسقط ما بعده، ولا يحلّ نتائجَه القائمة.
     *
     * @return array{opened: int, resolved: int}
     */
    /** العقلُ الثاني (المرحلة ٤): جولةُ فهرسةٍ إن كان مفعَّلاً — ومعزولُ الفشل كسائر الخطوات */
    protected function brainIndex(): int
    {
        try {
            // الجاهزيّةُ داخلَ الحارس: قاعدةُ العقل المستقلّة المتوقّفة لا تُسقط الجولةَ قبل نبضها
            if (! \App\Support\Ai\Brain\Brain::ready()) return 0;

            return (int) \App\Support\Ai\Brain\Brain::index($this->dry)['embedded'];
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * ملخّصُ تقارير المشروع (ProjectReportDigest): يحدّث ما فيه جديدٌ وحدَه — ومعزولُ الفشل كسائر الخطوات.
     * مطفأٌ ⇒ صفرٌ بلا نداء. **وبالتكرار الساعيّ** (`reports.project_digest_frequency=hourly`) يجدوله
     * `routes/console.php` كلَّ ساعة — فيُتخطّى هنا كي لا تجري جولتان في اليوم نفسِه على المشاريع نفسِها.
     */
    protected function reportDigest(): int
    {
        try {
            if (\App\Support\Ai\Reports\ProjectReportDigest::hourly()) return 0;
            if (! \App\Support\Ai\Reports\ProjectReportDigest::ready()) return 0;

            return (int) \App\Support\Ai\Reports\ProjectReportDigest::run($this->dry)['updated'];
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * تقريرُ أداء الموظّف (`EmployeePerformance`): الفترةُ المكتملةُ السابقةُ مرّةً، والجاريةُ مرّةً في اليوم
     * إن تغيّرت بصمتُها — ومعزولُ الفشل كسائر الخطوات. مطفأٌ ⇒ صفرٌ بلا نداء.
     */
    protected function employeePerformance(): int
    {
        try {
            if (! \App\Support\Ai\Reports\EmployeePerformance::ready()) return 0;

            return (int) \App\Support\Ai\Reports\EmployeePerformance::run($this->dry)['updated'];
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** تحليلُ الذكاء لأصناف العهد (`custody.ai_insights`): ما تغيّرت حقائقُه فقط — ومعزولُ الفشل */
    /** تقديرُ الطلبات الواردة ⇒ اقتراحات (docs/ai-hub/47 §العمود و) */
    protected function requestEstimates(): int
    {
        try {
            if (! \App\Support\Ai\Brief\RequestEstimator::enabled()) return 0;

            return (int) \App\Support\Ai\Brief\RequestEstimator::run($this->dry)['proposals'];
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** مؤشّراتٌ ذكيّة — تفسيرٌ وهدفٌ مقترح لما تغيّر أو مضى عليه أسبوع (docs/ai-hub/47 §العمود هـ) */
    protected function kpiInsights(): int
    {
        try {
            if (! \App\Support\Ai\Kpi\KpiInsights::enabled()) return 0;

            return (int) \App\Support\Ai\Kpi\KpiInsights::run($this->dry)['analysed'];
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** ملفُّ فهم المشروع واقتراحاتُه — لما تغيّرت مصادرُه أو مضى أسبوع (docs/ai-hub/47 §العمود ج) */
    protected function understanding(): int
    {
        try {
            if (! \App\Support\Ai\Understanding\ProjectUnderstanding::enabled()) return 0;

            return (int) \App\Support\Ai\Understanding\ProjectUnderstanding::run($this->dry)['built'];
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /** مصادرُ فهم المشروع: نصُّ الملفّات الجديدة ولقطاتُ المواقع التي فات أوانُها (docs/ai-hub/47 §العمود ج) */
    protected function projectSources(): array
    {
        try {
            return \App\Support\Ai\Sources\ProjectSources::run(null, $this->dry);
        } catch (\Throwable $e) {
            report($e);

            return ['files' => 0, 'sites' => 0, 'changed' => 0, 'errors' => 1];
        }
    }

    /** اقتراحاتُ الذكاء التي انتهى عمرُها بلا قرار تُغلق «منتهية» (docs/ai-hub/47 §العمود أ) */
    protected function proposalsExpire(): int
    {
        try {
            return \App\Support\Ai\Proposals\ProposalService::expire($this->dry);
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * طلباتُ الموافقة التي فاتت مهلتُها تُغلق ويُبلَّغ أصحابُها، وما ينتهي اليوم يُذكَّر به من ينتظر قرارَه.
     * بلا مهلةٍ مضبوطة (`approval.expire_days`) لا طلبَ له موعد، فلا شيء هنا.
     *
     * @return array{expired: int, today: int}
     */
    protected function approvalsLife(): array
    {
        try {
            return ['expired' => \App\Support\Platform\Approvals\ApprovalLife::expireDue($this->dry),
                'today' => \App\Support\Platform\Approvals\ApprovalLife::lastDay($this->dry)];
        } catch (\Throwable $e) {
            report($e);

            return ['expired' => 0, 'today' => 0];
        }
    }

    protected function custodyInsights(): int
    {
        try {
            if (! \App\Support\Assets\CustodyInsights::enabled()) return 0;

            return (int) \App\Support\Assets\CustodyInsights::run(null, $this->dry)['generated'];
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    protected function auditorRun(): array
    {
        try {
            $stats = \App\Support\Ai\Auditor\Auditor::run($this->dry);
        } catch (\Throwable $e) {
            report($e);

            return ['opened' => 0, 'resolved' => 0];
        }

        return [
            'opened' => array_sum(array_column($stats, 'opened')),
            'resolved' => $this->dry ? 0 : array_sum(array_column($stats, 'resolved')),
        ];
    }

    /**
     * تشذيبُ تصرّفاتِ الإشارات اليتيمة: إشارةٌ حُلَّت وزالت (لم تُرَ منذ مدّة) فلا
     * معنى لحالة تصرّفها. لا محرّكَ إشاراتٍ ثانٍ — الإشاراتُ تبقى محسوبةً حيّاً في
     * `hub_recommendations`/مركز الفعل، وتصلُ الملخّصَ اليوميّ عبر `hub:digest` أصلاً.
     */
    protected function signalsPrune(): int
    {
        if ($this->dry) return 0;
        try {
            return \App\Support\Insights\ActionCenter::prune();
        } catch (\Throwable $e) {
            report($e);

            return 0;
        }
    }

    /**
     * تثبيتُ قيم الأهداف من مصادرها — **في سياق النظام**.
     *
     * كانت الأعمدةُ المشتركة (`key_results.current_value` و`objectives.progress`)
     * تُكتب من فتح الشاشة، فيدهسها قارئٌ مقيَّد النطاق برقمِه الجزئيّ (v2.331).
     * والقراءةُ صارت لا تكتب — فالتثبيتُ يقع هنا بلا مستخدمٍ أصلاً: نطاقٌ كامل
     * ورقمٌ واحدٌ صادقٌ للجميع، مرةً في كل دورةِ أتمتة لا مع كل نقرة.
     */
    protected function okrRefresh(): int
    {
        if ($this->dry || ! \Illuminate\Support\Facades\Schema::hasTable('objectives')) return 0;

        $n = 0;
        try {
            foreach (\App\Models\Objective::whereNull('deleted_at')
                        ->whereNotIn('status', ['ملغى', 'مكتمل'])
                        ->orderBy('id')->limit(500)->pluck('id') as $id) {
                if (hub_okr_progress($id, true, false, true)) $n++;
            }
        } catch (\Throwable $e) {
            $this->warn('تعذّر تحديث الأهداف: ' . $e->getMessage());
        }

        return $n;
    }

    /**
     * CLM م4: تذكيرات الموقّعين المتلكئين — لكل عتبة من setting('esign.remind_days')
     * («3,7» افتراضاً) تذكيرٌ واحد بالضبط: عدد أحداث reminded يلحق عدد العتبات
     * المقطوعة فلا تكرار مهما أُعيد التشغيل.
     */
    protected function esignReminders(): int
    {
        $sent = 0;
        try {
            $thresholds = array_values(array_filter(array_map('intval',
                preg_split('/[\s,،]+/u', (string) (setting('esign.remind_days') ?: '3,7')))));
            if (! $thresholds) return 0;

            $pending = \App\Models\ContractSigner::where('status', 'بانتظار التوقيع')
                ->whereNotNull('email')->where('role', 'موقّع')->limit(500)->get();
            foreach ($pending as $s) {
                $req = \App\Models\SignRequest::find($s->request_id);
                if (! $req || $req->status !== 'بانتظار التوقيع' || $req->cancelled_at) continue;
                if ($req->expires_at && now()->gt($req->expires_at)) continue;
                if ($req->mode === 'متسلسل' && \App\Models\ContractSigner::where('request_id', $req->id)
                        ->where('role', 'موقّع')->where('order', '<', $s->order)
                        ->where('status', '!=', 'وُقّع')->exists()) continue;

                $since = $req->sent_at ?: $req->created_at;
                if (! $since) continue;
                $days = (int) now()->diffInDays($since, true);
                $crossed = count(array_filter($thresholds, fn ($t) => $days >= $t));
                $already = \App\Models\ContractEvent::where('request_id', $req->id)
                    ->where('signer_id', $s->id)->where('event', 'reminded')->count();
                if ($crossed <= $already) continue;

                if (! $this->dry) {
                    \App\Models\OutboxMessage::create([
                        ...\App\Support\Platform\Outward\Outward::of($req),
                        'kind' => 'sign_reminder', 'channel' => 'mail', 'target' => $s->email,
                        'text' => 'تذكير: وثيقة «' . \Illuminate\Support\Str::limit($req->title, 60)
                            . '» بانتظار توقيعك منذ ' . $days . ' يوماً: ' . route('sign.show', $s->token),
                        'state' => 'queued', 'created_at' => now(),
                    ]);
                    \App\Models\ContractEvent::log('reminded', $req, ['signer_id' => $s->id]);
                }
                $sent++;
            }
        } catch (\Throwable $e) {
            report($e);   // التذكيرات لا تُسقط بقية الأتمتة
        }

        return $sent;
    }

    /**
     * CLM م8: أتمتة دورة العقد.
     *  - الانتهاء التلقائي: ساري تجاوز نهايته → «منتهي» بحفظ Eloquent فيطلق
     *    contract.expired فعلاً لأول مرة — خلف setting('contracts.auto_expire')
     *    المعطل افتراضياً لإصدارٍ كامل (قرار الانقلاب الآلي للمنشأة لا لنا).
     *  - مسودة التجديد المبكرة: عقدٌ تجديده «تلقائي» وحقل الإشعار notice مضبوط
     *    تُبنى مسودة تجديده قبل النهاية بمدة الإشعار (idempotent عبر spawnRenewal).
     */
    protected function contractsAuto(): array
    {
        $expired = 0; $drafts = 0;
        try {
            // بالسلسلة لا بالنوع: hub:set يخزّن العدد 1 فيُقرأ int و`=== '1'` تفشل —
            // كان التفعيلُ من الأمر الموثَّق نفسِه لا يعمل
            if ((string) setting('contracts.auto_expire') === '1') {
                // مدىً لا دالّة: `DATE(date_end)` تُلغي `contracts_date_end_index`
                // (قِيس بـEXPLAIN: `type: ALL · key: NULL` ⟵ `type: range`)
                $due = \App\Models\Contract::where('status', 'ساري')->whereNotNull('date_end');
                $due = \App\Support\Platform\DayRange::before($due, 'date_end', today())->limit(200)->get();
                foreach ($due as $c) {
                    if (! $this->dry) {
                        $c->status = 'منتهي';
                        $c->save();
                        \App\Support\Platform\FlowRunner::fire('status', 'contracts', $c, 'منتهي');
                        $this->notifyMonitors('contract-exp',
                            'انتهى العقد «' . \Illuminate\Support\Str::limit($c->title, 60) . '» تلقائياً بتجاوز نهايته',
                            'contracts', $c->id, ['contracts' => ['end', 'status']]);
                    }
                    $expired++;
                }
            }

            // **المرشّحُ الخشن في SQL قبل الحدّ** (v2.316): `limit(200)` كان يُطبَّق
            // **قبل** مرشّح نافذة الإشعار في PHP، فمئتا عقدٍ مؤهّل تُخفي المستحقَّ
            // إن وقع خارج أوّلها — وهو يبقى «ساري» فيحتلّ خانتَه للأبد ولا تُنشأ
            // مسودةُ تجديده أبداً. ترتيبٌ حتميّ (`date_end` ثمّ `id`) والأقربُ
            // نهايةً أولاً، بعد حصر SQL بما يمكن أن يستحقّ أصلاً.
            $maxNotice = (int) \App\Models\Contract::where('status', 'ساري')->where('renewal', 'تلقائي')
                ->max('notice');
            $renewable = \App\Models\Contract::where('status', 'ساري')->where('renewal', 'تلقائي')
                ->whereNotNull('notice')->where('notice', '>', 0)->whereNotNull('date_end')
                ->tap(fn ($q) => \App\Support\Platform\DayRange::upto($q, 'date_end', today()->addDays(max(1, $maxNotice))))
                ->orderBy('date_end')->orderBy('id')->limit(200)->get()
                ->filter(fn ($c) => \Illuminate\Support\Carbon::parse($c->date_end)
                    ->lte(today()->addDays((int) $c->notice)));
            foreach ($renewable as $c) {
                if ($this->dry) { $drafts++; continue; }
                if ($new = \App\Http\Controllers\Web\ContractActionsController::spawnRenewal($c)) {
                    $drafts++;
                    $this->notifyMonitors('contract-renew',
                        'أُنشئت مسودة تجديد «' . \Illuminate\Support\Str::limit($c->title, 60)
                            . '» (' . $new->doc_no . ') قبل نهايته بمدة الإشعار — راجعها وأرسلها',
                        'contracts', $new->id, ['contracts' => ['end', 'notice', 'doc_no']],
                        'أُنشئت مسودة تجديد «' . \Illuminate\Support\Str::limit($c->title, 60) . '» — راجعها وأرسلها');
                }
            }
        } catch (\Throwable $e) {
            report($e);   // أتمتة العقود لا تُسقط بقية المحرك
        }

        return ['expired' => $expired, 'drafts' => $drafts];
    }

    /**
     * تنبيه «حد الميزانية»: alert_pct كان حقلاً ميتاً — ميزانية نشطة بلغ
     * استهلاكها الفعلي حدَّها تُنبّه المراقبين (مرة كل ٧ أيام لكل ميزانية).
     *
     * وميزانيةٌ عليها صرفٌ بعملةٍ لا سعرَ لها لا يُعرف كم بلغت، فلا يُقال «لم تبلغ» ولا يُسكَت: إشعارٌ
     * بنوعِه (`budget:ID:rate`، مرّةً في ثلاثين يوماً) — فلا يشغل مكانَ تنبيهِ الحدّ إن بلغته غداً.
     */
    protected function budgetsAuto(): int
    {
        $hits = 0;
        try {
            $budgets = DB::table('budgets')->whereNull('deleted_at')
                ->where('status', 'نشطة')->whereNotNull('alert_pct')->where('alert_pct', '>', 0)
                ->where('amount', '>', 0)->when(\App\Support\Platform\SchemaCache::hasColumn('budgets', 'basis'), fn ($q) => $q->whereNull('basis'))->limit(300)->get();   // موازنةُ المؤشّر لها راصدُها، والعمودُ قد يسبقه الكود
            foreach ($budgets as $b) {
                // النسبةُ من عملةِ الميزانية وما حُوِّل إليها بسعرِه — فلا إنذارَ من مجموعٍ مخلوط
                $ba = hub_budget_actual($b);
                $note = \App\Support\Finance\BudgetActual::note($ba);
                $hit = $ba['pct'] !== null && $ba['pct'] >= (int) $b->alert_pct;
                if ($ba['pct'] === null || (! $hit && $ba['other'] === [])) continue;
                $kind = 'budget:' . $b->id . ($hit ? '' : ':rate');
                $dup = HubNotification::where('kind', $kind)
                    ->where('created_at', '>=', now()->subDays($hit ? 7 : 30))->exists();
                if ($dup) continue;
                $hits++;
                if (! $this->dry) {
                    // **التنطيقُ لكل مستلمٍ على حدة** (v2.337): كانت الميزانياتُ
                    // تُقرأ بلا نطاق ويُوزَّع نصُّها — اسمُ الميزانية ومبلغُها
                    // ونسبتُها — على **كل** مالكٍ وحاملِ علم مراقبة، فيقرأ مراقبُ
                    // شركةٍ ميزانيةَ شركةٍ أخرى. والحارسُ نفسُه قائمٌ في
                    // `notifyMonitors` بهذا الملف، وهذا المسارُ لا يمرّ به.
                    foreach ($this->recipientUsers(null) as $ru) {
                        if (! hub_scope(DB::table('budgets')->whereNull('deleted_at')
                            ->where('id', $b->id), 'budgets', $ru)->exists()) continue;
                        // والتنبيهُ كلُّه من مبلغها ومصروفها: من حُجب عنه أحدُهما لا يصله
                        if (FieldMask::hidden('budgets', ['amount', 'alertPct', 'currency'], $ru)
                            || FieldMask::hidden('fin', ['total', 'currency'], $ru)) continue;

                        HubNotification::create([
                            'user_id' => $ru->id, 'kind' => $kind,
                            'text' => Str::limit("📊 الميزانية «{$b->name}»" . ($hit ? " بلغت {$ba['pct']}٪ من مخصصها" : " لا يُعرف كم بلغت: المحسوب {$ba['pct']}٪")
                                . ' (' . \App\Support\Finance\Currency::format($ba['spent'], $ba['currency']) . ' من ' . \App\Support\Finance\Currency::text($ba['amount'], $ba['currency']) . ')'
                                . ($note !== '' ? ' — ' . $note : ''), 590),
                            'module' => 'budgets', 'record_id' => $b->id,
                            'read' => false, 'created_at' => now(),
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {
            report($e);   // تنبيهات الميزانية لا تُسقط بقية المحرك
        }

        return $hits;
    }

    /* ───── 1) المصروفات المتكررة ───── */
    protected function recurring(): array
    {
        $docs = 0; $manual = 0;
        $cycles = ['شهري' => 1, 'ربع سنوي' => 3, 'نصف سنوي' => 6, 'سنوي' => 12];

        $due = RecurringDoc::whereNull('deleted_at')
            ->where('status', 'مفعّل')
            ->whereNotNull('next')
            ->tap(fn ($q) => \App\Support\Platform\DayRange::upto($q, 'next', today()))
            ->get();

        foreach ($due as $rec) {
          try {
            $months = $cycles[$rec->cycle] ?? 1;
            $guard  = 0;

            // التعويض عن مواعيد فائتة (بحد أقصى 24 دورة)
            while ($rec->next && Carbon::parse($rec->next)->lte(today()) && $guard++ < 24) {
                $onDate = substr((string) $rec->next, 0, 10);

                // NoOverflow: مرساةُ ٣١ يناير كانت تقفز فبراير (addMonths يفيض
                // إلى ٣ مارس) وتنجرف للأبد — نفس صنف عيب التقارير المُصلَح
                $after = Carbon::parse($rec->next)->addMonthsNoOverflow($months)->toDateString();

                // تقدّمُ الموعدِ لا يقول إنه دُفع: يبقى يومُه مكتوباً، ويسأل عنه النقدُ القادمُ الدفاترَ
                $rec->meta = [\App\Support\Metrics\Planning\Commitments::PASSED_ON => $onDate] + (array) $rec->meta;

                if ($rec->auto_post) {
                    $doc = null;

                    if (! $this->dry) {
                        /*
                         * **المستندُ وتقديمُ المؤشّرِ واقعةٌ واحدة** (البند #6 · F-12).
                         *
                         * حفظُ `next` مع كلِّ دورةٍ — لا بعد الحلقةِ كلِّها — إصلاحٌ
                         * سابقٌ صحيحٌ **يرتّب الكتابتَين ولا يجعلهما واحدة**: بينهما
                         * نافذةٌ يسقط فيها الحفظُ بعد أن التزم المستند، فيبقى مستندٌ
                         * ومؤشّرٌ لم يتقدّم — **فيُولَّد له توأمٌ في صباحِ الغد**.
                         *
                         * وهذا الأمرُ يعمل **كلَّ صباحٍ بلا من يراه**، و`catch` أدناه
                         * يمنع متكرّراً واحداً من إيقافِ البقيّة — فالعطلُ يُبلَّغ
                         * ويمضي، **ويظهر أثرُه بعد أسابيعَ فاتورةً مكرّرةً في دفترٍ
                         * ماليّ**. فالمعاملةُ هنا ليست تشدّداً: هي الفرقُ بين «سقطت
                         * الدورةُ فتُعاد غداً نظيفةً» و«سقطت فخلّفت أثراً».
                         *
                         * والإشعارُ خارجَها عمداً: **سقوطُ إشعارٍ لا ينقض واقعةً ماليّة.**
                         */
                        $doc = DB::transaction(function () use ($rec, $onDate, $after) {
                            $created = FinDocument::create([
                                'doc_no'     => FinDocument::nextRecurringNo(),   // متسلسلٌ فريدٌ لا عشوائيٌّ يتصادم
                                'kind'       => $rec->kind ?: 'مصروف',
                                'partner'    => $rec->partner,
                                'date'       => $onDate,
                                'due'        => $onDate,
                                'amount'     => $rec->amount,
                                'tax'        => 0,
                                'total'      => $rec->amount,
                                'currency'   => $rec->currency,
                                'project_id' => $rec->project_id,
                                'company_id' => $rec->company_id,
                                // الأبعاد كاملة: كانت تضيع عند التوليد (البند يُحشر نصاً في الوصف)
                                // فتعمى تقارير البنود ومراكز التكلفة عن كل المولَّد آلياً
                                'cc_id'      => $rec->cc_id,
                                'cat'        => $rec->cat,
                                'method'     => $rec->method,
                                'description'=> 'وُلّد تلقائياً من المتكرر: ' . $rec->name,
                            ]);

                            $rec->next = $after;
                            $rec->saveQuietly();

                            return $created;
                        });
                    } else {
                        // المعاينةُ تُقدّم المؤشّرَ في الذاكرةِ وحدَها كي تنتهيَ الحلقة
                        $rec->next = $after;
                    }

                    $docs++;
                    $this->notifyMonitors('recur',
                        "توليد تلقائي: {$rec->name} — " . \App\Support\Finance\Currency::text($rec->amount, $rec->currency),
                        'fin', $doc?->id, ['fin' => ['total', 'amount', 'currency'], 'recur' => ['amount', 'currency']],
                        "توليد تلقائي: {$rec->name}");
                } else {
                    $manual++;
                    $this->notifyMonitors('recur-manual',
                        "مستحق ({$onDate}): {$rec->name} — أنشئ المستند يدوياً",
                        'recur', $rec->id, ['recur' => 'next'], "مستحق: {$rec->name} — أنشئ المستند يدوياً");

                    // تذكيرٌ بلا مستند: **كتابةٌ واحدةٌ** فلا معاملةَ لها
                    $rec->next = $after;
                    if (! $this->dry) $rec->saveQuietly();
                }
            }
          } catch (\Illuminate\Validation\ValidationException $e) {
              // تاريخٌ في فترةٍ مقفلة مثلاً: لا يُبلَّغ هذا الصنفُ في سجلّ الأعطال، فيُقال لمن يراقب وإلا ضاع الاستحقاقُ صامتاً
              $this->notifyMonitors('recur', "لم يُولَّد مستندُ «{$rec->name}»: " . implode('، ', \Illuminate\Support\Arr::flatten($e->errors())), 'recur', $rec->id, ['recur' => 'name'], 'لم يُولَّد مستندُ متكرّر: افتحه لتعرف السبب');
          } catch (\Throwable $e) {
              // متكرّرٌ واحدٌ لا يوقف البقية، وعطلُه يُبلَّغ لا يُبتلع
              report($e);
          }
        }

        return ['docs' => $docs, 'manual' => $manual];
    }

    /* ───── 2) قواعد التنبيه ───── */
    // ── Control Plane: Phase 6 (WP-6.3) ── الجوهرُ استُخرج إلى App\Support\Ops\AlertEngine
    // **بلا تغيير سلوك** (الصلاحيةُ قبل النطاق، التنطيقُ لكل مستلمٍ قبل الحدّ،
    // ترقيمٌ بمؤشّر المعرّف، التصعيد) — يستدعيه هذا الأمرُ اليوميّ هنا، ويستدعي
    // `hub:alerts-evaluate` سكّتَه النافذية كلَّ ٥ دقائق.
    protected function alertRules(): array
    {
        return (new \App\Support\Ops\AlertEngine($this->dry, fn ($m) => $this->line($m)))->daily();
    }


    /** المستلمون: المحدد في القاعدة، وإلا المالكون + حاملو علم monitor */
    protected function recipients($toId): array
    {
        return $this->recipientUsers($toId)->pluck('id')->values()->all();
    }

    /** المستلمون كنماذج مستخدمين — يلزمنا المستخدم نفسه لفرض نطاقه على القاعدة */
    protected function recipientUsers($toId): \Illuminate\Support\Collection
    {
        if ($toId) return User::whereNull('deleted_at')->where('id', $toId)->with('role')->get()->values();

        // with('role') وذاكرةُ التشغيلة الواحدة: كان كلُّ نداءٍ يحمّل كلَّ
        // المستخدمين ثم دورَ كلٍّ باستعلامٍ مستقل (N+1) — مع كل إشعارٍ مولَّد.
        // تُصفَّر في مطلع handle() فلا تتلوث تشغيلاتُ العملية الواحدة.
        return $this->monitorUsers ??= User::whereNull('deleted_at')->with('role')->get()
            ->filter(fn ($u) => $u->role?->is_owner || hub_flag($u, 'monitor'))
            ->values();
    }

    protected ?\Illuminate\Support\Collection $monitorUsers = null;

    /**
     * إشعار للمالكين وحاملي monitor — **منطَّقاً لكلّ مستلم** (v2.316).
     *
     * كان يُرسَل للجميع بلا `hub_scope`، بخلاف `alertRules` في الملف نفسه الذي
     * ينطّق لكلّ مستلم على حدة. فمراقبُ شركةٍ يُشعَر بعقود شركةٍ أخرى **وبأسمائها
     * في نصّ الإشعار** — تسريبٌ يعبر حدَّ العزل من مسارٍ آليّ لا يراه أحد.
     * والتنطيقُ لا يُخرس شيئاً: غيرُ المحدود (المالك) يمرّ كما كان، ومَن لا
     * يُعرَف للسجلِّ وحدةٌ أو معرّف يُشعَر كما كان (لا سجلَّ يُقاس عليه).
     *
     * `$says`: الحقولُ التي يقولها النصّ (وحدةٌ ⇒ مفاتيحُها). من حُجب عنه واحدٌ منها يصله `$short`
     * بدلاً منه، أو لا يصله شيءٌ إن كان التنبيهُ كلُّه قولاً عنها.
     *
     * @param array<string, string|list<string>> $says
     */
    protected function notifyMonitors(string $kind, string $text, ?string $module, ?string $recordId, array $says = [], ?string $short = null): void
    {
        if ($this->dry) return;

        $md = $module ? hub_mod($module) : null;
        foreach ($this->recipientUsers(null) as $u) {
            // Permissions 360 · 18.1 — الرؤيةُ شرطٌ قبل النطاق: مراقبٌ لا يملك v على
            // الوحدةِ لا يُشعَر باسمِ سجلِّها (نصُّ الإشعارِ يحمل الاسمَ — تسريبُ حقلٍ
            // عبرَ حدِّ الصلاحيةِ لا النطاقِ فقط). المالكُ يمرّ عبر hub_can كالمعتاد.
            if ($md && ! hub_can($u, $module, 'v')) continue;
            if ($md && $recordId && ! hub_scope(
                DB::table($md['table'])->whereNull('deleted_at')->where('id', $recordId), $module, $u)->exists()) {
                continue;   // السجلُّ خارج نطاق هذا المستلم — لا يُشعَر باسمه
            }
            $veiled = collect($says)->contains(fn ($keys, $m) => FieldMask::hidden((string) $m, $keys, $u));
            if ($veiled && $short === null) continue;
            HubNotification::create([
                'user_id'    => $u->id,
                'kind'       => $kind,
                'text'       => Str::limit($veiled ? (string) $short : $text, 590),
                'module'     => $module,
                'record_id'  => $recordId,
                'read'       => false,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * الالتزام المتجاوز استحقاقَه يُقلب «متأخر» آلياً — كانت الحالة موثّقةً في
     * الهجرة ومبذورةً قاعدةَ تنبيهٍ ومسارَ عملٍ («🔴 التزام تعاقدي متأخر»)
     * ولا شيء في النظام يكتبها: حبرٌ على ورق لا يُطلق تنبيهاً أبداً.
     */
    protected function obligationsAuto(): int
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('contract_obligations')) return 0;
            $due = \App\Models\ContractObligation::where('status', 'قائم')
                ->whereNotNull('due')->where('due', '<', now()->toDateString())->get();
            // ما تُحسب حالتُه من الدليل لا يُكتب «متأخر» إلا إن حُكم عليه به
            $ruled = \App\Support\Insights\Duties\DutyBook::verdicts('obligations', $due);
            $due = $due->reject(fn ($ob) => ($ruled[$ob->id]['state'] ?? null) !== null && $ruled[$ob->id]['state'] !== \App\Support\Insights\Duties\DutyJudge::LATE);
            if ($this->dry) return $due->count();

            $n = 0;
            foreach ($due as $ob) {
                $ob->forceFill(['status' => 'متأخر'])->save();
                // عبر النموذج لا update جماعي: مسارات «متأخر» وقواعده المبذورة تُطلَق
                \App\Support\Platform\FlowRunner::fire('status', 'obligations', $ob, 'متأخر');
                $n++;
            }

            return $n;
        } catch (\Throwable $e) {
            report($e);
            return 0;
        }
    }

    /**
     * تقليم جرس الإشعارات: كان notifications_hub يتراكم بلا حذفٍ إطلاقاً بينما
     * الجرسُ يَعُدّ عليه في كل تحميل صفحة — المقروء يذهب بعد ٩٠ يوماً،
     * وكلُّ شيء بعد سنة (الأثر الدائم في سجل التدقيق لا هنا).
     */
    protected function pruneNotifications(): int
    {
        try {
            if ($this->dry) return 0;

            // عدّادٌ لكل جدولٍ على حدة — فالتقليم ليس صامتاً (§13): في آخر
            // التشغيلة يُكتب سطرُ تدقيقٍ واحدٌ لكل جدولٍ قُلّم فعلاً بعدده.
            $per = [];
            // مدّتا الجرس من الإعدادات لا من الشيفرة (WP-2.3 · critic #16) — بافتراضيّي
            // الأمس حرفياً: المقروءُ ٩٠ يوماً، وكلُّ شيءٍ (غيرُ المقروء المُهمَل) بعد سنةٍ
            // على الأقل مهما صغُر المفتاح — الأثرُ الدائم في سجل التدقيق لا هنا.
            $nKeep = max(7, (int) setting('retention.notifications_days', 90));
            $n = $per['notifications_hub'] = HubNotification::where('read', true)->where('created_at', '<', now()->subDays($nKeep))->delete()
               + HubNotification::where('created_at', '<', now()->subDays(max(365, $nKeep)))->delete();

            // **وسجلُّ الويبهوك الوارد** (v2.324): سطحٌ عامّ يكتب صفّاً لكل نداء
            // بحمولته، وكان بلا تقليمٍ إطلاقاً — نموٌّ غيرُ محدود يملأ القرص.
            if (\Illuminate\Support\Facades\Schema::hasTable('inbound_hook_events')) {
                $n += $per['inbound_hook_events'] = DB::table('inbound_hook_events')
                    ->where('created_at', '<', now()->subDays(max(7, (int) setting('retention.inbound_hooks_days', 90))))->delete();
            }
            // ورسائلُ مزوّدي المصادر على الباب نفسِه: كلامُها بعد أسبوعين، وأنّها جاءت بعد مدّتها
            if (\Illuminate\Support\Facades\Schema::hasTable('connect_deliveries')) {
                $per += $their = \App\Support\Connect\Hooks\Clearing::work((int) setting('retention.connect_messages_days', \App\Support\Connect\Hooks\Clearing::KEEP_DAYS));
                $n += array_sum($their);
            }

            // **ونقاطُ المقاييس** (v2.342): فحصُ التوافر يكتب نقطةً لكل موقعٍ
            // وسيرفرٍ **كل خمس دقائق** — أي مئاتُ الآلاف سنويّاً — وكان الجدولُ
            // الوحيدَ بلا تقليمٍ بين أربعةٍ شقيقة. والنظامُ يُرفع على استضافةٍ
            // مشتركة بقرصٍ محدود. سنةٌ كاملة تكفي لكل رسمٍ زمنيّ في الشاشات.
            // والمدّةُ من مفتاح retention.metric_points_days (WP-2.3 · critic #16)
            // بعدما ضاعف الطورُ الثاني الحجمَ (لقطاتُ ops كلَّ ٥ دقائق + تاريخُ النبضات).
            // **وتاريخُ تشغيل المجدولات** ('ops', <job>, 'run') الذي تكتبه Health::beat
            // تليمترٌ عمرُه سنةٌ **عمداً** (critic #23): اتجاهُ المدّة والفشل المتتالي
            // يكفيهما ذلك — الأثرُ الدائم في سجل التدقيق، لا صفوفُ قياسٍ تعيش للأبد.
            // والحذفُ **على دفعاتٍ** (نمطُ page_visits · critic #28): مسحةٌ واحدة على
            // جدولٍ بلغ مئاتِ الآلاف كانت تقفله طويلاً تحت محرّكٍ صارم.
            if (\Illuminate\Support\Facades\Schema::hasTable('metric_points')) {
                $mpKeep = max(30, (int) setting('retention.metric_points_days', 365));
                $per['metric_points'] = 0;
                do {
                    $gone = DB::table('metric_points')
                        ->where('at', '<', now()->subDays($mpKeep)->toDateTimeString())
                        ->limit(5000)->delete();
                    $n += $gone; $per['metric_points'] += $gone;
                } while ($gone >= 5000);
            }

            // **وزياراتُ الصفحات** (v2.350): كان التشذيبُ يقع **داخل طلب المستخدم**
            // (فرصةُ ١٪) — حذفٌ على عمودٍ بلا فهرسٍ في أثناء تحميل صفحة. نُقل هنا
            // بجوار إخوته، على دفعاتٍ محدودة كي لا يقفل الجدولَ طويلاً.
            // عدّاداتُ استخدام API: ٩٠ يوماً تكفي للتحليل (v2.399)
            $per['api_usage'] = \App\Support\Platform\Api::pruneUsage((int) setting('api.usage_keep_days', 90));

            // **سياسةُ احتفاظٍ لسجلات التشغيل** (v2.399) — كانت بلا سقفٍ إطلاقاً:
            // الصندوقُ الصادر المُسلَّم، وتسليماتُ الويبهوك الفاشلة، والأخطاءُ المحلولة أو البائتة.
            // (سلسلةُ التدقيق لا يقلّمها هذا الأمر ولا غيرُه: سياسةُ احتفاظها وصفيّةٌ
            // معلَنة — audit.retention_days للأبد افتراضاً، ولا كودَ تقليمٍ لها عمداً · ق٦.)
            // المدَدُ من الإعدادات لا من الشيفرة.
            if (\Illuminate\Support\Facades\Schema::hasTable('outbox')) {
                $n += $per['outbox'] = DB::table('outbox')->whereIn('state', ['sent', 'failed', 'skipped'])
                    ->where('created_at', '<', now()->subDays(max(30, (int) setting('retention.outbox_days', 180))))->delete();
            }
            $n += $per['flow_runs'] = \App\Support\Platform\FlowMonitor::prune((int) setting('retention.flow_runs_days', 90));
            $n += $per['record_reads'] = \App\Support\Access\RecordReads::prune();
            if (\Illuminate\Support\Facades\Schema::hasTable('webhook_deliveries')) {
                $n += $per['webhook_deliveries'] = DB::table('webhook_deliveries')->where('state', 'failed')
                    ->where('created_at', '<', now()->subDays(max(14, (int) setting('retention.webhook_failed_days', 90))))->delete();
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('error_events')) {
                $keep = max(30, (int) setting('retention.errors_days', 180));
                $per['error_events'] = DB::table('error_events')->where('status', 'محلول')->where('last_seen', '<', now()->subDays($keep))->delete();
                // الصفُّ العمريّ (ضعفُ الاحتفاظ) كان يحذف **كلَّ شيء** بصرف النظر
                // عن الحالة — فيختفي عطلٌ حرجٌ مفتوح صامتاً (§13: لا تقليمَ أدلةٍ
                // إنتاجيةٍ صامتاً). الآن يُقلَّم بالعمر ما دون HIGH شدّةً فقط
                // (قيمُ ErrorTaxonomy المخزّنة كما هي)؛ المفتوحُ HIGH/CRITICAL —
                // وكذلك القديمُ غيرُ المصنَّف (severity فارغة: صفوفٌ سبقت أعمدةَ
                // التصنيف، وقد تكون حرجة) — يبقى حتى يُحلّ فيلتقطه الصفُّ الأول.
                $per['error_events'] += DB::table('error_events')
                    ->where('last_seen', '<', now()->subDays($keep * 2))
                    ->whereIn('severity', ['INFO', 'WARNING', 'ERROR'])->delete();
                $n += $per['error_events'];
            }

            // ── Control Plane: Phase 3 (WP-3.2) ──
            // **وعيّناتُ وقوع الأخطاء** (error_occurrences): سقفَ الصفوف لكل حدثٍ
            // يفرضه الكاتبُ نفسُه (ErrorLog::occurrence)، وهذا مقصُّ العمر —
            // عيّنةٌ أقدمُ من retention.error_occurrences_days لا تفيد التشخيص،
            // والأثرُ الباقي هو الحدثُ المجمَّع أعلاه. حذفٌ على دفعاتٍ (نمطُ
            // page_visits) يقوده فهرسُ (occurred_at) فلا مسحَ كاملاً.
            if (\Illuminate\Support\Facades\Schema::hasTable('error_occurrences')) {
                $oKeep = max(7, (int) setting('retention.error_occurrences_days', 30));
                $per['error_occurrences'] = 0;
                do {
                    $gone = DB::table('error_occurrences')
                        ->where('occurred_at', '<', now()->subDays($oKeep)->toDateTimeString())
                        ->limit(5000)->delete();
                    $n += $gone; $per['error_occurrences'] += $gone;
                } while ($gone >= 5000);
                $n += $per['mobile_crashes'] = \App\Support\Ops\AppCrash::forget($oKeep);
            }
            /*
             * ── **حجوزاتُ الذكاءِ المعلَّقة** (المرحلة ٤ · P4-W4) ──
             *
             * **وهذا ليس مقصَّ عمرٍ بل إنقاذُ ميزانيّة.** مسارٌ مات بين الحجزِ
             * والالتزامِ يترك مالاً محجوزاً **إلى الأبد**، فتُخنَق ميزانيّةٌ
             * سليمةٌ بإنفاقٍ لم يقع قطّ. والصفُّ لا يُحذَف بل يُوسَم `expired`
             * — فسجلُّ «ماتَ هنا» أنفعُ للتشخيصِ من صمت.
             */
            if (\Illuminate\Support\Facades\Schema::hasTable('ai_usage_events')) {
                $per['ai_reservations_expired'] = \App\Support\Ai\Governance\AiLedger::expireStale();

                /*
                 * **ومقصُّ عمرِ السجلّ** — بأرضيّةٍ صلبةٍ ثلاثين يوماً.
                 *
                 * والعدّاداتُ في `ai_budget_periods` **لا تُقصّ**: مُجمَّعةٌ
                 * صغيرةٌ صفّاً لكلِّ فترة، وقصُّها يمحو تاريخَ الإنفاقِ الذي
                 * بُنيت لتحفظه. **وحذفُ المفصَّلِ لا يعني حذفَ المجمَّل.**
                 */
                $uKeep = max(30, (int) setting('retention.ai_usage_days', 400));
                $per['ai_usage_events'] = 0;
                do {
                    $gone = DB::table('ai_usage_events')
                        ->where('created_at', '<', now()->subDays($uKeep)->toDateTimeString())
                        ->limit(5000)->delete();
                    $n += $gone; $per['ai_usage_events'] += $gone;
                } while ($gone >= 5000);
            }

            // **ذاكرةُ «اسأل Hub»** (المرحلة ٢): خيوطٌ بلا نشاطٍ منذ ask.memory_days تُمحى بأدوارها
            $per['ask_threads'] = \App\Support\Ai\Ask\AskMemory::prune();
            $n += $per['ask_threads'];
            $n += $per['outside_visits'] = \App\Support\Research\Way\Door::prune();
            $n += $per['outside_counts'] = \App\Support\Research\Limits\DayLimits::prune();

            if (\Illuminate\Support\Facades\Schema::hasTable('page_visits')) {
                // ── Control Plane: Phase 7 (WP-7.4) ── الزياراتُ وحدَها كانت بثابتِ
                // ٩٠ في الشيفرة بينما إخوتُها بمفاتيحَ معلَنة — retention.visits_days
                // (spec §13)، بحدٍّ أدنى ٣٠: مقصٌّ أقصرُ من شهرٍ يُفقد أثرَ التحقيق
                // الأمنيّ قبل أن يُفتح. الافتراضيُّ ٩٠ حرفياً فلا يتغيّر سلوكُ أحد.
                $vKeep = max(30, (int) setting('retention.visits_days', 90));
                $per['page_visits'] = 0;
                do {
                    $gone = DB::table('page_visits')->where('at', '<', now()->subDays($vKeep))
                        ->limit(5000)->delete();
                    $n += $gone; $per['page_visits'] += $gone;
                } while ($gone >= 5000);
            }

            // **ورادارُ الكشف** (v2.356): كل ٤٠٣ أو تخمينِ رابطٍ يكتب صفّاً — سطحٌ
            // قد يفيض تحت طرقٍ متعمَّد. حدٌّ زمنيٌّ وسقفٌ صلبٌ معاً كإخوته أعلاه.
            $n += $per['access_denials'] = \App\Support\Security\SecurityRadar::prune();

            // **وقطعُ الرفعات المهجورة**: اتصالٌ انقطع في منتصف رفعةٍ مقطَّعة يترك
            // نصفَ ملفٍ على القرص. تُكنَس عند كل إنهاء رفعةٍ أيضاً، وهذه شبكةُ
            // أمانٍ ليوم لا يُنهي فيه أحدٌ رفعةً أصلاً.
            $n += $per['chunk_files'] = \App\Support\Collaboration\ChunkedUpload::prune();
            $n += $per['open_copies'] = \App\Support\Documents\Sealing\KeptFile::sweep();

            // **وكاشُ الاستكشاف البائت**: باركود سُئل عنه المزوّدون قبل أشهرٍ
            // طويلة لا يستحق صفاً — إعادةُ مسحِه تسألهم من جديد فتتجدد إجابتُه.
            if (\Illuminate\Support\Facades\Schema::hasTable('identity_lookups')) {
                $n += $per['identity_lookups'] = \App\Support\Discovery\Engine::prune();
            }

            // **سياسة احتفاظٍ لبيانات الأمن** (v2.369): سجلُّ الجلسات وألفةُ العناوين
            // لا يُحتفَظ بهما للأبد — بياناتُ تتبّعٍ حسّاسةٌ تُقلَّم بمدّةٍ مضبوطة.
            // (سلسلةُ التدقيق خارج كل تقليم: كشفُ العبث يحتاج التاريخَ كلَّه —
            // سياسةُ احتفاظها وصفيّةٌ معلَنة في audit.retention_days، للأبد افتراضاً · ق٦.)
            $sessKeep = max(30, (int) setting('security.sessions_keep_days', 180));
            if (\Illuminate\Support\Facades\Schema::hasTable('sessions_log')) {
                $n += $per['sessions_log'] = \Illuminate\Support\Facades\DB::table('sessions_log')
                    ->where('last_seen_at', '<', now()->subDays($sessKeep))->where('revoked', true)->delete();
            }
            $ipKeep = max(30, (int) setting('security.ip_keep_days', 365));
            if (\Illuminate\Support\Facades\Schema::hasTable('user_ips')) {
                $n += $per['user_ips'] = \Illuminate\Support\Facades\DB::table('user_ips')
                    ->where('last_seen_at', '<', now()->subDays($ipKeep))->delete();
            }

            // **ونقاطُ المسار الخام** (v2.371): سياسةُ خصوصيةٍ صريحة — الإحداثيات
            // الدقيقة لا تبقى للأبد؛ المسارُ المبسَّط على الجلسة يكفي للتاريخ.
            $n += $per['track_points'] = \App\Support\Workforce\Tracking::prune();

            // ── Control Plane: Phase 2 (WP-2.2) ──
            // **ودلاءُ قياس HTTP**: صفٌّ لكل (حاوية ٥ دقائق × سطح × فعل × مسار)
            // يكتبه Observability::terminate مع كل طلب — تليمتريا لا سجلُّ أعمال،
            // و٩٠ يوماً تكفي لكل اتجاهٍ تعرضه شاشاتُ RED. الحذفُ على دفعاتٍ
            // (نمطُ page_visits) كي لا يُقفَل جدولٌ ساخنٌ يكتب فيه كلُّ طلبٍ حيّ؛
            // والفريدُ (bucket_at, …) يقود شرطَ bucket_at وحدَه فلا مسحَ كاملاً.
            if (\Illuminate\Support\Facades\Schema::hasTable('http_metric_buckets')) {
                $keep = max(7, (int) setting('retention.http_buckets_days', 90));
                $per['http_metric_buckets'] = 0;
                do {
                    $gone = DB::table('http_metric_buckets')
                        ->where('bucket_at', '<', now()->subDays($keep)->toDateTimeString())
                        ->limit(5000)->delete();
                    $n += $gone; $per['http_metric_buckets'] += $gone;
                } while ($gone >= 5000);
            }

            // أثرُ التقليم (§13): لا حذفَ صامتاً — سطرُ تدقيقٍ واحدٌ لكل جدولٍ
            // قُلّم فعلاً، بعدد المحذوف. يعمل بلا مستخدمٍ مسجَّل (console):
            // hub_audit تترك user_id فارغاً كما في أمر hub:audit-verify.
            // والتشغيلةُ النظيفة (لا محذوف) لا تكتب شيئاً.
            foreach ($per as $table => $gone) {
                if ((int) $gone > 0) hub_audit('تقليم احتفاظ', null, null, $table . ': ' . (int) $gone . ' صف');
            }

            return $n;
        } catch (\Throwable $e) {
            report($e);
            return 0;
        }
    }
}
