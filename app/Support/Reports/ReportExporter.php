<?php

namespace App\Support\Reports;

use App\Models\ReportExport;
use App\Models\User;
use App\Support\Access\AuthorityMark;
use App\Support\Documents\Sealing\Resealing;
use App\Support\Documents\Sealing\Sealing;
use App\Support\Insights\Books\BooksExport;
use App\Support\Platform\Modules\ModuleExport;
use App\Support\Sources\MirrorScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * **ملفُّ تقريرٍ يُجهَّز صفحةً صفحة، ولا يُسلَّم إلا كاملاً وبحقٍّ قائم.**
 *
 * يُطلب عبر حزام التصدير القائم (`ModuleExport::exportBelt`: صلاحيتُه وتجميدُه وساعاتُه وتأكيدُ الهوية وأثرُه)، ويُكتب في
 * تخزينٍ خاصّ. وقبل كلِّ صفحةٍ وبعد آخرها وعند كلِّ تنزيلٍ يُقرأ من القاعدة حقُّ صاحبه، وربطُ شركته بأودو: ملفٌّ من دفاتر
 * شركةٍ رُبطت خطأً لا يُصلحه تصحيحُ الربط، فيُحذف.
 *
 * والصفوفُ كلُّها تُقرأ مرّةً في لحظةٍ واحدة ثم تُقلَّب من الذاكرة. ومن أكمل في دورٍ ثانٍ قابَل بصمةَ ما قرأه (الرقمُ الأوّلُ
 * وعددُ الصفوف وكلُّ صفّ) بما كُتب منه ما سبق: تغيّرت فيتوقّف، فلا يجمع الملفُّ لحظتَين.
 *
 * ومن يكتب يحمل رمزاً (`claim`)، وكلُّ كتابةٍ وتحديثٍ مشروطان به: من طالت قراءتُه حتى أخذ دورَه غيرُه ينسحب ولا يمسّ الملفّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Jobs/RunReportExport.php
 */
final class ReportExporter
{
    public const PAGE = 500;
    public const HOURS = 24;
    public const LIMIT = 100000;
    public const AT_ONCE = 5000;   // سطراً: ما زاد عليها لا ينتظره المتصفّح، فيُكتب كلُّه في `hub:reports`
    private const HOLD = 120;   // ثانية: من انقطع وهو يكتب يُستأنف بعده
    private const BOM = "\xEF\xBB\xBF";   // أوّلُ كلِّ ملفّ: به يقرأ Excel العربيّة
    public const AUDIT_DOWNLOAD = 'تنزيل ملفّ تقرير';

    public const RIGHTS_CHANGED = 'تغيّرت حقوقُك أثناء التجهيز فأُوقف وحُذف ما كُتب. اطلبه من جديد إن كان التقريرُ ما زال يفتح لك';
    public const LINK_CHANGED = 'تغيّر ربطُ الشركة بأودو بعد طلب الملفّ، فحُذف: قد تكون أرقامُه لشركةٍ أخرى. اطلبه من جديد';
    public const SOURCE_MOVED = 'وصلت بياناتٌ جديدةٌ أثناء التجهيز، فأُوقف كي لا يجمع الملفُّ رقمَين. اطلبه من جديد';
    public const LOST = 'ضاع بعضُ ما كُتب من الملفّ، فأُوقف. اطلبه من جديد';
    public const EXPIRED = 'مضى يومٌ على هذا الملفّ فلم يعد يُنزَّل. اطلبه من جديد';

    public static function allowed(?User $u, ReportDefinition $d): bool
    {
        return $u !== null && $d->module !== null && (hub_can($u, $d->module, 'export') || hub_exporter($u));
    }

