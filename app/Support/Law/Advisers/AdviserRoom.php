<?php

namespace App\Support\Law\Advisers;

use App\Models\AdviserEngagement;
use App\Models\AdviserOpening;
use App\Models\AdviserQuestion;
use App\Models\AdviserShare;
use App\Models\Attachment;
use App\Models\User;
use App\Support\Collaboration\AttachmentService;
use App\Support\Documents\DocumentPolicy;
use App\Support\Documents\Privilege;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Documents\UnsupportedPdfException;
use App\Support\Documents\Watermark;
use App\Support\Law\LawLog;
use App\Support\Access\OneWrite;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Access/OutsideAdvisers.php و Http/Middleware/KeepAdvisersToTheirEngagement.php
 *
 * **ما يصل المستشارَ، وهو كلُّ ما يصله.** يبدأ كلُّ قارئٍ من ارتباطٍ قائمٍ الآن: حالُه وأيّامُه، والقدرةُ لشركته، وموضوعُه لم
 * يُنقل ولم يُحذف. ثم ورقةٌ سُلِّمت إليه بعينها ولم تتبدّل. فالسحبُ والانتهاءُ يسريان في الطلب التالي، ولا يُقال له ما حُجب.
 */
final class AdviserRoom
{
    public const READ = 'preview';

    public const DOWNLOAD = 'download';

    public const ANSWERED = 'جواب مستشار';

    public const WHY_PRIVILEGED = 'رأيُ مستشارٍ من خارج المنشأة';

    // ── ما له ──

    /** ارتباطاتُه: القائمُ يُفتح، والمنتهي يُقال إنه انتهى @return array{open: list<AdviserEngagement>, over: list<AdviserEngagement>} */
    public static function home(User $u): array
    {
        $all = AdviserEngagement::where('user_id', $u->id)->whereIn('state', ['standing', 'ended'])->with('company')->orderByDesc('starts_on')->orderBy('id')->get();

        return ['open' => array_values($all->filter(fn (AdviserEngagement $e) => self::isOpen($e))->all()), 'over' => array_values($all->filter(fn (AdviserEngagement $e) => $e->isOver())->all())];
    }

    public static function isOpen(AdviserEngagement $e): bool
    {
        return $e->stands() && AdviserScope::live($e);
    }

    /** ارتباطُه القائم، أو ٤٠٤ بلا فرقٍ بين المنتهي وما ليس له */
    public static function engagement(User $u, string $id, bool $lock = false): AdviserEngagement
    {
        abort_unless($u->isAdviser(), 404);
        $q = AdviserEngagement::where('user_id', $u->id)->whereKey($id);
        $e = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_if($e === null || ! self::isOpen($e), 404);

        return $e;
    }

    /** الأوراقُ التي يفتحها الآن @return list<array{id: string, label: string, may_read: bool, may_download: bool}> */
    public static function papers(AdviserEngagement $e): array
    {
        $shares = $e->shares()->where('state', 'standing')->get();
        $files = Attachment::whereIn('id', $shares->pluck('attachment_id')->all())->orderBy('id')->get()->keyBy('id');
        $out = [];
        foreach ($shares as $s) {
            $a = $files[$s->attachment_id] ?? null;
            if ($a === null || ! self::covers($e, $s, $a)) continue;
            $out[] = ['id' => (string) $s->id, 'label' => $s->label, 'may_read' => in_array($a->mime, AttachmentService::INLINE_MIMES, true), 'may_download' => $s->may_download];
        }

        return $out;
    }

    /** أما زالت هي الورقةَ التي سُلِّمت؟ في موضعها، وبمحتواها، ولم تصر سريةً بعد تسليمها */
    private static function covers(AdviserEngagement $e, AdviserShare $s, Attachment $a): bool
    {
        return [(string) $a->module, (string) $a->record_id] === AdviserScope::folder($e) && (string) $a->checksum === (string) $s->checksum
            && $a->av_status !== 'infected' && ($s->is_privileged || ! AdviserScope::isPrivileged($a));
    }

