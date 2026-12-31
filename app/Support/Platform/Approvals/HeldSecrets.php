<?php

namespace App\Support\Platform\Approvals;

use App\Casts\EncryptedOrPlain;
use App\Models\Approval;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * سرٌّ عُدّل تحت قاعدة موافقة ينتظر القرارَ مشفّراً، ولا يُفكّ إلا ليُكتب في سجلّه: ما في الطلب يُنسخ كما هو في التدقيق
 * وفي نسخ الطلب وفي النسخة الاحتياطية، فما كُتب فيه نصّاً كُتب فيها كلِّها نصّاً.
 */
final class HeldSecrets
{
    /** بهذا يبدأ كلُّ ما يشفّره Laravel: `{"iv":` */
    private const SEALED = 'eyJpdiI6';

    private const DIGESTS = ['payload_digest', 'decided_digest'];

    /** ما يُحفظ في طلبٍ يُقدَّم الآن. ويُشفَّر كلُّ ما كُتب، ولو أشبه المشفَّر: من لصق نصّاً معمّى لا يُفكّ له */
    public static function seal(string $module, array $payload): array
    {
        foreach (self::typed($module, $payload) as $key => $value) $payload[$key] = Crypt::encryptString($value);

        return $payload;
    }

    /**
     * ما كتبه صاحبُ الطلب. وما قُدّم قبل التشفير يعود كما هو.
     *
     * @return ?array<string, mixed> فراغٌ حين لا يفتح سرَّه مفتاحٌ على هذا الخادم
     */
    public static function open(string $module, array $payload): ?array
    {
        foreach (self::typed($module, $payload) as $key => $value) {
            if (EncryptedOrPlain::locked($value)) return null;
            if (! EncryptedOrPlain::plain($value)) $payload[$key] = Crypt::decryptString($value);
        }

        return $payload;
    }

    /**
     * ما يُكتب في صفِّ طلبٍ أُعيد تشفيرُ سرِّه ولم يتغيّر ما كُتب فيه. وبصمتُه معه: هي بصمةُ ما في الصفّ بحروفه، فلو بقيت
     * لقيل للمعتمِد «تغيّر محتوى هذا الطلب بعد تقديمه».
     *
     * @param array<string, mixed> $row صفُّ الطلب كما هو، بأعمدة `columns`
     * @return array<string, string>
     */
    public static function rewritten(array $row, string $payload): array
    {
        [$was, $is] = [(new Approval)->newFromBuilder($row), (new Approval)->newFromBuilder(['payload' => $payload] + $row)];
        $set = ['payload' => $payload];
        foreach (self::DIGESTS as $digest) {
            if (is_string($row[$digest] ?? null) && hash_equals($row[$digest], ApprovalContent::digest($was))) $set[$digest] = ApprovalContent::digest($is);
        }

        return $set;
    }

    /** ما يلزم من الصفّ لذلك. @return list<string> */
    public static function columns(): array
    {
        return ['id', ...ApprovalContent::COLUMNS, ...array_filter(self::DIGESTS, fn (string $c) => hub_has_col('approvals', $c))];
    }

    /** طلباتٌ قُدّمت قبل التشفير، ونسخُها المحفوظة. وقيدُ التدقيق مختومٌ لا يُمسّ. @return int كم طلباً */
    public static function sealKept(bool $write = true): int
    {
        $n = 0;
        DB::table('approvals')->whereIn('mod', self::modules())->whereNotNull('payload')->select(self::columns())
            ->chunkById(200, function ($rows) use (&$n, $write) {
                foreach ($rows as $row) {
                    $sealed = self::sealedText((string) $row->mod, (string) $row->payload);
                    if ($sealed === null) continue;
                    $n++;
                    if ($write) DB::table('approvals')->where('id', $row->id)->update(self::rewritten((array) $row, $sealed));
                }
            });
        if (! $write) return $n;

        DB::table('record_versions')->where('module', 'approvals')->select(['id', 'snapshot'])
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    $was = json_decode((string) $row->snapshot, true);
                    if (! is_array($was) || ! is_string($was['payload'] ?? null)) continue;
                    $is = ['payload' => self::sealedText((string) ($was['mod'] ?? ''), $was['payload'])] + $was;
                    // لقطةٌ قديمةٌ قُصّ ما فيها عند 300 حرف: لا يُفكّ نصفُ نصّ، ولا يُستعاد منها شيء
                    if ($is['payload'] === null && self::readable((string) ($was['mod'] ?? ''), $was['payload']) !== []) unset($is['payload']);
                    elseif ($is['payload'] === null) continue;
                    DB::table('record_versions')->where('id', $row->id)->update(['snapshot' => json_encode($is, JSON_UNESCAPED_UNICODE)]);
                }
            });

        return $n;
    }

    /**
     * الأسرارُ التي تُقرأ في نصِّ حمولةٍ محفوظ، ولو قُصّ آخرُه.
     *
     * @return array<string, string> مفتاحُ الحقل وما يُقرأ من قيمته
     */
    public static function readable(string $module, string $json): array
    {
        $found = [];
        $cut = json_decode($json) === null;
        foreach (self::keys($module) as $key) {
            if (! preg_match('/"' . preg_quote($key, '/') . '":\s*"((?:[^"\\\\]|\\\\.)*)/u', $json, $m)) continue;
            $value = (string) json_decode('"' . ($cut ? preg_replace('/…$/u', '', $m[1]) : $m[1]) . '"');
            if ($value !== '' && ! str_starts_with($value, self::SEALED)) $found[$key] = $value;
        }

        return $found;
    }

    /** @return list<string> الوحداتُ التي تحفظ سرّاً */
    public static function modules(): array
    {
        return array_values(array_filter(array_keys((array) config('hub.modules')), fn (string $module) => self::keys($module) !== []));
    }

    /** الحمولةُ بعد تشفير ما بقي فيها نصّاً، وفراغٌ حين لا شيء */
    private static function sealedText(string $module, string $json): ?string
    {
        $payload = json_decode($json, true);
        if (! is_array($payload)) return null;
        $bare = array_filter(self::typed($module, $payload), EncryptedOrPlain::plain(...));

        return $bare === [] ? null : (string) json_encode(array_map(Crypt::encryptString(...), $bare) + $payload, JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, string> ما كُتب من أسرار الوحدة */
    private static function typed(string $module, array $payload): array
    {
        return array_filter(array_intersect_key($payload, array_flip(self::keys($module))), fn ($value) => is_string($value) && $value !== '');
    }

    /** @return list<string> مفاتيحُ حقول السرّ في الوحدة */
    public static function keys(string $module): array
    {
        return array_column(array_filter((array) (hub_mod($module)['fields'] ?? []), fn (array $f) => $f['type'] === 'sec'), 'key');
    }
}
