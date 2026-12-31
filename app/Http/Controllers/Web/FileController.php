<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Access\RecordReads;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Documents\Sealing\KeptFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * بوابة الملفات المخزَّنة في حقول الوحدات (file/img).
 *
 * كانت تخدم **أي ملفٍ تحت `hub/`** لأي مستخدمٍ مصادَق: لا وحدة ولا نطاق ولا
 * صلاحية — فسريّة عقد الموظف أو صورة هويته كانت في **عشوائية اسم الملف وحدها**،
 * ومن يعرف المسار (من نسخةٍ احتياطية، أو سجلٍّ رآه يوماً، أو تسريب) يقرؤه أبداً.
 *
 * الآن: يُبحث عن السجل المُشير إلى الملف في وحدات السجل، ويُخدَم الملف فقط إن
 * كان ذلك السجل مما **يراه** هذا المستخدم (صلاحية الوحدة + نطاقه + عزل شركاته).
 */
class FileController extends Controller
{
    /**
     * **فعلُ التدقيقِ لتنزيلِ ملفِّ حقلٍ في وحدة** (البند #16 · AUD-11).
     *
     * سكّةُ `download_log` مفتاحُها `attachment_id` **غيرُ قابلٍ للعدم**،
     * وملفُّ حقلِ الوحدةِ لا صفَّ مرفقٍ له. فأثرُه ينتمي إلى **سجلِّه** لا
     * إلى مرفقٍ لا وجودَ له — ومفتاحُ `(module, record_id)` في سجلِّ التدقيق
     * هو موضعُه الطبيعيّ، **بلا هجرةٍ تمسُّ مخطَّطَ الإنتاج**.
     */
    public const AUDIT_DOWNLOAD = 'تنزيل ملف حقل';

