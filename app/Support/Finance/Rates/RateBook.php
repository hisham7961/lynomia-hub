<?php

namespace App\Support\Finance\Rates;

use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **أسعارُ الصرف المنشورة** — مصدرٌ واحدٌ هو `currency_rates`: ما يُكتب بيد أو من ملفّ يُحفظ من هنا، وكلُّ سعرٍ بيومه ومن نشره.
 * سعرٌ بلا مصدرٍ أو بلا يومٍ يُرفض، ولا يُجلب شيءٌ من الشبكة. وأيُّ سعرٍ يحكم يوماً حكمُه في `Currency` وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Exchange/{RateLists,PublishedRates}.php
 */
final class RateBook
{
    public const AUDIT_FILE = 'استيراد أسعار صرف';
    public const MOST_ROWS = 400;
    /** ما كُتب في الأسعار قبل أن يُسأل عن مصدرها */
    public const NO_SOURCE = 'يدويّ';

    /** لماذا لا يرى الأسعارَ ولا يكتبها؟ السعرُ يحكم تحويلَ كلِّ مبلغ، فهو للمالك */
    public static function denied(?User $u): ?string
    {
        return $u !== null && hub_is_owner($u) ? null : 'أسعارُ الصرف إعدادٌ يحكم تحويلَ كلِّ مبلغ — للمالك';
    }

    /** المصدرُ كما يُقال، أو null لسعرٍ لم يُسجَّل مصدرُه */
    public static function source(?string $written): ?string
    {
        return blank($written) || trim((string) $written) === self::NO_SOURCE ? null : trim((string) $written);
    }

    /** يومٌ حقيقيٌّ مضى أو هو اليوم: سعرُ الغد لم يُنشر */
    public static function day(string $written): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $written, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;

