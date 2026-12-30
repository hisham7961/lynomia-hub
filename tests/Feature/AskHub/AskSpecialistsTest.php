<?php

namespace Tests\Feature\AskHub;

use App\Models\Contract;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\User;
use App\Support\Ai\Ask\AskAudit;
use App\Support\Ai\Ask\AskOpening;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Ask\Specialists\AskSpecialists;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\SalesComparison;
use App\Support\Ai\Ask\Tools\WaitingTool;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Insights\Strategy\PlanAccess;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Settings;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/** **المختصّون** (C-022): السؤالُ يُرسَل معه ما يلزمه من الأدوات، ولا تسقط أداةٌ لازمة */
class AskSpecialistsTest extends AskReadyCase
{
    /** سؤالٌ بلفظِ أصحابه، والأداةُ التي لا يُجاب بدونها */
    private const ASKED = [
        'hub_sales_change' => ['لماذا انخفضت المبيعات؟', 'ليش نزلت مبيعاتنا الشهر الماضي؟', 'كم بعنا هذا الأسبوع؟', 'هل تحسّن الإيراد عن العام الماضي؟', 'ما القناة الأضعف؟ وأيّ المنتجات تراجع؟', 'قارن مبيعات مايو بأبريل', 'وش سبب هبوط البيع في المتجر؟', 'كم حققنا الشهر هذا؟', 'لماذا قلّت الطلبيات؟',
            'هل النمو حقيقي أم موسمي؟', 'من أين جاء دخلنا؟ الدخل زاد كثيراً', 'كيف أداء الشركة هذا الربع؟', 'ما أكثر المنتجات بيعاً؟'],
        'hub_books_profit' => ['كم ربحنا في يونيو؟', 'هل نحن خاسرون هذا الشهر؟', 'ما المصروفات التي زادت؟', 'لماذا انخفض الهامش؟', 'كم صرفنا على الإعلانات؟', 'وين راحت الفلوس؟', 'ما أكبر بند في التكاليف؟', 'كم صافي الربح بعد المصاريف؟', 'هل الإيراد يغطّي النفقات؟', 'ما نتيجة الشركة المالية؟', 'أنفقنا أكثر من المعتاد؟'],
        'hub_books_debts' => ['من عليه ديون لنا؟', 'كم لنا على العملاء؟', 'كم علينا للمورّدين؟', 'ما الذمم المتأخّرة؟', 'من لم يسدّد منذ ثلاثة أشهر؟', 'ما الفواتير غير المدفوعة؟', 'هل تأخّر أحد في الدفع؟', 'متى يدفع لنا مستشفى السلام؟ عليه مستحقّات', 'كم المبلغ المتبقّي على شركة النور؟', 'من أكبر المدينين؟'],
        'hub_customers_stopped' => ['من توقّف عن الشراء؟', 'أيّ العملاء نخسره؟', 'من الزبائن الذين لم يشتروا منذ شهرين؟', 'هل فقدنا عملاء هذا العام؟', 'عملاؤنا القدامى لم يعودوا يطلبون، من هم؟', 'مين من عملائنا صار ما يشتري؟'],
        'hub_stock_cover' => ['ماذا سينفد قريباً؟', 'ما الأصناف التي ستنفد هذا الأسبوع؟', 'كم يكفينا المخزون؟', 'متى نطلب من المورّد؟', 'هل بقي من قهوة كولومبيا شيء؟', 'كم الكمية المقترحة لإعادة الطلب؟', 'ما البضاعة الراكدة في المستودع؟', 'هل السكّر متوفّر؟', 'أيّ المنتجات تخلص أوّلاً؟'],
        'hub_plan_standing' => ['أين نحن من الخطة؟', 'كم تحقّق من أهدافنا؟', 'ما تقدّم المبادرات؟', 'هل نصل إلى المستهدف هذا العام؟', 'كيف مؤشّراتنا؟', 'ما حال خطّتنا الاستراتيجية؟', 'كم أنجزنا من النتائج الرئيسية؟', 'وصلنا لأيّ مرحلة في الأهداف؟'],
        'hub_plan_late' => ['ما الذي تأخّر في الخطة؟', 'أيّ هدف متعثّر؟', 'أيّ المبادرات فات موعدها؟', 'ما الذي توقّف من مبادراتنا؟', 'لماذا تأخّرت أهدافنا؟', 'ما الذي تأخّر؟'],
        'hub_report_compliance' => ['من لم يسلّم تقريره أمس؟', 'كم موظّفاً كتب تقريره اليوم؟', 'هل التزم الفريق بالتقارير؟', 'من المتأخّر في التقرير اليوميّ؟', 'مين ما سلّم اليوم؟', 'من لم يلتزم أمس؟', 'من في إجازة اليوم؟', 'هل سلّم الجميع؟', 'كم نسبة تسليم الفريق؟', 'من لم يكتب أمس؟'],
        'hub_duties_late' => ['ما الالتزامات المتأخّرة؟', 'أيّ رخصة تنتهي هذا الشهر؟', 'متى ينتهي عقد العيادة؟', 'ما الذي يجب أن نجدّده؟', 'هل السجلّ التجاريّ ساري؟', 'ما الشهادات المنتهية؟', 'هل نحن ملتزمون نظاميّاً؟', 'أيّ التراخيص بلا دليل؟', 'ما المستحقّ علينا للبلدية؟', 'هل علينا غرامات؟', 'ما العقود التي تحتاج تجديداً؟'],
        'hub_top_risks' => ['ما أكبر المخاطر؟', 'ما أخطر ما يواجهنا؟', 'كم تعرّضنا المالي للمخاطر؟', 'أيّ خطر بلا ضوابط؟', 'ما أهمّ المشاكل عندنا؟', 'هل هناك مخاطر قانونية؟'],
        'hub_recovery_plans' => ['هل لدينا خطة طوارئ؟', 'متى آخر تمرين تعافٍ؟', 'ماذا لو توقّف الخادم الرئيسيّ؟', 'هل خطط الاستمرارية مجرّبة؟', 'ماذا نفعل عند كارثة؟', 'كم يلزمنا لاستعادة الخدمة بعد اختراق؟'],
    ];

