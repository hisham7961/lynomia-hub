import re
P=re.compile(r'<<<<<<< HEAD\n(.*?)=======\n(.*?)>>>>>>> merge2/commerce\n',re.S)
def res(p,*how):
    s=open(p).read(); h=P.findall(s); assert len(h)==len(how),(p,len(h),len(how)); it=iter(how)
    def f(m):
        x=next(it)
        return {'both':m[1]+m[2],'rev':m[2]+m[1],'ours':m[1],'theirs':m[2]}.get(x,x)
    open(p,'w').write(P.sub(f,s))
def sub(p,*prs):
    s=open(p).read()
    for a,b in prs:
        assert s.count(a)==1,(p,s.count(a),a[:80]); s=s.replace(a,b)
    open(p,'w').write(s)
A='app/'
res(A+'Http/Controllers/Api/MobileOperationsController.php',"            'books'        => MirrorScope::areaCompanies('books', $u) !== [],\n        ] + MobileCommerceController::access($u);\n")
res(A+'Support/Ai/Ask/Tools/AskToolRegistry.php',"    public const BUILT_IN = [SalesChangeTool::class, BooksProfitTool::class, BooksDebtTool::class, StockCoverTool::class, CustomersStoppedTool::class];\n")
res(A+'Support/Ai/Center/AiReleaseCheck.php',"""             'hub_report_compliance', 'hub_sales_change', 'hub_books_profit', 'hub_books_debts', 'hub_stock_cover', 'hub_customers_stopped']));

        return $extra === []
            ? self::pass('أدواتُ الكتابةِ مغلقة', 'ثلاثَ عشرةَ أداةً قارئةً مُراجَعة (آخرُها `hub_customers_stopped`) ولا أداةَ تكتب')
            : self::warn('أدواتُ الكتابةِ مغلقة',
                'أداةٌ خارجَ المُراجَعة: ' . implode(' · ', $extra) . ' — تُراجَع',
""")
res(A+'Support/Collaboration/NotificationLink.php',"""        parse_str($url['query'] ?? '', $q);
        if (($books = self::booksScreen((string) ($url['path'] ?? ''), $q)) !== null) return $books;
        foreach (self::SCREENS as $route => [$name, $keys]) {
            if (($url['path'] ?? '') !== parse_url(route($route), PHP_URL_PATH)) continue;
""",'theirs')
sub(A+'Support/Collaboration/NotificationLink.php',("'customers' => 'customers'];","'customers' => 'customers', 'books' => 'books'];"))
sub(A+'Support/Sources/MirrorAudience.php',("['sales', 'supply', 'customers']","['sales', 'supply', 'customers', 'books']"),
("            'customers' =>","            'books' => MirrorScope::areaCompanies('books', $u, $only),\n            'customers' =>"))
res(A+'Support/Metrics/Unavailable.php','both','both')
s=open(A+'Support/Metrics/Unavailable.php').read()
for l in ["    public const NOT_INSTALLED = 'not_installed';\n","        self::NOT_INSTALLED => 'غيرُ مثبّتٍ في المصدر، فالرقمُ مجهولٌ لا صفر',\n"]:
    i=s.rindex(l); assert s.count(l)==2; s=s[:i]+s[i+len(l):]
open(A+'Support/Metrics/Unavailable.php','w').write(s)
s=open(A+'Support/Mobile/MobileOpenApi.php').read(); h=P.search(s)
t=h[2].replace("مبيعاتُ شركةٍ في فترة، أو ","مبيعاتُ شركةٍ في فترة، أو دفاترُها و`params.view` أيُّ شاشاتها، أو ").replace("['sales', 'stock'","['sales', 'books', 'stock'")
assert "'books'" in t and 'params.view' in t
open(A+'Support/Mobile/MobileOpenApi.php','w').write(s[:h.start()]+t+s[h.end():])
f=A+'Support/Ops/AlertFindings.php'
res(f,'theirs','theirs','theirs')
sub(f,("        $q->where(fn ($w) => $w->whereNull('domain')->orWhere('domain', '!=', BooksWatch::DOMAIN)->orWhereNotNull('rule_id')->orWhereIn('company_id', $books));\n",""))
res(A+'Support/Ops/Health.php','both'); res(A+'Support/Platform/InformationArchitecture.php','both')
res('config/hub_features.php','both'); res('config/hub_ia.php','both')
s=open('config/hub_settings.php').read(); h=P.search(s); s=s[:h.start()]+h[1]+"            ],\n"+h[2]+s[h.end():]; open('config/hub_settings.php','w').write(s)
s=open('design/pages/rest.css').read(); h=P.search(s)
o=h[1].splitlines(1); t=h[2].splitlines(1)
assert o[2].startswith('/* دفاتر'); open('design/pages/rest.css','w').write(s[:h.start()]+''.join(t)+''.join(o[2:])+s[h.end():])
print(o[0]==t[0])
res('routes/api/mobile-operations.php','both','both'); res('routes/console.php','both'); res('routes/web/insights.php','both')
