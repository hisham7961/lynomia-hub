<?php

namespace Tests\Feature\AiHub;

use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\Minimiser;
use App\Support\Ai\Privacy\Sensitivity;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\AskHub\LiteLlmFixtures;

/**
 * (C-014) رمزٌ مكان الاسم في كلِّ ما يخرج، والاسمُ في الجواب.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Ai/{MinimiserTest,NamesAreWithheldInEveryTurnTest}.php
 */
class NamesHiddenTest extends AiGuardCase
{
    private const CLIENT = 'شركة النخيل للتجارة العامة';

    private const PERSON = 'محمد عبدالله العتيبي';

    protected function setUp(): void
    {
        parent::setUp();
        $this->row('clients', ['name' => self::CLIENT, 'contact' => 'سعاد الرويلي']);
        $this->row('employees', ['name' => self::PERSON]);
    }

    private function hide(string $level): void
    {
        Settings::put('ai.hide_names', $level, 'test');
    }

    private function row(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert($values + ['id' => $id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** ما خرج نصّاً، كما يقرؤه المزوّد */
    private function left(): string
    {
        return (string) json_encode($this->sent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function says(string $text): void
    {
        $this->answers(fn () => Http::response(LiteLlmFixtures::answer($text)));
    }

    /** سؤالٌ واحدٌ والردُّ كما تراه الميزة */
    private function heard(string $question, string $feature = 'assist'): string
    {
        return (string) $this->say($this->trip($feature), $question)['data']['choices'][0]['message']['content'];
    }

    public function test_مطفأٌ_افتراضاً_فلا_يتغيّر_حرف(): void
    {
        $this->assertSame(Minimiser::OFF, Minimiser::level());
        $this->says('قال: [[N1]].');
        $said = 'كم على ' . self::CLIENT . '؟ هاتفه 0790001122 [[N1]]';

        $this->assertSame('قال: [[N1]].', $this->heard($said));
        $this->assertSame([['role' => 'user', 'content' => $said]], $this->sent[0]['messages']);
    }

    /** كلُّ دورٍ في المحادثة، ونتيجةُ الأداة، ووسائطُها، وملفٌّ مرفق */
    public function test_لا_يخرج_اسمٌ_في_أي_دور_وتعود_الأسماء(): void
    {
        $this->hide(Minimiser::NAMES);
        $supplier = 'مؤسسة الصقر';
        $this->row('suppliers', ['name' => $supplier]);
        $this->row('odoo_partners', ['id' => 77, 'connection_id' => 1, 'odoo_id' => 5, 'name' => 'Al-Rayan Foods Co.']);
        $this->row('fin_documents', ['kind' => 'فاتورة', 'total' => 10, 'partner' => 'معرض الدانة']);
        $this->answers(fn () => Http::response(LiteLlmFixtures::toolCall([['name' => 'hub_search', 'args' => ['q' => '[[N1]]']]])));

        $res = $this->trip('assist')->call(['messages' => [
            ['role' => 'system', 'content' => 'تعليمات. أنت تكلّم ' . self::PERSON],
            ['role' => 'user', 'content' => 'كم على ' . self::CLIENT . ' وعلى Al-Rayan Foods Co.؟'],
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'hub_search', 'arguments' => json_encode(['q' => $supplier])]]]],
            ['role' => 'tool', 'tool_call_id' => 'c1', 'content' => json_encode(['rows' => [['name' => self::CLIENT, 'contact' => 'سعاد الرويلي', 'partner' => 'معرض الدانة']]], JSON_UNESCAPED_UNICODE)],
            ['role' => 'assistant', 'content' => 'على ' . self::CLIENT . ' مبلغ.'],
            ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'والملف: وقّع محمد العتيبي عن النخيل']]],
        ]], 400);

        $left = $this->left();
        foreach (['النخيل', 'سعاد', 'الرويلي', 'العتيبي', 'الصقر', 'Rayan', 'الدانة'] as $name) $this->assertStringNotContainsString($name, $left);
        // العميلُ نفسُه رمزٌ واحدٌ في كلِّ دور، والمختصرُ يُشرح
        $m = $this->sent[0]['messages'];
        $this->assertStringContainsString('كم على [[N1]] وعلى', $m[1]['content']);
        $this->assertSame('على [[N1]] مبلغ.', $m[4]['content']);
        $this->assertSame('[[N1]]', json_decode($m[3]['content'], true)['rows'][0]['name']);
        $this->assertSame(1, preg_match('/والملف: وقّع \[\[U\d\]\] عن (\[\[N\d\]\])/u', $m[5]['content'][0]['text'], $short));
        $this->assertStringContainsString($short[1] . ' قد يكون [[N1]].', $m[0]['content']);

        $this->assertSame(self::CLIENT, json_decode($res['data']['choices'][0]['message']['tool_calls'][0]['function']['arguments'], true)['q']);
    }

    public function test_الرمزُ_لصاحبه_في_خطوات_الطلب_كلِّها(): void
    {
        $this->hide(Minimiser::NAMES);
        $this->row('clients', ['name' => 'العميل الثاني المميز']);
        $gc = $this->trip('assist');
        $this->say($gc, 'أول: ' . self::CLIENT);
        $this->say($gc, 'ثانٍ: العميل الثاني المميز، ثم ' . self::CLIENT);

        $this->assertSame('أول: [[N1]]', $this->sent[0]['messages'][1]['content']);
        $this->assertSame('ثانٍ: [[N2]]، ثم [[N1]]', $this->sent[1]['messages'][1]['content']);

        // والنصُّ المعادُ كما هو يُشرح رمزُه في كلِّ مرّة، ونصٌّ بلا أسماءٍ لا يُزاد عليه حرف
        $this->say($gc, 'أول: ' . self::CLIENT);
        $this->assertSame($this->sent[0], $this->sent[2]);
        $this->say($gc, 'لا أحد');
        $this->assertSame([['role' => 'user', 'content' => 'لا أحد']], $this->sent[3]['messages']);
    }

    /** الأصلُ يجعل العميلين رمزاً واحداً، فيُخلط حسابٌ بحساب */
    public function test_اسمان_متطابقان_رمزان(): void
    {
        $this->hide(Minimiser::NAMES);
        [$a, $b] = [$this->row('clients', ['name' => 'مطعم الواحة الخضراء']), $this->row('clients', ['name' => 'مطعم الواحه الخضراء'])];
        $rows = [['id' => $a, 'name' => 'مطعم الواحة الخضراء', 'owes' => '500'], ['id' => $b, 'name' => 'مطعم الواحة الخضراء', 'owes' => '300'],
            ['id' => 'p-1', 'title' => 'متجر مطعم الواحة الخضراء', 'clientId' => $b], ['id' => $a, 'name' => 'مطعم الواحة الخضراء', 'owes' => '0']];
        $this->says('[[N1]] عليه 500 و[[N2]] عليه 300');

        $this->assertSame('مطعم الواحة الخضراء عليه 500 ومطعم الواحه الخضراء عليه 300', $this->heard(json_encode($rows, JSON_UNESCAPED_UNICODE) . "\nكم على مطعم الواحة الخضراء؟"));
        [$note, $said] = array_column($this->sent[0]['messages'], 'content');
        $out = json_decode(explode("\n", $said)[0], true);
        $this->assertSame(['[[N1]]', '[[N2]]', 'متجر [[N2]]'], [$out[0]['name'], $out[1]['name'], $out[2]['title']]);
        $this->assertSame([$a, $b], array_column(array_slice($out, 0, 2), 'id'));
        // والسؤالُ بعد الصفوف لا يقول أيَّهما، ولا يُنسب إلى آخرها: رمزٌ ثالثٌ يُشرح
        $this->assertStringEndsWith('كم على [[N3]]؟', $said);
        $this->assertStringContainsString('[[N3]] قد يكون [[N1]] أو [[N2]].', $note);
    }

    /** الموظفُ وحسابُه صفّان باسمٍ واحد، وهو شخصٌ واحد */
    public function test_الموظفُ_وحسابُه_رمزٌ_واحد(): void
    {
        $this->hide(Minimiser::NAMES);
        $id = $this->row('users', ['name' => self::PERSON, 'email' => 'm@x.test', 'password' => 'x']);
        $this->say($this->trip('assist'), json_encode([['id' => $id, 'name' => self::PERSON]], JSON_UNESCAPED_UNICODE) . ' ثم ' . self::PERSON);

        $this->assertSame(2, substr_count($this->sent[0]['messages'][1]['content'], '[[U1]]'));
    }

    /** عميلٌ اسمُه كلمةٌ من كلام Hub: يُخفى في صفّه، وتبقى الكلمةُ في كلِّ جملةٍ سواه */
    public function test_اسمٌ_كلمةٌ_عادية_يُخفى_في_صفِّه_وحدَه(): void
    {
        $this->hide(Minimiser::NAMES);
        $id = $this->row('clients', ['name' => 'المتجر']);
        $this->say($this->trip('assist'), json_encode(['id' => $id, 'name' => 'المتجر'], JSON_UNESCAPED_UNICODE) . ' افتح المتجر');

        $this->assertSame('{"id":"' . $id . '","name":"[[N1]]"} افتح المتجر', $this->sent[0]['messages'][1]['content']);
    }

    public function test_رمزٌ_لم_نعطه_يُكشف_ولا_يصير_أحداً(): void
    {
        $this->hide(Minimiser::NAMES);
        $this->says('الأكبر [[N1]] ثم [[N9]] و[[ N1 ]]');
        $this->assertSame('الأكبر ' . self::CLIENT . ' ثم ' . Minimiser::INVENTED . ' و' . self::CLIENT, $this->heard(self::CLIENT));

        // ونصٌّ في بياناتنا يشبه رمزاً لا يعود اسماً لأحد
        $this->says('كتب: [N1] و[[N1]] عن [[N2]]');
        $this->assertSame('كتب: [N1] و[N1] عن ' . self::CLIENT, $this->heard('ملاحظة: [[N1]] و' . self::CLIENT));
        $this->assertSame('ملاحظة: [N1] و[[N2]]', $this->sent[0]['messages'][1]['content']);

        // ورمزٌ أُعطي ثم كتب أحدٌ مثلَه في نصٍّ قُرئ بعده
        $gc = $this->trip('assist');
        $this->say($gc, self::CLIENT);
        $this->say($gc, self::CLIENT . ' وملاحظة: [[N1]]');
        $this->assertSame('[[N1]] وملاحظة: (N1)', end($this->sent)['messages'][1]['content']);
    }

    /** قُطع الجوابُ عند حدِّه، أو كتب النموذجُ الرمزَ بغير ما أُعطي: لا يقرأ أحدٌ رمزاً */
    public function test_رمزٌ_مقطوعٌ_أو_محرَّف(): void
    {
        $this->hide(Minimiser::NAMES);
        foreach (['ثانٍ', 'ثالث', 'رابع', 'خامس', 'سادس', 'سابع', 'ثامن', 'تاسع', 'عاشر'] as $n) $this->row('clients', ['name' => 'متجر النخبة ' . $n]);
        $two = self::CLIENT . ' و' . self::PERSON;
        $many = implode('، ', array_merge([self::CLIENT], array_map(fn ($n) => 'متجر النخبة ' . $n, ['ثانٍ', 'ثالث', 'رابع', 'خامس', 'سادس', 'سابع', 'ثامن', 'تاسع', 'عاشر'])));
        foreach ([
            'على [[N1' => [$two, 'على ' . self::CLIENT],
            'على [[N' => [$two, 'على …'],
            'على [[' => [$two, 'على …'],
            'على [[n1]] و[U1]' => [$two, 'على ' . self::CLIENT . ' و' . self::PERSON],
            'على [[N1، U1]].' => [$two, 'على ' . self::CLIENT . '، ' . self::PERSON . '.'],
            'على [N7] و[P1] و[#1]' => [$two, 'على [N7] و[P1] و[#1]'],
            'أولها [[N1' => [$many, 'أولها …'],                 // قد يكون العاشر
            'أولها [[N1]]' => [$many, 'أولها ' . self::CLIENT],
            'بلا أسماء [[' => ['لا أحد', 'بلا أسماء [['],
        ] as $reply => [$question, $read]) {
            $this->says($reply);
            $this->assertSame($read, $this->heard($question), $reply);
        }
    }

    /** موظفٌ وعميلٌ باسمٍ واحد: لكلٍّ رمزُه في صفِّه. وحيث لا صفَّ يقول أيُّهما هو، فهو شخص */
    public function test_موظفٌ_وعميلٌ_باسمٍ_واحد(): void
    {
        $this->hide(Minimiser::NAMES);
        $client = $this->row('clients', ['name' => self::PERSON]);
        $employee = (string) DB::table('employees')->where('name', self::PERSON)->value('id');
        $this->say($this->trip('assist'), json_encode([['id' => $employee, 'name' => self::PERSON], ['id' => $client, 'name' => self::PERSON]], JSON_UNESCAPED_UNICODE) . ' ثم ' . self::PERSON);

        [$note, $said] = array_column($this->sent[0]['messages'], 'content');
        $this->assertSame(['[[U1]]', '[[N1]]'], array_column(json_decode(explode(' ثم ', $said)[0], true), 'name'));
        $this->assertStringEndsWith(' ثم [[U2]]', $said);
        $this->assertStringContainsString('[[U2]] قد يكون [[U1]] أو [[N1]].', $note);
    }

    /** الصفةُ في الشرح شخصٌ أو جهة: السائلُ قد لا يرى العملاء، فلا يُقال للنموذج إن هذا عميل */
    public function test_الشرحُ_لا_يقول_في_أي_سجلٍّ_وُجد_الاسم(): void
    {
        $this->hide(Minimiser::NAMES);
        $this->row('suppliers', ['name' => 'مؤسسة الصقر']);
        $this->say($this->trip('assist'), self::CLIENT . ' ومؤسسة الصقر و' . self::PERSON);

        $note = $this->sent[0]['messages'][0]['content'];
        $this->assertStringContainsString('أخفاه Hub: U شخص، N جهة.', $note);
        $this->assertSame('[[N1]] و[[N2]] و[[U1]]', $this->sent[0]['messages'][1]['content']);
        $this->assertStringContainsString('ولا تقل إنه عميل أو موظف أو مسجَّل', $note);
    }

    /** الدليلُ يُقابَل بالسجلّ، والاسمُ يعود بكتابته أوّلَ مرّة: لا يضيع اقتراحٌ لهمزةٍ في اسم. وما سوى الاسم حرفاً، كما كان */
    public function test_اقتباسٌ_فيه_اسمٌ_عاد_بكتابةٍ_أخرى(): void
    {
        $this->row('employees', ['name' => 'أحمد عبدالله']);
        $id = $this->row('work_updates', ['done' => 'سلمت التصميم إلى احمد عبد الله وراجعه المورّد', 'work_date' => now()->toDateString()]);
        $holds = fn (string $quote) => [ProposalService::verifyEvidence([['module' => 'updates', 'record_id' => $id, 'quote' => $quote]]) !== null,
            FollowUp::quoted($quote, (string) DB::table('work_updates')->where('id', $id)->value('done'))];

        foreach ([
            'التصميم إلى احمد عبد الله' => [true, true],
            'التصميم إلى أحمد عبدالله' => [false, true],
            "التصميم  إلى\nأحمد بن عبدالله وراجعه المورّد" => [false, true],
            'التصميم إلى سالم عبدالله' => [false, false],
            'سلّمت التصميم إلى أحمد عبدالله' => [false, false],
            'أحمد عبدالله وراجعه المورد' => [false, false],
        ] as $quote => [$shown, $hidden]) {
            foreach ([Minimiser::OFF => $shown, Minimiser::NAMES => $hidden] as $level => $want) {
                $this->hide($level);
                $this->assertSame([$want, $want], $holds($quote), $level . ': ' . $quote);
            }
        }
    }

    public function test_الأرقامُ_وحدَها_تُخفى_وتعود_والاسمُ_يخرج(): void
    {
        $this->hide(Minimiser::NUMBERS);
        $row = ['id' => (string) Str::uuid(), 'name' => self::CLIENT, 'phone' => '22223333', 'email' => 'a@b.test', 'passport' => 'A1234567', 'civilId' => '288010112345', 'iban' => 'KW81CBKU0000000000001234560101',
            'emergency' => 'أم خالد 99887766', 'value' => '12500000', 'date' => '2026-12-30'];
        $this->says('هاتفه [[T1]]، وفي السؤال [[T7]].');
        $said = json_encode($row, JSON_UNESCAPED_UNICODE) . ' ورقمي 0790001122';

        $this->assertSame('هاتفه 22223333، وفي السؤال 0790001122.', $this->heard($said));
        $left = $this->left();
        foreach (['22223333', 'a@b.test', 'A1234567', '288010112345', 'KW81CBKU', '99887766', 'أم خالد', '0790001122'] as $v) $this->assertStringNotContainsString($v, $left);
        foreach ([$row['id'], self::CLIENT, '12500000', '2026-12-30'] as $v) $this->assertStringContainsString($v, $left);
    }

    /** الهاتفُ لا يخرج، فلا يُرفض السؤالُ لأجله. ومطفأً يبقى مقيداً */
    public function test_سؤالٌ_فيه_هاتفٌ_سريٌّ_حين_يُخفى(): void
    {
        $this->assertSame(C::RESTRICTED, Sensitivity::said('لمن الرقم 0790001122؟'));
        foreach ([Minimiser::NUMBERS, Minimiser::NAMES] as $level) {
            $this->hide($level);
            $this->assertSame(C::CONFIDENTIAL, Sensitivity::said('لمن الرقم 0790001122؟'));
        }
    }

    /** الإخفاءُ لا يفتح مزوّداً أدنى: ملاحظةٌ في سجلٍّ قد تسمّي من لا سجلَّ له */
    public function test_الإخفاءُ_لا_يخفض_الدرجة(): void
    {
        $this->hide(Minimiser::NAMES);
        $this->ceiling($this->first, C::INTERNAL);
        $this->ceiling($this->second, C::INTERNAL);
        $this->assertFalse($this->say($this->trip('assist'))['ok']);
        Http::assertNothingSent();
    }

    /** اسمٌ فيه علامةُ اقتباس لا يكسر جواباً مهيكلاً ولا وسائطَ أداة، وسطرٌ جديدٌ أو `\u` لا يُخفيه عنّا */
    public function test_الأسماءُ_في_JSON(): void
    {
        $this->hide(Minimiser::NAMES);
        $quoted = 'شركة "الصقر" للتجارة';
        $this->row('clients', ['name' => $quoted]);
        $this->row('clients', ['name' => 'North/South Trading']);
        $rows = ['a' => $quoted, 'b' => 'North/South Trading', 'c' => "سطر\n" . self::CLIENT, 'd' => 'للنخيل'];

        foreach ([0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES, JSON_PRETTY_PRINT] as $flags) {
            $this->answers(fn ($req) => Http::response(LiteLlmFixtures::answer((string) json_decode((string) $req->body(), true)['messages'][1]['content'])));
            $this->assertSame($rows, json_decode($this->heard((string) json_encode($rows, $flags)), true), 'رمزٌ ثم عودة');
            $this->assertSame(['[[N1]]', '[[N2]]', "سطر\n[[N3]]", 'ل[[N4]]'], array_values(json_decode($this->sent[0]['messages'][1]['content'], true)));
        }
        $this->says('```json' . "\n" . '{"text":"رسالة إلى [[N1]]"}' . "\n```");
        $this->assertStringContainsString('{"text":"رسالة إلى شركة \"الصقر\" للتجارة"}', $this->heard($quoted));
        $this->says('[[N1]] عليه 500');
        $this->assertSame($quoted . ' عليه 500', $this->heard($quoted), 'جوابٌ يبدأ برمزٍ ليس JSON');
    }

    /** ما يُفهرَس بالمعنى لا يعود، والرمزُ يتغيّر من طلبٍ إلى طلب: تُكتب صفتُه */
    public function test_ما_يُفهرَس_بالمعنى_يخرج_بلا_أسماء(): void
    {
        $this->hide(Minimiser::NAMES);
        $this->answers(fn () => Http::response(['object' => 'list', 'data' => [['index' => 0, 'embedding' => [0.1]]]]));
        $this->trip('audit')->embed(['اجتماع مع ' . self::CLIENT . ' حضره ' . self::PERSON . ' هاتفه 0790001122', 'بلا أحد'], 90);

        $this->assertSame(['اجتماع مع جهة حضره شخص هاتفه هاتف أو بريد أو رقم شخصي', 'بلا أحد'], $this->sent[0]['input']);
    }

    /** المزوّدُ الاحتياطيُّ يرى ما رآه الأول */
    public function test_الإعادةُ_والاحتياطُ_بالرموز(): void
    {
        $this->hide(Minimiser::NAMES);
        $this->answers(fn ($req, $n) => json_decode((string) $req->body(), true)['model'] === 'hub-first' ? Http::response(LiteLlmFixtures::providerDown(), 503) : Http::response(LiteLlmFixtures::answer('تم [[N1]]')));

        $this->assertSame('تم ' . self::CLIENT, $this->heard(self::CLIENT));
        $this->assertSame(['hub-first', 'hub-second'], array_values(array_unique(array_column($this->sent, 'model'))));
        $this->assertStringNotContainsString('النخيل', $this->left());
    }

    /** قيمةٌ لا نعرفها في الإعداد لا تُطفئه */
    public function test_قيمةٌ_غريبةٌ_هي_الأشدّ(): void
    {
        $this->hide('yes');
        $this->assertSame(Minimiser::NAMES, Minimiser::level());
        $this->hide('');
        $this->assertSame(Minimiser::OFF, Minimiser::level());
    }
}
