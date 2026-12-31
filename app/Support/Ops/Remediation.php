<?php

namespace App\Support\Ops;

use App\Models\Task;
use App\Support\Access\CompanyAuthority;
use Illuminate\Support\Str;
use App\Models\User;
use App\Support\Platform\RecordCompany;
use App\Support\Platform\Redactor;
use App\Support\Workforce\TaskOrigin;
use Illuminate\Support\Facades\DB;

/**
 * أفعالُ المعالجة (WP-8.5 · spec §6.13 · §31).
 *
 * «نتيجةٌ» بلا فعلٍ يُغلقها ليست إدارةً — هي لوحةُ شكوى. والفعلُ **لا يُخترع
 * له نظام**: المهامُّ نظامٌ قائمٌ بمسؤولٍ وموعدٍ وأولويةٍ وسجلِّ إغلاق، فزرُّ
 * «أنشئ مهمّةَ معالجة» يكتب مهمّةً كما يفعل `ErrorCenterController::toTask`
 * حرفياً — لا جدولَ «إجراءاتٍ تصحيحية» ثانياً بجانبه.
 *
 * ثلاثةُ التزاماتٍ تجعله فعلاً لا زرّاً:
 *  • **ذاكرةٌ تمنع التكرار** — النقرةُ العاشرة تفتح المهمّةَ الأولى لا العاشرة، ولو تزامنتا:
 *    `remediation_links` صفٌّ فريدٌ لكل نتيجةٍ يُقفل قبل الفحص. وإن أُغلقت مهمّتُها وعادت
 *    المشكلةُ فُتحت لها مهمّةٌ جديدة — المغلقةُ لا تعالج شيئاً.
 *  • **رابطٌ عكسيّ بنمط البيت** — عمودُ `task_id` على المصدر حيث يوجد، وإلا
 *    `tasks.meta.origin = {kind, module, key}` (مفتاحُ `(module, record_id)`
 *    متعدّدُ الأشكال نفسُه الذي يربط التعليقاتِ والمرفقاتِ والقياسات).
 *  • **أثرٌ** — من فتح، ولأيّ نتيجة، ومتى (§31).
 */
class Remediation
{
    /** أصنافُ النتائج التي تُعالَج — وكلُّ صنفٍ يقول وحدتَه ونصَّ مهمّته */
    public const KINDS = [
        'quality' => 'نتيجة جودة بيانات',
        'kpi'     => 'مؤشّر خارج الهدف',
        'okr'     => 'هدف متعثّر',
        'sla'     => 'خرق SLA',
        // يفتحها محرّكُ المبيعات من شاشته لا من `/remediation` (المصدرُ يتحقّق منه هو)
        'sales'   => 'نتيجة مبيعات',
        'supply'  => 'صنف ينفد',
        'customer' => 'عميل توقّف عن الشراء',
        'compliance' => 'التزام أو خطر يحتاج عملاً',
        'continuity' => 'خطة استمرارية تحتاج عملاً',
        'cash' => 'متابعة النقد القادم',
        'budget' => 'متابعة مصروف مقابل موازنته',
        'market' => 'متابعة السوق',
        'presence' => 'موقع يحتاج عملاً',
        'value' => 'تحسين لم يُقَس',
        'process' => 'عمل جاوز مهلته',
        'change' => 'مراجعة ما تغيّر في الأرقام',
        // يفتحها قرارُ «يحتاج عملاً» من صفحة الملاحظة
        'books' => 'ملاحظة في الدفاتر',
        // يفتحها من اعتمد اقتراحَ موظفٍ رقميّ (`Ai\Workforce\FollowUp`)
        'digital' => 'متابعة اقترحها موظف رقمي',
    ];

