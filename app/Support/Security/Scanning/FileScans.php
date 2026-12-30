<?php

namespace App\Support\Security\Scanning;

use App\Models\Attachment;
use App\Models\User;
use App\Support\Documents\OnDisk;
use App\Support\Documents\Sealing\KeptFile;
use App\Support\Documents\Sealing\Resealing;
use App\Support\Documents\Sealing\SealBroken;
use App\Support\Platform\Counted;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Http/Middleware/ScanUploads.php وDomain/Ai/Attachments/Scanning/{ScannerStanding,SetAside}.php
 *
 * فحصُ الملفات. بلا فاحصٍ موصول لا يُفحص شيء، وتقول الشاشاتُ ذلك. ومعه لا يدخل ملفٌّ قبل أن يقول فيه كلمتَه:
 * ما وُجد فيه شيءٌ يُرفض، وما لم يُجب عنه لا يُرفع. وما كان على القرص قبله يُفحص كلَّ ليلة، والمصابُ منه يُحجب.
 */
final class FileScans
{
    public const AUDIT_DOOR = 'رفض ملف مصاب عند رفعه';

    public const AUDIT_STORED = 'حجب ملف مخزَّن مصاب';

    public const AUDIT_SILENT = 'فاحص الملفات لا يجيب';

    public const AUDIT_BACK = 'عاد فاحص الملفات';

    /** ما يُقدَّم منه ملفٌّ لأحد، وجذرُه الذي لا يدخل في المسار: `FileController` يقدّم `public/hub/x` باسم `hub/x` */
    private const FOLDERS = ['hub' => '', 'public/hub' => 'public/', 'dataroom' => '', 'agent-releases' => ''];

    /** قطعُ الرفع تُفحص بعد جمعها، والحزمُ المؤقتة مما فُحص */
    private const SKIPPED = ['hub/chunks/', 'hub/tmp/'];

    /** يعود إلى ما فحصه قبل هذه المدة: ما لم يُعرف خبيثاً أمس قد يُعرف اليوم */
    private const AGAIN_DAYS = 30;

    /** ClamAV نفسُه ينبّه بعد سبعة أيام */
    private const DEFINITIONS_LAST_DAYS = 7;

    private const SEEN = 'hub.file-scans';

    private const MISSED = 'file-scanner:missed';

    private const SILENT = 'file-scanner:silent-since';

    private const AWAY = 'file-scanner:away';

    /** يقدّمه خادمُ الويب من `public/storage` بلا مرورٍ بنا، فلا بابَ يُحجب */
    private const LOGO = 'hub/branding/';

    public static function scanner(): ?FileScanner
    {
        if (app()->bound(FileScanner::class)) return app(FileScanner::class);
        $address = setting('files.scanner', '');
        $address = is_string($address) ? trim($address) : '';

        return $address === '' ? null : new ClamAv($address);
    }

    public static function on(): bool
    {
        return self::scanner() !== null;
    }

    /** قبل أن يقرأه أحد. يرمي خطأ تحقّقٍ على حقله إن لم يدخل */
    public static function atTheDoor(UploadedFile $file, string $field): void
    {
        $scanner = self::scanner();
        if ($scanner === null || ! $file->isValid() || self::of($file) !== null) return;

        $path = (string) $file->getRealPath();
        $v = $scanner->scan($path);
        self::heard($v->state !== ScanVerdict::SILENT);
        if ($v->state === ScanVerdict::CLEAN) {
            request()->attributes->set(self::SEEN, [$path => $v] + (array) request()->attributes->get(self::SEEN, []));

            return;
        }
        if ($v->state === ScanVerdict::INFECTED) {
            $sum = (string) hash_file('sha256', $path);
            hub_audit(self::AUDIT_DOOR, null, null, $v->finding, ['after' => ['found' => $v->finding, 'engine' => $v->engine, 'sha256' => $sum, 'bytes' => (int) $file->getSize()]]);
            if (Cache::add('file-scanner:told:' . $sum, 1, now()->addDay())) self::tell('حاول ' . (auth()->user()->name ?? 'أحدهم') . " رفع ملف وجد فيه الفحص ما يُعرف برنامجاً خبيثاً ({$v->finding}). لم يُحفظ منه شيء.");
            @unlink($path);
        }

        throw ValidationException::withMessages([$field => match ($v->state) {
            ScanVerdict::INFECTED => "رُفض الملف: وجد فيه فحص الملفات ما يُعرف برنامجاً خبيثاً ({$v->finding}). لم يُحفظ منه شيء.",
            ScanVerdict::TOO_LARGE => 'لم يُرفع الملف: لا يستطيع فاحص الملفات قراءته كله، لحجمه أو لكثرة ما ضُغط داخله. قسّمه، أو اطلب من مسؤول النظام رفع الحد.',
            default => 'لم يُرفع الملف: فاحص الملفات لا يجيب الآن. أعد المحاولة بعد دقائق، وإن تكرر فأبلغ مسؤول النظام.',
        }]);
    }

