<?php

namespace App\Support\Finance;

use App\Support\Money\CurrencyCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **محرّكُ الصرف — السلطةُ الواحدةُ على «كم يساوي هذا بعملةِ الأساس؟»**
 *
 * كان في النظامِ ٣٦ حقلَ عملةٍ في ٢٢ جدولاً، و`app.currency` **تسميةٌ لا
 * تحويل** (يقولها `hub_cur_label` صراحةً). فبطاقةٌ تجمع ديناراً ودولاراً
 * تُوسَم `mixed` ويُقرأ رقمُها مؤشّراً لا رقماً — **وذاك هو الصدقُ الصحيحُ في
 * غيابِ سعرِ صرف**، والعيبُ أنّ السعرَ لم يكن ممكناً أصلاً.
 *
 * **والعقدُ الحاكم: لا يُستبدَل صدقٌ بدقّةٍ موهومة.**
 *
 *   · بلا سعرٍ مُدخَل **لا يتغيّر شيء** — `mixed` تبقى، والأرقامُ كما هي.
 *   · بسعرٍ مُدخَل يُحوَّل **ويُعلَن أنّه محوَّل** وبأيِّ تاريخ.
 *   · وزوجٌ واحدٌ بلا سعرٍ يُبقي **المجموعَ كلَّه مخلوطاً** — لا يُحوَّل بعضُه
 *     ويُهمَل بعضُه، فذاك رقمٌ لا يُمثّل شيئاً وهو أسوأُ من «مخلوط».
 *
 * **والسعرُ مؤرَّخٌ لا لحظيّ:** يُقرأ **أحدثُ سعرٍ لا يتجاوز تاريخَ المستند**،
 * فتُحوَّل فاتورةُ يناير بسعرِ يناير — وإلّا تغيّر تقريرُ الربعِ الماضي كلَّ
 * صباح. ومستندٌ أقدمُ من أوّلِ سعرٍ مسجَّل **لا يُحوَّل**: ذاك استقراءٌ للخلف
 * لا تحويل.
 */
class Currency
{
    /**
     * رمزُ العملةِ العالميُّ واسمُها في قوائم الوحدات — **عملةٌ واحدةٌ باسمين**. المشترياتُ تكتب
     * `KWD` والمشاريعُ والميزانياتُ تكتب `د.ك`، والماليةُ تعرض الاثنين؛ فمن يفصل بالعملةِ
     * بلا هذا يُخرج فاتورةَ المورد من ميزانيةٍ هي بعملتِها ويسمّيها «عملةً أخرى». والمخزَّنُ لا يُمَسّ،
     * والكتاباتُ كلُّها في جدولٍ واحد: `Money\CurrencyCode`.
     * و«ريال» لا يقول أيَّ ريالٍ هو، فلا يُجمَع مع `SAR` تخميناً: من أرادهما واحداً سجّل سعرَهما ١.
     */
    private const NAMES = ['KWD' => 'د.ك', 'USD' => 'دولار', 'EUR' => 'يورو', 'AED' => 'درهم'];

    /** مخبأُ العمليّةِ الواحدة — الأسعارُ قليلةٌ وتُقرأ كثيراً */
    protected static ?array $memo = null;

    /** اسمُ العملةِ الواحد — والفارغُ عملةُ النظام (كما في `hub_cur_label`) */
    public static function canon(?string $cur, ?string $default = null): string
    {
        $c = trim((string) $cur);
        if ($c === '') $c = trim((string) ($default ?? setting('app.currency', 'د.ك')));
        $iso = CurrencyCode::iso($c);

        return $iso === null ? $c : (self::NAMES[$iso] ?? $iso);
    }

    /** أهما عملةٌ واحدةٌ وإن اختلفت الكتابة؟ — والفارغُ ليس عملةً، فلا يساوي إلا فارغاً */
    public static function same(?string $a, ?string $b): bool
    {
        return blank($a) || blank($b) ? blank($a) && blank($b) : self::canon($a) === self::canon($b);
    }

    /** الاسمُ الواحدُ للعرض، بكتابة `$default` حين تكون هي نفسَها؛ والفارغُ هو `$default` */
    public static function label(?string $cur, ?string $default = null): string
    {
        $default = $default ?? self::base();

        return blank($cur) || self::same($cur, $default) ? $default : self::canon($cur);
    }

    /** منازلُ العملة العشريّة — الفارغُ عملةُ الأساس */
    public static function decimals(?string $cur): int
    {
        return CurrencyCode::decimals(CurrencyCode::iso(filled($cur) ? $cur : self::base()) ?? '');
    }

