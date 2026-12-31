<?php

namespace Tests\Feature\AiHub;

use App\Models\AiModel;
use App\Models\AiUsageEvent;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\GovernedCompletion;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\OutboundPolicy;
use App\Support\Ai\Routing\AiRouteRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * (C-013) القرارُ الثاني: يراه القارئ، فهل يخرج إلى هذا المزود؟
 * كلُّ منعٍ هنا قبل الاتصال: لا طلبَ يغادر، ولا صفَّ في دفتر الاستهلاك، وفي التدقيق سببٌ مكتوب.
 */
class OutboundCeilingTest extends AiGuardCase
{
    public function test_سريٌّ_إلى_مزوّدٍ_سقفُه_داخليٌّ_لا_يغادر_الخادم(): void
    {
        $this->ceiling($this->first, C::INTERNAL);
        $this->ceiling($this->second, C::PUBLIC);

        $gc = $this->trip('audit');
        $r = $this->say($gc, 'تقريرٌ عن عميلٍ بعينه 771234');

        $this->assertSame(['ok' => false, 'code' => AskFailures::ABOVE_CEILING], $r);
        $this->assertSame([], $this->sent);
        Http::assertNothingSent();
        $this->assertSame(0, AiUsageEvent::query()->count(), 'لا محاولةَ فلا صفَّ ولا حجز');

        $rows = DB::table('audits')->where('action', OutboundPolicy::REFUSED)->orderBy('id')->pluck('after')->map(fn ($j) => json_decode((string) $j, true))->all();
        $this->assertCount(2, $rows, 'قيدٌ لكلِّ نموذجٍ مُنع');
        $this->assertSame(['hub-first', 'hub-second'], array_column($rows, 'model'));
        $this->assertSame('ما سيُرسل درجتُه «سري»، وسقف «مزوّد أول» «داخلي»', $rows[0]['why']);
        $this->assertStringNotContainsString('771234', (string) json_encode($rows), 'القيدُ بلا شيءٍ ممّا كان سيُرسَل');
        $this->assertStringContainsString('فلم تُرسَل', AskFailures::message(AskFailures::ABOVE_CEILING));
        $this->assertFalse(AskFailures::isPermission(AskFailures::ABOVE_CEILING), 'حقُّ الرؤية قائم');
    }

    /** العقد 2: الافتراضُ سلوكُ اليوم */
    public function test_بلا_سقفٍ_مكتوبٍ_يُرسَل_كلُّ_شيءٍ_كما_كان(): void
    {
        foreach (['employee_performance', 'audit', 'kpi_insights', 'ميزةٌ لم تُعلن'] as $feature) $this->assertTrue($this->say($this->trip($feature))['ok'], $feature);

        $this->assertSame(['hub-first'], array_values(array_unique(array_column($this->sent, 'model'))));
        $this->assertSame(0, DB::table('audits')->where('action', OutboundPolicy::REFUSED)->count());
    }

    public function test_نموذجٌ_بديلٌ_تحت_السقف_يُختار_بدل_الفشل(): void
    {
        $this->ceiling($this->first, C::INTERNAL);

        $gc = $this->trip('audit');
        $this->assertTrue($this->say($gc)['ok']);

        $this->assertSame(['hub-second'], array_column($this->sent, 'model'));
        $this->assertSame([['hub-first', AiRouteRun::ABOVE_CEILING]], array_map(fn ($h) => [$h['model'], $h['cause']], $gc->trail()));
        $this->assertTrue($this->say($this->trip('kpi_insights'))['ok']);
        $this->assertSame(['hub-second', 'hub-first'], array_column($this->sent, 'model'), 'والداخليُّ يبقى للأول');
    }

