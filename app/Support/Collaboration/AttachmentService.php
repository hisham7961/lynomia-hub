<?php

namespace App\Support\Collaboration;

use App\Models\Attachment;
use App\Support\Access\CompanyAuthority;
use App\Support\Access\OneWrite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Insights\Duties\Filings\FilingPapers;

/**
 * **جوهرُ المرفقات المشترك** — Mobile Readiness · الطور F · F.2 (نمطُ الجواهرِ
 * المشتركة: `CommentService`/`DmService`/`ApprovalService`).
 *
 * كان منطقُ الرفع والتنزيل موصولاً بطبقةِ ردِّ الويب في `AttachmentController`:
 * `store()` تُعيد `back()->with('ok',…)` (تحويلةٌ لا تصلح للجوال)، و`download()`
 * تُعيد ردَّ ملفٍّ لكنّها تُدقّق وتُسجّل وتُدرِج داخلَها. فاستُخرج هنا **الجوهرُ
 * المعيدُ للبيانات** كي يستدعيه **الويبُ والجوالُ معاً** بلا ازدواج (Critic F2):
 * التحقّقُ، وقائمةُ الكتابة البيضاء، والبصمةُ (sha256)، وحاجزُ الامتداد، وحارسُ
 * السجل (`guardRecord`) — سكّةٌ واحدة، فلا يعيد الجوالُ كتابةَ أيٍّ منها.
 *
 * **العقودُ المحفوظة (الويبُ يبقى حرفاً بحرف):**
 *  • القرصُ الخاصُّ `local` وحدَه (`store('hub/att','local')`) — لا رابطَ عامّ ولا base64.
 *  • البصمةُ `hash_file('sha256')`، والـmime/الحجم/`uploaded_by` من الخادم لا من العميل.
 *  • الصفُّ يُبنى بقائمةٍ بيضاءَ صريحة (Attachment مُتاحُ الإسناد `$guarded=['id']` —
 *    فالأمانُ في هذا المصفوف اليدويّ لا في النموذج · INVENTORY §5).
 *  • `guardRecord(...,'v')` نقطةُ التخويلِ الوحيدة (رؤيةُ الوحدة + نطاقُ السجل ⇒
 *    سجلٌّ خارج النطاق = ٤٠٤، وحدةٌ غيرُ مرئيّة = ٤٠٣) — لا IDOR.
 *  • المصابُ (`av_status='infected'`) لا يُقدَّم (٤٢٣)، والوصولُ المصنَّفُ يُدقَّق.
 *
 * التحقّقُ يرمي `ValidationException` فيترجمها الإطارُ آليّاً: الويبُ ⇒ رجوعٌ بأخطاءِ
 * جلسة، و`Api::render` ⇒ `VALIDATION_FAILED` — فلا فرعَ خاصّ لأيّ سطح.
 */
class AttachmentService
{
    /**
     * امتداداتٌ تُرفض مهما كان الإعداد — **مرآةٌ** لـ`UploadPolicy::BLOCKED` (FS-04):
     * القائمةُ الواحدةُ لكلِّ مسارات الرفع هناك، والثابتُ هنا باقٍ للتوافق فقط.
     */
    public const BLOCKED = \App\Support\Security\UploadPolicy::BLOCKED;

    /** أقصى ملفاتٍ في رفعةٍ واحدة — لقطاتُ متجرٍ لثلاث منصّاتٍ لا تتجاوزها */
    public const BATCH_MAX = 20;

    /**
     * أنواعٌ تُعاين/تُبثّ حيّاً داخل العميل — صورٌ نقطية وPDF فقط؛ SVG/HTML تبقى تنزيلاً
     * (قد تحمل سكربتات). مصدرُ الحقيقةِ الواحد لكلا السطحَين (`AttachmentController::INLINE_MIMES`
     * يشير إليه، ومعه بوّابةُ ملفات الوحدات وغرفةُ البيانات) — سياسةٌ واحدةٌ لا نسختان.
     */
    public const INLINE_MIMES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/avif', 'application/pdf'];

