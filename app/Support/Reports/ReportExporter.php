<?php

namespace App\Support\Reports;

use App\Models\ReportExport;
use App\Models\User;
use App\Support\Access\AuthorityMark;
use App\Support\Insights\Books\BooksExport;
use App\Support\Platform\Modules\ModuleExport;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * **ملفُّ تقريرٍ يُجهَّز صفحةً صفحة، ولا يُسلَّم إلا بحقٍّ قائم.**
 *
 * يُطلب عبر حزام التصدير القائم (`ModuleExport::exportBelt`: صلاحيتُه وتجميدُه وساعاتُه وتأكيدُ الهوية وأثرُه)، ويُكتب في
 * تخزينٍ خاصّ. وقبل كلِّ صفحةٍ وبعد آخرها وعند كلِّ تنزيلٍ يُقرأ حقُّ صاحبه من القاعدة: تغيَّر فتوقّف العملُ وحُذف ما كُتب.
 * ومصدرٌ تقدّم أثناء الكتابة يوقفه أيضاً: ملفٌّ نصفُه من يومٍ ونصفُه من آخر لا مجموعَ له.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Jobs/RunReportExport.php
 */
final class ReportExporter
{
    public const PAGE = 500;
    public const HOURS = 24;
    public const LIMIT = 100000;
    private const HOLD = 120;   // ثانية: من انقطع وهو يكتب يُستأنف بعده
    public const AUDIT_DOWNLOAD = 'تنزيل ملفّ تقرير';

    public const RIGHTS_CHANGED = 'تغيّرت حقوقُك أثناء التجهيز فأُوقف وحُذف ما كُتب. اطلبه من جديد إن كان التقريرُ ما زال يفتح لك';
    public const SOURCE_MOVED = 'وصلت بياناتٌ جديدةٌ أثناء التجهيز، فأُوقف كي لا يجمع الملفُّ رقمَين. اطلبه من جديد';

    public static function allowed(?User $u, ReportDefinition $d): bool
    {
        return $u !== null && $d->module !== null && (hub_can($u, $d->module, 'export') || hub_exporter($u));
    }

    /** @return ReportExport|Response|null ردُّ الحزام إن طلب تأكيداً، وnull = لا أرقامَ تُصدَّر */
    public static function start(User $u, ReportRun $run): ReportExport|Response|null
    {
        [, $total] = $run->rows(1, 1);
        if (! $run->ok()) return null;
        if ($stop = ModuleExport::exportBelt((string) $run->def->module, min($total, self::LIMIT), "سطر من تقرير «{$run->def->title}» — {$run->filters->words()} (CSV)")) return $stop;
        $f = $run->filters->f;   // بتاريخَيها: «الشهر حتى أمس» لا يتغيّر معناه إن عبر التجهيزُ منتصفَ الليل
        if (isset($f['period'])) $f['period'] = 'custom';

        return ReportExport::create(['user_id' => $u->id, 'report_key' => $run->def->key, 'company_id' => $run->filters->company, 'title' => mb_substr($run->def->title . '، ' . $run->filters->name(), 0, 200), 'params' => http_build_query($f),
            'mark' => AuthorityMark::of($u), 'status' => ReportExport::PREPARING, 'through' => $run->answer()['complete_through'], 'total' => min($total, self::LIMIT), 'expires_at' => now()->addHours(self::HOURS)]);
    }

