<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Application;
use App\Models\Client;
use App\Models\Company;
use App\Models\Competitor;
use App\Models\Contract;
use App\Models\FinDocument;
use App\Models\PricingPlan;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Ticket;
use App\Support\Insights\Recommendations;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** لوحاتُ المال والتنبيه: ما حُجب يُكتب محجوباً، لا صفراً ولا «لا يوجد» ولا «كلُّ شيءٍ بخير» */
class MaskedBoardsTest extends TestCase
{
    use MasksReader;

    /** لا يُقال لمن حُجب عنه الرقمُ إنّه صفرٌ أو غيرُ موجود */
    private const BOARDS = [
        // الشاشة ⇒ [ما يُحجَب، الرايات، ما كان يظهر، ما يُقال، ما لا يُقال]
        '/reports/finance' => [['fin' => ['total', 'paid']], ['finAnalytics'], ['648,231', '548,231'], ['المجاميع المالية محجوبة عن دورك', '••• محجوب'], ['لا مستحقات معلقة']],
        '/service-costs' => [['services' => ['price'], 'plans' => ['price']], ['finAnalytics'], ['52,413', '71,993'], ['محجوب عن دورك'], ['بلا سعر<']],
        '/pricing' => [['plans' => ['price'], 'competitors' => ['priceFrom', 'priceTo']], [], ['71,993', '88,321'], ['محجوب عن دورك'], ['بلا سعر معلن', 'بلا سعر<']],
        '/legal' => [['contracts' => ['value', 'end']], [], ['913,427'], ['نهايات العقود محجوب عن دورك'], ['لا عقود سارية بقيم']],
        '/media-center' => [['media' => ['reach'], 'events' => ['actualCost', 'budget', 'results']], [], ['637,113', '45,117'], ['محجوب عن دورك', 'مبالغُها محجوبة عن دورك'], ['بلا نتائج مسجَّلة']],
        '/social' => [['social' => ['followers', 'goal'], 'posts' => ['likes', 'reach', 'views']], [], ['729,317', '381,917'], ['محجوب عن دورك'], ['بلا هدف']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
    }

    private function scene(): Project
    {
        $co = Company::create(['name_ar' => 'شركة', 'status' => 'نشطة']);
        $c = Client::create(['name' => 'عميل', 'company_id' => $co->id]);
        $p = Project::create(['name' => 'مشروع الواحة', 'client_id' => $c->id, 'company_id' => $co->id, 'status' => 'قيد التنفيذ', 'cost' => 217431]);
        FinDocument::create(['doc_no' => 'INV-1', 'kind' => 'فاتورة مبيعات', 'client_id' => $c->id, 'partner' => 'عميل', 'project_id' => $p->id, 'company_id' => $co->id, 'total' => 648231, 'paid' => 100000,
            'currency' => 'د.ك', 'date' => now()->subDays(50)->toDateString(), 'due' => now()->subDays(40)->toDateString(), 'state' => 'مرسلة']);
        $sv = Server::create(['name' => 'سيرفر', 'cost' => 9000, 'cycle' => 'شهري', 'currency' => 'USD']);
        $s = Service::create(['name' => 'خدمة', 'price' => 52413, 'cost' => 91877, 'cycle' => 'شهري', 'currency' => 'د.ك', 'status' => 'نشطة', 'server_id' => $sv->id, 'company_id' => $co->id]);
        PricingPlan::create(['name' => 'خطة', 'service_id' => $s->id, 'price' => 71993, 'unit_cost' => 60000, 'currency' => 'د.ك', 'cycle' => 'شهري', 'status' => 'نشطة']);
        Competitor::create(['name' => 'منافس', 'service_id' => $s->id, 'price_from' => 88321, 'price_to' => 88321, 'currency' => 'د.ك', 'status' => 'نشط']);
        Contract::create(['title' => 'عقد', 'type' => 'عقد عميل', 'status' => 'ساري', 'value' => 913427, 'currency' => 'د.ك', 'date_start' => now()->subYear()->toDateString(), 'date_end' => now()->addDays(20)->toDateString(), 'company_id' => $co->id]);
        $put = fn (string $t, array $v) => DB::table($t)->insert($v + ['id' => (string) Str::uuid(), 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $put('media_items', ['title' => 'ظهور', 'type' => 'خبر', 'outlet' => 'جريدة', 'date' => now()->subDays(20)->toDateString(), 'reach' => 637113, 'impact' => 'إيجابي', 'status' => 'منشور']);
        foreach ([['معرض أول', 45117, 'د.ك'], ['معرض ثان', 31000, 'USD']] as [$t, $cost, $cur]) {
            $put('events', ['title' => $t, 'type' => 'معرض', 'date_start' => now()->subDays(30)->toDateString(), 'date_end' => now()->subDays(28)->toDateString(), 'budget' => 45000, 'actual_cost' => $cost, 'currency' => $cur, 'leads' => 40, 'status' => 'منتهٍ']);
        }
        $put('social_accounts', ['id' => $acc = (string) Str::uuid(), 'platform' => 'Instagram', 'handle' => 'lynomia', 'followers' => 729317, 'goal' => 900000, 'status' => 'نشط']);
        $put('social_posts', ['title' => 'منشور', 'social_id' => $acc, 'type' => 'صورة', 'status' => 'منشور', 'pub_at' => now()->subDays(5), 'views' => 900000, 'reach' => 800000, 'likes' => 381917]);

        return $p;
    }

    public function test_every_board_writes_masked_where_a_number_was(): void
    {
        $this->scene();
        foreach (self::BOARDS as $url => [$hide, $flags, $gone, $said, $unsaid]) {
            $this->assertShows($this->seenBy($this->owner, $url), $said, $gone, "$url للمالك:");
            $this->assertShows($this->seenBy($this->reader($hide, $flags), $url), array_merge($gone, $unsaid), $said, "$url:");
        }
    }

    /** إنفاقٌ بعملتين كان يُجمَع رقماً واحداً */
    public function test_spending_in_two_currencies_is_never_one_number(): void
    {
        $this->scene();
        $html = $this->seenBy($this->owner, '/media-center');
        $this->assertShows($html, ['76,117'], ['45,117 د.ك', '31,000 دولار']);
        // كلفةُ السيرفر بالدولار لا تُطرح من سعرٍ بالدينار
        $this->assertShows($this->seenBy($this->owner, '/service-costs'), ['100,877'], ['دولار']);
    }

    public function test_project_costs_keep_neither_profit_nor_order_for_who_cannot_see_revenue(): void
    {
        $p = $this->scene();
        $u = $this->reader(['fin' => ['total', 'amount']], ['finAnalytics']);
        foreach (['/costs', "/costs?p={$p->id}"] as $url) {
            $this->assertShows($this->seenBy($this->owner, $url), [], ['648,231']);
            $this->assertShows($this->seenBy($u, $url), ['648,231', '430,800'], ['محجوب عن دورك'], $url);
        }
        $this->assertShows($this->seenBy($u, "/m/projects/{$p->id}"), ['648,231', '430,800'], [], 'صفحة المشروع:');
    }

    /** لصيقةُ العملة ووسمُ الاختلاط من الأرقام الظاهرة وحدَها: عملةُ المشروع المحجوبةُ لا يقولها إيرادٌ مفوترٌ بغيرها */
    public function test_the_currency_label_names_only_what_the_reader_sees(): void
    {
        $p = Project::create(['name' => 'مشروع العملتين', 'status' => 'قيد التنفيذ', 'cost' => 700, 'budget' => 900, 'currency' => 'يورو']);
        FinDocument::create(['doc_no' => 'INV-2', 'kind' => 'فاتورة مبيعات', 'project_id' => $p->id, 'total' => 5000, 'paid' => 0, 'currency' => 'دولار', 'date' => now()->toDateString(), 'state' => 'مرسلة']);
        foreach (['/costs', "/costs?p={$p->id}"] as $url) {
            $this->assertShows($this->seenBy($this->reader([], ['finAnalytics']), $url), [], ['قد تختلط العملات', '5,000.00', '700.00'], $url);
            $this->assertShows($this->seenBy($this->reader(['projects' => ['currency']], ['finAnalytics']), $url), ['قد تختلط العملات', 'يورو', '700.00'], ['5,000.00', '(دولار)', 'محجوب عن دورك'], $url);
        }
        $this->assertShows($this->seenBy($this->reader(), "/m/projects/{$p->id}"), [], ['عملاتٌ مختلطة']);
        $this->assertShows($this->seenBy($this->reader(['projects' => ['currency']]), "/m/projects/{$p->id}"), ['عملاتٌ مختلطة'], ['5,000']);
    }

    /** قائمةُ «ما هو قائم» تقول أيُّها أُغلق، والإيرادُ الشهريُّ يقول دورةَ الباقة */
    public function test_service_costs_tell_neither_a_hidden_status_nor_a_hidden_cycle(): void
    {
        foreach ([['خدمة قائمة', 'نشطة', 52413], ['خدمة مغلقة', 'ملغاة', 31019]] as [$n, $st, $price]) {
            $s[$n] = Service::create(['name' => $n, 'price' => $price, 'cost' => 5, 'cycle' => 'شهري', 'currency' => 'د.ك', 'status' => $st]);
            PricingPlan::create(['name' => str_replace('خدمة', 'باقة', $n), 'price' => 1, 'unit_cost' => 2, 'currency' => 'د.ك', 'cycle' => 'شهري', 'status' => $st]);
        }
        Contract::create(['title' => 'عقد', 'type' => 'عقد عميل', 'status' => 'ساري', 'value' => 913427, 'currency' => 'د.ك', 'service_id' => $s['خدمة قائمة']->id]);
        $see = fn (array $hide) => $this->seenBy($this->reader($hide, ['finAnalytics']), '/service-costs');

        $this->assertShows($see([]), ['خدمة مغلقة'], ['خدمة قائمة', '52,413.0 د.ك</b>إيراد شهري مكافئ', '913,427.0']);
        $this->assertShows($see(['services' => ['status']]), ['52,413.0 د.ك</b>إيراد شهري مكافئ', '83,432'], ['خدمة قائمة', 'خدمة مغلقة', 'محجوب عن دورك</b>إيراد شهري مكافئ'], 'الحالة:');
        $this->assertShows($see([]), ['باقة مغلقة'], ['باقة قائمة', '1 تبيع بأقل من كلفتها']);
        $this->assertShows($see(['plans' => ['status']]), ['تبيع بأقل من كلفتها'], ['باقة قائمة', 'باقة مغلقة'], 'حالةُ الباقة:');
        $this->assertShows($see(['services' => ['cycle']]), ['913,427', '52,413.0 د.ك</b>'], ['الإيراد الشهري المتكرر محجوب عن دورك'], 'الدورة:');
    }

    public function test_a_recommendation_built_on_a_hidden_field_is_named_not_told(): void
    {
        $this->scene();
        Service::create(['name' => 'خدمة خاسرة', 'price' => 10, 'cost' => 90, 'cycle' => 'شهري', 'currency' => 'د.ك', 'status' => 'نشطة']);
        $texts = function (array $hide): array {
            \Illuminate\Support\Facades\Cache::flush();
            $this->actingAs($this->reader($hide, ['finAnalytics', 'opsAnalytics', 'monitor']));
            $r = Recommendations::build();

            return [json_encode($r['items'] ?? $r, JSON_UNESCAPED_UNICODE), $r['masked'] ?? []];
        };
        [$all, $none] = $texts([]);
        $this->assertStringContainsString('مستحق متأخر', $all);
        $this->assertStringContainsString('خدمة تبيع بخسارة', $all);
        $this->assertSame([], $none);
        [$left, $masked] = $texts(['fin' => ['paid'], 'services' => ['cost']]);
        $this->assertStringNotContainsString('مستحق متأخر', $left);
        $this->assertStringNotContainsString('خدمة تبيع بخسارة', $left);
        $this->assertContains('مستحق متأخر', $masked);
        $this->assertContains('خدمة تبيع بخسارة', $masked);
        $this->assertShows($this->seenBy($this->reader(['fin' => ['paid'], 'services' => ['cost']], ['finAnalytics', 'opsAnalytics', 'monitor']), '/recommendations'), [], ['تنبيهات لا تظهر لك لأن أصلها محجوب عن دورك']);
    }

    public function test_the_morning_page_and_the_inbox_do_not_print_what_is_left_to_pay(): void
    {
        $this->scene();
        $this->assertShows($this->seenBy($this->owner, '/morning'), [], ['متبقٍ 548,231']);
        $this->assertShows($this->seenBy($this->reader(['fin' => ['paid']]), '/morning'), ['548,231', '648,231'], ['المتبقّي محجوب عن دورك']);
        $this->assertShows($this->seenBy($this->reader(['fin' => ['due']]), '/morning'), ['متبقٍ'], ['لا تظهر لك لأن أصلها محجوب عن دورك: مستحقات خلال أسبوع، بعض المواعيد القريبة.']);
        // ظهورُ تذكرةٍ في «تجاوزت الاتفاقية» يقول أولويّتَها وحالتَها
        $t = Ticket::create(['subject' => 'تذكرة الصباح', 'priority' => 'عاجلة', 'status' => 'جديدة', 'assignee_id' => $this->owner->id]);
        $t->forceFill(['created_at' => now()->subDays(9)])->saveQuietly();
        $this->assertShows($this->seenBy($this->owner, '/morning'), [], ['تذكرة الصباح', 'تجاوزت أول رد']);
        $this->assertShows($this->seenBy($this->reader(['tickets' => ['priority']]), '/morning'), ['تذكرة الصباح'], ['لا تظهر لك لأن أصلها محجوب عن دورك: تذاكر تجاوزت الاتفاقية.']);
    }

    /** تطبيقٌ حُجبت تذاكرُه وأعطالُه لا يُقال له «لا أعطال» */
    public function test_the_app_center_does_not_call_a_hidden_list_empty(): void
    {
        $p = $this->scene();
        $app = Application::create(['name' => 'تطبيق', 'project_id' => $p->id, 'rating' => 4.7, 'downloads' => 648231, 'status' => 'منشور']);
        Ticket::create(['subject' => 'تذكرة التطبيق', 'app_id' => $app->id, 'priority' => 'عاجلة', 'status' => 'جديدة']);
        $this->assertShows($this->seenBy($this->owner, "/app/{$app->id}"), [], ['تذكرة التطبيق', '648,231']);
        $html = $this->seenBy($this->reader(['tickets' => ['appId'], 'apps' => ['downloads', 'rating']]), "/app/{$app->id}");
        $this->assertShows($html, ['تذكرة التطبيق', '648,231'], ['محجوب']);
    }
}