    /**
     * **التحقّقُ من طلبِ رفع** (مفردٌ أو دفعةٌ + وصفُ الوثيقة) — القواعدُ حرفاً بحرف
     * كما كانت في `AttachmentController::store`. `kind` مقيَّدٌ بمفاتيحِ ملفِّ الوثائق
     * للوحدة (`hub_doc_spec`) — مفتاحٌ معلنٌ لا نصٌّ حر. يعيد المصفوفَ المُتحقَّق.
     */
    public static function validateUpload(Request $r): array
    {
        return $r->validate([
            'module'    => ['required', 'string', 'max:60'],
            'record_id' => ['required', 'string', 'max:36'],
            // أحدُهما يكفي: المفردُ أو الدفعة — والتحقق على كل ملفٍ في الدفعة
            'file'      => ['required_without:files', 'nullable', 'file', 'max:' . hub_upload_cap()['kb']],
            'files'     => ['required_without:file', 'nullable', 'array', 'max:' . self::BATCH_MAX],
            'files.*'   => ['file', 'max:' . hub_upload_cap()['kb']],
            'note'      => ['nullable', 'string', 'max:300'],
            'kind'       => ['nullable', 'string', 'max:40',
                             Rule::in(collect(hub_doc_spec(hub_str($r->input('module'))))->pluck('key')->all())],
            'doc_no'     => ['nullable', 'string', 'max:80'],
            'issued_at'  => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
        ], [], [
            'note' => 'الملاحظة', 'kind' => 'نوع الوثيقة', 'doc_no' => 'رقم الوثيقة',
            'issued_at' => 'تاريخ الإصدار', 'expires_at' => 'تاريخ الانتهاء',
        ]);
    }

    /**
     * قائمةُ الملفات من الطلب — المفردُ والدفعةُ في مسارٍ واحد (بترتيب اختيارها)،
     * والمقطَّعُ يكون قد حُقن في `files` بوسيط `ResolveChunkedUploads` قبل هذا.
     * يرمي ٤٢٢ إن خلا الطلبُ من ملف (شبكةُ أمانٍ خلفَ التحقّق الذي يمسكها أوّلاً).
     *
     * @return \Illuminate\Http\UploadedFile[]
     */
    public static function filesFromRequest(Request $r): array
    {
        $files = $r->hasFile('files') ? array_values(array_filter((array) $r->file('files'))) : [];
        if ($r->hasFile('file')) array_unshift($files, $r->file('file'));
        abort_if(! $files, 422, 'لا ملف في الطلب');

        return array_slice($files, 0, self::BATCH_MAX);
    }

    /**
     * **إرفاقُ ملفاتٍ على سجل** — الجوهرُ المشترك: حاجزُ الامتداد ⇒ التخزينُ على القرص
     * الخاصّ ⇒ الصفُّ بقائمةٍ بيضاءَ يدويّة (بصمةٌ + mime/حجم/رافعٌ من الخادم) ⇒ إبطالُ
     * خبيئةِ «ينتهي قريباً» عند وثيقةٍ مؤرَّخة. يعيد المرفقاتِ المُنشأة (بترتيب الوصول).
     *
     * **الحارسُ يُنادى قبل هذا** (`guardRecord(...,'v')`) — هذا الجوهرُ لا يخوّل، يكتب.
     *
     * @param  \Illuminate\Http\UploadedFile[] $files
     * @param  array $meta note/kind/doc_no/issued_at/expires_at (من `validateUpload`)
     * @return Attachment[]
     */
    public static function attach(string $module, string $recordId, array $files, array $meta = []): array
    {
        // **الترتيبُ يتبع الوصول**: اللقطةُ الجديدة تُذيَّل ولا تقفز إلى الصدارة
        $sort = (int) Attachment::where('module', $module)
            ->where('record_id', $recordId)->max('sort');

        $made = [];
        foreach ($files as $f) {
            abort_if(\App\Support\Security\UploadPolicy::blocked($f), 422,
                'هذا النوع من الملفات غير مسموح: ' . Str::limit((string) $f->getClientOriginalName(), 40));

            $seen = \App\Support\Security\Scanning\FileScans::of($f);   // قبل النقل: يُعرف بمساره المؤقت
            $path = OneWrite::stored($f->store('hub/att', 'local'));

            $made[] = Attachment::create([
                'module'        => $module,
                'record_id'     => $recordId,
                'note'          => ($meta['note'] ?? null) ?: null,
                'kind'          => ($meta['kind'] ?? null) ?: null,
                'doc_no'        => ($meta['doc_no'] ?? null) ?: null,
                'issued_at'     => ($meta['issued_at'] ?? null) ?: null,
                'expires_at'    => ($meta['expires_at'] ?? null) ?: null,
                'disk'          => 'local',
                'path'          => $path,
                'original_name' => Str::limit((string) $f->getClientOriginalName(), 290, ''),
                'mime'          => substr((string) $f->getMimeType(), 0, 160),
                'size'          => (int) $f->getSize(),
                'checksum'      => hash_file('sha256', $f->getRealPath()) ?: null,
                'sort'          => ++$sort,
                'uploaded_by'   => auth()->id(),
            ] + ($seen === null ? [] : ['av_status' => $seen->state, 'av_engine' => $seen->engine, 'scanned_at' => now()]));
        }

        // وثيقةٌ لها مدّة تدخل رادار «ينتهي قريباً» فوراً لا بعد انقضاء المخبأ
        if (($made[0] ?? null) && $made[0]->expires_at) hub_expiry_bust();

        return $made;
    }