    /** @return ReportExport|Response|null ردُّ الحزام إن طلب تأكيداً، وnull = لا أرقامَ تُصدَّر */
    public static function start(User $u, ReportRun $run): ReportExport|Response|null
    {
        if (! $run->ok()) return null;
        [$d, $company, $total] = [$run->def, $run->filters->company, min($run->count(), self::LIMIT)];
        if ($stop = ModuleExport::exportBelt((string) $d->module, $total, "سطر من تقرير «{$d->title}» — {$run->filters->words()} (CSV)", [], $company)) return $stop;
        $f = $run->filters->f;   // بتاريخَيها: «الشهر حتى أمس» لا يتغيّر معناه إن عبر التجهيزُ منتصفَ الليل
        if (isset($f['period'])) $f['period'] = 'custom';

        return ReportExport::create(['user_id' => $u->id, 'report_key' => $d->key, 'company_id' => $company, 'title' => mb_substr($d->title . '، ' . $run->filters->name(), 0, 200), 'params' => http_build_query($f), 'mark' => AuthorityMark::of($u),
            'sources' => implode(',', MirrorScope::linkedIds($company)), 'status' => ReportExport::PREPARING, 'through' => $run->answer()['complete_through'], 'total' => $total, 'expires_at' => now()->addHours(self::HOURS)]);
    }

    /**
     * يُكمل التجهيزَ حتى يتمَّ أو يتوقّف أو ينفد الوقت، وصفحةً واحدةً على الأقلّ. والوقتُ للكتابة لا للقراءة: القراءةُ مرّةٌ في
     * كلِّ دور، وتطول في دفترٍ كبير، فلو حُسبت منه لذهب الدورُ كلُّه فيها وكُتبت صفحةٌ واحدة.
     */
    public static function advance(ReportExport $e, int $seconds): void
    {
        $won = ReportExport::query()->whereKey($e->id)->where('status', ReportExport::PREPARING)->where(fn ($q) => $q->whereNull('held_until')->orWhere('held_until', '<', now()))
            ->update(['claim' => (string) Str::uuid(), 'held_until' => now()->addSeconds(self::HOLD)]);
        if ($won !== 1) return;
        $e->refresh();
        try {
            $run = self::reopen($e);
            $digest = is_string($run) ? null : $run->hold(self::LIMIT);
            $why = match (true) {
                is_string($run) => $run,
                $digest === null, $run->answer()['complete_through'] !== $e->through, min($run->count(), self::LIMIT) !== $e->total, ($e->digest ?? $digest) !== $digest => self::SOURCE_MOVED,
                self::size($e) < $e->bytes => self::LOST,   // قرصُ خادمٍ آخر، أو تنظيفٌ بين دورَين
                default => null,
            };
            $until = microtime(true) + $seconds;
            while ($why === null && ! is_string($run)) {
                if (($e->page === 0 || $e->rows < $e->total) && ! self::page($e, $run, (string) $digest)) return;
                // بعد كلِّ صفحةٍ وبعد آخرها: ما سُحب أثناء كتابتها لا يُكمَل ولا يُسلَّم
                $why = is_string($now = self::reopen($e)) ? $now : null;
                if ($why !== null) break;
                if ($e->rows >= $e->total && ! self::whole($e)) {
                    $why = self::LOST;
                } elseif ($e->rows >= $e->total || microtime(true) >= $until) {
                    // يُكتب مقروءاً صفحةً في موضعها، ويُختم حين يكتمل
                    if ($e->rows >= $e->total && Sealing::on() && ! Resealing::seal(self::disk()->path(self::path($e)))) throw new \RuntimeException('تعذّر ختمُ ملفّ التقرير');
                    self::mark($e, ['held_until' => null] + ($e->rows >= $e->total ? ['status' => ReportExport::READY] : []));

                    return;
                }
            }
            self::stop($e, (string) $why);
        } catch (\Throwable $x) {
            self::stop($e, 'تعذّر تجهيزُ الملفّ. اطلبه من جديد');
            throw $x;
        }
    }

