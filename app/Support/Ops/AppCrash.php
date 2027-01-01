<?php

namespace App\Support\Ops;

use App\Support\Platform\Redactor;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **عطلٌ أغلق التطبيق، كما قاله نظامُ الجهاز بعد إعادة الفتح** (`ApplicationExitInfo` في أندرويد و`MetricKit` في آيفون).
 *
 * يُقبل ما في القائمة وحدَه وبشكله، ويُطمس ما فيه من سرٍّ بمُطهِّر مركز الأخطاء (`Redactor`) قبل أن يُحفظ أو يُبصم، وما عداه يسقط: لا رسالةَ ولا ذاكرةَ ولا مسارَ ملفّ. و`release` نسخةُ التطبيق يومَ وقع لا يومَ
 * أُرسل. وهو على الجهاز لا على من أرسله: قد يكون غيرَ من كان يستعمله. وما أُعيد إرسالُه يُعدّ مرّة.
 *
 * الأصل: premier-dash bcbd06372 mobile/lib/platform/fault_reporter.dart
 */
final class AppCrash
{
    public const TABLE = 'mobile_crashes';
    public const REASONS = ['crash' => 'توقّف التطبيق', 'crash_native' => 'توقّف في شيفرةٍ أصليّة', 'anr' => 'لم يستجب فأغلقه النظام', 'hang' => 'تجمّد', 'memory' => 'أُغلق لنقص الذاكرة'];
    public const FRAMES = 40;
    /** أكبرُ جسمٍ يُقبل */
    public const BYTES = 65536;

    private const SHAPES = [
        'release' => '/^\d[\w.+\-]{0,19}$/D',
        'os' => '/^(?:(?:android|ios) )?\d[\d.]{0,11}$/Di',
        'device_model' => '/^[A-Za-z0-9][A-Za-z0-9 ,._+()\-]{0,39}$/D',
        'signal' => '/^(?:SIG[A-Z0-9]{2,8}|\d{1,2})$/D',
        'exception_type' => '/^(?:[A-Za-z_$][\w.$]{0,119}|\d{1,10})$/D',
        'exception_code' => '/^-?(?:\d{1,20}|0x[0-9A-Fa-f]{1,16})$/D',
    ];

    private const FRAME = [
        'module' => '/^[\w.+\-]{1,80}$/D',
        'build_id' => '/^[0-9A-Fa-f\-]{8,64}$/D',
        'offset' => '/^(?:\d{1,20}|0x[0-9A-Fa-f]{1,16})$/D',
        'symbol' => '/^[\w:~<>,*&()$ .\-\[\]+=]{1,160}$/D',
    ];

    /**
     * @param  array<array-key, mixed>  $in
     * @return array<string, mixed>|null  null = سببٌ ليس في القائمة
     */
    public static function from(array $in): ?array
    {
        if (! is_string($in['reason'] ?? null) || ! isset(self::REASONS[$in['reason']])) return null;
        $out = ['reason' => $in['reason']];
        foreach (['at', 'at_from', 'at_to'] as $k) $out[$k] = self::moment($in[$k] ?? null);
        // MetricKit يكتب «iPhone OS 17.0 (21A329)»
        if (is_string($in['os'] ?? null)) $in['os'] = preg_replace('/^(?:iPhone OS|iPadOS|iOS) (\d[\d.]{0,11})(?: \([\w.]{1,12}\))?$/Di', 'ios $1', $in['os']);
        foreach (self::SHAPES as $k => $shape) $out[$k] = self::shaped($in[$k] ?? null, $shape);
        foreach (['hang_ms' => 86_400_000, 'rss_kb' => 1_000_000_000] as $k => $most) $out[$k] = is_int($v = $in[$k] ?? null) && $v >= 0 && $v <= $most ? $v : null;
        $out['foreground'] = is_bool($in['foreground'] ?? null) ? $in['foreground'] : null;
        $frames = [];
        foreach (array_slice(array_values(is_array($in['frames'] ?? null) ? $in['frames'] : []), 0, self::FRAMES) as $f) {
            if (! is_array($f)) continue;
            // اسمُ الملفّ لا مسارُه: المسارُ في أندرويد يحمل معرّفَ التثبيت
            if (is_string($f['module'] ?? null)) $f['module'] = basename(str_replace('\\', '/', $f['module']));
            $kept = [];
            foreach (self::FRAME as $k => $shape) $kept[$k] = self::shaped($f[$k] ?? null, $shape);
            $kept['offset'] = self::hex($kept['offset']);
            if (array_filter($kept) !== []) $frames[] = $kept;
        }
        $out['frames'] = $frames;

        return $out;
    }

    /** أوصل هذا بعينه من قبل؟ @param array<string, mixed> $c */
    public static function came(array $c, ?string $installation, ?string $key): bool
    {
        $print = self::sent($c, $installation, $key);

        return hub_has_col(self::TABLE, 'sent_key') ? DB::table(self::TABLE)->where('sent_key', $print)->exists() : Cache::has('appcrash:' . $print);
    }

    /** @param array<string, mixed> $c */
    private static function sent(array $c, ?string $installation, ?string $key): string
    {
        return hash('sha256', json_encode([$installation, filled($key) ? $key : $c], JSON_THROW_ON_ERROR));
    }