    /** ما قيل في ملفٍّ دخل بهذا الطلب، لمن يحفظه */
    public static function of(UploadedFile $file): ?ScanVerdict
    {
        return ((array) request()->attributes->get(self::SEEN, []))[(string) $file->getRealPath()] ?? null;
    }

    public static function blocked(string $path): bool
    {
        return $path !== '' && DB::table('file_scans')->where('path_hash', hash('sha256', $path))->where('state', ScanVerdict::INFECTED)->exists();
    }

    /** لكلِّ بابٍ يقدّم ملفاً بمساره */
    public static function refuse(?string $path): void
    {
        abort_if(self::blocked((string) $path), 423, 'حُجب هذا الملف: وجد فيه فحص الملفات ما يُعرف برنامجاً خبيثاً');
    }

    /**
     * ما على القرص، حتى ينتهي الوقت. ما لم يُفحص أوّلاً، ثم ما طال عهدُ فحصه.
     *
     * @return array{looked: int, blocked: int, left: bool, silent: bool}
     */
    public static function sweep(int $seconds): array
    {
        $out = ['looked' => 0, 'blocked' => 0, 'left' => false, 'silent' => false];
        $scanner = self::scanner();
        if ($scanner === null) return $out;
        $until = $seconds > 0 ? microtime(true) + $seconds : INF;

        foreach (self::due() as [$path, $row, $above]) {
            if (microtime(true) >= $until) return ['left' => true] + $out;
            try {
                $v = $scanner->scan(KeptFile::at(Storage::disk('local')->path($above . $path)));
            } catch (SealBroken) {
                self::settle($path, $row, ScanVerdict::unreadable());   // لا يقف به ما بعده

                continue;
            }
            self::heard($v->state !== ScanVerdict::SILENT);
            if ($v->state === ScanVerdict::SILENT) return ['silent' => true, 'left' => true] + $out;
            $out['looked']++;
            if (self::settle($path, $row, $v)) $out['blocked']++;
        }

        return $out;
    }

    /** @return array{answers: bool, engine: ?string, version: ?string, definitions_on: ?string, old: bool, hides: bool, silent_since: ?string, unscanned: int}|null لا شيءَ بلا فاحص */
    public static function standing(): ?array
    {
        $scanner = self::scanner();
        if ($scanner === null) return null;
        // خادمٌ غائبٌ يُنتظر ثلاثَ ثوانٍ، فلا تنتظرها كلُّ صفحةٍ تسأل عن الحال
        $about = Cache::has(self::AWAY) ? null : $scanner->about();
        if ($about !== null || Cache::add(self::AWAY, 1, now()->addSeconds(30))) self::heard($about !== null);
        $on = self::definitionsOn($about['version'] ?? null);

        return [
            'answers' => $about !== null, 'engine' => $about['engine'] ?? null, 'version' => $about['version'] ?? null,
            // بلا تاريخٍ لا يُقال إنها حديثة: خادمٌ لم تُنزَّل له تعريفاتٌ يجيب كغيره ولا يعرف شيئاً
            'definitions_on' => $on?->toDateString(), 'old' => $about !== null && ($on === null || $on->lt(now()->subDays(self::DEFINITIONS_LAST_DAYS))),
            'hides' => $about !== null && ! $scanner->tellsWhatItLeft(),
            'silent_since' => $about === null ? Cache::get(self::SILENT) : null,
            'unscanned' => Attachment::query()->where('disk', 'local')->whereIn('av_status', ['pending', 'error'])->count(),
        ];
    }