    /**
     * **تنزيلُ مرفقٍ** — الجوهرُ المشترك: حارسٌ (v) ⇒ حاجزُ الإصابة ⇒ وجودُ الملف ⇒
     * عدّادٌ + سجلُّ تنزيلٍ + تدقيقُ الوصولِ المصنَّف ⇒ ردُّ ملفٍّ بترويسة
     * `Content-Disposition: attachment` (فملفُ HTML/SVG مرفوعٌ لا يُنفَّذ في المتصفح).
     * لا رابطَ عامّ — كلُّ بايتٍ يمرّ بهذا الحاجز.
     */
    public static function download(Attachment $a): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        if (! FilingPapers::opensAway(auth()->user(), $a)) self::guardRecord($a->module, $a->record_id, 'v');
        // طبقةُ الوثيقةِ على مستوى المورد (المستوى 5/6): منعٌ صريحٌ لهذه الوثيقةِ ⇒ ٤٠٣
        DocumentPolicy::authorize(auth()->user(), $a, 'download');

        return self::serve($a);
    }

    /**
     * **تقديمُ ملفِّ المرفق بعد التخويل** — الجزءُ الخادمُ من `download` (حاجزُ
     * الإصابة ⇒ وجودُ الملف ⇒ عدّادٌ + سجلُّ تنزيلٍ + تدقيقُ الوصولِ المصنَّف ⇒
     * ردُّ `attachment`). استُخرج (الجولة 1 · F25) كي تستعمله بوّابةُ العميل التي
     * تخويلُها بعضويّةِ العميل وجمهورِ الوثيقة (`visibleToClient`) + `DocumentPolicy`
     * لا بمصفوفةِ `hub_can` الداخلية التي يفرضها `guardRecord`. **ليس** بديلاً عن
     * التخويل: شرطُ استدعاءٍ أن يكون المُنادي حرَس (نظيرُ `CommentService::create`).
     */
    public static function serve(Attachment $a): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        // مرفقٌ وُسم «مصاباً» بأداةٍ خارجية يُحجب فوراً — 423 Locked: محجوز لا مفقود
        abort_if($a->av_status === 'infected', 423, 'حُجب هذا الملف — وُسم مصاباً بفحص الفيروسات');

        $abs = Storage::disk($a->disk ?: 'local')->path($a->path);
        if (! is_file($abs)) \App\Support\Insights\Duties\Proof::lost($a);   // دليلٌ لا يُفتح لم يعد دليلاً
        abort_unless(is_file($abs), 404, 'الملف غير موجود على القرص');
        $abs = KeptFile::toServe($abs, $a->checksum);   // قبل العدّ والقيد: ما لا يُفتح، أو ليس هو، لم يُنزَّل
        Privilege::opened($a);   // أثرُ السريِّ مهنياً قبل أن يُعطى، ولا يُبتلع فشلُه

        $a->increment('downloads');
        DB::table('download_log')->insert([
            'attachment_id' => $a->id, 'user_id' => auth()->id(),
            'ip' => request()->ip(), 'device' => substr((string) request()->userAgent(), 0, 200),
            'created_at' => now(),
        ]);

        // تنزيلُ مرفقٍ على سجلٍّ مصنَّفٍ «سري» حدثُ وصولٍ حسّاسٍ يدخل سلسلةَ التدقيق
        self::auditClassifiedAccess($a);
        \App\Support\Access\RecordReads::saw((string) $a->module, (string) $a->record_id, 'file');

        return response()->download($abs, $a->original_name ?: basename($a->path));
    }

    /**
     * **بثُّ مرفقٍ للعرضِ الحيّ** — الجوهرُ المشترك (نظيرُ `download`): حارسٌ (v) ⇒ حاجزُ
     * الإصابة ⇒ حصرُ الأنواع على `INLINE_MIMES` (وإلا ٤١٥ «يُنزَّل ولا يُعاين») ⇒ وجودُ
     * الملف ⇒ سجلُّ معاينةٍ + تدقيقُ الوصولِ المصنَّف ⇒ ردُّ ملفٍّ بترويسة
     * `Content-Disposition: inline` مع `nosniff` وCSP صارمة (فصورةٌ/PDF تُعرض بلا تنفيذ).
     * لا رابطَ عامّ — كلُّ بايتٍ يمرّ بهذا الحاجز. يستدعيه الويبُ (`preview`) والجوالُ
     * (`stream`) معاً — نسخةٌ واحدةٌ لا نسختان (Critic F2).
     */
    public static function stream(Attachment $a): \Symfony\Component\HttpFoundation\Response
    {
        if (! FilingPapers::opensAway(auth()->user(), $a)) self::guardRecord($a->module, $a->record_id, 'v');
        // نفسُ طبقةِ الوثيقةِ على المعاينة (نظيرُ التنزيل): منعٌ صريحٌ ⇒ ٤٠٣ — لا معاينةَ تتجاوز
        DocumentPolicy::authorize(auth()->user(), $a, 'preview');

        return self::streamServe($a);
    }

    /**
     * **بثُّ ملفِّ المرفقِ بعد التخويل** — الجزءُ الخادمُ من `stream`، نظيرُ ما فعله
     * `serve()` مع `download` (الجولة 1 · F25). استُخرج (N-5) كي تستعمله بوّابةُ
     * الموظّفِ التي تخويلُها **ارتباطُ `employees.user_id`** + `DocumentPolicy`
     * لا مصفوفةُ `hub_can` التي يفرضها `guardRecord`.
     *
     * **ليس** بديلاً عن التخويل: شرطُ استدعاءٍ أن يكون المُنادي حرَس.
     */
    public static function streamServe(Attachment $a): \Symfony\Component\HttpFoundation\Response
    {
        abort_if($a->av_status === 'infected', 423, 'حُجب هذا الملف — وُسم مصاباً بفحص الفيروسات');
        // SVG/HTML مرفوعٌ لا يُعاين حيّاً (قد يحمل سكربتاً) — يُنزَّل attachment فلا يُنفَّذ
        abort_unless(in_array($a->mime, self::INLINE_MIMES, true), 415, 'هذا النوع يُنزَّل ولا يُعاين');

        $abs = Storage::disk($a->disk ?: 'local')->path($a->path);
        if (! is_file($abs)) \App\Support\Insights\Duties\Proof::lost($a);   // دليلٌ لا يُفتح لم يعد دليلاً
        abort_unless(is_file($abs), 404, 'الملف غير موجود على القرص');
        $abs = KeptFile::toServe($abs, $a->checksum);
        Privilege::opened($a);

        DB::table('download_log')->insert([
            'attachment_id' => $a->id, 'user_id' => auth()->id(),
            'ip' => request()->ip(), 'device' => substr('معاينة · ' . request()->userAgent(), 0, 200),
            'created_at' => now(),
        ]);
        self::auditClassifiedAccess($a);   // المعاينةُ/البثُّ وصولٌ كالتنزيل (v2.399)
        \App\Support\Access\RecordReads::saw((string) $a->module, (string) $a->record_id, 'file');

        return response()->file($abs, [
            'Content-Type'            => $a->mime,
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy'  => "default-src 'none'; style-src 'unsafe-inline'",
            'Cache-Control'           => 'private, max-age=300',
        ]);
    }

    /**
     * **نقطةُ التخويلِ الوحيدة:** الهدفُ موجودٌ، والوحدةُ مرئيّةٌ للمستخدم، والسجلُّ ضمن
     * نطاقه (`hub_scope(...)->findOrFail` ⇒ خارج النطاق = ٤٠٤). لا يُوثَق بأيِّ نطاقٍ
     * يرسله العميل — النطاقُ من `auth()->user()` وحدَه.
     */
    public static function guardRecord(?string $module, ?string $recordId, string $op): void
    {
        $def = hub_mod((string) $module);
        abort_unless($def && $recordId, 404);
        abort_unless(CompanyAuthority::may(auth()->user(), (string) $module, $op, $recordId), 403);
        $class = '\\App\\Models\\' . $def['model'];
        hub_scope($class::query(), $module)->findOrFail($recordId);
    }

    /**
     * **حارسُ الإرفاق** (Permissions 360 · 13.2): الإرفاقُ **كتابةٌ** على السجل، فلا
     * يكفيه ظلُّ العرض — يلزم `e` (المفتاحُ الرئيس) أو المفتاحُ الدقيقُ `attach`
     * (كتالوج hub_permissions). كان `v` يكفي بقرارٍ منتجيٍّ قديم («مشاهدٌ يُرفق
     * مستنداً داعماً»)؛ هجرةُ grant_attach أبقته لكلِّ دورٍ قائمٍ كان يرى (لا فقدَ
     * فوريّاً)، وصار سحبُه ممكناً من محرّرِ الأدوار لدورِ قراءةٍ بحتة. النطاقُ
     * والوجودُ كما في `guardRecord` حرفاً (خارجَ النطاق = ٤٠٤).
     */
    public static function guardAttach(?string $module, ?string $recordId): void
    {
        $def = hub_mod((string) $module);
        abort_unless($def && $recordId, 404);
        $u = auth()->user();
        abort_unless(CompanyAuthority::may($u, (string) $module, 'e', $recordId) || CompanyAuthority::may($u, (string) $module, 'attach', $recordId), 403,
            'الإرفاقُ يتطلّب صلاحيةَ التعديل أو مفتاحَ «إرفاق الملفات» على الوحدة');
        $class = '\\App\\Models\\' . $def['model'];
        hub_scope($class::query(), $module)->findOrFail($recordId);
    }

    /**
     * **حذفُ مرفق — الحارسُ الواحد للويب والجوال:** من رفعه، أو المالك، أو من يملك تعديلَ
     * وحدته (٤٠٣ لغيرهم)، ثم رؤيةُ السجلّ ونطاقُه (`guardRecord(...,'v')` · خارجَ النطاق ٤٠٤).
     * الترتيبُ ترتيبُ `AttachmentController::destroy` القائم حرفاً.
     */
    public static function authorizeDelete(Attachment $a): void
    {
        $u = auth()->user();
        abort_unless(
            $a->uploaded_by === $u->id || hub_is_owner($u) || CompanyAuthority::may($u, (string) $a->module, 'e', $a->record_id),
            403, 'حذف المرفق لمن رفعه أو من يملك تعديل الوحدة'
        );
        self::guardRecord($a->module, $a->record_id, 'v');
    }

    /** هل يملك المستخدمُ حذفَ هذا المرفق؟ (عرضٌ للقائمة — الحارسُ يعيد الفحص عند الفعل) */
    public static function mayDelete(Attachment $a, $user = null): bool
    {
        $u = $user ?? auth()->user();

        return $u !== null && ($a->uploaded_by === $u->id || hub_is_owner($u) || CompanyAuthority::may($u, (string) $a->module, 'e', $a->record_id));
    }

    /**
     * **الحذف** (بعد `authorizeDelete`): ناعمٌ — الملفُّ يبقى على القرص للاستعادة؛ ومرفقٌ مؤرَّخٌ
     * يخرج من رادار «ينتهي قريباً» فوراً؛ وقيدُ تدقيق.
     */
    public static function delete(Attachment $a): void
    {
        $a->delete();
        if ($a->expires_at) hub_expiry_bust();

        hub_audit('حذف مرفق', ...Privilege::trail($a));
    }

    /**
     * يُدوّن وصولاً لبياناتٍ مصنَّفة إن كان السجلُّ الأمّ يحمل حقلَ سرّيةٍ مُقيَّداً.
     * يقرأ الحقلَ من تعريف الوحدة (أيُّ حقلٍ اسمُه `secrecy`)، فلا يُخصّ وحدةً بعينها.
     */
    public static function auditClassifiedAccess(Attachment $a): void
    {
        if (DocumentPolicy::privileged($a)) return;   // أثرُه في `Privilege::opened` بلا اسم
        try {
            $def = hub_mod((string) $a->module);
            if (! $def) return;
            $sf = collect($def['fields'] ?? [])->firstWhere('col', 'secrecy');
            if (! $sf) return;
            $class = '\\App\\Models\\' . ($def['model'] ?? '');
            if (! class_exists($class)) return;
            $val = (string) ($class::whereKey($a->record_id)->value('secrecy') ?? '');
            if (in_array($val, ['سري', 'مقيّد', 'restricted', 'confidential'], true)) {
                hub_audit('وصول لبيانات مصنَّفة', $a->module, $a->record_id,
                    ($a->original_name ?: 'مرفق') . " — تصنيف: {$val}");
            }
        } catch (\Throwable $e) {
            // التصنيفُ إثراءٌ للتدقيق لا يكسر تنزيلاً
        }
    }
}
