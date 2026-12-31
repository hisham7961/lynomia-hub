<?php

namespace App\Support\Ops;

use App\Models\ErrorEvent;
use Illuminate\Support\Facades\DB;

/**
 * **عطلُ تطبيق الجوال كما يُحفظ**: نوعُه وموضعُه في الشيفرة، ولا شيءَ ممّا كان على الشاشة.
 *
 * نصُّ الخطأ في التطبيق قد يحمل ما كان يُقرأ: جواباً لم يُفهم بمحتواه، أو اسماً لم يُقبل. ولا يكفي أن يُنقّى نصٌّ حرّ، فلا
 * نمطَ يميّز اسمَ عميلٍ من كلمة. لذلك **يُقبل ما يكتبه المحرّكُ نفسُه بأجزائه الثابتة** (`KNOWN`)، وما عداه يُحفظ نوعُه
 * ويُقال إن نصَّه لم يُحفظ. ولا اعتمادَ على تنقية التطبيق: التطبيقُ يُفكّ ويُبدَّل.
 */
final class AppFault
{
    /** ما يُقال مكان نصٍّ لم يُعرف */
    public const WITHHELD = 'نصُّه لم يُحفظ لأنه قد يحمل ما كان على الشاشة';

    public const FRAMES = 30;

    /**
     * رسائلُ يكتبها محرّكُ Dart وFlutter بأجزائها الثابتة. ما يطابقه النمطُ **كلُّه** أسماءُ شيفرةٍ وكلماتٌ ثابتة، فيُحفظ كما
     * هو؛ وما بعده (قيمةٌ، أو مستقبِلُ النداء، أو النصُّ الذي لم يُفهم) يسقط.
     */
    private const KNOWN = [
        "type '[\w\$<>, ?.()\[\]{}]{1,120}' is not a subtype of type '[\w\$<>, ?.()\[\]{}]{1,120}'(?: in type cast| of '\w{1,60}')?",
        'Null check operator used on a null value',
        "NoSuchMethodError: The (?:method|getter|setter) '[\w\$=\[\]]{1,60}' was called on null",
        "NoSuchMethodError: Class '[\w\$<>, ?]{1,80}' has no instance (?:method|getter|setter) '[\w\$=\[\]]{1,60}'",
        "LateInitializationError: (?:Field|Local) '\w{1,60}' has (?:not|already) been (?:initialized|assigned during initialization)",
        'RangeError(?: \((?:index|length|start|end|count)\))?: (?:Invalid value|Value not in range|Index out of range)',
        'FormatException: (?:Unexpected (?:character|end of input|extension byte)|Missing extension byte|Invalid (?:date format|double|number|radix-\d+ number|UTF-8 byte|length|character|value|port|HTTP header field value))',
        'Bad state: (?:No element|Too many elements|Future already completed|Stream has already been listened to|Cannot add event after closing|Cannot add new events after calling close|Cannot fire new event)',
        'Concurrent modification during iteration',
        'Unsupported operation: (?:Cannot (?:add to|remove from|clear|modify|change)(?: the length of)? an? (?:unmodifiable|fixed-length) (?:list|map|set)|Cannot modify unmodifiable map|Infinity or NaN toInt)',
        'A RenderFlex overflowed by (?:[\d.]{1,12}|Infinity) pixels on the (?:right|left|top|bottom)',
        'RenderBox was not laid out: \w{1,60}',
        '(?:Vertical|Horizontal) viewport was given unbounded (?:height|width)',
        'BoxConstraints forces an infinite (?:height|width)',
        'Incorrect use of ParentDataWidget',
        'setState\(\)(?: or markNeedsBuild\(\))? called (?:after dispose\(\)|during build)',
        "Looking up a deactivated widget's ancestor is unsafe",
        'No \w{1,40} (?:widget )?(?:ancestor )?(?:widget )?found',
        'Duplicate GlobalKeys? detected in widget tree',
        'Multiple widgets used the same GlobalKey',
        'A \w{1,60} was used after being disposed',
        'Navigator operation requested with a context that does not include a Navigator',
        'There are multiple heroes that share the same tag',
        "'(?:package|dart):[\w./\-]{1,160}': Failed assertion: line \d{1,7} pos \d{1,5}",
        'MissingPluginException\(No implementation found for method \w{1,60} on channel [\w./\-]{1,90}\)',
        'PlatformException\([\w.\-]{1,60}',
        'Stack Overflow',
        'Out of Memory',
    ];

    /** أخطاءٌ يقول نوعُها كلَّ شيء، ونصُّها يحمل عنواناً */
    private const NAMED = '/^(?:SocketException|HandshakeException|HttpException|ClientException|TlsException|CertificateException|WebSocketException|TimeoutException)\b/';

    private const SYMBOL = '~^#\d{1,3}\s+([\w$.<>\[\] ,=+\-*/%&|^!]{1,160}?)\s+\(((?:package|dart):[\w./\-]{1,200})(?::(\d{1,7}))?(?::\d{1,7})?\)$~';

