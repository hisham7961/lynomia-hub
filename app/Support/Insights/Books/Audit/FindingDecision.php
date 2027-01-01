<?php

namespace App\Support\Insights\Books\Audit;

use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Metrics\Books\Books;
use App\Support\Ops\Remediation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **قرارُ الإنسان في ملاحظة:** السجلُّ صحيح، أو مقبولٌ كما هو بسببه، أو يحتاج عملاً فتُفتح له مهمّة.
 *
 *  - يقرّر من يحرّر القيودَ في Hub ويرى كلَّ ما في الملاحظة: من حُجب عنه شيءٌ منها لا يحكم فيها.
 *  - والقرارُ في ما رآه: إن تبدّل السجلُّ منذ فتح الصفحة رُدّ القرارُ ليقرأه من جديد.
 *  - ولا يكتب شيئاً في أودو. وسجلُّ التدقيق يقول من قرّر وماذا، ولا يحمل السببَ ولا المبلغ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Audit/FindingRegister.php
 */
final class FindingDecision
{
    public const AUDIT_DECIDED = 'قرار في ملاحظة دفاتر';

    /** ما رآه من حُجبت عنه الضريبة: في حال المستند متبقّيه، فتُعرف منه */
    public static function sum(string $state): string
    {
        return hash_hmac('sha256', $state, (string) config('app.key'));   // بمفتاح: المبلغُ يُعرف بالتجربة من بصمةٍ بلا مفتاح
    }

    /** القرارُ ⇒ [كما يُعرض بعده، ما يعنيه لمن يختاره] */
    public const WHAT = [
        'fine' => ['السجلُّ صحيح', 'راجعتُه ولا خطأ فيه.'],
        'accepted' => ['مقبولٌ كما هو', 'ما لوحظ صحيح، ونتركه لسببٍ أكتبه.'],
        'task' => ['يحتاج عملاً', 'أفتح مهمّةً لمن يصحّحه في أودو.'],
    ];

    /** وإعادتُها إلى الانتظار */
    public const AGAIN = 'again';

    public const REASON_MAX = 500;

    /** لماذا لا يقرّر هذا القارئُ في هذه الملاحظة. null = له ذلك */
    public static function why(User $u, Books $b, object $f): ?string
    {
        return match (true) {
            ! self::reads($u) => 'القرارُ لمن يملك تحريرَ القيود في Hub.',
            $f->gone_at !== null => 'زالت هذه الملاحظة، فلا قرارَ يلزم.',
            $f->partner_odoo_id !== null && ! $b->names => 'اسمُ الطرف محجوبٌ عن حسابك، والقرارُ لمن يرى الملاحظةَ كاملة.',
            ! $b->cash && in_array($f->kind, ['entry', 'payment', 'document'], true) && FindingDocument::of($b, $f)['withheld'] => 'في القيد سطرُ نقدٍ محجوبٌ عن حسابك، والقرارُ لمن يرى الملاحظةَ كاملة.',
            default => null,
        };
    }

    /** يحرّر القيودَ بلا موافقةٍ مسبقة */
    public static function reads(User $u): bool
    {
        return hub_can($u, 'entries', 'e') && ! hub_needs_approval($u, 'entries', 'e');
    }

    /** من يقرّر في دفاتر هذه الشركة @return list<string> */
    public static function deciders(string $companyId): array
    {
        $q = User::with('role');
        $q->whereIn('id', BooksWatch::readers($companyId))->orderBy('id');

        return array_values($q->get()->filter(fn (User $u) => self::reads($u))->map(fn (User $u) => (string) $u->id)->all());
    }