    /**
     * المبلغُ نصّاً بمنازل عملته — المُنسِّقُ الواحد: تقريبُ الدينار لمنزلتين يُضيع الفلوس.
     * والمجهولُ «—» لا صفر: من يعرف أنّ الغيابَ صفرٌ يمرّر صفراً.
     */
    public static function format(float|int|string|null $amount, ?string $cur = null): string
    {
        if ($amount === null || $amount === '') return '—';
        $places = self::decimals($cur);
        // عملةٌ لا يُعرف رمزُها («ريال»: أيُّ ريال؟) لا تُعرف منازلُها، فلا تُقرَّب خانتُها الثالثة إن وُجدت
        if (CurrencyCode::iso(filled($cur) ? $cur : self::base()) === null && round((float) $amount, 3) !== round((float) $amount, 2)) $places = 3;

        return number_format((float) $amount, $places);
    }

    /**
     * **سعرُ الوحدة كما اتُّفق عليه**: بمنازل عملته على الأقلّ (أو `$least` لمستندٍ يطبع كلَّ مبالغه بأكثر)، وما كُتب
     * بعدها يُطبع. «٠٫٠٤٥ دولار» لألف رسالةٍ خمسةٌ وأربعون، ومن يقرأ «٠٫٠٥» يحسبها خمسين.
     */
    public static function price(float|int|string|null $amount, ?string $cur = null, int $least = 0): string
    {
        if ($amount === null || $amount === '') return '—';
        $typed = strlen(rtrim(substr(number_format((float) $amount, 6, '.', ''), -6), '0'));

        return number_format((float) $amount, max($typed, $least, self::decimals($cur)));
    }

    /** يُبطل المخبأ — تستدعيه الشاشةُ بعد إدخالِ سعرٍ، والاختبارات */
    public static function flush(): void
    {
        self::$memo = null;
    }

    /**
     * **عملةُ الأساس** — ما تُحوَّل إليه المجاميع. افتراضُها `app.currency`
     * نفسُها، فلا يتغيّر شيءٌ لمن لم يضبط شيئاً.
     */
    public static function base(): string
    {
        $b = trim((string) setting('fin.base_currency', ''));

        return $b !== '' ? $b : (string) setting('app.currency', 'د.ك');
    }

    /** أزواجُ الأسعارِ المسجَّلةُ كلُّها، مرتّبةً بالتاريخ — قراءةٌ واحدةٌ للعمليّة */
    protected static function all(): array
    {
        if (self::$memo !== null) return self::$memo;
        if (! Schema::hasTable('currency_rates')) return self::$memo = [];

        $map = [];
        foreach (self::rows() as $r) {
            $map[self::canon($r->from_cur) . '→' . self::canon($r->to_cur)][] = [
                'as_of' => substr((string) $r->as_of, 0, 10),
                'rate' => (float) $r->rate,
                'pair' => [trim((string) $r->from_cur), trim((string) $r->to_cur)],   // كما كُتبا
                'source' => $r->source === null ? null : (string) $r->source,
                'raw' => (string) $r->rate,   // نصُّ القاعدة لمن يحسب بالعشريّ (`Money\HubExchangeRates`)
            ];
        }

        return self::$memo = $map;
    }

    /**
     * الأسعارُ تصاعديّاً بالتاريخ ثمّ بالمعرّف — فاختيارُ «أحدثِ ما لا يتجاوز» حتميّ. ويومٌ واحدٌ
     * سُجّل للزوجِ باسميه (`USD` و«دولار»): المكتوبُ بالرمز أخيراً فيغلب، لا قرعةَ معرّفات.
     */
    private static function rows(?string $on = null): Collection
    {
        $coded = fn ($c) => (int) (CurrencyCode::iso($c) === trim((string) $c));

        return DB::table('currency_rates')->whereNull('deleted_at')->when($on, fn ($q) => $q->whereDate('as_of', $on))
            ->orderBy('as_of')->orderBy('id')->get()
            ->sortBy(fn ($r) => substr((string) $r->as_of, 0, 10) . ($coded($r->from_cur) + $coded($r->to_cur)), SORT_STRING);
    }

    /** السطرُ الذي يحكم الزوجَ في ذلك اليوم، وإن سُجّل باسمه الآخر — هو ما يُصحَّح */
    public static function ruling(string $from, string $to, string $on): ?object
    {
        return self::rows($on)->last(fn ($r) => self::canon($r->from_cur) === self::canon($from) && self::canon($r->to_cur) === self::canon($to));
    }

