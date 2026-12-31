<?php

namespace Tests\Feature\AiHub;

use App\Models\AiProfile;
use App\Models\Company;
use App\Models\ErrorEvent;
use App\Models\KpiDef;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Brain\Brain;
use App\Support\Ai\Brief\RequestEstimator;
use App\Support\Ai\Dev\ErrorTriage;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Kpi\KpiInsights;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\OutboundPolicy;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\LiteLlmFixtures;

/**
 * (C-013) رقمُ شخصٍ في نصٍّ «سري» يرفعه إلى «مقيد»، حيث يُفتح النداء لا في كلِّ ميزة. ومن ينتظر الجوابَ يُقال له، والجولةُ التي
 * لا ينتظرها أحدٌ تُرسَل بلا الرقم فلا يحبس تقريرٌ واحدٌ تقاريرَ الفريق.
 */
class PersonalNumbersTest extends AiGuardCase
{
    private const SAID = 'سأتصل غداً بالعميل على هاتفه 0551234567 لإنهاء الربط';

    private function limit(string $level): void
    {
        $this->ceiling($this->first, $level);
        $this->ceiling($this->second, $level);
    }

    private function round(int $calls = 6): GovernedCompletion
    {
        $gov = GovernedCompletion::authorize(null, $this->profile, 'audit', 'corr-round')['gov'];

        return GovernedCompletion::open($this->profile, $gov, ['feature' => 'audit', 'max_calls' => $calls, 'max_output' => 200, 'in_tokens' => 50, 'unattended' => true]);
    }

    private function hidden(): int
    {
        return DB::table('audits')->where('action', OutboundPolicy::HID)->count();
    }

    public function test_جولةٌ_لا_ينتظرها_أحدٌ_تخرج_بلا_الرقم_ويعود_في_ردّها(): void
    {
        $this->limit(C::CONFIDENTIAL);
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"what":"الاتصال على [[T1]]"}', LiteLlmFixtures::usage())));
        $gc = $this->round();
        $r = $this->say($gc, self::SAID, C::CONFIDENTIAL);

        $this->assertTrue($r['ok'], (string) ($r['code'] ?? ''));
        $out = (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('0551234567', $out);
        $this->assertStringContainsString('على هاتفه [[T1]] لإنهاء الربط', $out, 'والباقي كما هو');
        $this->assertStringContainsString('الاتصال على 0551234567', (string) json_encode($r['data'], JSON_UNESCAPED_UNICODE), 'ولا ترى الميزةُ رمزاً');

        $this->assertTrue($this->say($gc, 'ثم هاتفُ المورّد 0557654321', C::CONFIDENTIAL)['ok']);
        $this->assertStringNotContainsString('0557654321', (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $this->hidden(), 'قيدٌ واحدٌ للجولة');
        $row = (string) DB::table('audits')->where('action', OutboundPolicy::HID)->value('after');
        $this->assertStringNotContainsString('0551234567', $row, 'القيدُ بلا الرقم');
    }

    public function test_وما_ينتظره_إنسانٌ_يُردّ_قبل_الاتصال_ولا_يوقف_ما_بعده(): void
    {
        $this->limit(C::CONFIDENTIAL);
        $gc = $this->trip('audit', 9);

        $this->assertSame(AskFailures::ABOVE_CEILING, $this->say($gc, self::SAID, C::CONFIDENTIAL)['code']);
        $this->assertSame([], $this->sent);
        $this->assertFalse($gc->stopsBatch(AskFailures::ABOVE_CEILING), 'هذا البندُ وحدَه فيه الرقم');
        $this->assertTrue($this->say($gc, 'أنهيت الربط', C::CONFIDENTIAL)['ok']);
        $this->assertSame(0, $this->hidden());
    }

    public function test_ومزوّدٌ_يحمل_المقيدَ_يُختار_ولا_يُخفى_شيء(): void
    {
        $this->ceiling($this->first, C::CONFIDENTIAL);
        foreach (['round', 'trip'] as $i => $how) {
            $gc = $how === 'round' ? $this->round() : $this->trip('audit');
            $this->assertTrue($this->say($gc, self::SAID, C::CONFIDENTIAL)['ok']);
            $this->assertSame('hub-second', $this->sent[$i]['model']);
            $this->assertStringContainsString('0551234567', (string) json_encode($this->sent[$i]));
        }
        $this->assertSame(0, $this->hidden());
    }

    /** الافتراض: لا سقفَ مكتوباً، فلا يتغيّر حرفٌ ولا مزوّد */
    public function test_بلا_سقفٍ_لا_يتغيّر_شيء(): void
    {
        foreach ([$this->round(), $this->trip('audit')] as $i => $gc) {
            $this->assertTrue($this->say($gc, self::SAID, C::CONFIDENTIAL)['ok']);
            $this->assertSame(['hub-first', self::SAID], [$this->sent[$i]['model'], $this->sent[$i]['messages'][0]['content']]);
        }
        $this->assertSame(0, DB::table('audits')->whereIn('action', [OutboundPolicy::HID, OutboundPolicy::REFUSED])->count());
    }

    /** إخفاءُ الرقم لا يُنزل ما هو مقيدٌ بغيره: راتبٌ ومعه هاتف */
    public function test_الإخفاءُ_لا_يُنزل_ما_أُعلن_مقيداً(): void
    {
        $this->limit(C::CONFIDENTIAL);
        $this->assertSame(AskFailures::ABOVE_CEILING, $this->say($this->round(), self::SAID, C::RESTRICTED)['code']);
        $this->assertSame([], $this->sent);
        $this->assertSame(0, $this->hidden(), 'لم يخرج شيءٌ فلا يُقيَّد أنه أُخفي');
    }

    /** وقيمةُ حقلِ مستندٍ أو باركود ليست هاتفاً مهما كان شكلُها */
    public function test_رقمُ_مستندٍ_في_حقله_ليس_رقمَ_شخص(): void
    {
        $personal = fn (array $row) => Sensitivity::anyPersonal([['role' => 'tool', 'tool_call_id' => 'call_99887766', 'content' => (string) json_encode($row, JSON_UNESCAPED_UNICODE)]]);
        foreach ([['barcode' => '6281234567890'], ['sku' => '99887766'], ['no' => '99887766'], ['doc_no' => '99887766'], ['id' => '99887766'], ['total' => '99887766.500'], ['due' => '20261230'],
            ['item' => 'عطر العود (62812345)'], ['item' => 'شاشة 24" (6281-2345)'], ['account' => '40010001 مبيعات']] as $row) $this->assertFalse($personal($row), (string) json_encode($row));
        foreach ([['civilId' => '288010112345'], ['name' => 'سالم 99887766'], ['body' => 'اتصل على 99887766'], ['notes' => '99887766'], ['شيءٌ لا نعرفه' => '99887766'],
            // والحقلُ نفسُه إن حمل غيرَ رمزه
            ['item' => 'خالد 99887766'], ['item' => 'خالد (+965 99887766)'], ['account' => '123456789012'], ['account' => 'KW81CBKU0000000000001234560101'], ['account' => 'KW81CBKU0000000000001234560101 خالد'], ['account' => 'خالد 99887766'], ['label' => 'خالد (99887766)']] as $row) $this->assertTrue($personal($row), (string) json_encode($row, JSON_UNESCAPED_UNICODE));
        $this->assertFalse(Sensitivity::anyPersonal([['role' => 'user', 'content' => [['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,99887766' . str_repeat('1234567890', 9)]]]]]), 'ملفٌّ مرمّزٌ لا يُقرأ رقماً');
    }

