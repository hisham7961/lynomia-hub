<?php

namespace Tests\Feature\Law;

use App\Models\HubNotification;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Law\EntityScope;
use App\Support\Law\LawDates;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** مواعيدُ الملف القانوني في محرك الالتزامات: تنبيهٌ واحدٌ لصاحبه، يُغلق بزواله، ولا يصل إلى من لا يقرأ ما فيه */
class LawWatchTest extends TestCase
{
    use LawFixture;

    private const M = ['matrix' => ['cases' => ['v' => 1, 'e' => 1], 'letters' => ['v' => 1, 'e' => 1]]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootLaw();
    }

    private function run_(): void
    {
        $this->artisan('hub:compliance-watch')->assertSuccessful();
    }

    /** @return list<string> */
    private function open(string $part): array
    {
        return DB::table('alert_instances')->where('domain', 'law.' . $part)->where('status', '!=', 'resolved')->orderBy('id')->pluck('title')->all();
    }

    /** @return list<string> */
    private function told(User $u): array
    {
        return HubNotification::where('user_id', $u->id)->where('kind', 'alert')->orderBy('created_at')->orderBy('id')->pluck('text')->all();
    }

    public function test_a_hearing_is_said_once_before_it_and_once_after_and_stops_when_the_case_ends(): void
    {
        $u = $this->person(self::READ, null, self::M);
        $else = $this->person(self::READ, null, self::M);
        $far = $this->person(self::READ, [$this->sister->id], self::M);
        $none = $this->person(self::READ);
        $c = $this->lawsuit(['next_hearing' => '2027-03-20', 'owner_id' => $u->id]);
        $this->lawsuit(['title' => 'بعيدةُ الجلسة', 'next_hearing' => '2027-06-01', 'owner_id' => $u->id]);
        for ($i = 0; $i < 3; $i++) $this->run_();
        $this->assertSame(['يقترب: نزاعُ توريدٍ مع المورّد'], $this->open('cases'));
        $this->assertCount(1, $this->told($u));
        $this->assertStringContainsString('الجلسة القادمة 2027-03-20', $this->told($u)[0]);
        foreach ([$else, $far, $none] as $x) $this->assertSame([], $this->told($x), 'لصاحبها وحدَه');

        $this->travelTo('2027-03-22 09:00');
        $this->run_();
        $this->assertSame(['فات موعدُه: نزاعُ توريدٍ مع المورّد'], $this->open('cases'));
        $this->assertStringContainsString('مضى يومُ الجلسة ولم يُكتب ما بعدها', $this->told($u)[1]);

        $c->update(['status' => 'مسحوبة']);
        $this->run_();
        $this->assertSame([], $this->open('cases'));
        $this->assertCount(2, $this->told($u), 'والزوالُ لا يرنّ');
    }

    /** جلسةٌ بعد جلسة: لكلِّ موعدٍ تنبيهُه، ولو حُدّدت الثانيةُ في أسبوع الأولى. والقضيةُ التي أُعيد فتحُها يعود تنبيهُها ولا يتكرّر */
    public function test_every_new_day_is_told_and_a_case_opened_again_is_watched_again(): void
    {
        $u = $this->person(self::READ, null, self::M);
        $c = $this->lawsuit(['next_hearing' => '2027-03-12', 'owner_id' => $u->id]);
        $this->run_();
        $c->update(['next_hearing' => '2027-03-16']);
        $this->travel(1)->minutes();   // لكلِّ إشعارٍ وقتُه
        for ($i = 0; $i < 2; $i++) $this->run_();
        $this->assertCount(1, $this->open('cases'), 'القديمُ أُغلق');
        $this->assertCount(2, $this->told($u));
        $this->assertStringContainsString('2027-03-16', $this->told($u)[1]);

        $c->update(['status' => 'مسحوبة']);
        $this->run_();
        $this->assertSame([], $this->open('cases'));
        $c->update(['status' => 'قيد النظر']);
        for ($i = 0; $i < 2; $i++) $this->run_();
        $this->assertCount(1, $this->open('cases'), 'عاد');
        $this->assertCount(2, $this->told($u), 'وعودتُه في أسبوعها وقوعٌ واحد');
        $c->delete();
        $this->run_();
        $this->assertSame([], $this->open('cases'), 'والمحذوفةُ لا موعدَ لها');
    }