    /** لـ`DocumentPolicy`: أله على هذا المرفق تسليمٌ قائمٌ بهذا الفعل؟ */
    public static function opens(User $u, Attachment $a, string $how): bool
    {
        $shares = AdviserShare::where('attachment_id', $a->id)->where('state', 'standing')->whereIn('engagement_id', AdviserEngagement::standing()->where('user_id', $u->id)->select('id'))->orderBy('id')->get();
        foreach ($shares as $s) {
            $e = AdviserEngagement::find($s->engagement_id);
            if ($e !== null && ($how !== self::DOWNLOAD || $s->may_download) && self::isOpen($e) && self::covers($e, $s, $a)) return true;
        }

        return false;
    }

    // ── فتحُ الورقة ──

    /**
     * تُجهَّز الورقةُ ثم يُكتب فتحُها والارتباطُ مقفلٌ، ثم تُعطى. فمن سُحبت منه بينهما لا تصله، وما لم يُكتب فتحُه لا يُعطى.
     *
     * @return array{bytes: string, mime: string, name: string}
     */
    public static function open(User $u, string $engagementId, string $shareId, string $how): array
    {
        [, $s, $a] = self::paper($u, $engagementId, $shareId, $how);
        $file = self::made($u, $s, $a, $how);
        OneWrite::run(function () use ($u, $engagementId, $shareId, $how) {
            DocumentPolicy::forget();
            [$e, $s, $a] = self::paper($u, $engagementId, $shareId, $how, true);
            request()->attributes->remove('privileged.' . $a->id);   // محاولةٌ أولى تراجعت أخذت قيدَها معها
            AdviserOpening::create(['engagement_id' => $e->id, 'share_id' => $s->id, 'attachment_id' => $a->id, 'user_id' => $u->id, 'how' => $how === self::READ ? 'read' : 'download',
                'ip' => hub_fit((string) request()->ip(), 60), 'device' => hub_fit((string) request()->userAgent(), 200), 'created_at' => now()]);
            Privilege::opened($a);
        });

        return $file;
    }

    /** @return array{0: AdviserEngagement, 1: AdviserShare, 2: Attachment} */
    private static function paper(User $u, string $engagementId, string $shareId, string $how, bool $lock = false): array
    {
        $e = self::engagement($u, $engagementId, $lock);
        $s = AdviserShare::where('engagement_id', $e->id)->where('state', 'standing')->whereKey($shareId)->first();
        $a = $s === null ? null : Attachment::find($s->attachment_id);
        abort_if($s === null || $a === null || ! self::covers($e, $s, $a) || ($how === self::DOWNLOAD && ! $s->may_download) || ! DocumentPolicy::allows($u, $a, $how), 404);

        return [$e, $s, $a];
    }

    /** بعلامته المائية حيث تُطبع. وما لا تُطبع عليه يُنزَّل كما هو لمن له تنزيلُه، ولا يُقرأ في الصفحة @return array{bytes: string, mime: string, name: string} */
    private static function made(User $u, AdviserShare $s, Attachment $a, string $how): array
    {
        $disk = Storage::disk($a->disk ?: 'local');
        abort_unless($disk->exists((string) $a->path), 404);
        $abs = $disk->path((string) $a->path);
        $kept = KeptFile::toServe($abs, $a->checksum);
        $ext = preg_replace('/[^a-z0-9]/i', '', pathinfo((string) $a->original_name, PATHINFO_EXTENSION));
        $of = fn (string $bytes) => ['bytes' => $bytes, 'mime' => (string) $a->mime, 'name' => $s->label . ($ext === '' || str_ends_with(mb_strtolower($s->label), '.' . mb_strtolower($ext)) ? '' : '.' . $ext)];
        $stamp = $u->email . ' · ' . now()->format('Y-m-d H:i');
        try {
            if ($a->mime === 'application/pdf') return $of(KeptFile::plainly($abs, fn (string $pdf) => Watermark::pdf($pdf, $stamp)));
            if (in_array($a->mime, AttachmentService::INLINE_MIMES, true) && ($made = self::stamped($kept, $stamp, (string) $a->mime)) !== null) return $of($made);
        } catch (UnsupportedPdfException) {
            abort_if($how === self::READ, 415, 'لا تُعرض هذه الورقةُ في الصفحة. اطلب ممّن سلّمها إليك نسخةً أخرى منها.');
        }
        abort_if($how === self::READ, 415, 'لا تُعرض هذه الورقةُ في الصفحة. اطلب ممّن سلّمها إليك نسخةً أخرى منها.');

        return $of((string) file_get_contents($kept));
    }

