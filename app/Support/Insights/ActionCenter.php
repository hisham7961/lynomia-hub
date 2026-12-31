<?php

namespace App\Support\Insights;

use App\Models\SignalState;
use App\Support\Ai\Auditor\AuditorSignals;
use App\Support\Ai\Auditor\Detectors\BooksFindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Support\Collaboration\Inbox;
use App\Support\Platform\Severity;

/**
 * **مركزُ الفعل الموحّد** — الجسرُ المجدولُ من الإشارة إلى الفعل الذي سمّاه التدقيقُ
 * الفجوةَ الوحيدة. **لا محرّكٌ ثانٍ**: يُركّب منتِجاتِ الإشارات القائمة —
 * `hub_recommendations()` (إشاراتٌ محسوبةٌ عبر الوحدات، منطَّقةٌ ومخبّأة) و`Inbox`
 * (ما ينتظر تصرّفي، ١٨ مصدراً بنطاقٍ وشارة) — في صفٍّ واحدٍ مرتَّبٍ بالأولوية،
 * ثم يُسقِط عليه **تصرّفَ المستخدم** (إقرار/تأجيل/رفض) من `signal_states`.
 *
 * العزلُ موروثٌ لا مخترَق: كلُّ منتِجٍ يقرأ بـ`hub_scope`/`hub_can` أصلاً، فمن لا
 * يرى سجلاً لا تصله إشارتُه. الحلُّ تلقائيٌّ: إشارةٌ زال شرطُها لا تُبثّ فتختفي.
 */
class ActionCenter
{
    /** ترتيبُ الشدّة — الأشدّ أولاً */
    public const RANK = ['حرج' => 3, 'مهم' => 2, 'اطّلاع' => 1];

    /**
     * صفُّ الفعل الكامل للمستخدم الحاليّ: الإشاراتُ المحسوبة (قابلةُ التصرّف) مجمَّعةً
     * بالكيان ومرتَّبةً، وعدّادات، وعددُ المؤجَّل، وملخّصُ «ما ينتظرني» من الصندوق.
     */
    public static function feed(bool $fresh = false, ?string $projectId = null): array
    {
        $signals = self::signals($fresh, $projectId);

        // تجميعٌ بالكيان (§٣٧): بدل ١٢ إشعاراً لمشروعٍ واحد → مجموعةٌ واحدة تُفصَّل
        $groups = [];
        foreach ($signals['visible'] as $s) {
            $gk = ($s['module'] ?? '') . ':' . ($s['record_id'] ?? $s['key'] ?? $s['title']);
            $groups[$gk] ??= ['module' => $s['module'] ?? null, 'record_id' => $s['record_id'] ?? null,
                'top' => $s['sev'], 'items' => []];
            $groups[$gk]['items'][] = $s;
            if ((self::RANK[$s['sev']] ?? 0) > (self::RANK[$groups[$gk]['top']] ?? 0)) $groups[$gk]['top'] = $s['sev'];
        }
        usort($groups, fn ($a, $b) => (self::RANK[$b['top']] ?? 0) <=> (self::RANK[$a['top']] ?? 0));

        return [
            'signals'  => $signals['visible'],
            'hidden'   => $signals['hidden'],
            'groups'   => array_values($groups),
            'counts'   => $signals['counts'],
            'snoozed'  => $signals['snoozed'],
            'dismissed' => $signals['dismissed'],
            // «ما ينتظرني» يبقى من الصندوق القائم — لا يُعاد تجميعُه
            'awaiting' => self::awaiting(),
            'masked' => self::masked($projectId),
        ];
    }

    /** تنبيهاتٌ لا تُبثّ لأنّ أصلَها محجوبٌ عن القارئ: تُسمّى له فلا يقرأ غيابَها «لا شيء» @return list<string> */
    public static function masked(?string $projectId = null): array
    {
        return [...hub_recommendations(false, $projectId)['masked'] ?? [], ...AttentionQueue::masked(),
            ...($projectId && AuditorSignals::offLens() ? ['ملاحظات المدقّق'] : [])];
    }