    /** جملةُ الحال لمركز التشغيل ومركز الأمن */
    public static function says(array $s): string
    {
        if (! $s['answers']) return 'لا يجيب' . ($s['silent_since'] ? ' منذ ' . CarbonImmutable::parse($s['silent_since'])->timezone((string) config('app.timezone'))->format('Y-m-d H:i') : '') . '، والرفع متوقف حتى يعود';
        $left = $s['unscanned'] > 0 ? '. بقي بلا فحص ' . Counted::of($s['unscanned'], 'file') : '';

        return match (true) {
            $s['definitions_on'] === null => 'يعمل، ولا يقول تاريخ تعريفاته: قد لا يعرف الجديد. راجع freshclam على الخادم',
            $s['old'] => "تعريفاته قديمة، من {$s['definitions_on']}. راجع freshclam على الخادم",
            default => "يعمل، تعريفاته من {$s['definitions_on']}",
        } . ($s['hides'] ? '. يقول «سليم» عن ملف أكبر من حدوده ولم ينظر فيه: أضف AlertExceedsMax yes إلى clamd.conf' : '') . $left;
    }

    /** @return iterable<array{0: string, 1: Attachment|null, 2: string}> المسارُ كما يُقدَّم، وصفُّه إن كان مرفقاً، وما فوقه على القرص */
    private static function due(): iterable
    {
        $old = now()->subDays(self::AGAIN_DAYS);
        $here = fn (string $p) => Storage::disk('local')->exists($p);

        // المعلّقُ أوّلاً. و«أكبر مما يقبله» لا يعود إليه إلا بعد مدّته، فقد يُرفع حدُّ الفاحص
        foreach ([['pending', null], [null, $old]] as [$state, $before]) {
            foreach (Attachment::withTrashed()->where('disk', 'local')
                ->when($state, fn ($q) => $q->where('av_status', $state))
                ->when($before, fn ($q) => $q->whereIn('av_status', ['clean', 'error'])->where('scanned_at', '<', $before))->lazyById(200) as $a) {
                if ($here((string) $a->path)) yield [(string) $a->path, $a, ''];
            }
        }

        foreach (self::FOLDERS as $folder => $above) {
            $batch = [];
            foreach (self::filesIn($folder) as $path) {
                $served = substr($path, strlen($above));
                $batch[hash('sha256', $served)] = [$served, null, $above];
                if (count($batch) === 200) {
                    yield from self::unseen($batch, $old);
                    $batch = [];
                }
            }
            yield from self::unseen($batch, $old);
        }
    }

    /** @return iterable<string> مساراتٌ من جذر القرص */
    private static function filesIn(string $folder): iterable
    {
        $root = Storage::disk('local')->path('');
        foreach (OnDisk::under($root . $folder) as $asked => $file) {
            $path = substr($asked, strlen($root));
            if (Str::startsWith($path, self::SKIPPED) || str_ends_with($path, Resealing::BESIDE)) continue;
            if (is_file($file)) {
                yield $path;
            } elseif (is_dir($file)) {
                report(new RuntimeException('فحص الملفات لا يقرأ هذا المجلد: ' . $path));   // ولا يقف به ما بعده
            }
        }
    }