        return $written <= now()->toDateString() ? $written : null;
    }

    /**
     * السعرُ الذي يحكم زوجاً في يوم، بيومه ومصدره. null = لا سعرَ سُجّل حتى ذلك اليوم
     *
     * @return array{rate: string, from: string, to: string, day: string, source: ?string, inverted: bool, age: int, old: bool}|null
     */
    public static function used(string $from, string $to, string $day): ?array
    {
        // كما يفعل المحوّل: المباشرُ أوّلاً ما دام حديثاً، وإلا المقلوبُ الحديث. ولا حديثَ في الاتجاهين: القديمُ مسمّىً قديماً
        $old = null;
        foreach ([[$from, $to, false], [$to, $from, true]] as [$f, $t, $inverted]) {
            $hit = null;
            foreach (Currency::quotes() as $q) if (Currency::same($q['from'], $f) && Currency::same($q['to'], $t) && $q['as_of'] <= $day) $hit = $q;
            if ($hit === null) continue;
            $age = (int) Carbon::parse($hit['as_of'])->diffInDays(Carbon::parse($day));

            $said = ['rate' => self::plain($hit['rate']), 'from' => Currency::canon($f), 'to' => Currency::canon($t), 'day' => $hit['as_of'], 'source' => self::source($hit['source']), 'inverted' => $inverted, 'age' => $age, 'old' => $age > CurrencyConverter::TOLERANCE_DAYS];
            if (! $said['old']) return $said;
            $old ??= $said;
        }

        return $old;
    }

    /**
     * آخرُ سعرٍ لكلِّ زوجٍ حتى يوم
     *
     * @return list<array{rate: string, from: string, to: string, day: string, source: ?string, inverted: bool, age: int, old: bool}>
     */
    public static function latest(string $day): array
    {
        $out = [];
        foreach (Currency::quotes() as $q) {
            $k = Currency::canon($q['from']) . '>' . Currency::canon($q['to']);
            if (! isset($out[$k]) && ($x = self::used($q['from'], $q['to'], $day)) !== null && ! $x['inverted']) $out[$k] = $x;
        }
        ksort($out);

        return array_values($out);
    }

    public static function plain(string $rate): string
    {
        return (string) BigDecimal::of($rate)->strippedOfTrailingZeros();
    }

    /**
     * ملفٌّ: سطرٌ لكلِّ سعر «من، إلى، اليوم، السعر». سطرٌ واحدٌ لا يستقيم يردّ الملفَّ كلَّه بأرقام سطوره
     *
     * @return array{rows: list<array{from: string, to: string, day: string, rate: string}>, wrong: list<string>}
     */
    public static function read(string $text): array
    {
        $rows = $wrong = $seen = [];
        $lines = preg_split('/\R/u', trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $text))) ?: [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') continue;
            $cut = str_contains($line, "\t") ? "\t" : (str_contains($line, ';') ? ';' : ',');
            $c = array_map(fn ($x) => trim((string) $x), str_getcsv($line, $cut, '"', ''));
            if ($i === 0 && ! preg_match('/\d/', $line)) continue;   // سطرُ العناوين
            [$n, $f, $t] = [$i + 1, CurrencyCode::iso($c[0] ?? null), CurrencyCode::iso($c[1] ?? null)];
            $day = self::day($c[2] ?? '');
            $rate = preg_match('/^\d{1,9}(\.\d{1,10})?$/', $c[3] ?? '') === 1 && BigDecimal::of($c[3])->isPositive() ? $c[3] : null;
            $k = min((string) $f, (string) $t) . max((string) $f, (string) $t) . $day;
            $why = match (true) {
                count($c) !== 4 => 'فيه ' . count($c) . ' خانات، والمطلوبُ أربع',
                $f === null || $t === null => 'عملةٌ لا يُعرف رمزُها',
                $f === $t => 'عملةٌ بنفسها',
                $day === null => 'يومُه غائبٌ أو لم يأتِ بعد، ويُكتب 2026-01-31',
                $rate === null => 'سعرُه ليس رقماً موجباً بعشر منازلَ على الأكثر',
                isset($seen[$k]) => "تكرارٌ لسطر {$seen[$k]}",
                default => null,
            };
            if ($why !== null) {
                $wrong[] = "سطر {$n}: {$why}";
                continue;
            }
            $seen[$k] = $n;
            $rows[] = ['from' => $f, 'to' => $t, 'day' => $day, 'rate' => $rate];
        }
        if ($rows === [] && $wrong === []) $wrong[] = 'لا سعرَ في الملفّ';
        if (count($rows) > self::MOST_ROWS) $wrong[] = 'في الملفّ أكثرُ من ' . self::MOST_ROWS . ' سعر. اقسمه';

        return ['rows' => $rows, 'wrong' => $wrong];
    }

    /**
     * يحفظ أسعارَ ملفّ، كلَّها أو لا شيء. ولا يبدّل سعراً مسجَّلاً: تصحيحُه من نموذجه، فيُقرأ ما بُدّل
     *
     * @return array{ok: bool, wrong: list<string>, saved: int, same: int}
     */
    public static function fromFile(User $u, string $text, string $source): array
    {
        if (self::denied($u) !== null) return ['ok' => false, 'wrong' => [(string) self::denied($u)], 'saved' => 0, 'same' => 0];
        if (self::source($source) === null) return ['ok' => false, 'wrong' => ['اكتب من نشر هذه الأسعار'], 'saved' => 0, 'same' => 0];
        ['rows' => $rows, 'wrong' => $wrong] = self::read($text);
        if ($wrong !== []) return ['ok' => false, 'wrong' => $wrong, 'saved' => 0, 'same' => 0];

        $res = DB::transaction(function () use ($u, $rows, $source) {
            $wrong = [];
            $saved = $same = 0;
            foreach ($rows as $i => $r) {
                if (($back = Currency::ruling($r['to'], $r['from'], $r['day'])) !== null) {
                    $wrong[] = "{$r['to']} ← {$r['from']} ليوم {$r['day']} مسجَّلٌ من قبل: " . self::plain((string) $back->rate) . '. سعران لزوجٍ واحدٍ في يومٍ لا يجتمعان';
                    continue;
                }
                if (($is = Currency::ruling($r['from'], $r['to'], $r['day'])) === null) continue;
                BigDecimal::of((string) $is->rate)->isEqualTo($r['rate']) ? $same++ : $wrong[] = "{$r['from']} ← {$r['to']} ليوم {$r['day']} مسجَّلٌ بسعرٍ آخر: " . self::plain((string) $is->rate);
                unset($rows[$i]);
            }
            if ($wrong !== []) return ['ok' => false, 'wrong' => $wrong, 'saved' => 0, 'same' => 0];
            foreach ($rows as $r) {
                $key = ['from_cur' => $r['from'], 'to_cur' => $r['to'], 'as_of' => $r['day']];
                $gone = DB::table('currency_rates')->where($key)->whereNotNull('deleted_at')->orderBy('id')->value('id');
                DB::table('currency_rates')->updateOrInsert(['id' => (string) ($gone ?? Str::uuid())], $key + ['rate' => $r['rate'], 'source' => trim($source), 'note' => null, 'created_by' => $u->id, 'deleted_at' => null, 'created_at' => now(), 'updated_at' => now()]);
                $saved++;
            }
            if ($saved > 0) hub_audit(self::AUDIT_FILE, 'fin', null, "{$saved} سعر من " . trim($source), ['after' => ['العدد' => $saved, 'من يوم' => min(array_column($rows, 'day')), 'إلى يوم' => max(array_column($rows, 'day'))]]);

            return ['ok' => true, 'wrong' => [], 'saved' => $saved, 'same' => $same];
        });
        Currency::flush();
        if ($res['saved'] > 0) hub_data_bump('currency_rates');

        return $res;
    }
}