    // ── أصنافٌ درجتُها ممّا قرأته ──

    /** استعلامٌ سقط وفيه راتبٌ أو جدولٌ لا وحدةَ له: أثرُ الخطأ يحمل قيمَه */
    public function test_أثرُ_خطأٍ_فيه_راتبٌ_درجتُه_درجةُ_الراتب(): void
    {
        $this->limit(C::CONFIDENTIAL);
        $explain = function (string $message, bool $alone = true): bool {
            Cache::flush();
            if ($alone) ErrorEvent::query()->delete();
            $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"items":[{"title":"خطأ"}]}', LiteLlmFixtures::usage())));
            ErrorTriage::explain($this->owner, ErrorEvent::create(['hash' => sha1($message), 'kind' => 'server', 'message' => $message, 'file' => base_path('app/Support/Ai/Ask/AskTools.php'), 'line' => 60, 'count' => 1, 'first_seen' => now(), 'last_seen' => now()]));

            return $this->sent !== [];
        };
        $this->hubSetting('dev.profile', 'general');

        foreach ([
            'SQLSTATE[HY000]: insert into `employees` (`name`, `salary`) values (سالم, 2375)',
            'SQLSTATE[HY000]: update "payroll_lines" set "net" = 2375',
            "SQLSTATE[HY000]: insert into `recurring_docs` (`name`, `cat`, `amount`) values (سالم, رواتب وأتعاب, 2375)",
        ] as $m) $this->assertFalse($explain($m), $m);
        foreach ([
            'Undefined array key "total"',
            'SQLSTATE[HY000]: select "title" from "projects" where "status" = x',
            "SQLSTATE[HY000]: insert into `recurring_docs` (`name`, `cat`, `amount`) values (الخوادم, استضافة وخدمات, 2375)",
            'SQLSTATE[HY000]: no such table: select * from "lost_table"',
        ] as $m) $this->assertTrue($explain($m), $m . ' ' . DB::table('audits')->orderByDesc('id')->value('after'));