    /**
     * الإشاراتُ المحسوبةُ بعد إسقاط التصرّف. تُرجع المرئيَّ + المخفيَّ (مؤجَّل/مرفوض)
     * منفصلين، والعدّادات. تُحدَّث `last_seen_at` للمفاتيح الحيّة فقط (لتشذيب اليتيم).
     *
     * `$health` مزوّدٌ كسولٌ يُمرَّر إلى `AttentionQueue` (انظر `produced`).
     */
    public static function signals(bool $fresh = false, ?string $projectId = null,
                                   ?\Closure $health = null): array
    {
        $failed = [];
        $items = self::produced($fresh, $projectId, $health, $failed);

        // مفاتيحُ حيّة: تُبنى لكل إشارةٍ تحمل مفتاحاً (القابلةُ للتصرّف)
        $keys = array_values(array_filter(array_map(fn ($s) => $s['key'] ?? null, $items)));
        $states = (! empty($keys) && Schema::hasTable('signal_states'))
            ? SignalState::whereIn('skey', $keys)->get()->keyBy('skey')
            : collect();

        // ختمُ الرؤية للمفاتيح الحيّة — دفعةً واحدة، على الصفوف القائمة فقط
        if (! empty($keys) && Schema::hasTable('signal_states')) {
            try { SignalState::whereIn('skey', $keys)->update(['last_seen_at' => now()]); } catch (\Throwable $e) {}
        }

        foreach ($items as $i => $s) {
            $k = $s['key'] ?? null;
            $st = $k ? ($states[$k] ?? null) : null;
            $items[$i]['state'] = match (true) {
                $st?->state === 'ack' => 'ack',
                // ما أُخفي وهو «مهم» ثم صار حرجاً يعود: الحرجُ لا يُخفى دائماً، يُؤجَّل فقط
                $st?->state === 'dismissed' && ($s['sev'] ?? '') !== 'حرج' => 'dismissed',
                $st?->state === 'snoozed' && $st->snoozed_until?->isFuture() => 'snoozed',
                default => 'open',
            };
            $items[$i]['snoozed_until'] = $st?->snoozed_until ? substr((string) $st->snoozed_until, 0, 10) : null;
            // وما أُجِّل قبل أن يُكتب ما قيل فيه يشمل ما يقوله اليوم
            $items[$i]['told'] = $items[$i]['state'] === 'open' ? [] : ($st->said ?? OneCause::causes($s));
            $items[$i]['can_act'] = (bool) $k;   // بلا مفتاحٍ لا تصرّف (توصيةٌ عامّة)
        }

        // ── Control Plane: Phase 6 (WP-6.3) ──
        // التنبيهاتُ النافذية المفتوحة (alert_instances) إشاراتٌ في الصفّ (ق٣) —
        // **بلا سكّة إقرارٍ ثانية** (critic #5): الإقرارُ الدائم يعيش في
        // alert_instances.acknowledged_by/at وحدَه (مركز التنبيهات)، فالإشارةُ هنا
        // بلا تصرّفٍ محليّ (can_act=false ⇒ لا صفَّ في signal_states أبداً) ورابطُها
        // يودي إلى المركز. القراءةُ بحارس المركز نفسِه: مالكٌ أو monitor.
        array_push($items, ...self::alertSignals($failed));

        // سطرٌ لكلِّ سبب، والأشدُّ أولاً. والتساوي بترتيب من قاله
        $visible = $hidden = [];
        foreach (OneCause::groups($items) as $its) {
            $m = ['state' => self::standing($its)] + OneCause::matter($its);
            // الحرجُ لا يُرفَض رفضاً دائماً — يبقى الزرُّ للتأجيل/الإقرار لا الإخفاء
            $m['can_dismiss'] = $m['can_act'] && $m['sev'] !== 'حرج';
            if (! in_array($m['state'], ['snoozed', 'dismissed'], true)) { $visible[] = $m; continue; }
            $m['snoozed_until'] = $m['state'] === 'snoozed' ? self::returnsOn($its) : null;
            $hidden[] = $m;
        }
        usort($visible, fn ($a, $b) => OneCause::rank($b) <=> OneCause::rank($a));

        return [
            'visible' => $visible,
            'hidden'  => $hidden,   // المؤجَّلُ والمرفوض — لعرضِ «أظهرها» (إعادةُ فتح)
            'counts'  => self::counts($visible),
            'snoozed' => count(array_filter($hidden, fn ($m) => $m['state'] === 'snoozed')),
            'dismissed' => count(array_filter($hidden, fn ($m) => $m['state'] === 'dismissed')),
            'failed'  => $failed,   // مصادرُ تعذّرت قراءتُها — بأسمائها
        ];
    }