    public function show(\Illuminate\Http\Request $r, string $path)
    {
        // داخل hub/ فقط وبلا صعود مسارات
        abort_unless(str_starts_with($path, 'hub/') && ! str_contains($path, '..'), 404);

        // السريُّ مهنياً: جوابُ مسارٍ لا يعرفه النظام، حرفاً. وخارجَ مخبأ `mayRead`، فالوسمُ يسري من ساعته
        $held = Privilege::ofPath($path);
        abort_unless(($held === null || DocumentPolicy::opensPrivileged($r->user())) && $this->mayRead($path), 403, 'هذا الملف يخصّ سجلاً خارج صلاحيتك');

        // حاجز الإصابة يسري على خدمة الملفات بالمسار كما على التنزيل والمعاينة:
        // مرفقٌ وُسم مصاباً لا يُبَثّ من هنا (هذا المسار يخدم مسارات المرفقات أيضاً).
        //
        // **FIO-1: الحاجزُ يغطّي المجموعةَ نفسَها التي يغطّيها إذنُ الوثيقة أدناه** — كان
        // يسأل النطاقَ الافتراضيّ (يعمى عن المحذوف ناعماً) وعمودَ `path` وحدَه، بينما
        // إذنُ `DocumentPolicy` على بُعدِ أسطرٍ يستعمل `withTrashed()` و`path OR thumb_path`.
        // فمرفقٌ مصابٌ حُذف ناعماً، أو **مصغّرةُ** مرفقٍ مصاب، كانا يتجاوزان الحجبَ ويُبَثّان.
        // القاعدة: الحاجزُ والإذنُ على المجموعة نفسِها (نظيرُ حارسِ الحذف الناعم · F-11).
        abort_if(\App\Models\Attachment::withTrashed()
            ->where(fn ($w) => $w->where('path', $path)->orWhere('thumb_path', $path))
            ->where('av_status', 'infected')->exists(),
            423, 'حُجب هذا الملف — وُسم مصاباً بفحص الفيروسات');
        \App\Support\Security\Scanning\FileScans::refuse($path);

        // **لا التفافَ على قاعدةِ الوثيقة عبر مسارِ الملف.** طبقةُ الوصولِ للوثيقة
        // (Permissions 360 · وثائق) تُفرَض على att.dl/att.view؛ وهذا مسارٌ بديلٌ يبثّ
        // البايتاتِ نفسَها بالمسار. فمن مُنع وثيقةً بعينها ثم عرف مسارَها المخزَّن كان
        // يأخذها من هنا — كسرٌ صامتٌ للمنع. إن كان المسارُ مرفقاً (أصلاً أو مصغّرةً)،
        // يُفرَض القرارُ نفسُه: المنعُ الصريحُ ٤٠٣ هنا كما هناك. (المالكُ يتجاوز.)
        /*
         * **`withTrashed` ليست تساهلاً — هي شرطُ صحّةِ الحارس** (المراجعةُ الشاملة · F-11).
         *
         * قرارُ **الإذن** أدناه (`canRead`) يسأل `DB::table('attachments')` خامّاً فيرى
         * المحذوفَ ناعماً؛ وقرارُ **الحماية** هنا كان يسأل النموذجَ وفيه `SoftDeletes`
         * فيعماه. فحذفٌ ناعمٌ واحدٌ كان يُسقط `DocumentPolicy` ويُبقي الوصولَ: جوازُ
         * سفرٍ محجوبٌ بـ`docsec`، أو وثيقةٌ مُنع منها شخصٌ بعينه، تصير مقروءةً لكلِّ
         * من يملك صلاحيّةَ الوحدة.
         *
         * **القاعدة: الحارسُ يغطّي المجموعةَ نفسَها التي يغطّيها الإذن** — وإلّا فالفرقُ
         * بينهما بابٌ مفتوح. (وقد وُجد الحارسُ مكتوباً وتعليقُه أدناه يشرح الهجمةَ
         * بعينها — وسقط بفارقِ مُنشئِ استعلامٍ على بُعدِ ستّةِ أسطر.)
         */
        if ($att = \App\Models\Attachment::withTrashed()
            ->where(fn ($w) => $w->where('path', $path)->orWhere('thumb_path', $path))->orderBy('created_at')->orderBy('id')->first()) {
            DocumentPolicy::authorize(auth()->user(), $att,
                $r->boolean('dl') ? 'download' : 'preview');
            RecordReads::saw((string) $att->module, (string) $att->record_id, 'file');
        }

        foreach ([storage_path('app/' . $path), storage_path('app/public/' . $path)] as $abs) {
            if (is_file($abs)) {
                $abs = KeptFile::toServe($abs, $att === null || $att->path !== $path ? null : $att->checksum);
                if ($held !== null) Privilege::opened($held);
                /*
                 * **لا تنفيذَ لمرفوع.** كانت البوابة تبثّ بترويسة noindex وحدها
                 * والنوعُ يُخمَّن من الملف — فـSVG/HTML مرفوعٌ في حقل وحدةٍ يعمل
                 * سكربتُه بأصل التطبيق لدى كل من يفتح السجل (XSS مخزَّن).
                 * سياسة المرفقات نفسها: الصور النقطية وPDF تُعاين حيّاً،
                 * وكل ما سواها تنزيلٌ قسري — وnosniff دائماً فلا يجتهد المتصفح.
                 */
                $mime = (string) (mime_content_type($abs) ?: 'application/octet-stream');
                $inline = in_array($mime, AttachmentController::INLINE_MIMES, true) && ! $r->boolean('dl');

                /*
                 * **`?dl=1` تنزيلٌ باسمٍ يُعرَف.** كان الملفُ المرفوع في حقل وحدة
                 * (شعارُ المشروع، الهويةُ البصرية، نسخةُ العقد) يُفتح معاينةً في
                 * تبويب ولا زرَّ لتنزيله؛ ومن حفظه بزرّ المتصفح حصل على
                 * `hub/9f3c…e1.png` — اسمُ التخزين العشوائيّ لا اسمُ الملف. فصار
                 * له بابٌ صريح، والاسمُ يُشتقّ من مصدره: الاسمُ الأصليّ إن حُفظ،
                 * وإلا من **السجل وحقله** («مشروع أطلس — شعار المشروع.png»).
                 */
                if (! $inline) {
                    /*
                     * **الأثرُ على التنزيلِ وحدَه** (البند #16 · AUD-11).
                     *
                     * صفحةُ سجلٍّ فيها خمسُ صورٍ تُصدِر خمسَ طلباتِ معاينة.
                     * فوسمُ كلِّ واحدةٍ «تنزيلاً» يُغرِق السجلَّ بضجيجٍ يُخفي
                     * التنزيلَ الحقيقيّ — **وسجلٌّ لا يُقرَأ ليس أثراً**.
                     * و`DocumentPolicy` أعلاه يفرّق بينهما أصلاً، فالأثرُ يتبع
                     * تفرقتَه القائمةَ ولا يخترع أخرى.
                     */
                    $this->trail($path, $att ?? null);

                    return response()->download($abs, $this->downloadName($path), [
                        'X-Robots-Tag' => 'noindex',
                        'X-Content-Type-Options' => 'nosniff',
                    ]);
                }

                return response()->file($abs, [
                    'X-Robots-Tag' => 'noindex',
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Disposition' => 'inline; filename="' . rawurlencode(basename($path)) . '"',
                ]);
            }
        }

        abort(404);
    }

