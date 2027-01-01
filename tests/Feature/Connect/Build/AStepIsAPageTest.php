<?php

namespace Tests\Feature\Connect\Build;

use App\Support\Connect\Build\NotBuilt;
use App\Support\Connect\Build\OwnContracts;
use App\Support\Connect\Build\StepForm;
use App\Support\Connect\Build\Steps;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\WritesConnectors;
use Tests\TestCase;

/** خطوةٌ كما تُعرض وكما تُرسل: لا يضيع من بيانٍ شيءٌ لأنّ صفحةً فُتحت وحُفظت. */
class AStepIsAPageTest extends TestCase
{
    use WritesConnectors;

    /** كلُّ عقدٍ يأتي مع Hub، وكلُّ خطوةٍ منه، يُعرض ثمّ يُرسل كما عُرض فيعود هو هو */
    #[Test]
    public function what_nobody_touched_comes_back_as_it_was(): void
    {
        $all = app(OwnContracts::class)->all() + ['small' => ['key' => 'x', 'version' => 1] + self::small()];
        self::assertGreaterThan(4, count($all));
        foreach ($all as $key => $told) {
            foreach (Steps::names() as $step) {
                $page = StepForm::of($told, $step);
                $part = StepForm::read($told, $step, self::asSent($page), $page['rest'], array_keys($told['datasets']));
                self::assertTrue(Steps::isSame(Steps::put($told, $step, $part), Steps::put($told, $step, Steps::part($told, $step))), "{$key}: {$step}");
            }
        }
    }

    #[Test]
    public function what_is_typed_is_written_in_the_words_of_the_manifest(): void
    {
        $told = ['names' => ['ar' => 'م', 'en' => 'M']] + self::small();
        $put = static fn (string $step, array $typed, string $rest = '', array $sets = ['orders']): array => Steps::put($told, $step, StepForm::read($told, $step, $typed + self::asSent(StepForm::of($told, $step)), $rest, $sets));

        self::assertSame(['a.desk.example', 'b.desk.example'], $put('host', ['hosts' => " a.desk.example \r\n\r\nb.desk.example"])['hosts']);
        $its = $put('host', ['settings' => [['key' => 'shop', 'names.ar' => 'رقم', 'names.en' => 'Number', 'pattern' => '/^[0-9]{4}$/', 'one_of' => ''], ['key' => '']]])['settings'];
        self::assertSame([['key' => 'shop', 'names' => ['ar' => 'رقم', 'en' => 'Number'], 'pattern' => '/^[0-9]{4}$/']], $its);
        self::assertSame(['a' => '1', 'b' => 'x=y'], $put('questions', ['datasets.orders.ask.query' => "a = 1\nb=x=y"])['datasets']['orders']['ask']['query']);
        self::assertSame(200, $put('rhythm', ['limits.every_ms' => '200'])['limits']['every_ms']);
        self::assertSame(['total', 'money:minor'], $put('fields', ['datasets.orders.map.total' => '["total", "money:minor"]'])['datasets']['orders']['map']['total']);
        self::assertArrayNotHasKey('number', $put('fields', ['datasets.orders.map.number' => ''])['datasets']['orders']['map']);
        self::assertSame(['orders', 'listings'], array_keys($put('questions', [], '', ['orders', 'listings'])['datasets']));
        self::assertSame([], $put('questions', [], '', [])['datasets']);
        foreach (['not_a_number:limits.every_ms' => ['rhythm', ['limits.every_ms' => 'سريع'], ''], 'not_a_pair:api.documents' => ['system', ['api.documents' => 'https://desk.example'], ''], 'not_json' => ['rhythm', [], '{"limits": '], 'word_of_another_step:hosts' => ['rhythm', [], '{"hosts": ["a.desk.example"]}']] as $why => [$step, $typed, $rest]) {
            $this->assertNotBuilt($why, static fn () => $put($step, $typed, $rest));
        }
    }

    /** ما لا يتّسع له حقلُه يبقى في النصّ ويُقال ذلك */
    #[Test]
    public function what_has_no_field_stays_as_text(): void
    {
        $told = self::small();
        $told['datasets']['orders']['ask']['query']['status'] = ['open', 'sent'];
        $page = StepForm::of($told, 'questions');
        $query = collect($page['fields']['orders'])->firstWhere('at', 'datasets.orders.ask.query');
        self::assertTrue($query['is_elsewhere']);
        self::assertStringContainsString('"sent"', $page['rest']);
        self::assertTrue(Steps::isSame($told, Steps::put($told, 'questions', StepForm::read($told, 'questions', ['datasets.orders.ask.query' => 'a = b'] + self::asSent($page), $page['rest'], ['orders']))), 'ما قيل إنّه في النصّ لا يكتبه الحقل');
        $this->expectException(NotBuilt::class);
        StepForm::read($told, 'questions', [], '"text"', ['orders']);
    }

    /** @param  array<string, mixed>  $page  @return array<string, mixed> */
    private static function asSent(array $page): array
    {
        return array_column(array_merge([], ...array_values($page['fields'])), 'value', 'at');
    }
}