    /** @param  list<array<string, mixed>>  $signals @return array{حرج: int, مهم: int, اطّلاع: int} */
    public static function counts(array $signals): array
    {
        return array_replace(['حرج' => 0, 'مهم' => 0, 'اطّلاع' => 0], array_count_values(array_column($signals, 'sev')));
    }

    /**
     * حالُ السبب كحال أشدِّ من يقوله: ما أُجِّل أو أُقِرَّ به لا يقول شيئاً عن أشدَّ منه ظهر بجانبه. والتنبيهُ لا يُتصرَّف
     * فيه هنا وينقل عن غيره، فلا يُبقي سبباً أُجِّل إلا إن كان أشدَّ ممّا نقل عنه.
     *
     * والتصرّفُ يخصّ ما قيل يومَه: من أجّل «الموجز وقف» لم يؤجّل أن التنبيهات وقفت بعده.
     *
     * @param  non-empty-list<array<string, mixed>>  $its
     */
    private static function standing(array $its): string
    {
        if (self::saysMore($its)) return 'open';

        $found = max([0, ...array_map(OneCause::rank(...), array_filter($its, fn ($s) => ! OneCause::passesOn($s)))]);
        $worst = array_fill_keys(['open', 'ack', 'snoozed', 'dismissed'], 0);
        foreach ($its as $s) {
            if (OneCause::passesOn($s) && OneCause::rank($s) <= $found) continue;
            $worst[$s['state']] = max($worst[$s['state']], OneCause::rank($s));
        }
        $off = max($worst['snoozed'], $worst['dismissed']);

        return match (true) {
            $worst['ack'] > 0 && $worst['ack'] >= max($worst['open'], $off) => 'ack',
            $off > 0 && $off >= $worst['open'] && $worst['open'] < self::RANK['حرج'] => $worst['snoozed'] > 0 ? 'snoozed' : 'dismissed',
            default => 'open',
        };
    }

    /**
     * أفي السطر ما لم يكن قد قيل يومَ التصرّف فيه؟
     *
     * @param  non-empty-list<array<string, mixed>>  $its
     */
    private static function saysMore(array $its): bool
    {
        $told = array_merge(...array_map(fn ($s) => $s['told'] ?? [], $its));
        // ما حُفظ قبل أن يُعرف سببُ مفتاحٍ يقوله مفتاحُه
        foreach ($told as $key) array_push($told, ...OneCause::causes(['key' => $key]));
        foreach ($its as $s) {
            // تنبيهُ العدد يعدّ ما لكلٍّ منه سطرُه
            if ($told === [] || ($s['counts'] ?? '') !== '') continue;
            $new = array_diff($says = OneCause::says($s), $told);
            // والتنبيهُ ينقل: ما عُرف سببٌ واحدٌ ممّا يقوله فهو عمّا قيل
            if (OneCause::passesOn($s) ? count($new) === count($says) && $says !== [] : $new !== []) return true;
        }

        return false;
    }