    /** من حُجبت عنه حالُ القضية لا يصل إليه تنبيهُها وإن كان صاحبَها، ويصل إلى من يعدّلها */
    public function test_an_owner_without_the_state_is_not_told(): void
    {
        $blind = $this->person(self::READ, null, self::M + ['field_rules' => ['cases' => ['status' => 'hide']]]);
        $this->lawsuit(['next_hearing' => '2027-03-12', 'owner_id' => $blind->id]);
        $u = $this->person(self::READ, null, self::M);
        $this->run_();
        $this->assertSame([], $this->told($blind));
        $this->assertCount(1, $this->told($u));
        $this->assertSame([], LawDates::due($blind, null));
    }

    public function test_a_letter_waits_until_a_reply_is_sent(): void
    {
        $u = $this->person(self::READ, null, self::M);
        $in = LegalLetter::query()->create(['title' => 'إشعارُ تفتيش', 'company_id' => $this->co->id, 'direction' => 'واردة', 'authority' => 'وزارة التجارة', 'ref_no' => '77', 'letter_on' => '2027-03-01', 'handed_on' => '2027-03-02', 'reply_by' => '2027-03-14', 'status' => 'مستلمة']);
        $this->run_();
        $this->assertSame(['يقترب موعدُ الردّ: إشعارُ تفتيش'], $this->open('letters'));
        $this->assertCount(1, $this->told($u), 'بلا صاحبٍ فلمن يعدّل المراسلات');
        LegalLetter::query()->create(['title' => 'ردُّنا', 'company_id' => $this->co->id, 'direction' => 'صادرة', 'authority' => 'وزارة التجارة', 'answers_id' => $in->id, 'handed_on' => '2027-03-10', 'proof' => 'قيد 12', 'status' => 'مرسلة']);
        $this->run_();
        $this->assertSame([], $this->open('letters'));
    }

