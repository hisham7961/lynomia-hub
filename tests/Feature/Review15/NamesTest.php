<?php

namespace Tests\Feature\Review15;

use App\Support\Ai\FollowUp\CommitmentExtractor;
use App\Support\Ai\Privacy\Minimiser;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AiHub\AiGuardCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** مراجعة C-014: الأسماءُ مخفيّةٌ في كلِّ اختبارٍ هنا */
class NamesTest extends AiGuardCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['محمد عبدالله العتيبي', 'سالم خالد فهد المطيري', 'أحمد العتيبي'] as $name) $this->row('employees', ['name' => $name]);
        Settings::put('ai.hide_names', Minimiser::NAMES, 'test');
    }

    private function row(string $table, array $cols): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert($cols + ['id' => $id, 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);

        return $id;
    }

    /** ما يقرؤه المستخدمُ حين يكتب النموذجُ `$reply` */
    private function heard(string $question, string $reply): string
    {
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer($reply)));

        return (string) $this->say($this->trip('assist'), $question)['data']['choices'][0]['message']['content'];
    }

    /** المعلنُ في التقرير: يخرج اسمٌ لا سجلَّ له، والاسمُ الأوّلُ وحدَه. وهذه لها سجلٌّ وليست اسماً أوّلَ وحدَه */
    public function test_اسمُ_موظفٍ_مسجّلٍ_يخرج_كما_هو_إن_كُتب_بصيغةٍ_شائعةٍ_أخرى(): void
    {
        $left = [];
        foreach (['محمد عبد الله العتيبي', 'محمد عبدالله', 'سالم خالد المطيري', 'سالم خالد'] as $name) {
            $this->say($this->trip('assist'), "ما مهام {$name}؟");
            if (str_contains((string) end($this->sent)['messages'][0]['content'], $name)) $left[] = $name;
        }
        $this->assertSame([], $left);
    }

    /** الاسمُ يعود بكتابته في السجلّ لا كما كُتب في التقرير، فلا يُوجد الاقتباسُ حرفياً ويُسقَط. والتقريرُ يُقرأ مرّةً واحدة */
    public function test_ما_وعد_به_موظفٌ_يضيع_إن_ذكر_اسماً_كُتب_بغير_همزته(): void
    {
        $this->hubSetting('followup.enabled', '1');
        $this->hubSetting('reports.project_digest_profile', 'general');
        $found = [];
        foreach ([Minimiser::OFF, Minimiser::NAMES] as $level) {
            Settings::put('ai.hide_names', $level, 'test');
            $this->row('work_updates', ['done' => 'x', 'next' => 'غداً سأسلم التصميم إلى احمد العتيبي', 'created_by' => $this->employee->id, 'work_date' => now()->toDateString(), 'hours' => 4]);
            // نموذجٌ أمينٌ ينسخ ما رآه حرفياً
            $this->answers(function () {
                $said = (string) collect((array) end($this->sent)['messages'])->last()['content'];
                preg_match('/غداً سأسلم التصميم إلى [^"]+/u', $said, $m);

                return Http::response(LiteLlmFixtures::answer((string) json_encode(['commitments' => [['n' => 1, 'what' => 'تسليم التصميم ' . count($this->sent), 'due' => null, 'quote' => $m[0] ?? '']]], JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage()));
            });
            $gc = null;
            $found[$level] = CommitmentExtractor::run($gc)['found'];
            $this->travel(1)->minutes();
        }
        $this->assertSame([Minimiser::OFF => 1, Minimiser::NAMES => 1], $found);
    }

    /** تعليقُ `swap`: «ما يشبه رموزَنا في نصٍّ مكتوبٍ ليس منها، فلا يعود اسماً لأحد» */
    public function test_رمزٌ_كتبه_المستخدمُ_بثلاثة_أقواسٍ_يعود_اسمَ_موظف(): void
    {
        $this->assertStringNotContainsString('العتيبي', $this->heard('ما معنى [[[U1]]]؟ سألني عنه أحمد العتيبي', 'المكتوب: [[U1]]'));
    }

    /** رمزٌ مقطوعٌ في آخر جوابٍ بلغ حدَّه، أو بأرقامٍ عربية، أو رمزان في قوسين */
    public function test_رمزٌ_لم_يكتبه_النموذجُ_كما_أُعطي_يظهر_للقارئ_رمزاً_تقنياً(): void
    {
        $raw = [];
        foreach (['المسؤول [[U1', 'المسؤول [[u1]]', 'المسؤول [U1]', 'المسؤولان [[U1, U2]]', 'المسؤول [[U١]]'] as $reply) {
            $read = $this->heard('من المسؤول: أحمد العتيبي أم محمد عبدالله العتيبي؟', $reply);
            if (! str_contains($read, 'العتيبي')) $raw[$reply] = $read;
        }
        $this->assertSame([], $raw);
    }

    /** التقرير: «واسمان متطابقان رمزان حين يحمل الصفُّ معرّفَ أحدهما». ويصحّ ذلك في الجدول الواحد، لا بين موظفٍ وعميل */
    public function test_صفُّ_موظفٍ_يُشرح_للنموذج_أنه_عميلٌ_إن_كان_لعميلٍ_اسمُه(): void
    {
        $this->row('clients', ['name' => 'أحمد العتيبي']);
        $id = DB::table('employees')->where('name', 'أحمد العتيبي')->value('id');
        $this->say($this->trip('assist'), (string) json_encode(['module' => 'hr', 'rows' => [['id' => $id, 'name' => 'أحمد العتيبي']]], JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('C عميل', (string) end($this->sent)['messages'][0]['content']);
    }
}