    /**
     * يومَ يعود السببُ المؤجَّل: تنقضي آجالُ من يقولونه واحداً بعد واحد، ولا يعود بانقضاء أجل أخفِّهم وحدَه.
     *
     * @param  non-empty-list<array<string, mixed>>  $its
     */
    private static function returnsOn(array $its): ?string
    {
        $days = array_unique(array_column(array_filter($its, fn ($s) => $s['state'] === 'snoozed'), 'snoozed_until'));
        sort($days);
        foreach ($days as $day) {
            $then = array_map(fn ($s) => $s['state'] === 'snoozed' && $s['snoozed_until'] <= $day ? ['state' => 'open', 'told' => []] + $s : $s, $its);
            if (! in_array(self::standing($then), ['snoozed', 'dismissed'], true)) return $day;
        }

        return null;
    }

    /**
     * **منتِجا الإشارات القابلة للتصرّف** — مصدرٌ واحدٌ يقرؤه العرضُ (`signals`)
     * والحارسُ (`liveByKey`) معاً، فلا تظهر إشارةٌ في الصفّ ويرفض التصرّفُ بها.
     *
     * ① `hub_recommendations` — الإشاراتُ التجارية المنطَّقة (قائمٌ كما هو).
     * ② `AttentionQueue::items` (WP-10.2) — حالةُ النظام: أمنٌ وتشغيلٌ وأخطاءٌ
     *    وتدقيقٌ وجودةٌ وتنفيذ. **منتِجٌ لا محرّك**: يُسقَط عليه تصرّفُ المستخدم
     *    من `signal_states` نفسِها بلا مخزنٍ ثالث، ويُحرَس بحارس مركز كلِّ مصدر
     *    داخلَه — فمن لا يرى مركزاً لا تصله إشارتُه.
     *
     * وسقوطُ أحدِ المنتِجَين لا يُسقط الآخر: الصفُّ الناقصُ خيرٌ من صفحةٍ بيضاء.
     *
     * @param \Closure|null $health مزوّدٌ **كسول** لنموذج `Health::check()` حين
     *        يكون المُنادي قد حسبه (أو سيحسبه) في الطلب نفسِه — فلا يُحسب أثقلُ
     *        قارئٍ مرّتين. النمطُ نفسُه في `AlertEngine::detect($rules, $health)`،
     *        وكسولٌ لا مصفوفةً لأنّ الطرفين مشروطان: صفحةٌ دافئةٌ لا تحتاجه أصلاً.
     * @param list<string> $failed يُضاف إليه اسمُ كلِّ مصدرٍ تعذّرت قراءتُه
     */
    protected static function produced(bool $fresh = false, ?string $projectId = null,
                                       ?\Closure $health = null, array &$failed = []): array
    {
        $items = [];
        try {
            $recs = Recommendations::build($fresh, $projectId);
            $items = $recs['items'];
            array_push($failed, ...($recs['failed'] ?? []));
        } catch (\Throwable $e) {
            $failed[] = 'التوصيات';
            report($e);
        }

        // ── Control Plane: Phase 10 (WP-10.2) ──
        try {
            $queue = AttentionQueue::read(null, $fresh, $health);
            array_push($items, ...$queue['items']);
            array_push($failed, ...$queue['failed']);
        } catch (\Throwable $e) {
            $failed[] = 'حالة النظام';
            report($e);
        }

        // ③ نتائجُ المدقّق (docs/ai-hub/46-ai-roadmap.md §٣) — منتِجٌ ثالثٌ لا محرّك:
        // مُعادةُ التنطيق للمشاهد، والتصرّفُ بها في signal_states نفسِها بلا مخزنٍ رابع
        try {
            // ملاحظةُ الدفاتر: من يرى التنبيهاتِ هنا يراها تنبيهاً فلا تُعرض له مرّتين، ومن يقرأ المالية ولا يعدّلها لا يرفضها عن غيره
            $alerts = hub_is_owner() || hub_monitor() || ! hub_can(auth()->user(), 'fin', 'e');
            foreach (AuditorSignals::visibleTo(auth()->user(), $projectId, $fresh) as $it) {
                if (! $alerts || ($it['detector'] ?? null) !== BooksFindings::KEY) $items[] = $it;
            }
        } catch (\Throwable $e) {
            $failed[] = 'نتائج المدقّق';
            report($e);
        }

        return $items;
    }