    /** ما يُسلَّم الآن: مسارُه في التخزين الخاصّ، أو سببُ ألّا يُسلَّم @return array{0: ?string, 1: ?string} */
    public static function deliver(ReportExport $e): array
    {
        if ($e->status !== ReportExport::READY || $e->expires_at->isPast()) return [null, $e->reason ?? ($e->expires_at->isPast() ? self::EXPIRED : 'الملفُّ غيرُ جاهز')];
        $run = self::reopen($e);
        $u = User::query()->with('role')->find($e->user_id);
        if (! is_string($run) && ! self::allowed($u, $run->def)) $run = self::RIGHTS_CHANGED;
        if (is_string($run)) {
            self::stop($e, $run);

            return [null, $run];
        }
        // ومفاتيحُ الحزام نفسُها عند التنزيل: قد يُرفع التجميدُ أو يحلّ الليلُ بعد الطلب
        if ((string) setting('security.freeze_exports', '0') === '1') return [null, 'التصدير مجمَّدٌ الآن بمفتاح طوارئٍ أمنيّ'];
        if (hub_export_blocked_now($run->def->module, $u)) return [null, 'نقلُ الملفّات ممنوعٌ خارج وقت العمل، ويعود مع بداية الدوام'];
        if (! self::whole($e)) return [null, 'الملفُّ لم يعد موجوداً كاملاً. اطلبه من جديد'];

        return [self::path($e), null];
    }

    /** @return int كم ملفّاً انتهى وقتُه فحُذف */
    public static function purge(): int
    {
        $n = 0;
        foreach (ReportExport::query()->where('expires_at', '<', now())->orderBy('id')->limit(200)->get() as $e) {
            /** @var ReportExport $e */
            self::disk()->delete(self::path($e));
            $e->delete();
            $n++;
        }

        return $n;
    }

    public static function disk(): FilesystemAdapter
    {
        /** @var FilesystemAdapter $d */
        $d = Storage::disk('local');

        return $d;
    }

    public static function path(ReportExport $e): string
    {
        return "report-exports/{$e->id}.csv";
    }

    public static function name(ReportExport $e): string
    {
        parse_str((string) $e->params, $q);

        return 'report-' . str_replace('_', '-', $e->report_key) . '-' . (is_string($q['to'] ?? null) ? $q['to'] : $e->created_at?->format('Y-m-d')) . '.csv';
    }

    /** التقريرُ بحقِّ صاحبه وربطِ شركته كما هما في القاعدة الآن، أو سببُ ألّا يُكمَل ولا يُسلَّم */
    private static function reopen(ReportExport $e): ReportRun|string
    {
        $u = AuthorityMark::standing((string) $e->mark, (string) $e->user_id);
        parse_str((string) $e->params, $q);
        $run = $u === null ? null : ReportRun::open($u, (string) $e->report_key, $q);
        if ($run === null) return self::RIGHTS_CHANGED;

        return implode(',', MirrorScope::linkedIds((string) $e->company_id)) === $e->sources ? $run : self::LINK_CHANGED;
    }

    /** الصفحةُ التالية: تُكتب ثم تُسجَّل @return bool false = أخذ الدورَ غيرُه */
    private static function page(ReportExport $e, ReportRun $run, string $digest): bool
    {
        [$page, $cols] = [$e->page + 1, array_column($run->answer()['columns'], 'key')];
        [$rows] = $run->rows($page, self::PAGE);
        if (count($rows) !== min(self::PAGE, $e->total - $e->rows)) throw new \RuntimeException("صفحةُ التقرير {$page} ليست بعدد صفوفها");
        $text = ($page === 1 ? self::head($run) : '') . self::lines(array_map(fn (array $r) => array_map(fn (string $c) => $r['cells'][$c] ?? null, $cols), $rows));

        return self::write($e, $text)
            && self::mark($e, ['page' => $page, 'rows' => $e->rows + count($rows), 'bytes' => $e->bytes + strlen($text), 'digest' => $digest, 'held_until' => now()->addSeconds(self::HOLD)]);
    }

    /** يُسجَّل إن بقي الصفُّ كما أخذه من يسجّل: حالُه ورمزُه @param array<string, mixed> $set */
    private static function mark(ReportExport $e, array $set): bool
    {
        if (self::held($e)->update($set) !== 1) return false;
        $e->forceFill($set)->syncOriginal();

        return true;
    }