    /** null لصورةٍ معطوبةٍ أو نوعٍ بلا مُرمِّزٍ هنا: كملفِّ PDF لا يقبل العلامة */
    private static function stamped(string $file, string $stamp, string $mime): ?string
    {
        try {
            return Watermark::image($file, $stamp, $mime);
        } catch (\RuntimeException) {
            return null;
        }
    }

    /** أتُطبع العلامةُ على هذه الورقة؟ يُسأل عند تسليمها، فلا تُعتمد ورقةٌ لا تُفتح */
    public static function canMark(Attachment $a): bool
    {
        $disk = Storage::disk($a->disk ?: 'local');
        if (! $disk->exists((string) $a->path)) return false;
        $abs = $disk->path((string) $a->path);

        return KeptFile::plainly($abs, fn (string $file): bool => $a->mime === 'application/pdf' ? Watermark::pdfSupported($file) : self::stamped($file, '·', (string) $a->mime) !== null);
    }

    // ── ما يكتبه ──

    public static function answer(User $u, string $engagementId, string $questionId, string $text): void
    {
        $text = trim($text);
        if (mb_strlen($text) < 2) throw ValidationException::withMessages(['answer' => 'اكتب جوابك.']);
        OneWrite::run(function () use ($u, $engagementId, $questionId, $text) {
            $e = self::engagement($u, $engagementId, true);
            $q = AdviserQuestion::where('engagement_id', $e->id)->where('kind', 'question')->whereNull('withdrawn_at')->whereKey($questionId)->lockForUpdate()->first() ?? abort(404);
            if ($q->answered_at !== null) throw ValidationException::withMessages(['answer' => 'أجبتَ عن هذا السؤال من قبل.']);
            $q->update(['answer' => hub_fit($text, 8000), 'answered_at' => now()]);
            LawLog::write(self::ANSWERED, $e->company()->firstOrFail(), $e->name);
            AdviserPost::told($e, $q->asked_by, 'أجاب عن سؤالك');
        });
    }

    /** رأيُه ورقةٌ سريةٌ مهنياً من ساعتها، في أوراق الموضوع */
    public static function opine(User $u, string $engagementId, UploadedFile $file, string $note): void
    {
        $sum = hash_file('sha256', $file->getRealPath());
        OneWrite::run(function () use ($u, $engagementId, $file, $note, $sum) {
            $e = self::engagement($u, $engagementId, true);
            // رأيُه سريٌّ، والسريةُ تتبع المحتوى: ورقةٌ سُلّمت إليه ثم رفعها رأياً تُغلق عنه وعن غيره
            if (AdviserShare::where('checksum', $sum)->whereIn('engagement_id', AdviserEngagement::where('user_id', $u->id)->select('id'))->exists()) throw ValidationException::withMessages(['file' => 'هذا الملفُّ من الأوراق التي سُلّمت إليك. ارفع رأيَك في ملفٍّ آخر.']);
            [$module, $record] = AdviserScope::folder($e);
            [$a] = AttachmentService::attach($module, $record, [$file], ['note' => 'رأيُ ' . $e->name]);
            Privilege::born($a, $u, self::WHY_PRIVILEGED . ': ' . $e->name, $module === 'cases' ? $record : null);
            AdviserQuestion::create(['engagement_id' => $e->id, 'kind' => 'opinion', 'body' => hub_fit(trim($note), 4000), 'attachment_id' => $a->id, 'answered_at' => now()]);
            // ولا قيدَ باسمه: وسمُ السرية قيدُه، وهو بلا اسمٍ عمداً. من يقرأ السجلَّ بلا إذنِها لا يعرف أنّ له رأياً
            $to = $e->asked_by === null ? null : User::with('role')->find($e->asked_by);
            if (DocumentPolicy::opensPrivileged($to)) AdviserPost::told($e, $e->asked_by, 'رفع رأيَه');
        });
        DocumentPolicy::forget();
    }
}