        // والأخطاءُ الشقيقةُ تُرسل معه، فدرجتُها درجتُه
        $explain('SQLSTATE[HY000]: insert into `employees` (`name`, `salary`) values (سالم, 2375)');
        $this->assertFalse($explain('Undefined array key "total"', false));
    }

    /** مؤشّرُ الراتب يُسجَّل بسببه وحدَه، وما بعده يُقرأ */
    public function test_مؤشّرٌ_فوق_السقف_لا_يوقف_قراءةَ_غيره(): void
    {
        $this->hubSetting('ai.kpi_insights', '1');
        $this->hubSetting('reports.project_digest_profile', 'general');
        $this->limit(C::CONFIDENTIAL);
        DB::table('employees')->insert(['id' => (string) Str::uuid(), 'name' => 'سامر', 'salary' => 2375, 'created_at' => now(), 'updated_at' => now()]);
        $kpi = fn (string $name, int $sort, array $a) => KpiDef::create(['name' => $name, 'unit' => 'رقم', 'target' => 9000, 'good' => 'up', 'sort' => $sort, 'formula' => ['a' => $a + ['st' => null], 'combine' => 'none']]);
        $pay = $kpi('متوسط راتب', 0, ['agg' => 'avg', 'module' => 'hr', 'col' => 'salary']);
        $kpi('عدد المشاريع', 1, ['agg' => 'count', 'module' => 'projects', 'col' => null]);
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"explanation":"أقل من الهدف","actions":["راجع الخطة"],"target":null}', LiteLlmFixtures::usage())));

        $r = KpiInsights::run();
        $this->assertSame([1, 1, null], [$r['analysed'], $r['failed'], $r['code']]);
        $this->assertStringNotContainsString('2375', (string) json_encode($this->sent));
        $this->assertStringContainsString('عدد المشاريع', (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE));
        $this->assertSame(AskFailures::ABOVE_CEILING, DB::table('kpi_insights')->where('kpi_id', $pay->id)->value('error_code'));
    }

    /** راتبٌ في المصروف المتكرر لا يُفهرَس عند مزوّدٍ سقفُه سري، وجارُه يُفهرَس */
    public function test_سجلُّ_راتبٍ_لا_يُفهرَس_تحت_سقفٍ_سري(): void
    {
        $m = \App\Models\AiModel::create(['provider_id' => $this->first->id, 'litellm_model_name' => 'hub-embed', 'upstream_model' => 'fake/hub-embed', 'display_name' => 'hub-embed',
            'enabled' => true, 'health' => 'UNKNOWN', 'params' => [], 'limits' => [], 'capabilities' => ['embeddings' => ['v' => true, 'src' => 'litellm']],
            'pricing' => ['input_per_1k' => ['v' => 0.0001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach(AiProfile::query()->where('key', 'embedding')->firstOrFail(), $m);
        Settings::put('brain.enabled', '1', 'test');
        Settings::put('brain.scope', 'all', 'test');
        $this->answers(fn () => Http::response(['object' => 'list', 'model' => 'hub-embed', 'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3],
            'data' => array_map(fn ($i) => ['index' => $i, 'embedding' => [1.0, 0.1 * $i]], array_keys((array) (end($this->sent)['input'] ?? [])))]));
        $co = Company::create(['name_ar' => 'ألِف']);
        foreach (['رواتب وأتعاب' => 'راتبُ سالم المطيري', 'استضافة وخدمات' => 'استضافةُ الخوادم'] as $cat => $name) {
            DB::table('recurring_docs')->insert(['id' => (string) Str::uuid(), 'name' => $name, 'notes' => $name . ' كلَّ شهر', 'kind' => 'مصروف', 'cat' => $cat, 'amount' => 2375, 'currency' => 'KWD', 'cycle' => 'شهري', 'next' => '2027-01-25', 'status' => 'مفعّل', 'company_id' => $co->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->limit(C::CONFIDENTIAL);

        $r = Brain::index();
        $out = (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('استضافةُ الخوادم', $out);
        $this->assertStringNotContainsString('راتبُ سالم', $out);
        $this->assertNotSame([], preg_grep('/^recur\./', $r['withheld']), 'ويُقال ما تُرك');
        $this->assertSame(array_values(array_unique($r['withheld'])), $r['withheld']);

        $this->sent = [];
        $this->assertSame(0, Brain::index()['embedded']);
        $this->assertSame([], $this->sent, 'ولا يُعاد كلَّ جولة');
    }

    /** طلبٌ رُدّ قبل أن يُنادى أحدٌ لا يُحسب «قُدِّر» شهراً */
    public function test_طلبٌ_رُدّ_قبل_النداء_يُقدَّر_في_الجولة_التالية(): void
    {
        $this->hubSetting('ai.request_estimates', '1');
        $this->hubSetting('reports.project_digest_profile', 'general');
        $req = fn (array $c) => DB::table('internal_requests')->insert($c + ['id' => (string) Str::uuid(), 'req_type' => 'شراء', 'created_at' => now(), 'updated_at' => now()]);
        $req(['title' => 'شراء أجهزة للفريق', 'status' => 'منفَّذ', 'est_days' => 10]);
        $req(['title' => 'شراء خوادم إضافية', 'status' => 'جديد']);

        $this->limit(C::INTERNAL);
        $this->assertSame(AskFailures::ABOVE_CEILING, RequestEstimator::run()['code']);
        $this->assertSame([], $this->sent);
        $this->limit(C::CONFIDENTIAL);
        RequestEstimator::run();
        $this->assertCount(1, $this->sent, 'رُفع السقفُ فقُدِّر');
        RequestEstimator::run();
        $this->assertCount(1, $this->sent, 'ومن نودي له لا يُعاد');
    }
}