    /**
     * @param array<string, array{0: string, 1: null, 2: string}> $batch ببصمة المسار
     * @return iterable<array{0: string, 1: null, 2: string}>
     */
    private static function unseen(array $batch, \DateTimeInterface $old): iterable
    {
        if ($batch === []) return;
        $done = DB::table('file_scans')->whereIn('path_hash', array_keys($batch))->where(fn ($w) => $w->where('state', ScanVerdict::INFECTED)->orWhere('scanned_at', '>=', $old))->pluck('path_hash')->all();
        $attached = Attachment::withTrashed()->whereIn('path', array_column($batch, 0))->pluck('path')->all();   // صفُّ المرفق يحمل حالتَه
        foreach (array_diff_key($batch, array_flip($done)) as $file) if (! in_array($file[0], $attached, true)) yield $file;
    }

    /** يحفظ ما قيل، ويقول إن حُجب به ملف */
    private static function settle(string $path, ?Attachment $row, ScanVerdict $v): bool
    {
        $bad = $v->state === ScanVerdict::INFECTED;
        if ($row !== null) {
            $row->forceFill(['av_status' => $v->settled() ? $v->state : 'error', 'av_engine' => mb_substr((string) $v->engine, 0, 60), 'scanned_at' => now()])->saveQuietly();
        } else {
            DB::table('file_scans')->updateOrInsert(['path_hash' => hash('sha256', $path)], [
                'path' => mb_substr($path, 0, 500), 'state' => $v->state, 'engine' => mb_substr((string) $v->engine, 0, 60) ?: null,
                'version' => mb_substr((string) $v->version, 0, 120) ?: null, 'finding' => $v->finding === null ? null : mb_substr($v->finding, 0, 160), 'scanned_at' => now(),
            ]);
        }
        if (! $bad) return false;
        hub_audit(self::AUDIT_STORED, $row?->module, $row?->record_id, $v->finding, ['after' => ['found' => $v->finding, 'engine' => $v->engine, 'attachment_id' => $row?->id]]);
        self::tell("وجد فحص الملفات في ملف محفوظ ما يُعرف برنامجاً خبيثاً ({$v->finding}). " . (str_starts_with($path, self::LOGO)
            ? 'هو شعار النظام، ويقدّمه الخادم مباشرةً فلا يُحجب: ارفع غيره من الإعدادات.' : 'حُجب الملف ولا يفتحه أحد. مكانه في سجل الأمن.'));

        return true;
    }

    /** بعد كلِّ سؤال: صمتٌ في دقيقتين إعادةُ تشغيل، وما طال عنهما شأنُ أحد */
    private static function heard(bool $answered): void
    {
        if ($answered) {
            Cache::forget(self::MISSED);
            Cache::forget(self::AWAY);
            if (Cache::pull(self::SILENT) !== null) hub_audit(self::AUDIT_BACK);

            return;
        }
        if (Cache::add(self::MISSED, now()->toIso8601String(), now()->addHour())) return;
        $since = (string) Cache::get(self::MISSED);
        if (CarbonImmutable::parse($since)->gt(now()->subMinutes(2))) return;
        if (Cache::add(self::SILENT, $since, now()->addDays(30))) {
            hub_audit(self::AUDIT_SILENT);
            self::tell('فاحص الملفات لا يجيب، فلا يُرفع ملف حتى يعود. راجع مركز التشغيل.');
        }
    }

    /** من يدير الخادم. النصُّ بلا اسم الملف: الاسمُ يقول عمّن هو، ويقرؤه من لا يرى سجلَّه */
    private static function tell(string $text): void
    {
        User::where('status', '!=', 'موقوف')->orderBy('id')->get()->load('role')
            ->filter(fn (User $u) => hub_is_owner($u) || hub_flag($u, 'monitor'))
            ->each(fn (User $u) => hub_notify($u->id, 'security', $text));
    }

    /** `1.4.7/27500/Tue Dec 22 09:14:02 2026`: آخرُها يومُ أحدث التعريفات */
    private static function definitionsOn(?string $version): ?CarbonImmutable
    {
        $day = explode('/', (string) $version, 3)[2] ?? null;

        return $day === null ? null : rescue(fn () => CarbonImmutable::parse($day), null, false);
    }
}