    /** عطلُ الأوّل لا يفتح باباً على مزوّدٍ سقفُه أدنى */
    public function test_الاحتياطُ_لا_يتجاوز_السقف(): void
    {
        $this->ceiling($this->second, C::INTERNAL);
        $this->answers(fn () => Http::response(['error' => ['message' => 'model not found']], 404));

        $gc = $this->trip('audit');
        $this->assertFalse($this->say($gc)['ok']);

        $this->assertSame(['hub-first'], array_column($this->sent, 'model'));
        $this->assertSame(['model_gone', AiRouteRun::ABOVE_CEILING], array_column($gc->trail(), 'cause'), 'والأثرُ يقول لماذا لم يُجرَّب الثاني');
        $this->assertSame(1, DB::table('audits')->where('action', OutboundPolicy::REFUSED)->count());
    }

    /** جولةٌ طويلةٌ فُتحت قبل أن يُخفَض السقف: النداءُ التالي يراه */
    public function test_السقفُ_يُقرأ_قبل_كلِّ_نداءٍ_لا_عند_الفتح(): void
    {
        $gc = $this->trip('audit');
        $this->assertTrue($this->say($gc)['ok']);

        $this->ceiling($this->first, C::PUBLIC);
        $this->assertTrue($this->say($gc)['ok']);
        $this->ceiling($this->second, C::PUBLIC);
        $this->assertSame(AskFailures::ABOVE_CEILING, $this->say($gc)['code']);
        $this->assertTrue($gc->stopsBatch(AskFailures::ABOVE_CEILING), 'البندُ التالي بالدرجة نفسِها، فتقف الجولةُ وتقول السبب');

        $this->assertSame(['hub-first', 'hub-second'], array_column($this->sent, 'model'));
    }

    /** بندٌ يحمل أكثرَ من درجة ميزته يعلنها، ثم يعود ما بعده إلى الأول */
    public function test_درجةُ_النداءِ_تعيينٌ_لا_تراكم(): void
    {
        $this->ceiling($this->first, C::CONFIDENTIAL);

        $gc = $this->trip('audit', 9);
        foreach ([C::CONFIDENTIAL, C::RESTRICTED, C::INTERNAL, 'لا نعرفها'] as $level) $this->assertTrue($this->say($gc, level: $level)['ok']);

        $this->assertSame(['hub-first', 'hub-second', 'hub-first', 'hub-second'], array_column($this->sent, 'model'));
        $this->assertSame(1, DB::table('audits')->where('action', OutboundPolicy::REFUSED)->count(), 'قيدٌ واحدٌ للسبب نفسِه في الرحلة');
    }

    /** ولا تُعلن ميزةٌ أقلَّ من درجتها */
    public function test_المنادي_لا_يُنزل_درجةَ_ميزته(): void
    {
        $this->ceiling($this->first, C::CONFIDENTIAL);
        $this->ceiling($this->second, C::CONFIDENTIAL);

        $this->assertSame(AskFailures::ABOVE_CEILING, $this->say($this->trip('employee_performance'), level: C::PUBLIC)['code']);
        $this->assertSame([], $this->sent);
    }

    public function test_سقفُ_النموذج_يضيّق_ولا_يوسّع(): void
    {
        $model = AiModel::query()->where('litellm_model_name', 'hub-first')->sole();

        $this->assertNull(OutboundPolicy::ceiling($this->first, $model), 'لم يُحدَّد');
        $model->forceFill(['max_classification' => C::INTERNAL])->save();
        $this->assertSame(C::INTERNAL, OutboundPolicy::ceiling($this->first->fresh(), $model));
        $this->ceiling($this->first, C::PUBLIC);
        $this->assertSame(C::PUBLIC, OutboundPolicy::ceiling($this->first->fresh(), $model));
        $this->ceiling($this->first, C::RESTRICTED);
        $this->assertSame(C::INTERNAL, OutboundPolicy::ceiling($this->first->fresh(), $model));

        $this->assertTrue($this->say($this->trip('audit'))['ok']);
        $this->assertSame(['hub-second'], array_column($this->sent, 'model'));
    }

