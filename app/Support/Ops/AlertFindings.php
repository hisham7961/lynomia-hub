<?php

namespace App\Support\Ops;

use App\Models\HubNotification;
use App\Models\User;
use App\Support\Platform\Api;
use App\Support\Platform\RecordCompany;
use App\Support\Platform\Severity;
use App\Support\Sources\MirrorAudience;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\SourceCheck;
use App\Support\Workforce\TaskOrigin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * **تنبيهاتُ المحرّكات** (المبيعات والجودة وما يلحق بها) على جدول `alert_instances` نفسِه.
 *
 * البابُ العامّ `AlertEngine::raise/settle`، وهذا تنفيذُه. صفٌّ واحدٌ لكل مفتاح: الرفعُ الثاني يحدّثه
 * ولا يكرّره، وكلُّ مستلمٍ يُبلَّغ مرّةً في الوقوع الواحد، والقارئُ لا يرى إلا ما تتيحه له شركتُه ووحدتُه.
 * وصفوفُ القواعد (`rule_id`) لا تمرّ من هنا: لها دورتُها في `AlertEngine::upsert`.
 */
final class AlertFindings
{
    /**
     * عودةُ الشرط خلال هذه الدقائق من شفائه **تتمّةُ الوقوع نفسِه** (لا إشعارَ ثانياً، والإقرارُ باقٍ)،
     * وبعدها وقوعٌ جديدٌ بإشعارٍ جديد. يبدّلها `reopen_after_min` في النتيجة الواحدة.
     */
    public const REOPEN_AFTER_MIN = 1440;

    /** أوّلُ نصِّ ما أُغلق ولم يتعافَ (حُذف مصدرُه مثلاً) */
    private const CLOSED = 'أُغلق بلا تعافٍ: ';

    /** فعلُ الإقرار في التدقيق، من مركز التنبيهات ومن صفحة الإشعار */
    public const ACKNOWLEDGED = 'إقرار تنبيه';