    /** الأولويةُ الافتراضية لكل صنف — تُعلَن ولا تُخترع عند كل نداء */
    public const PRIORITY = [
        'quality' => 'متوسطة', 'kpi' => 'عالية', 'okr' => 'عالية', 'sla' => 'عاجلة',
        'sales' => 'عالية', 'supply' => 'عالية', 'customer' => 'عالية', 'digital' => 'متوسطة',
        'compliance' => 'عالية', 'continuity' => 'عالية', 'cash' => 'عالية', 'budget' => 'عالية', 'market' => 'متوسطة', 'presence' => 'عالية', 'value' => 'متوسطة', 'process' => 'متوسطة', 'books' => 'عالية', 'change' => 'عالية',
    ];

    /** عرضُ عمود `tasks.title` — القصُّ بـ`mb_substr` عند الكاتب لا عند المحرّك */
    public const TITLE_MAX = 300;

    /**
     * مهمّةُ المعالجة القائمة لهذه النتيجة إن وُجدت — **الذاكرة**.
     * المفتاحُ نصٌّ واحدٌ (`kind:...`) يُستعلَم بمسار JSON محايدٍ للمحرّكين،
     * على نمط `meta->fingerprint` القائم في `helpers.php`.
     */
    public static function existing(string $key): ?Task
    {
        $linked = hub_has_col('remediation_links', 'task_id')
            ? DB::table('remediation_links')->where('origin_key', self::linkKey($key))->value('task_id') : null;
        if ($linked && ($task = Task::find($linked))) return $task;

        return Task::where('meta->origin->key', $key)->orderBy('id')->first();
    }