    /** @return Builder<ReportExport> */
    private static function held(ReportExport $e): Builder
    {
        return ReportExport::query()->whereKey($e->id)->where('status', $e->status)->where('claim', $e->claim);
    }

    private static function stop(ReportExport $e, string $why): void
    {
        if (self::mark($e, ['status' => ReportExport::STOPPED, 'reason' => $why, 'held_until' => null])) self::disk()->delete(self::path($e));
    }

    /**
     * الصفحةُ في موضعها بعد آخر ما سُجّل، فما كتبه من انقطع قبل أن يسجّله يزول بها. وتحت قفل الملفّ وبعد السؤال عن الدور: من
     * أُخذ دورُه لا يكتب فوق من بعده.
     *
     * @return bool false = أخذ الدورَ غيرُه
     */
    private static function write(ReportExport $e, string $text): bool
    {
        $path = self::path($e);
        if (! self::disk()->exists($path) && self::disk()->put($path, '') === false) throw new \RuntimeException('تعذّر إنشاءُ ملفّ التقرير');
        $f = fopen(self::disk()->path($path), 'r+b');
        if ($f === false) throw new \RuntimeException('تعذّر فتحُ ملفّ التقرير');
        try {
            if (! flock($f, LOCK_EX)) throw new \RuntimeException('تعذّر حجزُ ملفّ التقرير');
            if (! self::held($e)->exists()) return false;
            if (fseek($f, $e->bytes) !== 0 || fwrite($f, $text) !== strlen($text) || ! fflush($f) || ! ftruncate($f, $e->bytes + strlen($text))) throw new \RuntimeException('لم تُكتب صفحةُ التقرير كاملة');
        } finally {
            fclose($f);
        }

        return true;
    }

    /** ما على القرص هو ما كُتب؟ بحجمه وبأوّله: ملفٌّ ضاع بين صفحتين يُكتب ما بعده في موضعه، فيصحّ حجمُه وأوّلُه فراغ */
    private static function whole(ReportExport $e): bool
    {
        if (self::size($e) !== $e->bytes) return false;
        $f = self::disk()->readStream(self::path($e));
        if ($f === null) return false;
        $first = fread($f, strlen(self::BOM));
        fclose($f);

        return $first === self::BOM;
    }

    /** حجمُ ما على القرص، وصفرٌ حين لا ملفّ */
    private static function size(ReportExport $e): int
    {
        return self::disk()->exists(self::path($e)) ? self::disk()->size(self::path($e)) : 0;
    }

    private static function head(ReportRun $run): string
    {
        [$a, $total, $against] = [$run->answer(), $run->count(), $run->against()];
        $top = [[$a['title'], $a['company']['name'], $a['currency']], [$run->when()], ...($against === null ? [] : [['المقابلة', $against, $a['comparison_reason']]]), ...($a['headline'] === null ? [] : [[$a['headline']['label'], $a['headline']['value']]]),
            ...array_map(fn (string $g) => ['تنبيه', $g], $a['gaps']), ...array_map(fn (string $x) => ['ملاحظة', $x], $a['notes'])];
        if (! $a['complete']) $top[] = ['تنبيه', 'مصدرُ هذه الفترة لم يصل كاملاً بعد'];
        if ($total > self::LIMIT) $top[] = ['تنبيه', 'صُدّر أوّلُ ' . self::LIMIT . " من {$total}"];

        return self::BOM . self::lines([...$top, array_column($a['columns'], 'label')]);
    }

    /** @param list<array<array-key, ?string>> $rows */
    private static function lines(array $rows): string
    {
        $h = fopen('php://temp', 'r+');
        if ($h === false) throw new \RuntimeException('تعذّر فتحُ ذاكرةٍ مؤقّتة');
        foreach ($rows as $row) fputcsv($h, array_map([BooksExport::class, 'cell'], $row), ',', '"', '');
        rewind($h);
        $text = (string) stream_get_contents($h);
        fclose($h);

        return $text;
    }
}