    /**
     * (WP-6.3 · ق٣) التنبيهاتُ المفتوحة إشاراتٍ: المُطلقُ «كما هو»، والمُقَرُّ به
     * يبقى ظاهراً بوسمه (شرطُه لم يزل — الإقرارُ سكوتُ جرسٍ لا شفاء). المفتاحُ هو
     * dedup_key نفسُه (يبدأ بـ`alert:`)، وliveByKey لا يعرفه فيرفض disposition
     * عليه بصمتٍ — الإقرارُ الوحيدُ في مركز التنبيهات.
     */
    protected static function alertSignals(array &$failed = []): array
    {
        try {
            if (! Schema::hasTable('alert_instances') || ! (hub_is_owner() || hub_monitor())) return [];

            $sevWord = ['critical' => 'حرج', 'high' => 'مهم', 'medium' => 'مهم', 'low' => 'اطّلاع', 'info' => 'اطّلاع'];
            $out = [];
            $rows = \App\Support\Ops\AlertFindings::visible(DB::table('alert_instances'))->where('status', '!=', 'resolved')
                ->orderByDesc('last_at')->orderByDesc('id')->limit(20)->get();
            foreach ($rows as $a) {
                \App\Support\Ops\AlertFindings::redact($a);
                $lvl = Severity::normalize($a->severity);
                $out[] = [
                    'key' => (string) $a->dedup_key,
                    'sev' => $sevWord[$lvl] ?? 'مهم',
                    'title' => '🔔 ' . mb_substr((string) $a->title, 0, 160)
                        . ($a->status === 'acknowledged' ? ' (مُقَرٌّ به)' : ''),
                    'why' => 'تنبيهٌ نافذيّ ' . ($a->status === 'acknowledged' ? 'مُقَرٌّ به' : 'مُطلق')
                        . ' — رُصد ×' . (int) $a->count,
                    'module' => $a->module ?: null, 'record_id' => $a->record_id ?: null,
                    'url' => route('alerts.center'),
                    'state' => 'open', 'snoozed_until' => null,
                    'can_act' => false, 'can_dismiss' => false,
                    // (WP-10.2) وسمُ النوع: به يفرز مستوى التحكّم إشارةَ النظام
                    // عن الإشارة التجارية — إضافةٌ متوافقةٌ خلفياً لا تغيّر سلوكاً.
                    'type' => 'alert',
                ] + self::aboutAlert($a);
            }

            return $out;
        } catch (\Throwable $e) {
            $failed[] = 'التنبيهات المفتوحة';
            report($e);

            return [];
        }
    }

    /**
     * ما يقوله التنبيه: قاعدتان على المصدر نفسِه تقولان الشيءَ نفسَه، وتنبيهُ العدد يعدّ ما يقوله غيرُه مفصَّلاً.
     *
     * @return array{causes: list<string>, counts?: string}
     */
    private static function aboutAlert(object $a): array
    {
        $causes = $a->incident_id ? ['incidents:' . $a->incident_id] : [];
        // راصدُ الالتزامات ورادارُ المواعيد يقولان الموعدَ نفسَه
        if ($a->rule_id === null && isset(Duties\DutyBook::SOURCES[$a->module]) && filled($a->record_id) && preg_match('/:(late|due|soon)$/', (string) $a->dedup_key) === 1) $causes[] = "{$a->module}:{$a->record_id}:due";
        if ($a->rule_id === null) return ['causes' => $causes];

        $source = explode(':', (string) $a->dedup_key, 3)[1] ?? '';
        if ((string) $a->subject !== '') {
            return ['causes' => [...$causes, ($source === 'health.scheduler' ? 'scheduler.job' : $source) . ':' . $a->subject]];
        }
        $counts = ['errors.critical_count' => 'error.critical:', 'security.failed_logins' => $source . ':', 'security.denials' => $source . ':'][$source] ?? null;

        return ['causes' => [...$causes, $source]] + ($counts === null ? [] : ['counts' => $counts]);
    }