    /** شركةٌ منعت سياستُها الثاني، والأولُ دون الدرجة: يخصّ بندَها وحدَه ولا يوقف أخواتِها */
    public function test_ما_يخصّ_شركةً_واحدةً_لا_يوقف_الجولة(): void
    {
        $a = \App\Models\Company::create(['name_ar' => 'ألِف']);
        $this->ceiling($this->first, C::INTERNAL);
        \App\Models\AiPolicyRule::create(['key' => 'r-guard', 'label' => 'سياسةُ اختبار', 'scope_type' => 'company', 'scope_id' => (string) $a->id,
            'effect' => 'deny', 'enabled' => true, 'priority' => 100, 'provider_id' => (string) $this->second->id]);

        $gc = $this->trip('audit');
        $code = $this->say($gc->forCompany((string) $a->id))['code'];
        $this->assertSame([AskFailures::ABOVE_CEILING, false], [$code, $gc->stopsBatch($code)]);
        $this->assertTrue($this->say($gc->forCompany(null))['ok']);
        $this->assertSame(['hub-second'], array_column($this->sent, 'model'));
    }

    /**
     * كلُّ نداءٍ إلى مزوّدٍ في `app/` بابُه خمسُ دوالّ في `GovernedCompletion` (يحرسه `GovernedCompletionTest`). وهنا: كلٌّ منها يسأل القرارَ
     * أوّلاً. سقفٌ لا نعرفه لا يحمل حتى «العام»، فلا يغادر منها شيء.
     */
    public function test_كلُّ_باب_إلى_المزوّد_يمرّ_من_القرار(): void
    {
        $model = AiModel::query()->where('litellm_model_name', 'hub-first')->sole();
        $doors = [
            'call' => fn () => $this->say($this->trip('kpi_insights'))['ok'],
            'embed' => fn () => $this->trip('audit')->embed(['نص'], 2)['ok'],
            'transcribe' => fn () => $this->hears(),
            'probe' => fn () => GovernedCompletion::probe($model, ['messages' => [['role' => 'user', 'content' => 'ok']]], 5, fn () => null)['blocked'] === null,
            'testCredential' => fn () => GovernedCompletion::testCredential($model, ['model' => 'fake/x'], 'chat')['blocked'] === null,
        ];
        foreach ($doors as $name => $door) {
            $this->assertTrue($door(), $name . ' يعمل بلا سقف');
        }
        $this->assertCount(5, $this->sent);

        $this->answers(fn () => Http::response([]));
        $before = AiUsageEvent::query()->count();
        $this->ceiling($this->first, 'none');
        $this->ceiling($this->second, 'none');
        foreach ($doors as $name => $door) $this->assertFalse($door(), $name . ' تجاوز القرار');
        $this->assertSame([], $this->sent);
        $this->assertSame($before, AiUsageEvent::query()->count());
    }

    /** صوتٌ بأيِّ ميزة: هنا يُسأل البابُ وحدَه، وما فوقه في `VoiceQuestionTest` */
    private function hears(): bool
    {
        file_put_contents($at = (string) tempnam(sys_get_temp_dir(), 'voice'), 'صوت');
        try {
            return $this->trip('audit')->transcribe($at, 'question.webm', 5, 'ar')['ok'];
        } finally {
            unlink($at);
        }
    }

    /** وبابٌ سادسٌ يُكتب غداً يسقط هنا باسمه حتى يُثبَت أعلاه (`loop` خلف `call` و`embed` و`transcribe`) */
    public function test_ولا_بابَ_غيرُ_المُثبَت(): void
    {
        $doors = [];
        foreach ((new \ReflectionClass(GovernedCompletion::class))->getMethods() as $m) {
            $code = implode('', array_slice((array) file((string) $m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
            if (preg_match('/AiChat::(complete|embed|transcribe)\(|LiteLlmAdmin::testConnection\(/', $code)) $doors[] = $m->getName();
        }
        sort($doors);

        $this->assertSame(['loop', 'probe', 'testCredential'], $doors);
    }
}