    /** أثرٌ بلا أسماء (بناءٌ مُعمّى): عنوانُه ومعرّفُ بنائه يكفيان لاستخراج الأسماء من ملفّ الرموز */
    private const ADDRESS = '~^#\d{2,3}\s+abs\s+[0-9a-f]{8,16}(?:\s+virt\s+[0-9a-f]{8,16})?\s+_kDart\w{1,60}\+0x[0-9a-f]{1,12}$~';

    /**
     * @param  array<string, mixed>  $in  `kind, message, trace[], screen, release, platform, os`
     * @return array{message: string, file: ?string, line: ?int, trace: ?string, screen: string, release: string, device: string}
     */
    public static function from(array $in): array
    {
        $kind = self::kind(self::text($in, 'kind'));
        $said = self::said(self::text($in, 'message'));
        [$frames, $where] = self::frames(is_array($in['trace'] ?? null) ? $in['trace'] : []);

        return [
            'message' => $said === null ? "{$kind}: " . self::WITHHELD : (str_starts_with($said, $kind) ? $said : "{$kind}: {$said}"),
            'file' => $where[0] ?? null,
            'line' => $where[1] ?? null,
            'trace' => $frames === [] ? null : implode("\n", $frames),
            'screen' => self::screen(self::text($in, 'screen')),
            'release' => preg_match('/^\d[\w.+\-]{0,19}$/D', $v = self::text($in, 'release')) ? $v : '',
            'device' => trim((in_array($p = self::text($in, 'platform'), ['android', 'ios'], true) ? $p : '') . ' '
                . (preg_match('/^\d[\d.]{0,11}$/D', $o = self::text($in, 'os')) ? $o : '')),
        ];
    }

    /** أحدثُ نسخةٍ من التطبيق وقع فيها هذا العطل: يُختم بها الحلّ، فما بعدها عودةٌ وما قبلها هاتفٌ لم يُحدَّث */
    public static function seenUpTo(ErrorEvent $e): string
    {
        $seen = DB::table('error_occurrences')->where('error_event_id', $e->id)->distinct()->pluck('release')
            ->push($e->release, $e->resolved_release, $e->regression_release)->map(fn ($v) => (string) $v)->filter()->values()->all();
        usort($seen, version_compare(...));

        return (string) end($seen);
    }

    /** أبلاغٌ من نسخةٍ أُصلح العطلُ بعدها؟ يُعدّ ولا يُحسب عودة */
    public static function solvedSince(?string $release, ?string $solvedAfter): bool
    {
        return $release !== null && ! version_compare($release, (string) $solvedAfter, '>');
    }

    private static function text(array $in, string $key): string
    {
        return is_string($in[$key] ?? null) ? trim($in[$key]) : '';
    }

    /** اسمُ الصنف في الشيفرة، وإلا «Error» */
    private static function kind(string $k): string
    {
        return preg_match('/^[A-Za-z_$][\w$]{0,79}(?:<[\w$<>, ?]{1,80}>)?$/D', $k) ? $k : 'Error';
    }

    /** الجزءُ الثابتُ من رسالةٍ يكتبها المحرّك، و`null` لما لا يُعرف */
    private static function said(string $raw): ?string
    {
        $first = preg_replace('/^(?:Another exception was thrown: |Unhandled Exception: |Exception: )+/', '', (preg_split('/\R/', $raw, 2) ?: [''])[0]);
        $first = trim(mb_substr((string) $first, 0, 600));
        if (preg_match(self::NAMED, $first, $m)) return $m[0];
        foreach (self::KNOWN as $shape) {
            if (preg_match('~^(?:' . $shape . ')~', $first, $m)) return rtrim($m[0], ' ,(');
        }

        return null;
    }

    /**
     * أسطرُ الأثر التي لها شكلُ سطرِ أثر، وموضعُ العطل: أوّلُ سطرٍ من شيفرة التطبيق، وإلا أوّلُ سطر.
     *
     * @param  array<mixed>  $lines
     * @return array{0: list<string>, 1: array{0: string, 1: ?int}|null}
     */
    private static function frames(array $lines): array
    {
        $kept = [];
        $first = $ours = null;
        foreach (array_slice(array_values($lines), 0, 200) as $line) {
            if (count($kept) >= self::FRAMES) break;
            $line = is_string($line) ? trim(mb_substr($line, 0, 400)) : '';
            if (preg_match(self::SYMBOL, $line, $m)) {
                $at = [$m[2], isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null];
                $first ??= $at;
                if ($ours === null && str_starts_with($m[2], 'package:lynomia_hub_app/')) $ours = $at;
                $kept[] = $line;
            } elseif (preg_match(self::ADDRESS, $line) || preg_match("/^build_id: '[0-9a-f]{16,64}'$/D", $line) || $line === '<asynchronous suspension>') {
                $kept[] = $line;
            }
        }

        return [$kept, $ours ?? $first];
    }

    /** الشاشةُ بمسارها لا بسجلّها: المعرّفُ والرقمُ يُعمَّمان، وما بعد «؟» يسقط */
    private static function screen(string $s): string
    {
        $s = explode('#', explode('?', $s, 2)[0], 2)[0];
        if (! preg_match('~^/?[\w\-/:.{}]{1,120}$~D', $s)) return '';

        return mb_substr(ErrorLog::maskPath('/' . ltrim($s, '/')), 0, 120);
    }
}
