<?php

namespace Tests\Feature\Review15;

use App\Models\AiModel;
use App\Models\AiProfile;
use App\Models\Company;
use App\Models\KpiDef;
use App\Models\Project;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Assist\DraftAssistant;
use App\Support\Ai\Brain\Brain;
use App\Support\Ai\FollowUp\CommitmentExtractor;
use App\Support\Ai\Kpi\KpiInsights;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Reports\ProjectReportDigest;
use App\Support\Ai\Routing\AiProfiles;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AiHub\AiGuardCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-013: الهاتفُ «مقيدٌ» في السؤال والبحث، ونفسُه في نصِّ سجلٍّ «سري». كلُّ مزوّدٍ هنا سقفُه «سري» */
class CeilingDoorsTest extends AiGuardCase
{
    private const PHONE = '0551234567';

    private const SAID = 'سأتصل غداً بالعميل على هاتفه 0551234567 لإنهاء ربط بوابة الدفع';

    private Company $co;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->co = Company::create(['name_ar' => 'ألِف']);
        $this->hubSetting('reports.project_digest_profile', 'general');
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer('{"items":[],"commitments":[]}', LiteLlmFixtures::usage())));
        $this->ceiling($this->first, C::CONFIDENTIAL);
        $this->ceiling($this->second, C::CONFIDENTIAL);
    }

    private function left(string $what = self::PHONE): bool
    {
        return str_contains((string) json_encode($this->sent, JSON_UNESCAPED_UNICODE), $what);
    }

    /** @param array<string, mixed> $cols */
    private function row(string $table, array $cols): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert($cols + ['id' => $id, 'company_id' => $this->co->id, 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);

        return $id;
    }

    private function embedder(): void
    {
        $m = AiModel::create(['provider_id' => $this->first->id, 'litellm_model_name' => 'hub-embed', 'upstream_model' => 'fake/hub-embed', 'display_name' => 'hub-embed',
            'enabled' => true, 'health' => 'UNKNOWN', 'params' => [], 'limits' => [], 'capabilities' => ['embeddings' => ['v' => true, 'src' => 'litellm']],
            'pricing' => ['input_per_1k' => ['v' => 0.0001, 'src' => 'litellm'], 'output_per_1k' => ['v' => 0, 'src' => 'litellm'], 'currency' => 'USD', 'unit' => 'per_1k_tokens']]);
        AiProfiles::attach(AiProfile::query()->where('key', 'embedding')->firstOrFail(), $m);
        Settings::put('brain.enabled', '1', 'test');
        Settings::put('brain.scope', 'all', 'test');
        $this->answers(fn ($req, $n) => Http::response(['object' => 'list', 'model' => 'hub-embed', 'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3],
            'data' => array_map(fn ($i) => ['index' => $i, 'embedding' => [1.0, 0.1 * $i]], array_keys((array) (end($this->sent)['input'] ?? [])))]));
    }

    public function test_الفهرسةُ_بالمعنى_ترسل_هاتفاً_في_متن_تذكرةٍ_إلى_مزوّدٍ_سقفُه_سري(): void
    {
        $this->embedder();
        $this->assertSame(AskFailures::ABOVE_CEILING, Brain::search($this->owner, 'صاحب الهاتف ' . self::PHONE)['code'], 'وفي البحث نفسِه يُردّ');
        $this->row('tickets', ['subject' => 'الفاتورة لا تُطبع', 'body' => 'اتصلوا بي على هاتفي ' . self::PHONE]);
        Brain::index();
        $this->assertFalse($this->left(), 'فُهرس عنده هاتفٌ مكتوبٌ في تذكرة');
    }

    public function test_مساعدُ_الصياغة_يرسل_هاتفاً_في_متن_تذكرةٍ_إلى_مزوّدٍ_سقفُه_سري(): void
    {
        $this->actingAs($this->owner);
        DraftAssistant::draft($this->owner, 'task', 'tickets', $this->row('tickets', ['subject' => 'الفاتورة لا تُطبع', 'body' => 'اتصلوا بي على هاتفي ' . self::PHONE]));
        $this->assertFalse($this->left(), 'خرج مع المسودة هاتفٌ مكتوبٌ في تذكرة');
    }

    public function test_متابعةُ_الالتزامات_ترسل_هاتفاً_في_تقريرٍ_يوميٍّ_إلى_مزوّدٍ_سقفُه_سري(): void
    {
        $this->hubSetting('followup.enabled', '1');
        $this->row('work_updates', ['done' => 'x', 'next' => self::SAID, 'created_by' => $this->employee->id, 'work_date' => now()->toDateString(), 'hours' => 4]);
        $gc = null;
        CommitmentExtractor::run($gc);
        $this->assertNotSame([], $this->sent, 'لم يُنادَ أحد');
        $this->assertFalse($this->left(), 'خرج هاتفُ عميلٍ من تقريرٍ يوميّ');
    }

    public function test_ملخّصُ_التقارير_يرسل_هاتفاً_في_تقريرٍ_يوميٍّ_إلى_مزوّدٍ_سقفُه_سري(): void
    {
        $this->hubSetting('reports.project_digest', '1');
        $p = Project::create(['name' => 'بوابة الدفع', 'company_id' => $this->co->id, 'status' => 'قيد التنفيذ']);
        $this->row('work_updates', ['done' => self::SAID, 'project_id' => $p->id, 'created_by' => $this->employee->id, 'work_date' => now()->toDateString(), 'hours' => 4]);
        $r = ProjectReportDigest::run(false, (string) $p->id);
        $this->assertNotSame([], $this->sent, 'لم يُنادَ أحد: ' . json_encode($r, JSON_UNESCAPED_UNICODE) . ' ' . ProjectReportDigest::whyNot());
        $this->assertFalse($this->left(), 'خرج هاتفُ عميلٍ من تقريرٍ يوميّ');
    }

    /** `hr.salary` «مقيد»، وقراءةُ المؤشّرات «داخلي» مهما كان حقلُ المؤشّر */
    public function test_مؤشّرُ_متوسط_الراتب_يبلغ_مزوّداً_سقفُه_داخلي(): void
    {
        $this->hubSetting('ai.kpi_insights', '1');
        $this->ceiling($this->first, C::INTERNAL);
        $this->ceiling($this->second, C::INTERNAL);
        $this->row('employees', ['name' => 'سامر الخطيب', 'salary' => 2375]);
        KpiDef::create(['name' => 'متوسط راتب فريق التصميم', 'unit' => 'د.ك', 'target' => 1000, 'good' => 'down', 'sort' => 0,
            'formula' => ['a' => ['agg' => 'avg', 'module' => 'hr', 'col' => 'salary', 'st' => null], 'combine' => 'none']]);
        KpiInsights::run();
        $this->assertFalse($this->left('2375'), 'الراتبُ نفسُه (موظفٌ واحد) عند مزوّدٍ لا يحمل إلا الداخليّ');
    }
}