    /** وأسئلةٌ كتبها غيرُ كاتبِ القائمة: من مجموعة تقييم الأصل (premier-dash bcbd06372 backend/resources/ai/evaluation-corpus.json وأخواتها) */
    private const OTHERS = [
        'hub_sales_change' => ['كم عدد الطلبات في الشهر الماضي؟', 'ما متوسط قيمة الطلب الشهر الماضي؟', 'كم وحدة بعنا؟', 'كيف أداء المتاجر، وما مصير ما باعته؟', 'ما أكثر المنتجات مبيعاً الشهر الماضي؟', 'أي علامة تجارية حققت أعلى إيراد الشهر الماضي؟', 'أي عميل نما أكثر الشهر الماضي؟',
            'أي منتج نما أكثر الشهر الماضي؟', 'هل نما متوسط قيمة الطلب الشهر الماضي؟', 'هل ارتفعت نسبة الخصم الممنوح الشهر الماضي؟', 'كم أنفق كل عميل الشهر الماضي؟', 'ما حجم المشتريات لكل عميل خلال الشهرين الأخيرين؟', 'ما اتجاه عدد الطلبات لدينا؟', 'كم بلغت الإيرادات في الشهر الحالي حتى الآن؟',
            'كم باعت شركة الحرف؟', 'أي المنتجات تصنع معظم مبيعاتنا؟', 'أي صابون بيع أكثر، وكم جلب؟', 'كم طلبا وصل، وما متوسط حجمها؟', 'من اشترى، وبكم؟', 'أي المنتجات ينمو؟', 'أي الفئات تنمو؟', 'في أي الدول تنمو المبيعات؟', 'كيف حال قنواتنا؟', 'كيف كان أداء الشركة في الشهر الماضي؟',
            'أي الدول تزيد طلباتها من المتاجر المتصلة؟', 'ماذا تبيع؟', 'لماذا تغيّر الأداء؟', 'كيف يقارَن الشهر الماضي بالشهر الذي سبقه؟', 'هل تغيّرت نسبة تسليم الطلبات الشهر الماضي؟', 'كم كمية الطلبات المسلَّمة والمفوترة الشهر الماضي؟', 'وماذا عن الشهر الذي قبله؟', 'أي الأصناف يُباع في متجر ولا يوجد في متجر آخر؟'],
        'hub_books_profit' => ['كم كانت تكلفة المبيعات الشهر الماضي؟', 'ما هامش ربح المجموعة الشهر الماضي؟', 'كيف تحرّكت تكلفة المبيعات مقارنة بالشهر السابق؟', 'ما مصروفات التشغيل الشهر الماضي؟', 'كم نسبة المصروفات إلى الإيراد الشهر الماضي؟', 'لماذا ارتفعت المصروفات التشغيلية هذا الشهر؟', 'كم كانت الأرباح في يونيو؟',
            'لماذا المصاريف مرتفعة الشهر الماضي؟', 'أي منتج يربح أكثر؟', 'هل ربحنا في الشهر الماضي؟', 'كم أنفق في الشهر الماضي، وكم نسبته من المبيعات؟', 'كم يترك كل منتج من ربح؟', 'هل ترتفع التكاليف المباشرة تدريجياً؟', 'ما الذي نخسره؟', 'هل توجد فواتير وهمية في دفاترنا؟', 'كيف تحقق الشركة دخلها؟'],
        'hub_books_debts' => ['كم يدين كل عميل لنا؟', 'ما هي الذمم المستحقة من الشهر الماضي؟', 'كم بلغت المبالغ المحصلة الشهر الماضي؟', 'ما الرصيد المستحق على عميل واحد فقط؟', 'هل تم تحصيل أي مبلغ قبل شهرين؟', 'أي عميل عليه أكبر رصيد؟', 'كم المبلغ المستحق علينا تحصيله؟', 'كم على Gulf Trading Co؟', 'كم لدينا من ذمم مستحقة على العملاء؟',
            'كم لنا عند العملاء اليوم؟', 'كم للشركة على غيرها؟', 'كم في البنك وكم المستحق؟', 'كم سيكون في البنك حين يسوى كل ما هو مستحق؟', 'ما الذي بيع ولم يُفوتر أو لم يُدفع، وماذا يُفعل بشأنه؟', 'هل يكفي النقد إن تأخر التحصيل أو تقدّم الدفع؟'],
        'hub_customers_stopped' => ['من توقف عن الشراء؟', 'أي العملاء المهمين قلّت مشترياته؟', 'من يشتري مرة أخرى، ومتى، وكم قيمتهم؟', 'من هم عملاؤنا؟'],
        'hub_stock_cover' => ['الكمية المتوفرة شو هي؟', 'كم المخزون المتوفر لدينا؟', 'ما قيمة المخزون الحالية؟', 'أي المنتجات لدينا منها أكبر كمية في المخزن؟', 'كم الكمية المحجوزة من المخزون؟', 'هل المخزون محدث؟', 'ما المنتجات التي ينبغي إعادة الطلب عليها؟', 'ما حالة المخزون في المستودع؟', 'ما وضع المخزون عندنا؟', 'هل يجب طلب الصابون من جديد؟',
            'ما الذي يطول بقاؤه في المخزون؟', 'هل وصلت الشحنة في موعدها، وكم كلف إحضارها؟', 'أي مورد سلم في الموعد؟', 'ماذا ينقص الأصناف في المتاجر؟', 'أي مورد وكمية وطريقة شحن تُبقي أكثر؟'],
        'hub_plan_standing' => ['إلى أين وصل الهدف الاستراتيجي للشركاء في الخارج؟', 'ما أهداف الشركة في استراتيجيتنا؟', 'كم متجراً لدينا الآن وفق الخطة الاستراتيجية؟', 'أين وصلت استراتيجيتنا؟', 'كيف تسير الخطط؟', 'أين وصلت الخطط؟', 'أي فرص النمو قيد التنفيذ وما خطوتها التالية؟', 'ما الذي تريد تحقيقه، ومتى؟', 'ما الذي وُعد به، وما الذي نُفّذ، وماذا عاد فعلاً؟'],
        'hub_plan_late' => ['أي أهداف خطتنا الاستراتيجية متأخر؟', 'أي أهداف خطتنا متأخر، ولماذا؟', 'ما الذي يستدعي الانتباه؟', 'ما الذي يحتاج إلى مراجعة؟', 'ما أولويات اليوم؟'],
        'hub_report_compliance' => ['من يتأخر في التسليم؟', 'ماذا تعمل الآن؟', 'أين ينتظر العمل؟'],
        'hub_duties_late' => ['ما موقفها النظامي؟', 'ما الاشتراكات التي يحين تجديدها خلال أسبوع؟', 'ما التزاماتنا التي لم يُحسم بعد هل تنطبق علينا؟', 'ما الموقف القانوني لشركتنا اليوم؟', 'هل نحن ممتثلون في الربع الثالث من 2026؟ وهل جرت كل الفحوص؟', 'هل نحن ممتثلون للقانون في الدولة XB؟', 'ما الالتزامات المتأخرة وما القادم منها؟',
            'ما المستندات الناقصة لتجديد الرخصة؟', 'متى تنتهي هذه الرخصة؟', 'هل هناك ما هو مستحق، وهل يجوز وصف الشركة بأنها ملتزمة؟', 'ما الضرائب المستحقة؟', 'ما الالتزام الضريبي علينا هذا العام؟', 'من اقترب تجديده؟', 'ما المستندات الناقصة في ملف شركتنا؟',
            'ما البنود التي تستحق مراجعة في هذا العقد، وما الذي بُحث عنه ولم يوجد، وما الذي لم يؤكده أحد بعد؟', 'ما الضرائب المستحقة علينا عن الربع الثالث من 2026؟'],
        'hub_data_quality' => ['متى كانت آخر مزامنة للبيانات؟', 'ما مدى حداثة البيانات؟', 'هل المخزون محدث؟', 'هل البيانات المستوردة من أودو مكتملة؟', 'هل قرئت الدفاتر حتى الآن؟', 'ما الأنظمة المرتبطة بهذه الشركة، وحتى متى قُرئ كل منها؟', 'هل في البيانات خلل؟', 'هل يمكن الوثوق بالبيانات؟',
            'أي الأنظمة يخبرنا، ومنذ متى؟', 'ما مدى اكتمال البيانات التي تعتمد عليها أرقام هذه الشركة، وما الناقص منها أو الذي أخفق في الفحص؟', 'من أين جاء رقم مبيعات المتاجر، وعلى أي سجلات يقوم؟'],
        'hub_top_risks' => ['ما المخاطر القانونية لدينا الآن؟', 'كم مجموع الغرامات في المخاطر القانونية المسجّلة علينا؟', 'ما المخاطر القانونية المسجلة؟', 'ما مستوى المخاطرة المقبول؟'],
    ];