    /**
     * **أثرُ التنزيل — مصرفان لا واحد، كلٌّ لموضوعِه** (البند #16 · AUD-11).
     *
     * ── **الفجوةُ التي أُغلقت** ──
     *
     * سكّةُ `download_log` مستعمَلةٌ في خمسةِ مواضعَ ولم تكن هنا. وهذا البابُ
     * — كما يقول توثيقُ الصنفِ أعلاه — **يبثّ البايتاتِ نفسَها بالمسار**،
     * ولذلك يفرض عليه `DocumentPolicy` القرارَ نفسَه. **فكان الإذنُ موحَّداً
     * بين البابَين والأثرُ ليس كذلك**: من نزّل وثيقةً من شاشةِ المرفقات يُرى،
     * ومن نزّلها بمسارِها لا يُرى.
     *
     * ── **ولماذا مصرفان؟** ──
     *
     * `download_log.attachment_id` عمودٌ **غيرُ قابلٍ للعدم**. فملفُّ حقلِ
     * وحدةٍ لا صفَّ مرفقٍ له لا مكانَ له فيه إلّا بتغييرِ مخطَّطٍ يمسُّ
     * الإنتاج. وسجلُّ التدقيقِ يحمل الواقعةَ بمفتاحِها الطبيعيِّ
     * `(module, record_id)` بلا ذلك — **فالمصرفُ يتبع الموضوعَ لا العكس**.
     *
     * ── **ولا يُسقِط فشلُ الأثرِ تنزيلاً مشروعاً** ──
     *
     * القارئُ طلب ملفّاً وحُرس وأُذِن له. فلو سقط قيدُ الأثرِ — عمودٌ ضاق أو
     * اتّصالٌ انقطع — **فالصوابُ أن يصل الملفُّ ويُبلَّغ العطل**، لا أن يُمنع
     * القارئُ من حقٍّ ثبت له. وهذا هو الميزانُ نفسُه الذي يزنه `hub_audit`
     * في الإنتاج: لا تُكسَر عمليّةٌ حقيقيّةٌ لأجلِ قيدِ تدقيق.
     */
    protected function trail(string $path, ?\App\Models\Attachment $att): void
    {
        try {
            if ($att && ! $att->trashed()) {
                DB::table('download_log')->insert([
                    'attachment_id' => $att->id,
                    'user_id'       => auth()->id(),
                    'ip'            => request()->ip(),
                    'device'        => substr((string) request()->userAgent(), 0, 200),
                    'created_at'    => now(),
                ]);

                return;                       // مرفقٌ: سكّتُه هي سكّةُ بابِ المرفقات نفسُها
            }

            if ($at = $this->locate($path)) {
                hub_audit(self::AUDIT_DOWNLOAD, $at['module'], $at['id'], $at['label']);
                RecordReads::saw($at['module'], $at['id'], 'file');
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * **أينَ يقيم هذا الملف؟** — الوحدةُ والسجلُّ والحقلُ، أو `null` لملفٍّ
     * لا سجلَّ لوحدةٍ يشير إليه.
     *
     * والمسحُ هو مسحُ `downloadName` نفسُه — استُخرج كي لا يُمشى على ثلاثين
     * وحدةً مرّتين في الطلبِ الواحد. **ولا يُنادى إلّا في مسارِ التنزيل**:
     * المعاينةُ مسارٌ ساخنٌ (صورُ الصفحة) لا يحتمل استعلاماً لكلِّ وحدة.
     *
     * @return array{module: string, id: string, label: string}|null
     */
    protected function locate(string $path): ?array
    {
        foreach (hub_modules() as $mk => $def) {
            $table = (string) ($def['table'] ?? '');
            if ($table === '' || ! Schema::hasTable($table)) continue;

            $cols = collect($def['fields'] ?? [])
                ->filter(fn ($f) => in_array($f['type'] ?? '', ['file', 'img'], true) && ! empty($f['col']))
                ->mapWithKeys(fn ($f) => [(string) $f['col'] => (string) ($f['label'] ?? $f['col'])])->all();
            if (! $cols) continue;

            // **ترتيبٌ حتميٌّ ولو بدا الصفُّ واحداً** — سجلّان قد يشيران إلى
            // الملفِّ نفسِه (نسخٌ أو استيراد)، و`first()` بلا ترتيبٍ **قرعةٌ**
            // تُعطي أثراً مختلفاً بين المحرّكَين لنفسِ التنزيل.
            $row = DB::table($table)->where(function ($w) use ($cols, $path) {
                foreach (array_keys($cols) as $c) $w->orWhere($c, $path);
            })->orderBy('id')->first();
            if (! $row) continue;

            // أيُّ عمودٍ منها يحمل هذا الملف؟ (السجل قد يحمل ملفين)
            $col = collect(array_keys($cols))->first(fn ($c) => ($row->{$c} ?? null) === $path);
            if (! $col) continue;

            $disp = (string) ($row->{hub_display_col($mk)} ?? '');

            return [
                'module' => $mk,
                'id'     => (string) ($row->id ?? ''),
                'label'  => trim($disp !== '' ? "{$disp} — {$cols[$col]}" : $cols[$col]),
            ];
        }

        return null;
    }

    /**
     * **اسمُ الملف عند التنزيل** — لا اسمَ تخزينه العشوائيّ.
     *
     * الملفُّ يُخزَّن باسمٍ مولَّد (`hub/9f3c…e1.png`) حمايةً من التخمين، فمن
     * نزّله وجد في «التنزيلات» ملفاً لا يدلّ على شيء — وعشرةُ ملفاتٍ كذلك تصير
     * كومةً لا تُميَّز. الاسمُ هنا يُستردّ من مصدره بالترتيب:
     *
     *   ١. **المرفق العام**: اسمه الأصليّ محفوظٌ في `attachments.original_name`.
     *   ٢. **وثيقة الوارد**: `inbox_documents.orig`.
     *   ٣. **حقلُ ملفٍ في وحدة**: الاسمُ الأصليّ إن خُتم في `meta.files.{عمود}`
     *      (يُختم منذ هذه النسخة)، وإلا يُبنى وصفاً من **السجل وحقله** —
     *      وهو للملفات القديمة أدلُّ من اسمٍ عشوائيّ لا يقول شيئاً.
     *
     * والامتدادُ يُفرض من الملف المخزَّن دائماً: اسمٌ يعد بامتدادٍ غير محتواه
     * يُربك من فتحه، وسجلٌّ اسمُه «تقرير.php» لا يُنزَّل بامتدادٍ تنفيذيّ.
     */
    protected function downloadName(string $path): string
    {
        $base = basename($path);
        $ext = (string) pathinfo($base, PATHINFO_EXTENSION);

        if (Schema::hasTable('attachments')
            && ($n = DB::table('attachments')->where('path', $path)->value('original_name'))) {
            return $this->safeName((string) $n, $ext);
        }

        if (Schema::hasTable('inbox_documents')
            && ($n = DB::table('inbox_documents')->where('path', $path)->value('orig'))) {
            return $this->safeName((string) $n, $ext);
        }

        foreach (hub_modules() as $mk => $def) {
            $table = (string) ($def['table'] ?? '');
            if ($table === '' || ! Schema::hasTable($table)) continue;

            $cols = collect($def['fields'] ?? [])
                ->filter(fn ($f) => in_array($f['type'] ?? '', ['file', 'img'], true))
                ->mapWithKeys(fn ($f) => [(string) $f['col'] => (string) $f['label']])->all();
            if (! $cols) continue;

            $row = DB::table($table)->where(function ($w) use ($cols, $path) {
                foreach (array_keys($cols) as $c) $w->orWhere($c, $path);
            })->orderBy('id')->first();
            if (! $row) continue;

            // أيُّ عمودٍ منها يحمل هذا الملف؟ (السجل قد يحمل ملفين)
            $col = collect(array_keys($cols))->first(fn ($c) => ($row->{$c} ?? null) === $path);
            if (! $col) continue;

            $meta = json_decode((string) ($row->meta ?? ''), true) ?: [];
            if ($orig = ($meta['files'][$col]['name'] ?? null)) {
                return $this->safeName((string) $orig, $ext);
            }

            $disp = (string) ($row->{hub_display_col($mk)} ?? '');
            $label = $cols[$col];

            return $this->safeName(trim($disp !== '' ? "{$disp} — {$label}" : $label), $ext);
        }

        return $base;
    }

    /** اسمُ ملفٍ صالحٌ لكل نظام: بلا فواصل مسارٍ ولا محارف تحكّم، بامتداد المخزَّن */
    protected function safeName(string $name, string $ext): string
    {
        $name = preg_replace('#[\\\\/:*?"<>|\x00-\x1F]#u', '-', trim($name)) ?: '';
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || $name === '.' || $name === '..') $name = 'ملف';
        $name = hub_fit($name, 120);

        if ($ext !== '' && ! str_ends_with(mb_strtolower($name), '.' . mb_strtolower($ext))) {
            $name .= '.' . $ext;
        }

        return $name;
    }

    /**
     * هل يملك المستخدم رؤية سجلٍ يشير إلى هذا الملف؟
     *
     * البحث على أعمدة الملفات في وحدات السجل وحدها (نحو ثلاثين وحدة)، ثم على
     * المرفقات العامة وصندوق الوارد — وهي تُخدم من مساراتها المحروسة أصلاً،
     * فوجودها هنا لا يفتح باباً جديداً بل يمنع كسر ما كان يعمل.
     */
    protected function mayRead(string $path): bool
    {
        $u = auth()->user();
        if (! $u) return false;
        if (hub_is_owner($u)) return true;

        // **الختم يسبق المهلة، والمفتاحُ يحمل نطاقَ القارئ لا دورَه وحده.**
        // كان يحمل الدورَ والمستخدمَ وختمَ الأدوار — فتبديلُ الشركة النشطة أو
        // عدسةِ المشروع **لا يُبطله**، ويُقدَّم ملفٌ من شركةٍ خرج منها القارئ
        // طَوالَ ١٢٠ث. `hub_scope_key` هي المعيارُ المرسَّخ لهذا بعينه.
        return (bool) Cache::remember(
            hub_scope_key('fileacc') . ':' . sha1($path) . ':' . hub_data_stamp(['roles']), 120,
            function () use ($u, $path) {
                // **مرفقُ رسالةٍ مباشرة**: يراه طرفا المحادثةِ وحدَهما (خصوصيّةُ DM).
                // مرفقُ الـDM يُخزَّن في `dm_messages.att` لا في `attachments` ولا في
                // حقلِ ملفٍّ لوحدةٍ مسجَّلة، فكان يسقط من كلِّ الفحص أدناه ويُرفَض ٤٠٣
                // لغيرِ المالك — أي رسالةٌ بمرفقٍ لا يفتحها متلقّيها. يُحرَس بطرفَيه:
                // المُرسِلُ أو المُستقبِل فقط، ولا ثالثَ لهما.
                if (\App\Support\Platform\SchemaCache::hasColumn('dm_messages', 'att')
                    && DB::table('dm_messages')->where('att', $path)
                        ->where(fn ($w) => $w->where('from_id', $u->id)->orWhere('to_id', $u->id))
                        ->exists()) {
                    return true;
                }

                foreach (hub_modules() as $mk => $def) {
                    $table = (string) ($def['table'] ?? '');
                    if ($table === '' || ! Schema::hasTable($table)) continue;

                    $fileFields = collect($def['fields'] ?? [])
                        ->filter(fn ($f) => in_array($f['type'] ?? '', ['file', 'img'], true)
                            && ! empty($f['col']));
                    if ($fileFields->isEmpty()) continue;

                    // الوحدة غير مرئيةٍ له: لا حاجة لاستعلامٍ أصلاً
                    if (! hub_can($u, $mk, 'v')) continue;

                    // **قيدُ الحقلِ يحرسُ ملفَّه** (Permissions 360 · 05.1): حقلُ ملفٍّ
                    // وُسم `hide` للدورِ يختفي من الجداولِ والصفحاتِ والتصديرِ — فلا يُخدَمُ
                    // ملفُّه بالمسارِ التفافاً. نقصرُ المطابقةَ على الأعمدةِ غيرِ المخفيّةِ له.
                    // **hub_field_mode بمفتاحِ الحقلِ لا بعمودِه** (قواعدُ الحقلِ مفتاحُها `key`).
                    $visibleCols = $fileFields
                        ->filter(fn ($f) => hub_field_mode($u, $mk, (string) $f['key']) !== 'hide')
                        ->pluck('col')->values()->all();
                    if (! $visibleCols) continue;

                    $q = DB::table($table)
                        ->when(\App\Support\Platform\SchemaCache::hasColumn($table, 'deleted_at'), fn ($x) => $x->whereNull('deleted_at'))
                        ->where(function ($w) use ($visibleCols, $path) {
                            foreach ($visibleCols as $c) $w->orWhere($c, $path);
                        });

                    // (الجولة 1 · F21) **«سري» وعدٌ نافذٌ على الرابط الخام أيضاً**: سجلٌّ
                    // موسومٌ «سري» في حقل `secrecy` لا يُشرَّع ملفُّه بالمسار لغير حاملِ
                    // docsec على وحدته — إلا لمُنشئِ السجلِّ نفسِه (نظيرُ استثناءِ الرافع
                    // في `DocumentPolicy::decide`؛ والمالكُ تجاوزَ في صدرِ mayRead).
                    // «داخلي»/«عام» كما كانا — التضييقُ على «سري» حصراً.
                    if (collect($def['fields'] ?? [])->firstWhere('col', 'secrecy')
                        && ! hub_can($u, $mk, 'docsec')) {
                        $q->where(function ($w) use ($table, $u) {
                            $w->whereNull('secrecy')->orWhere('secrecy', '!=', 'سري');
                            if (\App\Support\Platform\SchemaCache::hasColumn($table, 'created_by')) $w->orWhere('created_by', $u->id);
                        });
                    }

                    if (hub_scope($q, $mk, $u)->exists()) return true;
                }

                /*
                 * **البابُ الخلفيّ**: كان هذا الجزء يعود `true` لأي مسارٍ موجودٍ
                 * في `attachments` أو `inbox_documents` **بلا صلاحيةٍ ولا نطاق**،
                 * بحجّة أن «لهما بوابتاهما المحروستان» — وهذه هي البوابة. فكلُّ
                 * الفحص أعلاه يُلتف عليه بمسارٍ واحدٍ من مرفقات سجلٍّ لا يملكه
                 * القارئ: عقدُ موظفٍ، أو صورةُ هويةٍ، أو كشفُ راتب.
                 *
                 * المرفقُ يُقاس بسجله: من يرى السجل يرى مرفقه، ولا أحد سواه.
                 */
                if (Schema::hasTable('attachments')) {
                    $rows = DB::table('attachments')->where('path', $path)
                        ->orWhere('thumb_path', $path)->get(['module', 'record_id']);
                    foreach ($rows as $a) {
                        $mk = (string) $a->module;
                        if (! hub_mod($mk) || ! hub_can($u, $mk, 'v')) continue;
                        if (! $a->record_id) continue;
                        if (hub_read($mk, $u)?->where('id', $a->record_id)->exists()) return true;
                    }
                }

                // صندوق الوارد: خلف صلاحية الوثائق نفسها التي تحرس شاشته — **وبعزلِ الشركة**
                // (Permissions 360 · 13.1): كان يُخدَمُ أيُّ مسارِ وارِدٍ لأيِّ حاملِ صلاحيةٍ ولو
                // كان خارجَ شركاتِه؛ نُطبّق عزلَ InboxDocController::scoped نفسَه (شركتُه أو بلا شركة).
                if (Schema::hasTable('inbox_documents')
                    && (hub_can($u, 'inboxdocs', 'v') || hub_can($u, 'files', 'v'))) {
                    $iq = DB::table('inbox_documents')->whereNull('deleted_at')->where('path', $path);
                    if (($cids = hub_company_ids($u)) !== null) {
                        $iq->where(fn ($w) => $w->whereIn('company_id', $cids)->orWhereNull('company_id'));
                    }
                    if ($iq->exists()) return true;
                }

                // مرفقات الرسائل المباشرة: لطرفَي المحادثة وحدهما. dm ليست وحدةً
                // في السجل فلم تكن البوابة تعرفها — وكل مرفقٍ يُرفض 403 حتى
                // لمرسِله ومستلمه أنفسهما، والرابط في الخيط ميت.
                if (Schema::hasTable('dm_messages')
                    && DB::table('dm_messages')->where('att', $path)
                        ->where(fn ($w) => $w->where('from_id', $u->id)->orWhere('to_id', $u->id))
                        ->exists()) {
                    return true;
                }

                /*
                 * **مرفقاتُ التعليقات**: `comments` ليست وحدةً في السجل فلم تكن
                 * البوابةُ تعرفها — فكلُّ مرفق تعليقٍ يُردّ 403 لغير رافعه، ورابطُه
                 * ظاهرٌ في الخيط يُغري بالضغط: ميزةٌ كاملةٌ ميتةٌ صامتة. الإذنُ
                 * يُشتقّ من **سجلِّ التعليق** بالحارس نفسِه الذي يحرس كتابته.
                 */
                if (Schema::hasTable('comments')) {
                    foreach (DB::table('comments')->whereNull('deleted_at')->where('att', $path)
                                ->get(['module', 'record_id', 'user_id']) as $c) {
                        if ((string) $c->user_id === (string) $u->id) return true;   // رافعُه يراه
                        $mk = (string) $c->module;
                        if ($mk === 'feed') return true;                             // قناةٌ عامّة لكل مصادَق
                        if (! hub_mod($mk) || ! hub_can($u, $mk, 'v')) continue;
                        if (! $c->record_id) continue;
                        if (hub_read($mk, $u)?->where('id', $c->record_id)->exists()) return true;
                    }
                }

                return false;
            }
        );
    }
}