    /**
     * **سعرُ زوجٍ في تاريخ** — أحدثُ سعرٍ **لا يتجاوز** التاريخ، أو `null`.
     *
     * ويُقبَل المقلوبُ: من سجّل «دولار ← دينار» لا يُطالَب بتسجيلِ العكس.
     * ولا يُشتقُّ سعرٌ عبر عملةٍ ثالثة — تلك دقّةٌ موهومةٌ تُراكم خطأَ زوجَين.
     */
    public static function rate(?string $from, ?string $to = null, ?string $date = null): ?float
    {
        $to = self::canon($to ?: self::base());
        $from = self::canon($from, $to);
        if ($from === $to) return 1.0;

        $date = substr((string) ($date ?: now()->toDateString()), 0, 10);
        $all = self::all();

        if ($r = self::pick($all[$from . '→' . $to] ?? [], $date)) return $r;
        // المقلوب: سعرُ «to→from» يُعطي «from→to» بقلبِه
        if ($r = self::pick($all[$to . '→' . $from] ?? [], $date)) return $r > 0 ? 1 / $r : null;

        return null;
    }

    /** أحدثُ سعرٍ لا يتجاوز التاريخ — والأقدمُ من أوّلِ سعرٍ لا يُحوَّل */
    protected static function pick(array $series, string $date): ?float
    {
        $best = null;
        foreach ($series as $row) {
            if ($row['as_of'] <= $date) $best = $row['rate'];
            else break;                       // مرتَّبةٌ تصاعديّاً — ما بعدَه أحدث
        }

        return $best;
    }

    /** المبلغُ بعملةِ الأساس، أو `null` إن لم يكن للزوجِ سعرٌ في ذلك التاريخ */
    public static function toBase(float $amount, ?string $from, ?string $date = null): ?float
    {
        $r = self::rate($from, self::base(), $date);

        return $r === null ? null : round($amount * $r, 3);
    }

    /**
     * **مجموعُ صفوفٍ قد تختلف عملاتُها** — الجوابُ الصادقُ عن «كم المجموع؟».
     *
     * @param  iterable<array{amount: float|int|string, currency: ?string, date: ?string}>  $rows
     * @return array{total: float, cur: string, mixed: bool, converted: bool, missing: array<int,string>}
     */
    public static function sum(iterable $rows): array
    {
        $base = self::base();
        $seen = [];      // العملاتُ الظاهرة، كلٌّ كما كُتبت؛ وما كُتب باسمين (`KWD` و«د.ك») عملةٌ واحدةٌ باسمها
        $missing = [];   // ما لا سعرَ له
        $rawTotal = 0.0; // المجموعُ بلا تحويل (سلوكُ ما قبلَ المحرّك)
        $conv = 0.0;     // المجموعُ محوَّلاً

        foreach ($rows as $row) {
            $amount = (float) ($row['amount'] ?? 0);
            $raw = trim((string) ($row['currency'] ?? '')) ?: $base;
            $cur = self::canon($raw);
            $seen[$cur] = ($seen[$cur] ?? $raw) === $raw ? $raw : $cur;
            $rawTotal += $amount;

            $c = self::toBase($amount, $cur, $row['date'] ?? null);
            if ($c === null) $missing[$cur] = true;
            else $conv += $c;
        }

        $mixed = count($seen) > 1;
        $missing = array_values(array_intersect_key($seen, $missing));
        // يُحوَّل **فقط** حين يكون مخلوطاً فعلاً ولا زوجَ ناقصاً — ومجموعُ عملةٍ
        // واحدةٍ لا يُوسَم «محوَّلاً» لأنّه لم يُحوَّل
        $converted = $mixed && ! $missing;

        return [
            'total' => $converted ? round($conv, 3) : round($rawTotal, 3),
            'cur' => $converted ? $base : ($mixed ? $base : (reset($seen) ?: $base)),
            'mixed' => $mixed && ! $converted,
            'converted' => $converted,
            'missing' => $missing,
        ];
    }

    /**
     * الأسعارُ المسجَّلةُ كما هي، نصوصاً عشريّةً — لمحوِّل `App\Support\Money` الذي لا يقبل عائماً.
     *
     * @return list<array{from: string, to: string, as_of: string, rate: string, source: ?string}>
     */
    public static function quotes(): array
    {
        $out = [];
        foreach (self::all() as $rows) {
            foreach ($rows as $r) $out[] = ['from' => $r['pair'][0], 'to' => $r['pair'][1], 'as_of' => $r['as_of'], 'rate' => $r['raw'], 'source' => $r['source']];
        }

        return $out;
    }