    /**
     * افتح مهمّةَ معالجةٍ لنتيجة — أو أعِد القائمةَ ما دامت مفتوحة.
     *
     * الشركةُ من `company_id` وإلا من السجلّ نفسِه. و`link` (اختياريّ) مسارٌ داخليٌّ للعودة إلى المصدر
     * حين لا يكفي رابطُ السجلّ. و`$actor` من تُنسب إليه وتُفحص صلاحيتُه — وإلا صاحبُ الجلسة.
     *
     * @param  array{kind:string,module:?string,record:?string,key:string,title:string,
     *               body:string,company_id:?string,project_id:?string,name:?string,link?:?string}  $origin
     * @return array{task: Task, created: bool}
     */
    public static function open(array $origin, array $input = [], ?User $actor = null): array
    {
        $actor = $actor ?? auth()->user();
        $kind = (string) $origin['kind'];
        abort_unless(isset(self::KINDS[$kind]), 422, 'صنفُ معالجةٍ غير معروف');
        abort_unless(hub_can($actor, 'tasks', 'a'), 403, 'إنشاء المهام يتطلب صلاحيتها');

        $key = (string) $origin['key'];
        abort_if($key === '', 422, 'نتيجةٌ بلا مفتاح');
        if (blank($origin['company_id'] ?? null) && filled($origin['module'] ?? null) && filled($origin['record'] ?? null)) {
            $origin['company_id'] = RecordCompany::of((string) $origin['module'], (string) $origin['record']);
        }
        // قبل الهجرة: السلوكُ السابق (فحصٌ بلا قفل)، والمغلقةُ لا تُعاد
        if (! hub_has_col('remediation_links', 'task_id')) {
            $old = self::existing($key);

            return $old && ! hub_is_closed($old->status) ? ['task' => $old, 'created' => false]
                : self::write($origin, $input, $kind, $key, $old);
        }

        // الصفُّ يُحجز أولاً بفهرسه الفريد ثم يُقفل: نقرتان متزامنتان تتسلسلان فترى الثانيةُ مهمّةَ الأولى
        $lk = self::linkKey($key);
        if (! DB::table('remediation_links')->where('origin_key', $lk)->exists()) {
            DB::table('remediation_links')->insertOrIgnore(['origin_key' => $lk, 'kind' => $kind,
                'module' => $origin['module'] ?? null, 'record_id' => $origin['record'] ?? null,
                'company_id' => $origin['company_id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        }

        return DB::transaction(function () use ($origin, $input, $kind, $key, $lk) {
            $link = DB::table('remediation_links')->where('origin_key', $lk)->lockForUpdate()->orderBy('id')->first();
            $old = $link?->task_id ? Task::whereKey($link->task_id)->lockForUpdate()->first() : null;
            $old = $old ?? self::existing($key);   // مهمّةٌ فُتحت قبل الجدول، أو حُذفت المربوطة
            $res = $old && ! hub_is_closed($old->status) ? ['task' => $old, 'created' => false]
                : self::write($origin, $input, $kind, $key, $old);
            DB::table('remediation_links')->where('origin_key', $lk)
                ->update(['task_id' => $res['task']->id, 'updated_at' => now()]);

            return $res;
        }, 3);
    }

    /** المفتاحُ بعرض عموده — الأطولُ يُختصر ببصمته كي لا يلتقي مفتاحان */
    private static function linkKey(string $key): string
    {
        return mb_strlen($key) <= 191 ? $key : mb_substr($key, 0, 150) . ':' . sha1($key);
    }

    /** @return array{task: Task, created: bool} */
    private static function write(array $origin, array $input, string $kind, string $key, ?Task $previous): array
    {
        $task = Task::create([
            // القصُّ عند الكاتب بعرض العمود الصريح — لا اقتطاعٌ صامتٌ من MySQL
            'title' => mb_substr('🛠 معالجة: ' . $origin['title'], 0, self::TITLE_MAX),
            'status' => 'جديدة',
            'priority' => $input['priority'] ?? (self::PRIORITY[$kind] ?? 'متوسطة'),
            'assignee_id' => $input['assignee_id'] ?? null,
            'due' => $input['due'] ?? null,
            // شركةُ المصدر تُورَّث: مهمّةٌ بلا شركةٍ تخرج من تقارير شركتها
            // ومن رؤية كلِّ معزولٍ عليها — فتُفتح ولا يراها من يعنيه أمرُها
            'company_id' => $origin['company_id'] ?? null,
            'project_id' => $origin['project_id'] ?? null,
            // الوصفُ يمرّ بالمُطهِّر الواحد: المهمّةَ يقرؤها من لا يملك فتحَ
            // المركز الذي وُلدت فيه — فلا تسريبَ عبرها
            'description' => Redactor::text($origin['body']),
            'meta' => ['origin' => [
                'kind' => $kind,
                'module' => $origin['module'] ?? null,
                'record' => $origin['record'] ?? null,
                'key' => $key,
                'at' => now()->toDateTimeString(),
            ] + (($path = TaskOrigin::path($origin['link'] ?? null)) ? ['link' => $path] : [])
              + ($previous ? ['previous' => (string) $previous->id] : [])],
        ]);

        // الرابطُ العكسيّ على المصدر حيث يوجد عمودُه (بحارس العمود قبل الترحيل)
        $module = (string) ($origin['module'] ?? '');
        $record = (string) ($origin['record'] ?? '');
        $def = $module ? hub_mod($module) : null;
        if ($def && $record !== '' && hub_has_col((string) $def['table'], 'task_id')) {
            CompanyAuthority::touching($module, $record);
            DB::table($def['table'])
                ->where('id', $record)
                ->where(fn ($q) => $previous ? $q->whereNull('task_id')->orWhere('task_id', $previous->id) : $q->whereNull('task_id'))
                ->update(['task_id' => $task->id]);
        }

        // الأثر (§31): فتحُ معالجةٍ فعلُ مستوى تحكّمٍ — من، ولأيّ نتيجة، ومتى.
        // و`audits.record_id` من نوع uuid فلا يسعه مفتاحُ نتيجةِ جودة — يمرّ
        // المفتاحُ في الاسم وتبقى الخانةُ فارغةً بدل أن تُحشى بما ليس معرّفاً.
        hub_audit('إنشاء مهمّة معالجة', $module ?: null,
            Str::isUuid($record) ? $record : null,
            mb_substr((string) ($origin['name'] ?? $origin['title']), 0, 300),
            ['after' => ['kind' => self::KINDS[$kind], 'key' => $key, 'task_id' => $task->id]]);

        return ['task' => $task, 'created' => true];
    }
}