    /** يُكمل التجهيزَ حتى يتمَّ أو يتوقّف أو ينفد الوقت. من يملك الصفَّ وحدَه يكتب فيه */
    public static function advance(ReportExport $e, int $seconds): void
    {
        $until = microtime(true) + $seconds;
        $was = $e->fresh()?->held_until;
        $mine = ReportExport::query()->whereKey($e->id)->where('status', ReportExport::PREPARING)->where(fn ($q) => $q->whereNull('held_until')->orWhere('held_until', '<', now()))
            ->update(['held_until' => now()->addSeconds(self::HOLD)]);
        if ($mine !== 1) return;
        // انقطع كاتبُه وهو يكتب: قد تكون صفحتُه في الملفّ ولم تُسجَّل، فيُعاد من أوّله كي لا يتكرّر سطر
        if ($was !== null) $e->update(['page' => 0, 'rows' => 0]);
        $e->refresh();
        try {
            do {
                $run = self::reopen($e);
                if ($run === null) {
                    self::stop($e, self::RIGHTS_CHANGED);

                    return;
                }
                if (! $run->ok() || $run->answer()['complete_through'] !== $e->through) {
                    self::stop($e, self::SOURCE_MOVED);

                    return;
                }
                $page = $e->page + 1;
                [$rows, $total] = $run->rows($page, self::PAGE);
                self::write($e, ($page === 1 ? self::head($run) : '') . self::lines(array_map(fn (array $r) => array_map(fn (array $c) => $r['cells'][$c['key']] ?? null, $run->answer()['columns']), $rows)), $page === 1);
                $e->update(['page' => $page, 'rows' => $e->rows + count($rows), 'held_until' => now()->addSeconds(self::HOLD)]);
                if ($rows === [] || $page * self::PAGE >= min($total, self::LIMIT)) {
                    // بعد آخر صفحةٍ أيضاً: ما سُحب أثناء كتابتها لا يُسلَّم
                    self::reopen($e) === null ? self::stop($e, self::RIGHTS_CHANGED) : $e->update(['status' => ReportExport::READY, 'held_until' => null]);

                    return;
                }
            } while (microtime(true) < $until);
        } catch (\Throwable $x) {
            self::stop($e, 'تعذّر تجهيزُ الملفّ. اطلبه من جديد');
            throw $x;
        }
        $e->update(['held_until' => null]);
    }

    /** ما يُسلَّم الآن: مسارُه في التخزين الخاصّ، أو سببُ ألّا يُسلَّم @return array{0: ?string, 1: ?string} */
    public static function deliver(ReportExport $e): array
    {
        if ($e->status !== ReportExport::READY || $e->expires_at->isPast()) return [null, $e->reason ?? 'الملفُّ غيرُ جاهز'];
        $run = self::reopen($e);
        $u = User::query()->with('role')->find($e->user_id);
        if ($run === null || ! self::allowed($u, $run->def)) {
            self::stop($e, self::RIGHTS_CHANGED);

            return [null, self::RIGHTS_CHANGED];
        }
        // ومفاتيحُ الحزام نفسُها عند التنزيل: قد يُرفع التجميدُ أو يحلّ الليلُ بعد الطلب
        if ((string) setting('security.freeze_exports', '0') === '1') return [null, 'التصدير مجمَّدٌ الآن بمفتاح طوارئٍ أمنيّ'];
        if (hub_export_blocked_now($run->def->module, $u)) return [null, 'نقلُ الملفّات ممنوعٌ خارج وقت العمل، ويعود مع بداية الدوام'];
        if (! self::disk()->exists(self::path($e))) return [null, 'الملفُّ لم يعد موجوداً. اطلبه من جديد'];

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

    /** التقريرُ بحقِّ صاحبه كما هو في القاعدة الآن، أو null إن تغيّر */
    private static function reopen(ReportExport $e): ?ReportRun
    {
        $u = AuthorityMark::standing((string) $e->mark, (string) $e->user_id);
        parse_str((string) $e->params, $q);

        return $u === null ? null : ReportRun::open($u, (string) $e->report_key, $q);
    }

    private static function stop(ReportExport $e, string $why): void
    {
        self::disk()->delete(self::path($e));
        $e->update(['status' => ReportExport::STOPPED, 'reason' => $why, 'held_until' => null]);
    }

    private static function write(ReportExport $e, string $text, bool $first): void
    {
        $first ? self::disk()->put(self::path($e), $text) : file_put_contents(self::disk()->path(self::path($e)), $text, FILE_APPEND | LOCK_EX);
    }

    private static function head(ReportRun $run): string
    {
        $a = $run->answer();
        [, $total] = $run->rows(1, 1);
        $top = [[$a['title'], $a['company']['name'], $a['currency']], [$run->when()], ...($a['headline'] === null ? [] : [[$a['headline']['label'], $a['headline']['value']]]),
            ...array_map(fn (string $g) => ['تنبيه', $g], $a['gaps']), ...array_map(fn (string $x) => ['ملاحظة', $x], $a['notes'])];
        if (! $a['complete']) $top[] = ['تنبيه', 'مصدرُ هذه الفترة لم يصل كاملاً بعد'];
        if ($total > self::LIMIT) $top[] = ['تنبيه', 'صُدّر أوّلُ ' . self::LIMIT . " من {$total}"];

        return "\xEF\xBB\xBF" . self::lines([...$top, array_column($a['columns'], 'label')]);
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