    /**
     * الإشاراتُ الحيّةُ للمستخدم مفهرسةً بمفتاحها — يُحرَس بها التصرّف (لا تصرّفَ على
     * إشارةٍ لا يراها)، ومنها يُؤخَذ module/record_id الموثوقان (لا تخمينٌ من المفتاح).
     */
    public static function liveByKey(bool $fresh = false, ?string $projectId = null): array
    {
        // المنتِجان معاً (WP-10.2): حارسُ التصرّف يقرأ ما يقرؤه العرضُ حرفياً —
        // وإلا رُفض تأجيلُ بندٍ ظاهرٍ في الصفّ بلا سببٍ يفهمه المستخدم.
        $items = self::produced($fresh, $projectId);

        $out = [];
        foreach ($items as $s) {
            if (! empty($s['key'])) $out[$s['key']] = $s;
        }

        return $out;
    }

    /** مجموعةُ المفاتيح الحيّة فقط */
    public static function liveKeys(bool $fresh = false): array
    {
        return array_keys(self::liveByKey($fresh));
    }

    /** ملخّصُ «ما ينتظرني» من الصندوق القائم — عددٌ ومقدّمة، بلا إعادة تجميع */
    protected static function awaiting(): array
    {
        try {
            $items = Inbox::items();

            return ['count' => Inbox::count(), 'items' => array_slice($items, 0, 12)];
        } catch (\Throwable $e) {
            return ['count' => 0, 'items' => []];
        }
    }