    /**
     * @param  array{decision?: ?string, reason?: ?string, seen?: ?string, title?: ?string, assignee_id?: ?string, due?: ?string}  $in
     * @return array{ok: bool, code: string, why: ?string, task: ?Task}
     */
    public static function decide(User $u, string $id, array $in): array
    {
        $no = fn (string $code, string $why) => ['ok' => false, 'code' => $code, 'why' => $why, 'task' => null];
        $one = BooksFindings::one($u, $id);
        if ($one === null) return $no('missing', 'لا ملاحظةَ بهذا الرابط ضمن ما تراه');
        $what = (string) ($in['decision'] ?? '');
        if ($what !== self::AGAIN && ! isset(self::WHAT[$what])) return $no('decision', 'اختر قراراً');
        $reason = trim((string) ($in['reason'] ?? ''));
        if ($what === 'accepted' && mb_strlen($reason) < 3) return $no('reason', 'اكتب لماذا يُقبل كما هو');
        if (mb_strlen($reason) > self::REASON_MAX) return $no('reason', 'السببُ أطولُ من ' . self::REASON_MAX . ' حرف');

        $res = DB::transaction(function () use ($u, $id, $in, $no, $one, $what, $reason) {
            // القفلُ قبل القراءة: قرارُ زميلٍ أو فحصٌ جديدٌ في اللحظة نفسِها يُرى هنا
            $f = DB::table('books_findings')->where('id', $id)->lockForUpdate()->first();
            if ($f === null) return $no('missing', 'لا ملاحظةَ بهذا الرابط ضمن ما تراه');
            if (($why = self::why($u, $one['books'], $f)) !== null) return $no('forbidden', $why);
            if (! in_array((string) ($in['seen'] ?? ''), [$f->state, self::sum($f->state)], true)) return $no('changed', 'تبدّل السجلُّ منذ فتحتَ الصفحة. اقرأه من جديدٍ ثم قرّر.');
            $c = AuditCatalogue::of($f->check_key);
            $task = null;
            if ($what === 'task') {
                $r = self::task($u, $f, $c, $in);
                if (is_string($r)) return $no('task', $r);
                $task = $r;
            }
            $again = $what === self::AGAIN;
            if ($again && $f->decision === null) return ['ok' => true, 'code' => 'same', 'why' => null, 'task' => null];
            DB::table('books_findings')->where('id', $id)->update(['decision' => $again ? null : $what, 'decided_state' => $again ? null : $f->state, 'reason' => $again || $reason === '' ? null : $reason, 'decided_by' => $again ? null : $u->id,
                'decided_at' => $again ? null : now(), 'task_id' => $task === null ? $f->task_id : (string) $task->id, 'updated_at' => now()]);
            // ما هو عن التكلفة يُكتب بلا قوله: السجلُّ والمهمّةُ يبلغان من حُجبت عنه
            $quiet = $c['cost'] ?? false;
            hub_audit(self::AUDIT_DECIDED, 'entries', null, mb_substr($quiet ? self::title($f) : $c['title'] . ' · ' . $f->reference, 0, 300),
                ['after' => ['القرار' => $again ? 'أُعيدت إلى الانتظار' : self::WHAT[$what][0], 'الملاحظة' => $quiet ? 'مراجعةُ أمر بيع' : ($c['conditions'][$f->found_as] ?? $f->found_as), 'رقمُها' => $f->id]]);

            return ['ok' => true, 'code' => 'saved', 'why' => null, 'task' => $task];
        }, 3);
        // تنبيهُ الشركة يعدّ ما ينتظر: ينقص بهذا القرار، ويُغلق بآخرِه
        if ($res['code'] === 'saved') BooksAudit::alert($one['books']->companyId);

        return $res;
    }

    /** أيفتح مهمّةً من هنا؟ من تمرّ مهامُّه بالموافقة لا يلتفّ عليها بهذا الزرّ */
    public static function mayOpenTask(User $u): bool
    {
        return hub_can($u, 'tasks', 'a') && ! hub_needs_approval($u, 'tasks', 'a');
    }

    /**
     * مهمّةٌ واحدةٌ للملاحظة، برقم المستند ورابطه وبلا مبلغٍ ولا اسم: قد تُسند إلى من لا يراهما.
     *
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $in
     * @return Task|string نصٌّ = لماذا لم تُفتح
     */
    private static function task(User $u, object $f, array $c, array $in): Task|string
    {
        if (! self::mayOpenTask($u)) return 'فتحُ المهمّة يحتاج صلاحيةَ إنشاء المهامّ بلا موافقةٍ مسبقة';
        $to = trim((string) ($in['assignee_id'] ?? '')) ?: null;
        if ($to !== null && ! isset(SalesFollowUp::assignable((string) $f->company_id)[$to])) throw ValidationException::withMessages(['assignee_id' => 'هذا الشخص لا يرى مهامَّ هذه الشركة']);
        $due = trim((string) ($in['due'] ?? '')) ?: now()->addDays(7)->toDateString();
        $title = mb_substr(trim((string) ($in['title'] ?? '')) ?: self::title($f), 0, 200);

        return Remediation::open(['kind' => 'books', 'module' => 'entries', 'record' => null, 'key' => 'books:' . $f->company_id . ':' . substr($f->fingerprint, 0, 40), 'title' => $title, 'name' => $title,
            'body' => ($c['cost'] ?? false) ? 'في تدقيق الدفاتر ملاحظةٌ عن هذا الأمر، يقرؤها من الرابط من له ذلك.' : $c['conditions'][$f->found_as] . '. ' . $c['do'], 'company_id' => (string) $f->company_id, 'project_id' => null, 'link' => route('companybooks.finding', ['id' => $f->id], false)], ['assignee_id' => $to, 'due' => $due], $u)['task'];
    }

    public static function title(object $f): string
    {
        $c = AuditCatalogue::of($f->check_key);

        return (($c['cost'] ?? false) ? 'مراجعة أمر البيع' : $c['title']) . ': ' . $f->reference;
    }
}
