<?php

namespace Tests\Feature\Connect\Screen;

use App\Models\AuditEntry;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectBudget;
use App\Models\Connect\ConnectChange;
use App\Models\Connect\ConnectEvidence;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStorage;
use App\Models\Connect\ConnectStream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\LivesWithAnAccount;
use Tests\Concerns\PlaysReadings;
use Tests\TestCase;

/** حسابٌ يُربط من الشاشة خطوةً خطوةً حتى يُقرأ وحدَه، وما يُردّ في كلِّ خطوة، وأنّ السرّ يدخل ولا يعود. المزوّدُ مخترع. */
class AnAccountFromTheScreenTest extends TestCase
{
    use LivesWithAnAccount;
    use PlaysReadings;
    use RefreshDatabase;

    private const SECRET = 'shp_invented_screen_4f1c9b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openTheLife();
        $this->provider($this->shape('shape_shop'));
    }

    #[Test]
    public function an_account_is_connected_step_by_step_until_it_reads_by_itself(): void
    {
        $this->actingAs($this->owner)->get(route('connect.catalogue'))->assertOk()->assertSee('شوبيفاي')->assertSee('ماي فاتورة')->assertSee('جُرّب على ردود مُختلقة');
        $this->get(route('connect.provider', 'shape_shop'))->assertOk()->assertSee('اسم المتجر')->assertSee('الإعدادات، التطبيقات، تطبيق خاص بصلاحيتي القراءة فقط.')->assertSee('read_orders')->assertSee('تكلفة البضاعة')->assertSee('طلبات المتجر');

        // اسمٌ بلا حقله: يُحفظ ولا يكتمل، والصفحةُ تقف عند ما ينقص
        $this->post(route('connect.account.store'), ['company' => $this->ours->id, 'provider' => 'shape_shop', 'name' => 'متجرنا'])->assertRedirect();
        $account = ConnectAccount::query()->sole();
        self::assertSame(ConnectAccount::DRAFT, $account->state);
        $page = route('connect.account', $account->id);
        $this->get($page)->assertOk()->assertSee('سمِّ الحساب')->assertSee('id="f-settings.shop"', false)->assertDontSee('أكّد هويتك لتكتب المفتاح');

        // حقلٌ لا يصحّ يعود مكتوباً ومعه ما ينقصه
        $this->from($page)->post(route('connect.account.change', $account->id), ['name' => 'متجرنا', 'settings' => ['shop' => 'my shop'], 'seen' => $this->lock($account)])->assertRedirect($page)->assertSessionHasErrors('settings.shop');
        $this->get($page)->assertSee('value="my shop"', false)->assertSee('#f-settings.shop', false);
        $this->from($page)->post(route('connect.account.change', $account->id), ['name' => 'متجرنا', 'settings' => ['shop' => 'my-shop'], 'seen' => $this->lock($account)])->assertRedirect($page)->assertSessionHasNoErrors();
        self::assertSame(ConnectAccount::VALIDATED, $this->again($account)->state);

        // حقلُ المفتاح لا يظهر قبل تأكيد الهويّة
        $this->get($page)->assertSee('أكّد هويتك لتكتب المفتاح')->assertDontSee('name="secrets[token]"', false);
        $this->confirmed()->get($page)->assertSee('name="secrets[token]"', false)->assertSee('يبدأ بـ shp_.');
        $this->from($page)->post(route('connect.account.right', $account->id), ['secrets' => ['token' => self::SECRET], 'ends_on' => '2027-02-01', 'seen' => $this->lock($account)])->assertRedirect($page)->assertSessionHas('ok');
        self::assertSame(ConnectAccount::AUTHORISED, $this->again($account)->state);
        self::assertSame('2027-02-01', ConnectSecret::query()->sole()->ends_at->setTimezone('Asia/Kuwait')->toDateString());
        self::assertSame([], $this->sent, 'إلى هنا لم يُسأل المزوّدُ شيئاً');
        $this->get($page)->assertSee('انظر ما في الحساب')->assertSee('محفوظ')->assertDontSee(self::SECRET);

        $this->from($page)->post(route('connect.account.look', $account->id))->assertRedirect($page)->assertSessionHas('ok');
        $source = ConnectSource::query()->sole();
        $this->get($page)->assertSee('حدد لمن كل مصدر')->assertSee(route('connect.source.give', $source->id));
        $this->post(route('connect.source.give', $source->id), ['company' => $this->ours->id, 'zone' => 'Asia/Kuwait', 'of' => $source->id])->assertRedirect(route('connect.source', $source->id));

        // صفحةٌ واحدةٌ تُعرض في الجواب نفسِه ولا تُحفظ، والمالكُ يقرأ صفوفَها ويؤكّدها باسمه
        $tried = $this->post(route('connect.account.test', $account->id))->assertOk()->assertSee('طلبات المتجر')->assertSee('أؤكد أنها صحيحة')->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame(0, DB::table('fabric_orders')->where('company_id', $this->ours->id)->count());
        $change = ConnectChange::query()->where('what', 'tested')->sole();
        self::assertStringContainsString('name="change" value="'.$change->id.'"', $tried->getContent());
        $this->post(route('connect.account.confirm', $account->id), ['change' => $change->id])->assertRedirect($page)->assertSessionHas('ok');
        self::assertSame((string) $this->owner->id, ConnectEvidence::query()->sole()->confirmed_by);
        $this->get($page)->assertSee('اختر ما يُقرأ');

        // يُختار ما يُقرأ من صفحة المصدر دفعةً واحدة، بموعده المعتاد
        $this->get(route('connect.source', $source->id))->assertOk()->assertSee('name="datasets[]"', false)->assertSee('ابدأ بقراءتها');
        $this->post(route('connect.source.choose', $source->id), ['datasets' => ['orders', 'returns'], 'from' => '2020-01-01'])->assertRedirect()->assertSessionHas('ok');
        self::assertSame(['orders' => 60, 'returns' => 1_440], ConnectStream::query()->where('is_on', true)->pluck('every_minutes', 'dataset')->sortKeys()->all());
        $this->from($page)->post(route('connect.account.act', $account->id), ['do' => 'activate', 'seen' => $this->lock($account)])->assertRedirect($page)->assertSessionHas('ok');
        self::assertSame(ConnectAccount::ACTIVE, $this->again($account)->state);

        // ومن هنا يعمل وحدَه
        foreach (range(1, 6) as $_) {
            $this->artisan('hub:connect')->assertSuccessful();
            $this->travel(2)->minutes();
        }
        self::assertGreaterThan(0, DB::table('fabric_orders')->where('company_id', $this->ours->id)->count());
        $this->get($page)->assertSee('كيف يُقرأ')->assertDontSee('الطريق إلى أن يُقرأ');
        $this->get(route('connect.source', $source->id))->assertSee('القراءات الأخيرة')->assertSee('مكتملة');
        self::assertSame([true], AuditEntry::query()->where('company_id', $this->ours->id)->where('action', 'like', '%مصدر%')->pluck('user_id')->map(fn (?string $id): bool => $id === (string) $this->owner->id)->unique()->values()->all());
    }

    /** لا حرفَ منه في صفحةٍ ولا جلسةٍ ولا سجلّ ولا رسالة: لا وهو يُقبل، ولا وهو يُردّ */
    #[Test]
    public function a_secret_goes_in_and_comes_back_nowhere(): void
    {
        [$account] = $this->shopThatIsRead();
        $page = route('connect.account', $account->id);
        $this->actingAs($this->insider)->confirmed();
        $log = storage_path('logs/laravel.log');
        $before = is_file($log) ? filesize($log) : 0;

        // يُردّ لأنّ الصفحة قديمة، ثمّ لأنّ حقلاً لا يصحّ، ثمّ لأنّ اليوم مضى
        foreach ([
            ['secrets' => ['token' => self::SECRET], 'seen' => 0],
            ['secrets' => ['token' => self::SECRET.' شيء'], 'seen' => $this->lock($account)],
            ['secrets' => ['token' => self::SECRET, 'other' => self::SECRET], 'seen' => $this->lock($account)],
            ['secrets' => ['token' => self::SECRET], 'ends_on' => '2020-01-01', 'seen' => $this->lock($account)],
        ] as $wrong) {
            $answer = $this->from($page)->post(route('connect.account.right', $account->id), $wrong)->assertRedirect($page);
            $this->assertNowhere($answer);
            $this->assertNowhere($this->get($page)->assertOk());
        }
        self::assertSame(1, ConnectSecret::query()->whereNull('ended_at')->count(), 'لم يتغيّر شيء');

        // ويومٌ ليس يوماً يُردّ بلا جلسة
        $this->assertNowhere($this->from($page)->post(route('connect.account.right', $account->id), ['secrets' => ['token' => self::SECRET], 'ends_on' => 'غداً', 'seen' => $this->lock($account)])->assertStatus(422));

        // ويُقبل مكان القديم فتُقرأ به صفحة
        $this->assertNowhere($this->from($page)->post(route('connect.account.right', $account->id), ['secrets' => ['token' => self::SECRET], 'seen' => $this->lock($account)])->assertOk());
        self::assertSame(self::SECRET, ConnectSecret::query()->whereNull('ended_at')->sole()->sealed);
        $this->assertNowhere($this->get($page)->assertOk()->assertSee('محفوظ'));
        self::assertStringNotContainsString(self::SECRET, (string) json_encode([DB::table('connect_secrets')->get(), DB::table('connect_changes')->get(), DB::table('audits')->get(), DB::table('notifications_hub')->get()]));
        clearstatcache();
        if (is_file($log)) self::assertStringNotContainsString(self::SECRET, (string) file_get_contents($log, offset: $before));
    }

    /** صفوفُ المتجر لمن يقرأ مجالَها. ومن يدير الحسابَ وحدَه يعرف أنّها جاءت ولا يراها، فلا يؤكّدها */
    #[Test]
    public function whoever_manages_an_account_does_not_read_its_rows_by_trying_it(): void
    {
        [$account] = $this->shopThatIsRead();
        $rows = $this->actingAs($this->owner)->post(route('connect.account.test', $account->id))->assertOk()->assertSee('الصفوف كما فُهمت')->getContent();
        preg_match('/<summary><bdi dir="ltr">([^<]+)</', $rows, $met);
        $key = $met[1];

        $this->actingAs($this->onlyConnects())->post(route('connect.account.test', $account->id))->assertOk()->assertSee('لا تُعرض عليك الصفوف')->assertDontSee('الصفوف كما فُهمت')->assertDontSee(">{$key}<", false)->assertDontSee('أؤكد أنها صحيحة');
        $change = ConnectChange::query()->where('what', 'tested')->latest('id')->firstOrFail();
        $this->post(route('connect.account.confirm', $account->id), ['change' => $change->id])->assertRedirect()->assertSessionHas('err');
        self::assertSame(0, ConnectEvidence::query()->count());
    }

    /** ما يقوله المزوّدُ حين لا يجيب يُقال جملةً في الصفحة نفسِها، ولا يُكسر شيء */
    #[Test]
    public function what_goes_wrong_at_the_provider_is_said_in_words_on_the_same_page(): void
    {
        [$account] = $this->shopThatIsRead();
        $page = route('connect.account', $account->id);
        $this->provider($this->shape('shape_shop'), ['probe' => [Http::response('down', 503)], 'orders' => [Http::response(['errors' => ['code' => 'token_revoked']])]]);
        $this->actingAs($this->insider)->from($page)->post(route('connect.account.test', $account->id))->assertRedirect($page)->assertSessionHas('err');
        $said = (string) session('err');
        self::assertStringNotContainsString('authority_ended', $said);
        self::assertMatchesRegularExpression('/\p{Arabic}/u', $said);
        self::assertSame(ConnectAccount::NEEDS_AUTHORITY, $this->again($account)->state);
        $this->get($page)->assertOk()->assertSee('امنح صلاحية القراءة');
    }

    #[Test]
    public function an_account_is_paused_goes_on_and_is_left_from_its_page(): void
    {
        [$account] = $this->shopThatIsRead();
        $page = route('connect.account', $account->id);
        $act = fn (string $do, array $more = []): TestResponse => $this->from($page)->post(route('connect.account.act', $account->id), ['do' => $do, 'seen' => $this->lock($account)] + $more)->assertRedirect($page);
        $this->actingAs($this->insider);

        // الإيقافُ بلا سببٍ لا يقع
        $act('pause')->assertSessionHas('err');
        self::assertSame(ConnectAccount::ACTIVE, $this->again($account)->state);
        $act('pause', ['why' => 'يُجرد المتجر'])->assertSessionHas('ok');
        $this->get($page)->assertSee('استأنف القراءة')->assertSee('يُجرد المتجر');
        $act('resume')->assertSessionHas('ok');

        // وما تغيّر بينما كانت الصفحةُ مفتوحةً يُردّ
        $this->from($page)->post(route('connect.account.act', $account->id), ['do' => 'pause', 'why' => 'x', 'seen' => 1])->assertSessionHas('err');
        $this->get($page)->assertSee('افصله نهائياً')->assertSee('أما لدى متجر مُختلق فتبقى حتى يلغيها شخص هناك.')->assertSee('وقد مُنحت هكذا');
        $this->confirmed();
        $act('disconnect', ['why' => 'انتقل المتجر'])->assertSessionHas('ok');
        self::assertSame([ConnectAccount::DISCONNECTED, 0], [$this->again($account)->state, ConnectSecret::query()->whereNotNull('sealed')->count()]);
        $this->get($page)->assertOk()->assertDontSee('إدارة الحساب')->assertDontSee('<form method="POST" action="'.route('connect.account.act', $account->id), false);
        $this->get(route('connect.index'))->assertSee('ما انتهى (1)');
        // ولا يعود بابٌ يفتحه
        $act('resume')->assertSessionHas('err');
    }

    /** الحقُّ يُعطى على صفحة المزوّد: يعود الشخصُ نفسُه بكلمةٍ تُستعمل مرّة، والعنوانُ لا يبقى أمامه */
    #[Test]
    public function a_right_given_on_the_page_of_the_provider_comes_back_to_the_person_who_asked(): void
    {
        $manifest = $this->shape('shape_ads');
        $this->provider($manifest);
        [$account] = $this->connected($manifest, $this->ours, key: 'act-1');
        ConnectSecret::query()->where('key', 'lasting')->delete();
        $account->update(['state' => ConnectAccount::VALIDATED]);
        $page = route('connect.account', $account->id);
        $this->actingAs($this->insider)->confirmed()->get($page)->assertOk()->assertSee('اذهب إلى صفحة المزود')->assertSee(url('/connect/back'));
        $begin = function () use ($account): string {
            $away = (string) $this->post(route('connect.account.consent', $account->id))->assertRedirect()->headers->get('Location');
            parse_str((string) parse_url($away, PHP_URL_QUERY), $asked);
            self::assertSame(['sign.shape-ads.example', url('/connect/back')], [parse_url($away, PHP_URL_HOST), $asked['redirect_uri']]);

            return route('connect.back', ['state' => $asked['state'], 'code' => 'invented-code-88']);
        };

        // غيرُه في الشركة نفسِها لا يعود بها، والكلمةُ تُستهلك بمحاولته
        $back = $begin();
        $this->actingAs($this->ofOne)->get($back)->assertRedirect($page)->assertSessionHas('err');
        $this->actingAs($this->insider)->get($back)->assertRedirect($page)->assertSessionHas('err');
        self::assertSame([], $this->sent, 'لم يُسأل المزوّدُ شيئاً بكلمةٍ ليست لصاحبها');
        $back = $begin();
        $done = $this->get($back)->assertRedirect($page)->assertSessionHas('ok');
        self::assertStringNotContainsString('invented-code-88', (string) json_encode([$done->headers->all(), session()->all()]));
        self::assertSame(ConnectAccount::AUTHORISED, $this->again($account)->state);
        // ومرّةٌ ثانيةٌ لا تُقبل، ومن غير الشركة لا يعرف أنّ شيئاً هنا
        $this->get($back)->assertRedirect($page)->assertSessionHas('err');
        $this->actingAs($this->stranger)->get($back)->assertNotFound();
        $this->actingAs($this->insider)->get(route('connect.back'))->assertNotFound();
    }

    /** مبلغٌ للأسئلة التي تكلّف: يقترحه واحدٌ ويعتمده غيرُه، ولا يُعرض البابُ حيث السؤالُ بلا كلفة */
    #[Test]
    public function what_asking_costs_is_allowed_by_a_second_person(): void
    {
        $costly = $this->aNewerVersion(static function (array $told): array {
            $told['datasets']['orders']['costs'] = ['each' => ['amount' => '0.01', 'currency' => 'USD'], 'en' => 'Each question costs a cent.', 'ar' => 'كل سؤال يكلّف سنتاً.'];

            return $told;
        });
        [$free] = $this->shopThatIsRead();
        [$account] = $this->connected($costly, $this->ours, key: '9002');
        $this->actingAs($this->insider)->get(route('connect.account', $free->id))->assertOk()->assertDontSee('كلفة الأسئلة');
        $page = route('connect.account', $account->id);
        $this->get($page)->assertOk()->assertSee('كلفة الأسئلة')->assertSee('كل سؤال يكلّف سنتاً.')->assertSee('لا شيء بعد');
        $door = route('connect.account.budget', $account->id);
        $this->from($page)->post($door, ['do' => 'propose', 'amount' => '12.5', 'why' => 'سؤالٌ كلَّ يوم'])->assertRedirect($page)->assertSessionHas('ok');
        $budget = ConnectBudget::query()->sole();
        $this->get($page)->assertSee('يعتمده شخص غيرك.')->assertDontSee('اعتمد المبلغ');
        $this->confirmed()->from($page)->post($door, ['do' => 'approve', 'budget' => $budget->id])->assertSessionHas('err');
        self::assertSame(ConnectBudget::PROPOSED, $budget->refresh()->state);

        $this->actingAs($this->ofOne)->get($page)->assertSee('اعتمد المبلغ');
        $this->from($page)->post($door, ['do' => 'approve', 'budget' => $budget->id])->assertSessionHas('ok');
        self::assertSame(ConnectBudget::APPROVED, $budget->refresh()->state);
        $this->get($page)->assertSee('12.50 USD');
        // مبلغُ حسابٍ آخرَ لا يُقرَّر من هنا
        $this->from($page)->post(route('connect.account.budget', $free->id), ['do' => 'refuse', 'budget' => $budget->id])->assertNotFound();
    }

    #[Test]
    public function a_storage_the_documents_do_not_name_is_decided_on_the_page_as_it_was_shown(): void
    {
        [$account] = $this->shopThatIsRead();
        $one = ConnectStorage::query()->create(['company_id' => $this->ours->id, 'connect_account_id' => $account->id, 'host' => 'reports.example.com', 'state' => ConnectStorage::ASKED, 'seen_at' => now()]);
        $page = route('connect.account', $account->id);
        $door = route('connect.account.storage', $account->id);
        $this->actingAs($this->insider)->confirmed()->get($page)->assertOk()->assertSee('reports.example.com')->assertSee('مخازن التقارير');
        // شخصٌ يعتمد غيرَ ما رآه
        $this->from($page)->post($door, ['do' => 'approve', 'storage' => $one->id, 'host' => 'other.example.com'])->assertSessionHas('err');
        self::assertSame(ConnectStorage::ASKED, $one->refresh()->state);
        $this->from($page)->post($door, ['do' => 'approve', 'storage' => $one->id, 'host' => 'reports.example.com'])->assertSessionHas('ok');
        self::assertSame(ConnectStorage::APPROVED, $one->refresh()->state);
        // ومن يقرأ ولا يدير لا يرى المخازن
        $this->actingAs($this->personWith(['v' => 1], [$this->ours]))->get($page)->assertOk()->assertDontSee('reports.example.com');
    }

    private function confirmed(): static
    {
        return $this->withSession(['stepup.ok_until' => now()->addHours(2)->timestamp]);
    }

    private function assertNowhere(TestResponse $answer): void
    {
        self::assertStringNotContainsString(self::SECRET, (string) $answer->getContent());
        self::assertStringNotContainsString(self::SECRET, (string) json_encode([$answer->headers->all(), session()->all()], JSON_PARTIAL_OUTPUT_ON_ERROR));
    }
}