    /**
     * تسجيلُ تصرّفٍ على إشارة — بعد التحقّق أنّها **حيّةٌ في صفّ المستخدم نفسِه**
     * (فلا يُتصرَّف على إشارةِ عميلٍ خارج النطاق). يُدمَج بمفتاح `skey` فلا يتكرّر.
     *
     * @param  string  $do  ack | snooze | dismiss | reopen
     * @param  ?string  $projectId  عدسةُ المشروع النشطة — **لازمةٌ** ليُعاد بناءُ الصفّ
     *   نفسِه الذي رآه المستخدم: تحت `?p=PID` يعرض الصفُّ إشاراتٍ منطَّقةً بالمشروع قد
     *   تغيب عن الصفّ العامّ (سادسُ أقدمِ مستحقٍّ للمشروع ليس سادسَ أقدمِ المنشأة). بلا
     *   تمريرها كان الحارسُ يبني الصفَّ العامّ فيرفض إشارةً ظاهرةً في صفّ العدسة.
     */
    public static function disposition(string $skey, string $do, ?string $until = null, ?string $note = null, ?string $projectId = null): bool
    {
        // **خبيئةُ الصفّ نفسِه** (لا `fresh=true`): يكفي التحقّقُ من أنّ المفتاح في صفِّ
        // المستخدم كما رآه — لا إعادةُ بناءٍ قسريّةٌ لكلّ المحرّكات عند كلّ نقرة.
        // والعدسةُ تُمرَّر فيُطابَق الصفُّ المعروض تماماً (لا الصفَّ العامّ).
        [$its, $said] = self::sameCause($skey, $projectId);
        if ($its === []) return false;   // ليست في صفّه → تُرفَض بصمت

        // module/record_id/sev من الإشارة نفسها (موثوقٌ) لا من تخمينِ المفتاح
        $recordId = array_column($its, null, 'key')[$skey]['record_id'] ?? null;
        $u = auth()->user();

        if ($do === 'reopen') {
            SignalState::whereIn('skey', array_column($its, 'key'))->delete();
            hub_audit('إعادةُ فتح إشارة', 'signals', $recordId, $skey);

            return true;
        }

        $state = match ($do) { 'ack' => 'ack', 'snooze' => 'snoozed', 'dismiss' => 'dismissed', default => null };
        if ($state === null) return false;

        // **لا إخفاءَ دائمٌ لإشارةٍ حرجة**: تُقَرّ أو تُؤجَّل تأجيلاً مؤقتاً فقط — فلا
        // يُسكَت خطرٌ حرجٌ متكرّرٌ إلى الأبد (كان الرفضُ الدائمُ يُخفي حرجاً عائداً).
        if ($state === 'dismissed' && in_array('حرج', array_column($its, 'sev'), true)) return false;

        foreach ($its as $sig) {
            $data = [
                'module' => $sig['module'] ?? null, 'record_id' => $sig['record_id'] ?? null,
                'state' => $state, 'by' => $u?->id, 'at' => now(), 'last_seen_at' => now(),
                'company_id' => $u?->company_id,
                'note' => $note ? mb_substr($note, 0, 300) : null,
                'snoozed_until' => $state === 'snoozed'
                    ? \Illuminate\Support\Carbon::parse($until ?: now()->addDay()->toDateString())->endOfDay()
                    : null,
            ] + (hub_has_col('signal_states', 'said') ? ['said' => $said] : []);

            try {
                SignalState::updateOrCreate(['skey' => $sig['key']], $data);
            } catch (\Illuminate\Database\QueryException $e) {
                // سباقُ نقرتين على المفتاح الفريد نفسه: الأولى كتبت الحالةَ المقصودة،
                // فالثانيةُ «نجاحٌ» لا ٥٠٠ (updateOrCreate ليست ذرّيّةً على unique).
                if ((string) $e->getCode() !== '23000') throw $e;
                SignalState::where('skey', $sig['key'])->update($data);
            }
        }
        hub_audit('تصرّفٌ بإشارة: ' . $do, 'signals', $recordId, $skey);

        return true;
    }

    /**
     * ما يُتصرَّف فيه ممّا يقول السببَ نفسَه: تأجيلُ السبب تأجيلُ كلِّ من يقوله، وإلا عاد في الحال من بابٍ آخر.
     * ومعه ما قيل في السطر كلِّه، والتنبيهُ منه.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private static function sameCause(string $skey, ?string $projectId): array
    {
        foreach (OneCause::groups([...self::produced(false, $projectId), ...self::alertSignals()]) as $its) {
            $said = array_values(array_unique(array_merge(...array_map(OneCause::causes(...), $its))));
            $its = array_values(array_filter($its, fn ($s) => ! empty($s['key']) && ! OneCause::passesOn($s)));
            if (in_array($skey, array_column($its, 'key'), true)) return [$its, $said];
        }

        return [[], []];
    }

    /**
     * تشذيبُ التصرّفات اليتيمة: `last_seen_at` يُختَم كلّما رُئيت الإشارةُ حيّةً (عند
     * عرضِ الصفّ أو التصرّف). فصفٌّ لم يُرَ حيّاً منذ مدّةٍ طويلة = إشارتُه حُلَّت
     * وزالت فلا معنى لحالته. النافذةُ **طويلةٌ عمداً** (تشذيبُ اليتيم لا إسقاطُ
     * الحيّ): تأجيلٌ أو رفضٌ لا يُنظَر إليه أشهراً يبقى محترَماً حتى تتجاوز النافذة.
     */
    public static function prune(int $days = 120): int
    {
        if (! Schema::hasTable('signal_states')) return 0;

        return SignalState::where('last_seen_at', '<', now()->subDays($days))->delete();
    }
}