    /**
     * **مجموعُ استعلامٍ يُطرَح من غيره أو يُقارَن به** — كـ`hub_money_sum_q`، ويزيد عليه أنّ
     * مجموعاً كلُّه بعملةٍ أجنبيّةٍ واحدةٍ يُحوَّل أيضاً: شهرٌ بالدولار ومصروفُه بالدينار لا
     * يُطرَحان خاماً. وبلا سعرٍ يعود الجوابُ الخامُ بعملته كما كان.
     *
     * @return array{total: float, cur: string, mixed: bool, converted: bool, missing: array<int,string>}
     */
    public static function sumInBase($q, string $amount = 'total', string $cur = 'currency', string $date = 'date'): array
    {
        $m = hub_money_sum_q($q, $amount, $cur, $date);
        if ($m['mixed'] || $m['converted'] || ! self::enabled() || self::same($m['cur'], self::base())) return $m;

        $ym = hub_ym_expr($q->getConnection(), $date);
        $rows = (clone $q)->select($cur, DB::raw("{$ym} as hub_ym"), DB::raw("SUM({$amount}) as hub_amt"))
            ->groupBy($cur)->groupBy(DB::raw($ym))->get()
            ->map(fn ($r) => ['amount' => $r->hub_amt, 'currency' => $r->{$cur}, 'date' => hub_ym_date($r->hub_ym)]);
        $total = hub_money_base_total($rows);

        return $total === null
            ? ['missing' => [$m['cur']]] + $m
            : ['total' => $total, 'cur' => self::base(), 'mixed' => false, 'converted' => true, 'missing' => []];
    }

    /** أهذا النصُّ اسمُ عملةٍ يعرفها النظام؟ — رمزُها أو اسمُها، أو عملةُ النظام نفسُها */
    public static function known(string $text): bool
    {
        $c = self::canon($text);

        return trim($text) !== '' && (in_array($c, [...self::NAMES, 'ريال', 'SAR'], true) || $c === self::canon(null));
    }

    /**
     * المبلغُ من عملةٍ إلى أخرى بسعرِ تاريخه، أو `null` بلا سعر — بعقدِ `rate()` نفسِه (أحدثُ سعرٍ
     * لا يتجاوز التاريخ، والمقلوبُ مقبول، ولا عملةَ ثالثة)، والسعرُ يُقبَل بأيِّ الاسمين سُجِّل.
     */
    public static function convert(float $amount, ?string $from, ?string $to, ?string $date = null): ?float
    {
        [$f, $t] = [self::canon($from), self::canon($to)];
        if ($f === $t) return round($amount, 3);

        return ($r = self::rate($f, $t, $date)) === null ? null : round($amount * $r, 3);
    }

    /** المبلغُ واسمُ عملته: `format` وبعده الاسمُ كما أُعطي (والفارغُ بلا اسم) */
    public static function text(float|int|string|null $amount, ?string $cur = null): string
    {
        $c = trim((string) $cur);
        $t = self::format($amount, $c);

        return $c === '' || $t === '—' ? $t : $t . ' ' . $c;
    }

    /** أزواجُ العملاتِ المسجَّلةُ — لشاشةِ الإدارة */
    public static function pairs(): array
    {
        return array_keys(self::all());
    }

    /**
     * **هل سُجِّل سعرُ صرفٍ واحدٌ أصلاً؟** — مفتاحُ المسارِ كلِّه.
     *
     * المحرّكُ موصولٌ بالشاشاتِ التي تجمع المال، ووصلُه يُغيّر شكلَ استعلامِها
     * (تجميعٌ بالعملةِ والشهرِ بدل مجموعٍ قياسيٍّ واحد). فمن **لم يسجّل سعراً**
     * لا يدفع ثمنَ ميزةٍ لم يُفعّلها: الشاشةُ تسلك مسارَها القديمَ حرفيّاً،
     * والاستعلامُ هو الاستعلامُ نفسُه. وقراءةُ هذا المفتاحِ رخيصةٌ لأنّ
     * `all()` مخبوءةٌ للعمليّةِ الواحدة.
     */
    public static function enabled(): bool
    {
        return self::all() !== [];
    }
}