    /**
     * @param array{title:string, module?:?string, record_id?:?string, company_id?:?string, severity?:?string,
     *     body?:?string, link?:?string, recipients?:array<int,string>, domain?:?string, subject?:?string,
     *     reopen_after_min?:int, fields?:list<string>} $finding
     *     `fields`: مفاتيحُ حقول الوحدة التي كُتبت قيمُها في العنوان أو النصّ (مثل `amount`) — من حُجب عنه
     *     أحدُها لا يُشعَر، ويقرأ في المركز سطراً عامّاً بلا قيمة. لا تُسقطها إن ذكرتَ مبلغاً أو راتباً.
     * @return array{id:?int, outcome:string, status:?string, notified:list<string>, escalated:list<string>}
     *     outcome: raised (وقوعٌ جديد) · updated (قائمٌ حُدّث) · reopened (عاد ضمن نافذته) · unavailable (قبل الهجرة)
     *     escalated: من فوق المُبلَّغين، حين يُؤكَّد السببُ بعد مهلة الإقرار (`AlertEscalation`)
     */
    public static function raise(string $key, array $finding): array
    {
        $key = self::key($key);
        $title = mb_substr(trim((string) ($finding['title'] ?? '')), 0, 300);
        if ($title === '') throw new \InvalidArgumentException('تنبيهٌ بلا عنوان');
        if (! hub_has_col('alert_instances', 'episode')) {
            return ['id' => null, 'outcome' => 'unavailable', 'status' => null, 'notified' => [], 'escalated' => []];
        }

        $module = filled($finding['module'] ?? null) ? (string) $finding['module'] : null;
        $record = $module !== null && filled($finding['record_id'] ?? null) ? (string) $finding['record_id'] : null;
        $company = filled($finding['company_id'] ?? null) ? (string) $finding['company_id']
            : ($record !== null ? RecordCompany::of((string) $module, $record) : null);
        $row = [
            'module' => $module === null ? null : mb_substr($module, 0, 60), 'record_id' => $record,
            'company_id' => $company, 'title' => $title, 'severity' => Severity::normalize($finding['severity'] ?? 'medium'),
            'body' => filled($finding['body'] ?? null) ? mb_substr((string) $finding['body'], 0, 4000) : null,
            'link' => self::internalLink($finding['link'] ?? null),
            'subject' => filled($finding['subject'] ?? null) ? mb_substr((string) $finding['subject'], 0, 120) : null,
            'domain' => mb_substr((string) ($finding['domain'] ?? 'business'), 0, 24),
            'shown_fields' => ($f = array_filter(array_map('strval', (array) ($finding['fields'] ?? []))))
                ? mb_substr(implode(',', $f), 0, 300) : null,
        ];
        $window = max(0, (int) ($finding['reopen_after_min'] ?? self::REOPEN_AFTER_MIN));
        $now = now();

        // الصفُّ يُحجز قبل المعاملة: الفهرسُ الفريد يُبقي واحداً من رافعَين متزامنين، والقفلُ يُسلسلهما بعده
        if (! DB::table('alert_instances')->where('dedup_key', $key)->exists()) {
            DB::table('alert_instances')->insertOrIgnore($row + [
                'dedup_key' => $key, 'status' => 'triggered', 'episode' => 0, 'count' => 0,
                'first_at' => $now, 'last_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                'request_id' => mb_substr((string) Api::requestId(), 0, 40) ?: null,
            ]);
        }

        return DB::transaction(function () use ($key, $row, $window, $now, $finding) {
            $cur = DB::table('alert_instances')->where('dedup_key', $key)->lockForUpdate()->orderBy('id')->first();
            if (! $cur || $cur->rule_id !== null) throw new \RuntimeException('مفتاحُ التنبيه محجوزٌ لقاعدة: ' . $key);

            $told = array_values(array_map('strval', (array) json_decode((string) $cur->notified_to, true)));
            $upd = $row + ['last_at' => $now, 'updated_at' => $now, 'count' => (int) $cur->count + 1];
            $outcome = 'updated';
            $status = (string) $cur->status;
            $back = $status === 'resolved';
            $lapsed = $back && (! $cur->resolved_at || Carbon::parse($cur->resolved_at)->lte($now->copy()->subMinutes($window)));

            if ((int) $cur->episode === 0 || $lapsed) {
                $outcome = 'raised';
                $status = 'triggered';
                $told = [];
                $upd = ['episode' => (int) $cur->episode + 1, 'status' => $status, 'count' => 1, 'first_at' => $now,
                    'resolved_at' => null, 'acknowledged_by' => null, 'acknowledged_at' => null, 'incident_id' => null] + AlertEscalation::opened() + $upd;
            } elseif ($back) {
                $outcome = 'reopened';
                $status = $cur->acknowledged_at ? 'acknowledged' : 'triggered';
                $upd = ['status' => $status, 'resolved_at' => null] + AlertEscalation::returned() + $upd;
            }

            $new = $status === 'acknowledged' ? []   // الإقرارُ يُسكت الجرس والعدّادُ يستمرّ
                : self::tell((array) ($finding['recipients'] ?? []), $told, $row + ['id' => (int) $cur->id]);
            if ($new) $upd['notified_at'] = $now;
            $upd['notified_to'] = json_encode([...$told, ...$new]);
            $up = self::climb($cur, $row + ['id' => (int) $cur->id], array_values([...$told, ...$new]));
            if ($up) $upd += ['escalated_at' => $now, 'escalated_to' => json_encode($up)];
            DB::table('alert_instances')->where('id', $cur->id)->update($upd);

            return ['id' => (int) $cur->id, 'outcome' => $outcome, 'status' => $status, 'notified' => $new, 'escalated' => $up];
        }, 3);
    }

    /** أُغلق هذا الصفُّ ولم يتعافَ ما نبّه عنه؟ */
    public static function endedUnrecovered(object $row): bool
    {
        return ($row->status ?? null) === 'resolved' && str_starts_with((string) ($row->body ?? ''), self::CLOSED);
    }

