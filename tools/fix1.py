import re
def sub(p,pairs):
    s=open(p,encoding='utf8').read()
    for a,b in pairs:
        assert s.count(a)==1,(p,s.count(a),a[:60]); s=s.replace(a,b)
    open(p,'w',encoding='utf8').write(s)

sub('app/Support/Insights/Sales/SalesWatch.php',[
("""        if ($company === null || ! CompanyFeatures::on(self::FEATURE, $companyId)) return ['outcome' => 'off', 'pct' => null, 'metric' => null];
""","""        if ($company === null || ! self::watched($companyId)) {
            self::close($companyId);

            return ['outcome' => 'off', 'pct' => null, 'metric' => null];
        }
"""),
("""            AlertEngine::settle(self::key($companyId));
            ProposalService::withdrawAction(SalesFollowUp::KIND, $companyId);

            return ['outcome' => 'fine'] + $out;""","""            self::close($companyId);

            return ['outcome' => 'fine'] + $out;"""),
("""    /** أوامرُ البيع أوّلاً، والفواتيرُ""","""    /** أتُرصد الآن؟ القدرةُ مفعَّلةٌ لها، وعرضُ مبيعاتها مفعَّل، ولها شركةُ مصدرٍ مربوطة */
    public static function watched(string $companyId): bool
    {
        return CompanyFeatures::on(self::FEATURE, $companyId) && MirrorScope::forCompany($companyId)->isNotEmpty();
    }

    /** كلُّ من يمرّ عليه الأمرُ المجدول: المفعَّلةُ، وما أُطفئ أو فُكّ ربطُه وبقي له تنبيهٌ مفتوح @return list<string> */
    public static function companies(?string $only = null): array
    {
        $open = DB::table('alert_instances')->whereNull('rule_id')->where('domain', self::DOMAIN)->where('status', '!=', 'resolved')
            ->whereNotNull('company_id')->when($only !== null, fn ($q) => $q->where('company_id', $only))->orderBy('id')->pluck('company_id')->map('strval')->all();

        return array_values(array_unique([...CompanyFeatures::onlyEnabled(self::FEATURE, $only === null ? null : [$only]), ...$open]));
    }

    /** يُغلق التنبيهَ ويسحب الاقتراح معاً: لا يبقى أحدُهما بعد الآخر */
    private static function close(string $companyId): void
    {
        AlertEngine::settle(self::key($companyId));
        ProposalService::withdrawAction(SalesFollowUp::KIND, $companyId);
    }

    /** أوامرُ البيع أوّلاً، والفواتيرُ"""),
])
sub('app/Console/Commands/HubSalesWatch.php',[
("foreach (CompanyFeatures::onlyEnabled(SalesWatch::FEATURE, $only === '' ? null : [$only]) as $id)","foreach (SalesWatch::companies($only === '' ? null : $only) as $id)"),
("'off' => 'غيرُ مفعَّلة'","'off' => 'غيرُ مفعَّلةٍ أو بلا مصدرٍ مربوط، وأُغلق ما كان مفتوحاً'"),
])
s=open('app/Console/Commands/HubSalesWatch.php').read().replace("use App\\Support\\Platform\\CompanyFeatures;\n","");open('app/Console/Commands/HubSalesWatch.php','w').write(s)
sub('app/Support/Insights/Sales/SalesFollowUp.php',[
("""        return SalesWatch::episode((string) $p->record_id) === (string) $p->current_value ? null : 'زال الانخفاضُ الذي بُني عليه الاقتراح';""",
"""        if (! SalesWatch::watched((string) $p->record_id)) return 'أُوقف رصدُ مبيعات هذه الشركة';

        return SalesWatch::episode((string) $p->record_id) === (string) $p->current_value ? null : 'زال الانخفاضُ الذي بُني عليه الاقتراح';"""),
("->first(fn (AiProposal $x) => $x->kind === self::KIND) : null;","->first(fn (AiProposal $x) => $x->kind === self::KIND && (new self())->stale($x) === null) : null;"),
])
sub('app/Support/Ops/AlertFindings.php',[
("""        // أرقامُ المبيعات على مستوى الشركة: من لا يقرأ شاشتَها (محدودٌ بمشاريع مثلاً) لا يقرأ تنبيهَها
        if (MirrorScope::denied($user) !== null) $q->where(fn ($w) => $w->whereNull('domain')->orWhere('domain', '!=', SalesWatch::DOMAIN));
""","""        // أرقامُ المبيعات على مستوى الشركة: من لا يقرأ شاشتَها الآن (حُجب عنه أو أُوقف عرضُها) لا يقرأ تنبيهَها
        $sales = MirrorScope::hubCompanies($user);
        $q->where(fn ($w) => $w->whereNull('domain')->orWhere('domain', '!=', SalesWatch::DOMAIN)->orWhereNotNull('rule_id')->orWhereIn('company_id', $sales));
"""),
])
sub('app/Support/Metrics/SalesFacts.php',[
("""            foreach (DB::table('odoo_products')->whereIn('connection_id', $this->connections())->whereIn('odoo_id', $ids['p'])->get(""",
"""            // الاتصالُ الواحدُ قد يجمع شركات: لا يُسمّى إلا منتجٌ له بندٌ في شركات السؤال نفسِها
            $sold = fn (string $table) => fn ($w) => $w->selectRaw('1')->from($table . ' as s')->whereColumn('s.product_odoo_id', 'odoo_products.odoo_id')
                ->whereColumn('s.connection_id', 'odoo_products.connection_id')->whereIn('s.odoo_company_id', $this->sources->pluck('id')->all());
            foreach (DB::table('odoo_products')->whereIn('connection_id', $this->connections())->whereIn('odoo_id', $ids['p'])
                ->where(fn ($w) => $w->whereExists($sold('odoo_sales_order_lines'))->orWhereExists($sold('odoo_invoice_lines')))->get("""),
("(لم يُستورد اسمُه)","(اسمُه غيرُ متاح)"),
])
sub('app/Http/Controllers/Web/OdooSourceController.php',[
("""        $s = OdooCompany::query()->whereIn('connection_id'""","""        if ($stop = hub_require_stepup(route('integrations.odoo'))) return $stop;   // ينقل مبيعاتِ شركةٍ إلى أخرى
        $s = OdooCompany::query()->whereIn('connection_id'"""),
("""        $d = $r->validate(['company_id' => ['required', 'string', 'max:36'], 'enabled'""","""        if ($stop = hub_require_stepup(route('integrations.odoo'))) return $stop;
        $d = $r->validate(['company_id' => ['required', 'string', 'max:36'], 'enabled'"""),
])
sub('app/Support/helpers.php',[
("""            return '🔒 إشعارٌ عن سجلٍّ في وحدةٍ لم تعد تملك رؤيتَها';
        }

        return $text;""","""            return '🔒 إشعارٌ عن سجلٍّ في وحدةٍ لم تعد تملك رؤيتَها';
        }

        return \\App\\Support\\Collaboration\\NotificationLink::withheld($user, $n) ? '🔒 إشعارٌ عن أرقامٍ لم تعد تملك رؤيتَها' : $text;"""),
])
sub('app/Support/Collaboration/NotificationLink.php',[
("""    /**
     * رابطُ الويب — ""","""    /** أيُحجب نصُّه اليوم؟ إشعارُ أرقامِ شركةٍ يُقرأ ما دام قارئُه يفتح شاشتَها: شركتُه ومبالغُه وتفعيلُها */
    public static function withheld(?\\App\\Models\\User $u, mixed $n): bool
    {
        $s = self::screenOf((string) (is_array($n) ? ($n['link'] ?? '') : ($n->link ?? '')));
        if ($s === null) return false;
        $company = $s['params']['company'] ?? null;

        return \\App\\Support\\Sources\\MirrorScope::hubCompanies($u, $company === null ? null : [$company]) === [];
    }

    /**
     * رابطُ الويب — """),
])
sub('app/Http/Controllers/Web/AlertCenterController.php',[
("""        $kind = in_array((string) $i->domain, ['system'""","""        // الحوادثُ يقرؤها كلُّ من يملك وحدتَها في كلِّ شركة: فلا يُنقل إليها ما يخصّ شركةً واحدة
        if ($i->rule_id === null && $i->company_id !== null) {
            return back()->with('err', 'هذا تنبيهٌ يخصّ شركةً واحدة، والحوادثُ يراها فريقُ كلِّ الشركات — تابِعه من شاشته');
        }

        $kind = in_array((string) $i->domain, ['system'"""),
("'business', 'sales'], true)","'business'], true)"),
])
sub('resources/views/alerts/center.blade.php',[
("@elseif ($ai->status !== 'resolved')\n","@elseif ($ai->status !== 'resolved' && ($ai->rule_id !== null || $ai->company_id === null))\n"),
])
sub('app/Support/Platform/TwoPeople.php',[
("""    /** أهو صاحبُ هذا الطلب؟ */""","""    /** ما يُعتمَد في أمر الشراء: من يكتب واحداً منها بعد إنشائه صار ممّن أعدّوه، فلا يعتمده */
    public const SUBSTANCE = ['purchases' => ['amount', 'currency', 'supplier_id', 'items']];

    /** أهو صاحبُ هذا الطلب؟ */"""),
("""        return (hub_can($u, $module, 'approve') || hub_approver($u)) && $row->exists && ! self::isOwn($u, $row);""",
"""        return (hub_can($u, $module, 'approve') || hub_approver($u)) && $row->exists && ! self::isOwn($u, $row)
            && ! $row->isDirty(self::SUBSTANCE[$module] ?? ['id']);   // ولا يكتب المبلغَ ويعتمده في حفظةٍ واحدة"""),
("""    public static function watch(string $class, string $module): void
    {
""","""    public static function watch(string $class, string $module): void
    {
        if ($substance = self::SUBSTANCE[$module] ?? []) {
            $class::updating(function (Model $row) use ($module, $substance) {
                $u = auth()->user();
                if (! $u instanceof User || ! $row->isDirty($substance)) return;
                if (in_array((string) $row->getOriginal('status'), self::PAST_DECISION[$module], true)) return;   // القرارُ وقع
                self::stamp($row, 'prepared_by', $u, add: true);
            });
        }
"""),
])