    /** اسمُ القضية محجوبٌ عن دوره، أو أُطفئت القدرة، أو لا يقرأ الوحدة: لا يصل إليه، ولا يُقال له كم هي */
    public function test_nothing_reaches_who_may_not_read_it(): void
    {
        $blind = $this->person(self::READ, null, self::M + ['field_rules' => ['cases' => ['title' => 'hide']]]);
        $owns = $this->lawsuit(['next_hearing' => '2027-03-12', 'owner_id' => $blind->id]);
        $letters = $this->person(self::READ, null, ['matrix' => ['letters' => ['v' => 1, 'e' => 1]]]);
        for ($i = 0; $i < 12; $i++) $this->lawsuit(['title' => "نزاع $i", 'next_hearing' => '2027-03-12']);
        $this->run_();
        $this->assertCount(10, $this->open('cases'), 'عشرةٌ على الأكثر، وآخرُها يعدّ البقيّة');
        $this->assertSame([], $this->told($letters));
        $this->assertSame([], preg_grep('/نزاع/u', $this->told($blind)), 'عنوانُها محجوبٌ عنه وإن كان صاحبَها');
        $this->assertSame(0, AlertFindings::visible(DB::table('alert_instances')->where('domain', 'law.cases'), $letters)->count());
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'إطفاء');
        $this->run_();
        $this->assertSame([], $this->open('cases'));
        $this->assertNotNull($owns->fresh());
    }

    /** نهايةُ ولاية مدير: لمن يقرأ الخاصّ، مرّةً واحدةً وإن كان للكيان شركتان، ولا يبقى اسمُه بعد سحب الإذن */
    public function test_the_end_of_a_term_reaches_who_reads_the_private_part_once(): void
    {
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->linked($e, $this->sister);
        $this->fact($e, 'director', ['name' => 'سالم المدير', 'term_ends_on' => '2027-04-15']);
        $both = $this->person(self::WRITE, [$this->co->id, $this->sister->id]);
        $sister = $this->person(self::WRITE, [$this->sister->id]);
        $reader = $this->person(self::READ, [$this->co->id, $this->sister->id]);
        $this->run_();
        $this->run_();
        $this->assertCount(1, $this->told($both), 'شركتان وتنبيهٌ واحد');
        $this->assertCount(1, $this->told($sister), 'ومن له إحداهما لا يفوته');
        $this->assertCount(1, $this->told($this->owner));
        $this->assertStringContainsString('ولاية سالم المدير', $this->told($both)[0]);
        $this->assertSame([], $this->told($reader));
        $this->assertSame(0, AlertFindings::visible(DB::table('alert_instances')->where('domain', 'law.terms'), $reader)->count());
        $this->assertSame(1, AlertFindings::visible(DB::table('alert_instances')->where('domain', 'law.terms'), $sister)->count());

        $n = HubNotification::where('user_id', $both->id)->where('kind', 'alert')->sole();
        $this->assertStringContainsString('سالم المدير', hub_notification_text($both, $n));
        $at = '/api/mobile/v1/notifications';
        $this->assertStringContainsString('سالم المدير', $this->words($this->phone($both)->getJson($at)->assertOk()->assertJsonFragment(['name' => 'law_entity', 'params' => ['id' => (string) $e->id]])));
        $both->role->update(['matrix' => ['companies' => self::READ]]);
        $this->assertStringNotContainsString('سالم المدير', hub_notification_text($both->fresh(), $n));
        $this->assertStringNotContainsString('سالم المدير', $this->words($this->phone($both->fresh())->getJson($at)->assertOk()->assertJsonCount(1, 'data.notifications')));
    }

    /** حيث لا أحدَ يصل الكيانَ إلا بالشركة الأخرى لا يُكتب تنبيهٌ ثانٍ */
    public function test_one_row_for_the_term_when_one_company_covers_every_reader(): void
    {
        $e = $this->entity();
        foreach ([$this->co, $this->sister] as $c) $this->linked($e, $c);
        $this->fact($e, 'director', ['name' => 'سالم المدير', 'term_ends_on' => '2027-03-01']);
        $this->run_();
        $this->assertCount(1, $this->open('terms'));
        $this->assertStringStartsWith('انتهت: ', $this->open('terms')[0]);
    }

    /** لوحةُ الالتزامات تجمعها مع غيرها، كما يقرؤها كلُّ حساب، ولا تدخل عدَّ ما له دليل */
    public function test_the_board_shows_them_to_who_reads_them(): void
    {
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, (string) $this->co->id, true, 'تجربة');
        $this->lawsuit(['next_hearing' => '2027-03-12']);
        $e = $this->entity();
        $this->linked($e, $this->co);
        $this->fact($e, 'director', ['name' => 'سالم المدير', 'term_ends_on' => '2027-03-05']);
        $m = ['matrix' => ['compliance' => ['v' => 1], 'cases' => ['v' => 1]]];
        [$reads, $private, $none] = [$this->person(self::READ, null, $m), $this->person(self::WRITE, null, $m), $this->person(['v' => 1], null, ['matrix' => ['compliance' => ['v' => 1]]])];
        $at = fn (array $q = []) => route('compliance.board', ['company' => $this->co->id] + $q);
        $this->actingAs($reads)->get($at())->assertOk()->assertSee('نزاعُ توريدٍ مع المورّد')->assertDontSee('سالم المدير')->assertDontSee('جهّز ما يلزم لها');
        $this->actingAs($private)->get($at())->assertOk()->assertSee('ولاية سالم المدير')->assertSee('اكتب تجديدَها أو من بعده');
        $this->get($at(['tab' => 'duties']))->assertOk()->assertSee('وممّا في الملف القانوني')->assertSee('لا التزاماتٍ مسجَّلةٌ لهذه الشركة');
        $this->actingAs($none)->get($at())->assertOk()->assertDontSee('نزاعُ توريدٍ مع المورّد')->assertDontSee('سالم المدير');
        $this->phone($private)->getJson('/api/mobile/v1/ops/compliance?company=' . $this->co->id)->assertOk()->assertJsonPath('data.week', [])->assertJsonPath('data.count', 0);
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'إطفاء');
        $this->actingAs($private)->get($at())->assertOk()->assertDontSee('نزاعُ توريدٍ مع المورّد')->assertDontSee('سالم المدير');
        $this->assertSame([], LawDates::due($private, [(string) $this->co->id]));
    }
}