    /**
     * زال الشرط: يصير «تعافى» بلا إشعار. يعيد true إن كان مفتوحاً فأُغلق.
     *
     * @param ?string $why سببُ الإغلاق حين لم يتعافَ شيء: يُكتب أوّلَ النصّ وفي خطّ الحادثة
     */
    public static function settle(string $key, ?string $why = null): bool
    {
        $key = self::key($key);
        $incident = DB::transaction(function () use ($key, $why) {
            $cur = DB::table('alert_instances')->where('dedup_key', $key)->whereNull('rule_id')
                ->lockForUpdate()->orderBy('id')->first();
            if (! $cur || $cur->status === 'resolved') return false;
            DB::table('alert_instances')->where('id', $cur->id)->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]
                + ($why === null ? [] : ['body' => mb_substr(trim(self::CLOSED . $why . '. ' . $cur->body), 0, 4000)]));

            return [(string) $cur->incident_id, (string) $cur->title];
        }, 3);
        if ($incident === false) return false;
        if ($incident[0] !== '') {
            AlertEngine::noteRecovery($incident[0], ($why === null ? 'زال شرطُ التنبيه: ' : 'أُغلق التنبيهُ بلا تعافٍ (' . $why . '): ') . mb_substr($incident[1], 0, 180));
        }

        return true;
    }

    /**
     * إقرارٌ واحدٌ لكلّ بابٍ: يُسكت الجرسَ ويمنع التصعيد، ويبقى التنبيهُ مفتوحاً حتى يزول سببُه.
     *
     * @return 'done'|'already'|'resolved'|'denied'
     */
    public static function acknowledge(string $id, User $by): string
    {
        return DB::transaction(function () use ($id, $by) {
            $a = DB::table('alert_instances')->where('id', $id)->lockForUpdate()->orderBy('id')->first();
            if (! $a || ! self::mayAcknowledge($a, $by)) return 'denied';
            if ($a->status !== 'triggered') return $a->status === 'resolved' ? 'resolved' : 'already';
            DB::table('alert_instances')->where('id', $a->id)->update([
                'status' => 'acknowledged', 'acknowledged_by' => $by->id, 'acknowledged_at' => now(), 'updated_at' => now(),
            ]);
            // سجلُّ النشاط يقرؤه كلُّ الفريق بلا وحدة: وعنوانُ تنبيهِ شركةٍ قد يسمّي عميلاً أو صنفاً
            hub_audit(self::ACKNOWLEDGED, null, null, $a->rule_id === null && $a->company_id !== null ? 'تنبيهٌ يخصّ شركةً واحدة' : mb_substr((string) $a->title, 0, 290));

            return 'done';
        }, 3);
    }

    /** المالكُ دائماً. ومن أُبلغ بتنبيهِ محرّكٍ إن كان عدمُ الإقرار يصعد به، وما دام يحقّ له أن يراه */
    private static function mayAcknowledge(object $a, User $u): bool
    {
        if (hub_is_owner($u)) return true;
        if (AlertEscalation::hours() === 0 || $a->rule_id !== null) return false;
        $told = [...(array) json_decode((string) $a->notified_to, true), ...(array) json_decode((string) ($a->escalated_to ?? ''), true)];

        return in_array((string) $u->id, array_map('strval', $told), true) && self::mayKnow($u, (array) $a);
    }

    /**
     * حالُ التنبيه وراء كلِّ إشعارٍ من إشعارات صاحبها، بمعرّف الإشعار. لا شيءَ والتصعيدُ مطفأ: فالإقرارُ عندها للمالك
     * من مركزه، ولا يُعرض هنا ما لا يُفعل.
     *
     * @param iterable<HubNotification> $list
     * @return array<string, array{status: string, acknowledged_by: ?string, acknowledged_at: ?string, can_acknowledge: bool}>
     */
    public static function standing(iterable $list, ?User $u): array
    {
        $of = [];
        foreach ($list as $n) if ($n->alert_id !== null) $of[(string) $n->id] = (int) $n->alert_id;
        if ($u === null || $of === [] || AlertEscalation::hours() === 0) return [];
        $alerts = DB::table('alert_instances')->whereNull('rule_id')->whereIn('id', array_unique($of))->orderBy('id')->get()->keyBy('id');
        $names = User::withTrashed()->whereIn('id', $alerts->pluck('acknowledged_by')->filter()->unique()->all())->pluck('name', 'id');
        $state = $alerts->map(fn (object $a) => [
            'status' => (string) $a->status,
            'acknowledged_by' => $a->acknowledged_by === null ? null : (string) ($names[$a->acknowledged_by] ?? ''),
            'acknowledged_at' => $a->acknowledged_at === null ? null : Carbon::parse($a->acknowledged_at)->toIso8601String(),
            'can_acknowledge' => $a->status === 'triggered' && self::mayAcknowledge($a, $u),
        ])->all();

        return array_filter(array_map(fn (int $id) => $state[$id] ?? null, $of));
    }

    /**
     * **ما يراه القارئُ من `alert_instances`** — يُطبَّق على كلّ قارئٍ وكلّ عدّاد.
     *
     * الشركةُ: تنبيهُ شركةٍ لا يراه إلا من يرى الشركة. وتنبيهُ قاعدةٍ بلا شركة شأنُ النظام كلِّه فيبقى
     * كما كان. وتنبيهُ محرّكٍ بلا شركةٍ ولا سجلّ لا يراه المعزول. ثم تنبيهاتُ المحرّكات تتبع حقَّ الوحدة
     * ونطاقَ السجلّ نفسِه.
     */
    public static function visible($q, ?User $user = null)
    {
        $user = $user ?? auth()->user();
        if (! $user) return $q->whereRaw('1 = 0');
        if (hub_is_owner($user)) return $q;

        // أرقامُ المرآة على مستوى الشركة: من لا يقرأ شاشتَها الآن (حُجب عنه أو أُوقف عرضُها) لا يقرأ تنبيهَها
        foreach (MirrorAudience::DOMAINS as $domain) {
            $may = MirrorAudience::companies($domain, $user);
            $q->where(fn ($w) => $w->whereNull('domain')->orWhere('domain', '!=', $domain)->orWhereNotNull('rule_id')->orWhereIn('company_id', $may));
        }
        // ومطابقةُ المصدر لمن يقرأ أرقامَه، ومطابقةُ مجالٍ (الدفتر والمخزون والمشتريات) لا يقرؤها من لا يقرأ ذلك المجال
        $sales = MirrorScope::hubCompanies($user);
        $q->where(fn ($w) => $w->whereNull('domain')->orWhere('domain', '!=', SourceCheck::DOMAIN)->orWhereNotNull('rule_id')->orWhereIn('company_id', $sales));
        foreach (array_filter(array_column(SourceCheck::PARTS, 'area', 'module')) as $module => $area) {
            $may = MirrorScope::areaCompanies($area, $user);
            $q->where(fn ($w) => $w->whereNull('domain')->orWhere('domain', '!=', SourceCheck::DOMAIN)->orWhereNull('module')->orWhere('module', '!=', $module)->orWhereIn('company_id', $may));
        }

        if (($cos = hub_company_ids($user)) !== null) {
            $q->where(fn ($w) => $w->whereIn('company_id', $cos)->orWhere(fn ($n) => $n->whereNull('company_id')
                ->where(fn ($r) => $r->whereNotNull('rule_id')->orWhereNotNull('record_id'))));
        }

        $mods = DB::table('alert_instances')->whereNull('rule_id')->whereNotNull('module')->distinct()->pluck('module')
            ->filter(fn ($m) => ($def = hub_mod((string) $m)) && hub_can($user, (string) $m, 'v'))->values();

        return $q->where(function ($w) use ($mods, $user) {
            $w->whereNotNull('rule_id')->orWhereNull('module');
            foreach ($mods as $m) {
                $w->orWhere(fn ($x) => $x->where('module', $m)->where(fn ($y) => $y->whereNull('record_id')
                    ->orWhereIn('record_id', hub_scope(DB::table(hub_mod((string) $m)['table'])->select('id'), (string) $m, $user))));
            }
        });
    }

    /** سطرٌ عامٌّ لمن حُجب عنه حقلٌ تظهر قيمتُه في النصّ — يُطبَّق على كلّ صفٍّ يُعرض */
    public static function redact(object $row, ?User $user = null): object
    {
        if (self::hidden($user ?? auth()->user(), $row->module ?? null, (string) ($row->shown_fields ?? ''))) {
            $row->title = 'تنبيهٌ في ' . (hub_mod((string) $row->module)['label'] ?? $row->module) . ' فيه حقلٌ محجوبٌ عنك';
            $row->body = null;
        }

        return $row;
    }

    // ── داخليّ ──

    private static function hidden(?User $u, ?string $module, string $fields): bool
    {
        foreach ($module === null ? [] : array_filter(explode(',', $fields)) as $f) {
            if (hub_field_mode($u, $module, $f) === 'hide') return true;
        }

        return false;
    }

    /**
     * يُبلِّغ من يحقّ له ولم يُبلَّغ في هذا الوقوع — والحقُّ يُفحص لحظةَ الإرسال لا لحظةَ حساب القائمة.
     *
     * @param list<string> $told
     * @return list<string> من أُبلغ الآن
     */
    private static function tell(array $recipients, array $told, array $row): array
    {
        $ids = array_values(array_diff(array_unique(array_filter(array_map('strval', $recipients))), $told));
        if (! $ids) return [];
        $out = [];
        foreach (User::with('role')->findMany($ids)->sortBy('id') as $u) {
            if (! self::mayKnow($u, $row)) continue;
            self::bell($u, $row, '🔔 ' . self::said($row));
            $out[] = (string) $u->id;
        }

        return $out;
    }

    /**
     * مضت مهلةُ الإقرار والسببُ مؤكَّدٌ الآن: يُبلَّغ من فوق المُبلَّغين ممّن يحقّ له أن يرى هذا التنبيهَ نفسَه.
     * والصفُّ مقفولٌ عند مناديه، فلا تصعد نوبةٌ مرّتين. وما لم يبلغ أحداً لا يُختم.
     *
     * @param list<string> $told
     * @return list<string>
     */
    private static function climb(object $cur, array $row, array $told): array
    {
        if (! AlertEscalation::due($cur)) return [];
        $out = [];
        foreach (AlertEscalation::above($told, fn (User $u) => self::mayKnow($u, $row)) as $u) {
            self::bell($u, $row, AlertEscalation::line((string) $cur->unanswered_since, self::said($row)), true);
            $out[] = (string) $u->id;
        }

        return $out;
    }

    private static function said(array $row): string
    {
        return $row['title'] . ($row['body'] === null ? '' : ' — ' . $row['body']);
    }

    private static function bell(User $u, array $row, string $text, bool $escalated = false): void
    {
        HubNotification::create([
            'user_id' => $u->id, 'kind' => 'alert', 'module' => $row['module'], 'record_id' => $row['record_id'], 'text' => $text,
            'read' => false, 'created_at' => now(), 'severity' => $row['severity'], 'alert_id' => $row['id'], 'escalated' => $escalated,
        ] + (hub_has_col('notifications_hub', 'link') ? ['link' => $row['link']] : []));
    }

    /** حسابٌ نشطٌ داخليّ، يرى الوحدة، والشركةَ، والسجلَّ إن كان وراء التنبيه سجلّ */
    private static function mayKnow(User $u, array $row): bool
    {
        if ($u->status !== User::STATUS_ACTIVE || hub_is_client($u)) return false;
        if ($row['module'] !== null && (! hub_mod($row['module']) || ! hub_can($u, $row['module'], 'v'))) return false;
        if (self::hidden($u, $row['module'], (string) $row['shown_fields'])) return false;
        if (in_array($row['domain'], MirrorAudience::DOMAINS, true) && MirrorAudience::companies($row['domain'], $u, [(string) $row['company_id']]) === []) return false;
        if ($row['domain'] === SourceCheck::DOMAIN && MirrorScope::denied($u) !== null) return false;
        if ($row['domain'] === SourceCheck::DOMAIN && ($area = SourceCheck::areaOf($row['module'])) !== null && MirrorScope::deniedArea($area, $u) !== null) return false;
        $cos = hub_company_ids($u);
        if ($cos !== null && $row['company_id'] !== null && ! in_array($row['company_id'], $cos, true)) return false;
        if ($cos !== null && $row['company_id'] === null && $row['record_id'] === null) return false;

        return $row['record_id'] === null || hub_scope(
            DB::table(hub_mod($row['module'])['table'])->where('id', $row['record_id']), $row['module'], $u)->exists();
    }

    /** مفتاحٌ بعرض عموده؛ الأطولُ يُختصر ببصمته، ومفاتيحُ القواعد (`alert:`) محجوزةٌ لها */
    private static function key(string $key): string
    {
        $key = trim($key);
        if ($key === '' || str_starts_with($key, 'alert:')) throw new \InvalidArgumentException('مفتاحُ تنبيهٍ غير صالح: ' . $key);

        return mb_strlen($key) <= 191 ? $key : mb_substr($key, 0, 150) . ':' . sha1($key);
    }

    /** مسارٌ داخليّ وحدَه (`/m/…`) — لا نطاقَ خارجيّاً ولا مخطّطاً */
    private static function internalLink(mixed $link): ?string
    {
        return TaskOrigin::path($link);
    }
}
