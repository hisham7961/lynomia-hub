exec(open('/tmp/w/fix1.py').read().split("sub('app/Support/Insights")[0])
sub('app/Support/Metrics/DateRange.php',[
(""" * المطلوب لا من المقصوص: «هذا الربع» في أسبوعه الأوّل يبقى ربعاً.
""",""" * المطلوب لا من المقصوص: «هذا الربع» في أسبوعه الأوّل يبقى ربعاً. ومن يعرف النوعَ يقوله (`$kind`):
 * أربعةُ أسابيعَ من ١ إلى ٢٨ ليست شهراً، و«السنة حتى أمس» في فبراير ليست ربعاً.
"""),
("""    private function __construct(""","""    public const KINDS = ['days', 'month', 'quarter', 'year'];

    private function __construct("""),
("of(\\DateTimeInterface|string $from, \\DateTimeInterface|string $to): self","of(\\DateTimeInterface|string $from, \\DateTimeInterface|string $to, ?string $kind = null): self"),
("""        $kind = match (true) {
            $s->day !== 1 => 'days',""","""        $fits = match ($kind) {
            null, 'days' => true, 'month' => $s->day === 1 && $e->isSameMonth($s),
            'quarter' => $s->day === 1 && $s->month % 3 === 1 && $e->isSameQuarter($s),
            'year' => $s->day === 1 && $s->month === 1 && $e->year === $s->year, default => false,
        };
        if (! $fits) throw new \\InvalidArgumentException('نوعُ الفترة لا يطابق تاريخَيها');
        $kind ??= match (true) {
            $s->day !== 1 => 'days',"""),
])
sub('app/Support/Metrics/SalesQuestion.php',[
("        public int $limit = 10,\n","        public int $limit = 10,\n        ?string $span = null,\n"),
("DateRange::of($from, $to);","DateRange::of($from, $to, $span);"),
])
sub('app/Support/Metrics/SalesAnswer.php',[
("'from' => $q->from, 'to' => $q->to, 'compare' => $q->comparison, 'by' => $q->by])),","'from' => $q->from, 'to' => $q->to, 'span' => $q->range->kind, 'compare' => $q->comparison, 'by' => $q->by])),"),
])
sub('app/Support/Insights/Sales/SalesScreen.php',[
("""            $range = $f['period'] === 'custom' ? DateRange::of(self::word($in, 'from'), self::word($in, 'to')) : self::preset($f['period']);""",
"""            // `span` نوعُ الفترة كما سألها من كتب الرابط، فتبقى المقارنةُ هي نفسَها
            $range = $f['period'] === 'custom' ? DateRange::of(self::word($in, 'from'), self::word($in, 'to'), self::word($in, 'span') ?: null) : self::preset($f['period']);"""),
("""$f + ['from' => $range->from(), 'to' => $range->to()], 'range'""","""$f + ['from' => $range->from(), 'to' => $range->to(), 'span' => $range->kind], 'range'"""),
("$f['compare'], $f['by'], 8));","$f['compare'], $f['by'], 8, $f['span']));"),
("""        return DateRange::of($start, $key === 'last_month' ? $start->endOfMonth() : $end);""",
"""        return DateRange::of($start, $key === 'last_month' ? $start->endOfMonth() : $end, ['days30' => 'days', 'quarter' => 'quarter', 'year' => 'year'][$key] ?? 'month');"""),
("""            'compare' => ['required', 'string'], 'title'""","""            'compare' => ['required', 'string'], 'span' => ['nullable', 'string'], 'title'"""),
("$d['compare'], 'product', 8);","$d['compare'], 'product', 8, ($d['span'] ?? '') ?: null);"),
])
sub('app/Support/Insights/Sales/SalesFollowUp.php',[
("'comparison' => $a->question->comparison,","'comparison' => $a->question->comparison, 'span' => $a->period->kind,"),
("@return array{title: string, due: string, metric: string, from: string, to: string, comparison: string, body: string}","@return array{title: string, due: string, metric: string, from: string, to: string, comparison: string, span: string, body: string}"),
("""        $d = self::stored($p);

        return route('companysales.index', ['company' => $p->record_id, 'metric' => $d['metric'] ?? MetricRegistry::CONFIRMED,
            'period' => 'custom', 'from' => $d['from'] ?? '', 'to' => $d['to'] ?? '']);""","""        return self::link((string) $p->record_id, self::stored($p));"""),
("""        $link = route('companysales.index', ['company' => $companyId, 'metric' => $draft['metric'], 'period' => 'custom', 'from' => $draft['from'], 'to' => $draft['to']], false);
""","""        $link = self::link($companyId, $draft, false);
"""),
("""    // ── عقدُ الاقتراح ──
""","""    /** رابطُ الأرقام كما سُئلت: الفترةُ ونوعُها وما تُقارن به @param array<string, string> $d */
    private static function link(string $companyId, array $d, bool $absolute = true): string
    {
        return route('companysales.index', array_filter(['company' => $companyId, 'metric' => $d['metric'] ?? MetricRegistry::CONFIRMED, 'period' => 'custom',
            'from' => $d['from'] ?? '', 'to' => $d['to'] ?? '', 'span' => $d['span'] ?? '', 'compare' => $d['comparison'] ?? '']), $absolute);
    }

    // ── عقدُ الاقتراح ──
"""),
])
sub('app/Support/Collaboration/NotificationLink.php',[("'from', 'to', 'compare', 'by']","'from', 'to', 'span', 'compare', 'by']")])
sub('resources/views/companysales/index.blade.php',[
("['from' => $f['from'], 'to' => $f['to']] : [])));","['from' => $f['from'], 'to' => $f['to'], 'span' => $f['span']] : [])));"),
("array_filter(['company' => $f['company'], 'metric' => $f['metric'], 'from' => $p['from'], 'to' => $p['to'], 'by' => $group ? $f['by'] : null, 'group' => $group]));",
 "array_filter(['company' => $f['company'], 'metric' => $f['metric'], 'from' => $p['from'], 'to' => $p['to'], 'by' => $group ? $f['by'] : null, 'group' => $group,\n        'view' => http_build_query(\\Illuminate\\Support\\Arr::only($f, $f['period'] === 'custom' ? ['period', 'from', 'to', 'span', 'compare', 'by'] : ['period', 'compare', 'by']))]));"),
("""<input type="hidden" name="compare" value="{{ $d['comparison'] }}">""","""<input type="hidden" name="compare" value="{{ $d['comparison'] }}"><input type="hidden" name="span" value="{{ $d['span'] ?? '' }}">"""),
])
sub('app/Http/Controllers/Web/CompanySalesController.php',[
("""            'back' => route('companysales.index', ['company' => $company, 'metric' => SalesScreen::word($r->query(), 'metric'), 'period' => 'custom', 'from' => $range->from(), 'to' => $range->to(), 'by' => SalesScreen::word($r->query(), 'by') ?: null])]);""",
"""            'back' => self::back($r, $company, $range)]);"""),
("""    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا""","""    /** إلى الأرقام كما كانت معروضة (`view`)، وإلا إلى فترة المستندات */
    private static function back(Request $r, string $company, DateRange $range): string
    {
        parse_str(SalesScreen::word($r->query(), 'view'), $was);
        $was = array_filter(array_intersect_key($was, array_flip(['period', 'from', 'to', 'span', 'compare', 'by'])), 'is_string');

        return route('companysales.index', ['company' => $company, 'metric' => SalesScreen::word($r->query(), 'metric')]
            + ($was !== [] ? $was : ['period' => 'custom', 'from' => $range->from(), 'to' => $range->to()]));
    }

    /** @return array<string, string> معرّفُ الشركة ⇒ اسمُها، ممّا"""),
])
sub('app/Support/Insights/Sales/SalesWatch.php',[
(""" * والمجهولُ لا يُنبّه ولا يُشفي: استيرادٌ متأخّرٌ أو سعرُ صرفٍ ناقصٌ يُبقي التنبيهَ على حاله. والحسابُ كلُّه في `SalesMetrics`.""",
""" * والمجهولُ لا يُنبّه ولا يُشفي: استيرادٌ متأخّرٌ (فترةٌ مقصوصة) أو سعرُ صرفٍ ناقصٌ يُبقي التنبيهَ على حاله.
 * وثباتُ المبيعات عند مستواها المنخفض ليس تعافياً: يبقى التنبيهُ حتى تقترب ممّا كانت عليه، أو تمضي `LASTING_DAYS`
 * فيصير المستوى الجديدُ هو المعتاد. والحسابُ كلُّه في `SalesMetrics`."""),
("    public const DOMAIN = 'sales';\n","    public const DOMAIN = 'sales';\n    public const LASTING_DAYS = 84;\n"),
("$end->subDays(self::DAYS - 1), $end, by: $by, limit: 10);","$end->subDays(self::DAYS - 1), $end, by: $by, limit: 10, span: 'days');"),
("off · unknown · fine · raised · updated · reopened · unavailable */","off · unknown · fine · lasting · raised · updated · reopened · unavailable */"),
("""        if (BigDecimal::of((string) $a->pct)->isGreaterThan(-self::threshold())) {
""","""        if ($a->pct === null || BigDecimal::of($a->pct)->isGreaterThan(-self::threshold())) {
            if (self::stillBelow($companyId, $a)) return ['outcome' => 'lasting'] + $out;
"""),
("""    /** أوامرُ البيع أوّلاً، والفواتيرُ لمن لا يستعمل الأوامر. وبلا نسبةٍ معلومةٍ لا حكم. */
    private static function reading(string $companyId): ?SalesAnswer
    {
        foreach ([MetricRegistry::CONFIRMED, MetricRegistry::INVOICED] as $metric) {
            $a = SalesMetrics::compareForCompany($companyId, self::question($companyId, $metric));
            if ($a->state === 'ok' && $a->pct !== null) return $a;
        }

        return null;
    }
""","""    /** أوامرُ البيع، والفواتيرُ لمن لا يستعمل الأوامر وحدَه. وبلا فترةٍ كاملةٍ ونسبةٍ معلومةٍ لا حكم. */
    private static function reading(string $companyId): ?SalesAnswer
    {
        $a = SalesMetrics::compareForCompany($companyId, self::question($companyId, self::metric($companyId)));

        return self::whole($a) && ($a->pct !== null || $a->direction === 'up') ? $a : null;
    }

    /** رقمٌ معلومٌ لأيّامه كلِّها: ما قُصّ لتأخّر الاستيراد يقارن أيّاماً غيرَ أيّام السؤال */
    private static function whole(SalesAnswer $a): bool
    {
        return $a->state === 'ok' && ! $a->partialDay && $a->period?->toArray() === $a->question->range->toArray();
    }

    /** من باع بأوامرَ في سنةٍ مضت تُرصد أوامرُه: تعذُّرُ رقمها اليومَ لا يُجيب عنه رقمُ الفواتير */
    private static function metric(string $companyId): string
    {
        $orders = DB::table('odoo_sales_orders')->whereIn('odoo_company_id', MirrorScope::forCompany($companyId)->pluck('id')->all())
            ->whereIn('state', ['sale', 'done'])->whereNull('removed_at')->where('order_day', '>=', now()->subYear()->toDateString())->exists();

        return $orders ? MetricRegistry::CONFIRMED : MetricRegistry::INVOICED;
    }

    /** أما زالت دون ما كانت عليه قبل بدء هذا التنبيه بالعتبة نفسِها؟ */
    private static function stillBelow(string $companyId, SalesAnswer $a): bool
    {
        $since = DB::table('alert_instances')->where('dedup_key', self::key($companyId))->where('status', '!=', 'resolved')->orderBy('id')->value('first_at');
        if ($since === null) return false;
        $day = CarbonImmutable::parse((string) $since)->startOfDay();
        if ($day->diffInDays(CarbonImmutable::now()) > self::LASTING_DAYS) return false;
        // ٢٨ يوماً قبل الفترة التي أُطلق عليها: يومُ الإطلاق ناقصُ يومٍ، ثم فترتُه، ثم ما قبلها
        $end = $day->subDays(self::DAYS + 1);
        $was = SalesMetrics::compareForCompany($companyId, new SalesQuestion($a->question->metric, $companyId, $end->subDays(self::DAYS - 1), $end, span: 'days'));

        return self::whole2($was) && BigDecimal::of((string) $a->current)->multipliedBy(100)
            ->isLessThanOrEqualTo(BigDecimal::of((string) $was->current)->multipliedBy(100 - self::threshold()));
    }
"""),
("""            . ($names === [] ? '' : ' أكبرُ ما نقص: ' . implode('، ', $names) . '.');""","""            . ($names === [] ? '' : ' أكبرُ ما نقص: ' . implode('، ', $names) . '.')
            . ($a->held > 0 ? ' وفي المصدر ' . $a->held . ' صفّاً لم تُحفظ بعد، فقد يكون بعضُ النقص منها.' : '');"""),
("""'from' => $a->period->from(), 'to' => $a->period->to()], false);""","""'from' => $a->period->from(), 'to' => $a->period->to(), 'span' => $a->period->kind, 'compare' => $a->question->comparison], false);"""),
])
sub('app/Console/Commands/HubSalesWatch.php',[("'raised' => 'تنبيهٌ جديد'","'lasting' => 'ثبتت عند المستوى المنخفض، والتنبيهُ باقٍ',\n        'raised' => 'تنبيهٌ جديد'")])