    /**
     * يحفظه على الجهاز ويضعه في مركز الأخطاء بين أعطال التطبيق.
     *
     * @param  array<string, mixed>  $c  ناتجُ `from`
     * @return bool  false = وصل من قبل
     */
    public static function keep(array $c, ?string $installation, ?string $key): bool
    {
        $print = self::sent($c, $installation, $key);
        $id = (string) Str::uuid();
        $table = hub_has_col(self::TABLE, 'sent_key');
        $new = $table ? DB::table(self::TABLE)->insertOrIgnore(['id' => $id, 'installation_id' => $installation, 'sent_key' => $print, 'frames' => $c['frames'] === [] ? null : json_encode($c['frames']), 'created_at' => now()->toDateTimeString()] + $c) === 1
            : Cache::add('appcrash:' . $print, 1, now()->addDays(7));   // قبل الهجرة: يصل المركزَ ولا تُحفظ تفاصيلُه
        if (! $new) return false;

        $top = $c['frames'][0] ?? null;
        $what = implode(' ', array_filter([$c['signal'], $c['exception_type'], $c['exception_code']], fn ($v) => $v !== null));
        ErrorLog::capture('app', self::REASONS[$c['reason']] . ($what === '' ? '' : ": {$what}") . ($top === null ? '' : ' في ' . self::frame($top)), $top['module'] ?? null, null,
            $c['frames'] === [] ? null : implode("\n", array_map(fn (int $i, array $f) => "#{$i} " . self::frame($f) . ($f['build_id'] === null ? '' : " build {$f['build_id']}"), array_keys($c['frames']), $c['frames'])),
            ['far' => ['screen' => '', 'release' => (string) $c['release'], 'device' => trim("{$c['device_model']} {$c['os']}"), 'nobody' => true, 'place' => self::place($c)]], $event);
        if ($table && $event !== null) DB::table(self::TABLE)->where('id', $id)->update(['error_event_id' => $event]);

        return true;
    }

    /** ما قاله النظامُ عن آخر أعطال هذه البصمة، ومعها جهازُ كلٍّ منها @return Collection<int, \stdClass> */
    public static function of(string $eventId): Collection
    {
        if (! hub_has_col(self::TABLE, 'error_event_id')) return collect();

        return DB::table(self::TABLE . ' as c')->leftJoin('mobile_installations as i', 'i.id', '=', 'c.installation_id')->where('c.error_event_id', $eventId)
            ->orderByDesc('c.created_at')->orderByDesc('c.id')->limit(20)
            ->get(['c.id', 'c.reason', 'c.at', 'c.at_from', 'c.at_to', 'c.release', 'c.os', 'c.device_model', 'c.hang_ms', 'c.foreground', 'c.rss_kb', 'c.created_at', 'c.installation_id', 'i.platform']);
    }

    /** @return int ما حُذف */
    public static function forget(int $days): int
    {
        $n = 0;
        if (! hub_has_col(self::TABLE, 'created_at')) return 0;
        do {
            $n += $gone = DB::table(self::TABLE)->where('created_at', '<', now()->subDays($days)->toDateTimeString())->limit(5000)->delete();
        } while ($gone >= 5000);

        return $n;
    }

    /**
     * ما يميّز عطلاً من عطل. يُبصم كما هو لا بعد تعميم أرقام الرسالة: الإزاحةُ ورقمُ الاستثناء هنا هما المكانُ والسبب.
     *
     * @param  array<string, mixed>  $c
     */
    private static function place(array $c): string
    {
        $top = $c['frames'][0] ?? [];

        return json_encode([$c['reason'], $c['signal'], $c['exception_type'], $c['exception_code'], $top['module'] ?? null, $top['symbol'] ?? $top['offset'] ?? null], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, ?string> $f */
    private static function frame(array $f): string
    {
        return $f['symbol'] ?? trim(($f['module'] ?? '?') . ($f['offset'] === null ? '' : '+' . $f['offset']));
    }

    private static function shaped(mixed $v, string $shape): ?string
    {
        if (is_int($v)) $v = (string) $v;

        // الشكلُ على ما وصل، والطمسُ بعده قد يطيله فيُقصّ إلى حدِّ حقله
        return is_string($v) && preg_match($shape, $v = trim($v)) === 1 ? mb_substr(Redactor::text($v), 0, max(16, strlen($v))) : null;
    }

    /** الإزاحةُ تصل عشريّةً من آيفون وستَّ عشريّةٍ من أندرويد: تُحفظ بصيغةٍ واحدة */
    private static function hex(?string $offset): ?string
    {
        if ($offset === null) return null;

        return '0x' . (str_starts_with($offset, '0x') ? (ltrim(strtolower(substr($offset, 2)), '0') ?: '0') : BigInteger::of($offset)->toBase(16));
    }

    /** بساعة النظام. وما لا يُقرأ، أو كان قبل عامٍ أو بعد غد، ليس وقتَ عطل */
    private static function moment(mixed $v): ?string
    {
        if (! is_string($v) || preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d(?::\d\d(?:\.\d{1,9})?)?(?:Z|[+\-]\d\d:?\d\d)$/D', $v) !== 1) return null;
        try {
            $at = CarbonImmutable::parse($v)->setTimezone((string) config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }

        return $at->lt(now()->subYear()) || $at->gt(now()->addDay()) ? null : $at->toDateTimeString();
    }
}
