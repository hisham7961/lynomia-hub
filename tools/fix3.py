exec(open('/tmp/w/fix1.py').read().split("sub('app/Support/Insights")[0])
sub('app/Support/Insights/Sales/SalesWatch.php',[
("return self::whole2($was) && BigDecimal","return $was->current !== null && $was->period?->toArray() === $was->question->range->toArray() && BigDecimal"),
])
sub('app/Support/Metrics/SalesAnswer.php',[
("        public array $notes = [],\n    ) {","        public array $notes = [],\n        public int $held = 0,   // صفوفٌ في المصدر لم تُحفظ بعد: الرقمُ قد ينقصها\n    ) {"),
])
sub('app/Support/Metrics/SalesMetrics.php',[
("            notes: [...$w['notes'], ...self::conversionNotes($currency, $now, $before)],\n","            notes: [...$w['notes'], ...self::conversionNotes($currency, $now, $before)],\n            held: $w['held'],\n"),
("partial: bool, notes: list<string>}\n","partial: bool, notes: list<string>, held: int}\n"),
("use (&$period, $q, $complete, $through): array","use (&$period, $q, $complete, $through, $held): array"),
("'partial' => $partial, 'notes' => $notes];","'partial' => $partial, 'notes' => $notes, 'held' => $held];"),
])
sub('app/Support/Sources/MirrorFreshness.php',[
("""        $q = DB::table(ReadModels::spec($entity)['table'])->whereIn('odoo_company_id', $companyIds)->whereNull('removed_at');
        $day = $entity === 'orders' ? $q->whereIn('state', ['sale', 'done'])->min('order_day')
            : $q->whereIn('move_type', ['out_invoice', 'out_refund'])->where('state', 'posted')->min('invoice_day');

        return $day === null ? null : substr((string) $day, 0, 10);""","""        [$col, $kinds] = $entity === 'orders' ? ['order_day', [['state' => 'sale'], ['state' => 'done']]]
            : ['invoice_day', [['state' => 'posted', 'move_type' => 'out_invoice'], ['state' => 'posted', 'move_type' => 'out_refund']]];
        $days = [];
        // قيمةٌ واحدةٌ لكلِّ (شركة، حالة) من رأس الفهرس، لا مسحٌ لكلِّ المستندات قبل كلِّ رقم
        foreach ($companyIds as $id) {
            foreach ($kinds as $is) {
                $days[] = DB::table(ReadModels::spec($entity)['table'])->where('odoo_company_id', $id)->where($is)->whereNull('removed_at')
                    ->whereNotNull($col)->orderBy($col)->limit(1)->value($col);
            }
        }
        $days = array_filter($days);

        return $days === [] ? null : substr((string) min($days), 0, 10);"""),
])
sub('app/Http/Controllers/Web/OdooSourceController.php',[
("""        $was = $s->company_id;
""","""        if ($to !== null && ($twin = self::twin($s)) !== null) {
            return $this->back()->withErrors(['sources' => '«' . $s->name . '» مربوطةٌ أصلاً من حساب «' . $twin->name . '» على القاعدة نفسِها — ربطُها مرّتين يجمع كلَّ بيعٍ مرّتين']);
        }

        $was = $s->company_id;
"""),
("""    public function feature(Request $r)""","""    /** الشركةُ نفسُها (الخادمُ والقاعدةُ والرقم) مربوطةٌ عبر حسابِ قراءةٍ آخر؟ */
    private static function twin(OdooCompany $s): ?OdooConnection
    {
        $where = fn (?OdooConnection $c) => $c === null ? null : [strtolower((string) parse_url((string) $c->url, PHP_URL_HOST)), rtrim((string) parse_url((string) $c->url, PHP_URL_PATH), '/'), trim((string) $c->db)];
        $mine = $where(OdooConnection::query()->find($s->connection_id));
        $others = OdooCompany::query()->where('odoo_id', $s->odoo_id)->where('id', '!=', $s->id)->whereNotNull('company_id')->whereNull('removed_at')->pluck('connection_id');

        return OdooConnection::query()->whereIn('id', $others)->orderBy('id')->get()->first(fn (OdooConnection $c) => $where($c) === $mine);
    }

    public function feature(Request $r)"""),
])
sub('app/Support/Sources/Odoo/OdooReader.php',[
("""    public function count(string $entity): int""","""    /** أرقامُ البنود الباقية لهذه المستندات @param list<int> $parents @return list<int> */
    public function linesOf(string $entity, array $parents, int $after, int $limit): array
    {
        return array_column($this->search($entity, [['id', '>', $after], [ReadModels::PARENT_FIELD[$entity], 'in', $parents]], ['id'], $limit), 'id');
    }

    public function count(string $entity): int"""),
])
sub('app/Support/Sources/Odoo/ReadModels.php',[
("""    /** كياناتُ الأرقام: عمودُ""","""    /** البنودُ ⇒ حقلُ مستندها في أودو، وعمودُه عندنا بالاسم نفسِه تقريباً */
    public const PARENT_FIELD = ['order_lines' => 'order_id', 'invoice_lines' => 'move_id'];

    /** كياناتُ الأرقام: عمودُ"""),
])
sub('app/Support/Sources/Odoo/MirrorSync.php',[
(""" * والمحذوفُ في أودو لا يظهر في نافذة التعديل، فيكشفه""",""" * وبنودُ المستند المعدَّل تُطابَق معه في الدورة نفسِها (`dropLines`): حذفُ بندٍ يعدّل مستندَه.
 * والمحذوفُ في أودو لا يظهر في نافذة التعديل، فيكشفه"""),
("""    private const REMOVAL_FLOOR = 50;
""","""    private const REMOVAL_FLOOR = ['orders' => 10, 'invoices' => 10, 'order_lines' => 50, 'invoice_lines' => 50];
"""),
("""                if (! $this->sweepDue($e)) continue;
""","""                if (! $this->sweepDue($e)) continue;
                // تعثّر تطابقُ المستندات فبنودُها لا تُحذف قبلها: الرقمُ يُجمع منها
                $parent = ReadModels::spec($e)['parent'] ?? null;
                if ($parent !== null && ($out[$parent . '#ids']['status'] ?? 'done') === 'failed') continue;
"""),
("count($gone) > max(self::REMOVAL_FLOOR, (int) ($alive->count() / 5))","count($gone) > max(self::REMOVAL_FLOOR[$entity], (int) ($alive->count() / 5))"),
("""            $this->ingest($entity, $keep ? $keep($records) : $records, $run, fn () => $cur->forceFill($next + ['failures' => 0, 'last_error' => null])->save());
""","""            $gone = $cur->window_from_utc === null ? [] : $this->droppedLines($entity, array_column($records, 'id'));
            $this->ingest($entity, $keep ? $keep($records) : $records, $run, function () use ($cur, $next, $gone) {
                foreach ($gone as $table => $ids) {
                    foreach (array_chunk($ids, 500) as $chunk) DB::table($table)->whereIn('id', $chunk)->update(['removed_at' => now(), 'updated_at' => now()]);
                }
                $cur->forceFill($next + ['failures' => 0, 'last_error' => null])->save();
            });
"""),
("""    /** ما أُمسك في تشغيلاتٍ سابقة""","""    /**
     * بنودٌ عندنا لهذه المستندات المعدَّلة ولم تعد في أودو. وما فاق حدَّ التطابق يُترك له: قد يكون صلاحيةً ضُيّقت.
     *
     * @param  list<int>  $changed
     * @return array<string, list<string>> الجدولُ ⇒ معرّفاتُ صفوفنا
     */
    private function droppedLines(string $entity, array $changed): array
    {
        $lines = ['orders' => 'order_lines', 'invoices' => 'invoice_lines'][$entity] ?? null;
        if ($lines === null || $changed === []) return [];
        $table = ReadModels::spec($lines)['table'];
        $here = DB::table($table . ' as l')->join(ReadModels::spec($entity)['table'] . ' as d', 'd.id', '=', 'l.' . ($entity === 'orders' ? 'order_id' : 'invoice_id'))
            ->where('d.connection_id', $this->conn->id)->whereIn('d.odoo_id', $changed)->whereNull('l.removed_at')->pluck('l.id', 'l.odoo_id')->all();
        if ($here === []) return [];
        $there = [];
        $after = 0;
        do {
            $ids = $this->reader->linesOf($lines, $changed, $after, self::INDEX_PAGE);
            foreach ($ids as $id) $there[$id] = true;
            $after = $ids === [] ? $after : max($ids);
        } while (count($ids) === self::INDEX_PAGE);
        $gone = array_values(array_diff_key($here, $there));

        return $gone === [] || count($gone) > max(self::REMOVAL_FLOOR[$lines], (int) (count($here) / 5)) && ! $this->allowRemoval ? [] : [$table => $gone];
    }

    /** ما أُمسك في تشغيلاتٍ سابقة"""),
])
sub('app/Support/Insights/Decisions/DecisionCase.php',[
("""        if (filled($in['worst'] ?? null) && filled($in['gain'] ?? null) && BigDecimal::of($in['worst'])->isGreaterThan($in['gain'])) {""",
"""        // ما لم يُرسَل يبقى كما كُتب، فالمقارنةُ بما سيُحفظ لا بما وصل
        [$worst, $gain] = array_map(fn ($k) => array_key_exists($k, $in) ? $in[$k] : $one->getAttribute($k), ['worst', 'gain']);
        if (filled($worst) && filled($gain) && BigDecimal::of($worst)->isGreaterThan($gain)) {"""),
("'exec_id' => $d->exec_id] + $by]);","'exec_id' => $d->exec_id,\n                    'unbacked' => self::unbacked($r->options, Evidence::read($user, 'decisions', $d->id, true))] + $by]);"),
("""        $unbacked = $options->reject->is_nothing->filter(fn ($o) => ($evidence['strength'][$o->id]['level'] ?? Evidence::UNKNOWN) === Evidence::UNKNOWN)->pluck('id')->all();
""","""        // ما اعتُمد يُقرأ بدليله يومَ اعتُمد: سحبُ دليلٍ بعده يظهر في الأدلّة ولا يغيّر ما قيل للموقّع
        $unbacked = $round?->agreed['unbacked'] ?? self::unbacked($options, $evidence);
"""),
("""    /** قراراتٌ حان يومُ مراجعتها""","""    /** خياراتٌ بلا دليلٍ يسندها @return list<string> */
    private static function unbacked($options, array $evidence): array
    {
        return $options->reject->is_nothing->filter(fn ($o) => ($evidence['strength'][$o->id]['level'] ?? Evidence::UNKNOWN) === Evidence::UNKNOWN)->pluck('id')->values()->all();
    }

    /** قراراتٌ حان يومُ مراجعتها"""),
("'digest' => hash('sha256', $copy->id . $e->digest)]","'digest' => Evidence::digest(['option_id' => $copy->id] + $e->getAttributes())]"),
])
sub('app/Support/Workforce/PayrollMonth.php',[
("""                if (preg_match(self::word($name), $low)) {
                    return self::build((int) $y['y'], $num);
                }
            }
""","""                if (preg_match(self::word($name), $low)) {
                    return self::build((int) $y['y'], $num);
                }
            }
            // ملتصقٌ بما قبله («شهرأغسطس» · payrollAug): يُقبل إن خُتمت به الكلمة، إلا «آب» لأنها تختم كلماتٍ كثيرة
            foreach (self::NAMES as $name => $num) {
                if ($num === 8 && mb_strlen($name) === 2) continue;
                if (preg_match('/' . preg_quote($name, '/') . '(?!\\p{L})/u', $low)) return self::build((int) $y['y'], $num);
            }
"""),
])
sub('app/Http/Controllers/Web/CeoController.php',[
("""            'unpaid'  => Currency::sumInBase($fin()->whereIn('kind', $this->income)
                            ->whereIn('state', ['مرسلة', 'مدفوعة جزئياً', 'متأخرة']),
                            'total - COALESCE(paid, 0)')['total'],""","""            'unpaid'  => ($owed = Currency::sumInBase($fin()->whereIn('kind', $this->income)
                            ->whereIn('state', ['مرسلة', 'مدفوعة جزئياً', 'متأخرة']),
                            'total - COALESCE(paid, 0)'))['total'],"""),
("""        $currency = $money['cur'];
""","""        $currency = $money['cur'];
        // المستحقُّ يجمع ما قبل هذه الفترة أيضاً: عملتُه تدخل في التنبيه نفسِه
        $money['mixed'] = $money['mixed'] || $owed['mixed'] || ($owed['total'] != 0.0 && ! Currency::same($owed['cur'], $currency));
        $money['converted'] = ! $money['mixed'] && ($money['converted'] || $owed['converted']);
        $money['missing'] = array_values(array_unique([...$money['missing'], ...$owed['missing']]));
"""),
])
p='app/Http/Controllers/Web/PerformanceController.php'
sub(p,[
("""        return view('performance.index', [
            'company' => $this->companyKpis(),""","""        $company = $this->companyKpis();

        return view('performance.index', [
            'company' => $company,"""),
("            'currency' => setting('app.currency', 'د.ك'),\n","            'currency' => $company['money']['cur'],\n"),
("            'rev'      => $rev,\n","            'rev'      => $rev,\n            // عملةُ الأرقام الثلاثة كما خرجت: محوَّلةٌ أو مخلوطةٌ بلا سعر\n            'money'    => \\App\\Support\\Finance\\Currency::sumInBase($fin()->whereIn('kind', [...$this->income, ...$this->expense])->whereBetween('date', [$p0, $mEnd])),\n"),
])
sub('app/Support/Insights/Decisions/Evidence.php',[
("""        $digest = hash('sha256', json_encode(array_map(fn ($k) => $row[$k] ?? null, array_combine(
            $same = ['option_id', 'role', 'kind', 'source_module', 'source_id', 'source_field', 'source_value', 'statement', 'url'], $same)), JSON_THROW_ON_ERROR));
""","""        $digest = self::digest($row);
"""),
("""    /**
     * قوةُ الدليل درجةٌ""","""    /** بصمةُ الدليل: الدليلُ نفسُه على الخيار نفسِه صفٌّ واحد، كُتب أو نُسخ مع جولةٍ جديدة @param array<string, mixed> $row */
    public static function digest(array $row): string
    {
        $same = ['option_id', 'role', 'kind', 'source_module', 'source_id', 'source_field', 'source_value', 'statement', 'url'];

        return hash('sha256', json_encode(array_map(fn ($k) => $row[$k] ?? null, array_combine($same, $same)), JSON_THROW_ON_ERROR));
    }

    /**
     * قوةُ الدليل درجةٌ"""),
])
sub('resources/views/performance/index.blade.php',[
("""{{-- مؤشرات الشركة --}}
""","""{{-- مؤشرات الشركة --}}
@if ($company['money']['mixed'])@include('partials._mixedcur', ['currency' => $currency, 'what' => 'الإيرادُ والنموُّ والهامش أدناه', 'missing' => $company['money']['missing']])
@elseif ($company['money']['converted'])@include('partials._convertedcur', ['currency' => $currency, 'what' => 'الإيرادُ والنموُّ والهامش أدناه'])@endif
"""),
])
sub('app/Console/Commands/HubPayrollMonths.php',[
("""        foreach (DB::table('payroll_runs')->whereNotNull('month_key')->whereNull('deleted_at')
            ->orderBy('id')->get(['id', 'name', 'month', 'month_key']) as $r) {
            $k = PayrollMonth::key($r->month);
            if ($k === null || $k === substr((string) $r->month_key, 0, 10)) continue;
            try {
                DB::table('payroll_runs')->where('id', $r->id)->update(['month_key' => $k]);
                $this->line("صُحّح شهرُ «{$r->name}»: " . substr((string) $r->month_key, 0, 7) . ' ← ' . substr($k, 0, 7));
            } catch (\\Illuminate\\Database\\UniqueConstraintViolationException) {
                $this->warn("«{$r->name}» شهرُه " . substr($k, 0, 7) . ' ويشغله مسيّرٌ آخر — القرارُ للمحاسب.');
            }
        }
""","""        $wrong = DB::table('payroll_runs')->whereNotNull('month_key')->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'month', 'month_key'])
            ->map(fn ($r) => [$r, PayrollMonth::key($r->month)])->reject(fn ($x) => $x[1] === null || $x[1] === substr((string) $x[0]->month_key, 0, 10))->all();
        // شهرٌ يشغله مسيّرٌ سيُصحَّح هو أيضاً يخلو بعده: يُعاد المرورُ ما دام مرورٌ يصحّح شيئاً
        do {
            $before = count($wrong);
            foreach ($wrong as $i => [$r, $k]) {
                try {
                    DB::transaction(fn () => DB::table('payroll_runs')->where('id', $r->id)->update(['month_key' => $k]));
                    $this->line("صُحّح شهرُ «{$r->name}»: " . substr((string) $r->month_key, 0, 7) . ' ← ' . substr($k, 0, 7));
                    unset($wrong[$i]);
                } catch (\\Illuminate\\Database\\UniqueConstraintViolationException) {
                    continue;
                }
            }
        } while ($wrong !== [] && count($wrong) < $before);
        foreach ($wrong as [$r, $k]) $this->warn("«{$r->name}» شهرُه " . substr($k, 0, 7) . ' ويشغله مسيّرٌ آخر — القرارُ للمحاسب.');
"""),
])
# app
sub('../lynomia-hub-app/lib/features/ops/sales_screens.dart',[
("        'compare': d.str('comparison'),\n","        'compare': d.str('comparison'),\n        'span': d.str('span'),\n"),
("'to': _iso(r.end)});","'to': _iso(r.end), 'span': ''});"),
])