    private function everything(): void
    {
        $conn = OdooConnection::create(['name' => 'حساب', 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test']);
        OdooCompany::create(['connection_id' => $conn->id, 'odoo_id' => 1, 'name' => 'مصدر', 'company_id' => $this->alpha->id]);
        foreach ([MirrorScope::FEATURE, MirrorScope::AREAS['books']['feature'], MirrorScope::AREAS['stock']['feature'], PlanAccess::FEATURE, DutyBook::FEATURE, PlanBook::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $this->alpha->id, true, 'تجربة');
        if (! $this->app->bound(SalesComparison::class)) $this->app->instance(SalesComparison::class, $this->createStub(SalesComparison::class));
    }

    /** @return list<string> */
    private function names(User $u, array $without = []): array
    {
        return array_map(fn ($t) => $t['function']['name'], AskTools::schema(AskTools::catalog($u), $u, $without));
    }

    /** @return iterable<string, array{string, string}> */
    public static function asked(): iterable
    {
        foreach ([self::ASKED, self::OTHERS] as $i => $set) foreach ($set as $tool => $questions) foreach ($questions as $q) yield $i . ' ' . $q . ' ' . $tool => [$q, $tool];
    }

    #[DataProvider('asked')]
    public function test_الأداةُ_اللازمةُ_لا_تسقط(string $q, string $tool): void
    {
        $r = AskSpecialists::for($q);
        $this->assertNotContains($tool, $r['without'], 'المجالات: ' . implode('، ', $r['domains']));
    }

    /** يسأل بالمولّدِ الحقيقيّ والبوّابةُ مزيّفة، ويعيد أوّلَ حمولةٍ خرجت: أسماءَ أدواتِها و`tools_offered` في مظروفِها */
    private function sent(User $u, string $q, array $earlier = [], ?AskOpening $opening = null): array
    {
        $sent = null;
        Http::fake(function ($r) use (&$sent) {
            $sent ??= $r->data();

            return Http::response(LiteLlmFixtures::answer('لا جواب.', LiteLlmFixtures::usage()), 200);
        });
        AskPipeline::ask($q, $u, new LiteLlmAskGenerator(), $earlier, null, $opening);
        $this->assertNotNull($sent, 'لم يخرج نداء');
        $this->assertSame(1, preg_match('/"tools_offered":\s*(\[[^\]]*\])/u', implode("\n", array_filter(array_column($sent['messages'], 'content'), 'is_string')), $m));

        return ['tools' => array_map(fn ($t) => $t['function']['name'], $sent['tools'] ?? []), 'offered' => json_decode($m[1], true)];
    }

    /** ما سقط بالاسم، وما سواه بقي: أداةٌ يضيفها فريقٌ آخرُ بلا مجالٍ لا تُسقط هذا الاختبار */
    public function test_سؤالٌ_ماليٌّ_لا_يُرسَل_معه_أدواتُ_المجالات_الأخرى(): void
    {
        $this->everything();
        $others = ['hub_stock_cover', 'hub_plan_standing', 'hub_plan_late', 'hub_duties_late', 'hub_top_risks', 'hub_recovery_plans', 'hub_report_compliance'];
        $full = $this->names($this->asker);
        $this->assertSame([], array_diff([...AskSpecialists::DOMAINS['money']['tools'], ...$others], $full), 'التجربةُ لا تعرض كلَّ الأدوات');

        $r = $this->sent($this->asker, 'هل ربحنا في الشهر الماضي؟');
        $this->assertEqualsCanonicalizing($others, array_values(array_diff($full, $r['tools'])));
        $this->assertSame([], array_diff($r['tools'], $full), 'التضييقُ زاد أداة');
        // و`hub_semantic` يذكره المظروفُ دائماً، ويُعلَن حين يُفعَّل
        $this->assertEqualsCanonicalizing($r['tools'], array_values(array_diff($r['offered'], ['hub_semantic'])), 'المظروفُ يذكر أدواتٍ أُسقطت');
    }

    public function test_ولا_يُعطى_من_لا_يملك_المالَ_أداةً_منه(): void
    {
        $this->everything();
        $u = $this->scopedUser('nomoney@ask.local', [$this->alpha->id], ['projects', 'tasks', 'updates']);
        $before = $this->names($u);
        $r = $this->sent($u, 'كم بعنا وكم ربحنا، وكم علينا من ديون؟');
        $this->assertSame([], array_diff($r['tools'], $before), 'التضييقُ زاد أداة');
        $this->assertSame([], array_intersect($r['tools'], [...AskSpecialists::DOMAINS['money']['tools'], 'hub_report_compliance']));
    }

    public function test_وأداةٌ_جديدةٌ_بلا_مجالٍ_معلنٍ_تبقى_في_كلّ_سؤال(): void
    {
        $this->app->instance(AskToolRegistry::class, new AskToolRegistry([new FakeBalanceTool()]));
        foreach (['هل ربحنا في الشهر الماضي؟', 'ما حال المشروع؟', 'ما المخاطر علينا؟', 'أين الموظفون اليوم؟'] as $q) {
            $this->assertNotSame([], AskSpecialists::for($q)['without'], $q);
            $this->assertContains('hub_test_balance', $this->sent($this->asker, $q)['tools'], $q);
        }
    }

    /** سؤالُ الأداةِ أهي متاحةٌ قد يقرأ القاعدة: لا يُدفع ثمنُه لأداةٍ لن تُعرض */
    public function test_وما_أُسقط_لا_يُسأل_أهو_متاح(): void
    {
        $this->app->instance(AskToolRegistry::class, new AskToolRegistry([$tool = new FakeBalanceTool()]));
        $this->assertNotContains('hub_test_balance', $this->names($this->asker, ['hub_test_balance']));
        $this->assertSame(0, $tool->asked);
        $this->assertContains('hub_test_balance', $this->names($this->asker));
        $this->assertGreaterThan(0, $tool->asked);
    }

    public function test_وما_لم_يُعرف_مجالُه_تبقى_له_الأدواتُ_كلُّها(): void
    {
        $this->everything();
        foreach (['ما الذي يستدعي الانتباه؟', 'ماذا تغيّر منذ أمس؟', 'لخّص لي وضع الشركة', 'ما أخبار النخبة؟', 'أعطني تقريراً شاملاً عن المبيعات وغيرها', 'what changed?', 'ما التقارير التي يمكنني تشغيلها؟', 'ما موضوع الطلب؟'] as $q) {
            $this->assertSame(['domains' => [], 'without' => [], 'steps' => AskPolicy::maxModelSteps()], AskSpecialists::for($q), $q);
        }
        $this->assertEqualsCanonicalizing($this->names($this->asker), $this->sent($this->asker, 'ما الذي يستدعي الانتباه؟')['tools']);
    }

    public function test_والإعدادُ_المطفأ_يعرضها_كلَّها(): void
    {
        $this->everything();
        Settings::put('ask.narrow_tools', '0', 'test');
        $this->assertEqualsCanonicalizing($this->names($this->asker), $this->sent($this->asker, 'هل ربحنا في الشهر الماضي؟')['tools']);
        $this->assertSame(AskPolicy::maxModelSteps(), AskSpecialists::for('كم مشروعاً لدينا؟')['steps']);
    }

    public function test_سؤالُ_العدد_خمسُ_خطواتٍ_ولا_يرفع_سقفاً_أدنى(): void
    {
        $this->assertGreaterThan(AskSpecialists::COUNT_STEPS, AskPolicy::maxModelSteps());
        foreach (['كم مشروعاً لدينا؟', 'ما عدد الموظفين؟', 'وكم عقداً ينتهي هذا الشهر؟'] as $q) $this->assertSame(AskSpecialists::COUNT_STEPS, AskSpecialists::for($q)['steps'], $q);
        foreach (['كم مشروعاً تأخر ولماذا؟', 'قارن كم بعنا بالشهر الماضي', 'ما حال المشروع؟', 'هل حكم القضية صدر؟'] as $q) $this->assertSame(AskPolicy::maxModelSteps(), AskSpecialists::for($q)['steps'], $q);

        Settings::put('ask.max_model_steps', '3', 'test');
        $this->assertSame(3, AskPolicy::maxModelSteps());
        $this->assertSame(3, AskSpecialists::for('كم مشروعاً لدينا؟')['steps']);
    }

    public function test_وسقفُ_العدد_يقف_عنده_المنسّق(): void
    {
        $gen = new ScriptedGenerator(array_map(fn (int $i) => ['kind' => 'tool', 'tool' => 'hub_count', 'args' => ['module' => 'projects', 'filters' => ['status' => 'حالة ' . $i]]], range(1, 9)));
        AskPipeline::ask('كم مشروعاً لدينا؟', $this->asker, $gen);
        $this->assertCount(AskSpecialists::COUNT_STEPS, $gen->seenEnvelopes);
    }

    public function test_وأسئلةُ_المحادثة_قبله_تزيد_مجالاتِه(): void
    {
        $alone = AskSpecialists::for('وما حال المخزون؟');
        $this->assertContains('hub_books_debts', $alone['without']);
        $after = AskSpecialists::for('وما حال المخزون؟', ['من العملاء الذين لم يسددوا؟']);
        $this->assertNotContains('hub_books_debts', $after['without']);
        $this->assertNotContains('hub_stock_cover', $after['without']);
        $this->everything();
        $this->assertContains('hub_books_debts', $this->sent($this->asker, 'وما حال المخزون؟', ['من العملاء الذين لم يسددوا؟'])['tools']);
        // وسؤالٌ لاحقٌ لا مجالَ له لا يُضيَّق بمجالِ ما قبله
        $this->assertSame([], AskSpecialists::for('وماذا عن الذي قبله؟', ['من العملاء الذين لم يسددوا؟'])['without']);
    }

    public function test_ووحدةُ_السجلّ_المسؤول_عنه_تزيد_مجالَها(): void
    {
        $this->assertContains('hub_duties_late', AskSpecialists::for('كم ندفع فيه؟')['without']);
        $this->assertNotContains('hub_duties_late', AskSpecialists::for('كم ندفع فيه؟', [], 'contracts')['without']);
        $this->assertNotContains('hub_books_debts', AskSpecialists::for('كم ندفع فيه؟', [], 'contracts')['without']);
        // ووحدةٌ لا مجالَ لها هنا لا تُسقط شيئاً
        $free = array_values(array_diff(array_keys(config('hub.modules')), ...array_values(array_column(AskSpecialists::DOMAINS, 'modules'))));
        $this->assertNotSame([], $free);
        foreach ($free as $m) $this->assertSame([], AskSpecialists::for('كم ندفع فيه؟', [], $m)['without'], $m);

        $this->everything();
        $c = Contract::create(['title' => 'عقدُ إيجار', 'type' => 'عقد عميل', 'company_id' => $this->alpha->id, 'status' => 'ساري']);
        $r = $this->sent($this->asker, 'كم ندفع فيه؟', [], AskOpening::of($this->asker, ['q' => 'كم ندفع فيه؟', 'module' => 'contracts', 'id' => (string) $c->id]));
        $this->assertContains('hub_books_debts', $r['tools']);
        $this->assertContains('hub_duties_late', $r['tools']);
        $this->assertNotContains('hub_stock_cover', $r['tools']);
    }

    public function test_القائمةُ_تسمّي_أدواتٍ_ووحداتٍ_قائمة(): void
    {
        foreach (AskSpecialists::DOMAINS as $key => $d) {
            $this->assertSame([], array_diff($d['tools'], AskTools::names()), $key);
            $this->assertSame([], array_diff($d['modules'], array_keys(config('hub.modules'))), $key);
        }
        $this->assertNotContains((new WaitingTool())->key(), array_merge(...array_values(array_column(AskSpecialists::DOMAINS, 'tools'))));
    }

    public function test_وأداةٌ_لم_تُعرض_وطلبها_النموذجُ_تُقاس_بالحقّ_وحدَه(): void
    {
        $this->everything();
        $q = 'هل ربحنا في الشهر الماضي؟';
        $this->assertContains('hub_duties_late', AskSpecialists::for($q)['without']);
        $asked = function (User $u) use ($q) {
            AskPipeline::ask($q, $u, new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_duties_late', 'args' => []], ['kind' => 'answer', 'answer' => 'لا جواب.', 'sources' => []]]));

            return json_decode((string) DB::table('audits')->where('action', AskAudit::ACTION_ASKED)->orderByDesc('id')->value('after'), true);
        };

        $mine = $asked($this->asker);
        $this->assertSame(['money'], $mine['domains']);
        $this->assertSame(['hub_duties_late'], $mine['requested']);
        $this->assertSame([], $mine['denied']);
        $this->assertSame(['hub_duties_late'], $asked($this->scopedUser('noduties@ask.local', [$this->alpha->id], ['fin']))['denied']);
    }
}
