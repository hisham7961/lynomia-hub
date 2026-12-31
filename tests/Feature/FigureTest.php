<?php

namespace Tests\Feature;

use App\Support\Metrics\Metric;
use App\Support\Metrics\Unavailable;
use App\Support\Money\Figure;
use App\Support\Money\Money;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * **الرقمُ على الشاشة أربعُ حالات** (F-001): معلومٌ وتقديرٌ ومدىً ومجهولٌ بسببه. وشارةُ التغيّر (F-003) تُقرأ بلا لون.
 */
class FigureTest extends TestCase
{
    public function test_المعلومُ_بمنازل_عملته_معزولُ_الاتجاه(): void
    {
        $this->assertSame('<span class="fig"><bdi dir="ltr">1,234.500</bdi> <small>د.ك</small></span>', Figure::amount(1234.5, 'د.ك')->toHtml());
        $this->assertSame('1,234.50 دولار', Figure::amount('1234.5', 'دولار')->text());
        // السالبُ بعلامة الطرح لا بشرطةٍ تنكسر، والموجبُ بعلامته حيث يُطلب، والصفرُ بلا علامة
        $this->assertSame('−12.345 د.ك', Figure::amount(-12.345, 'د.ك')->text());
        $this->assertSame('+12.345 د.ك', Figure::amount(12.345, 'د.ك', signed: true)->text());
        $this->assertSame('0.000 د.ك', Figure::amount(0, 'د.ك', signed: true)->text());
        $this->assertSame('0.000 د.ك', Figure::amount(-0.0001, 'د.ك')->text());
    }

    public function test_المجهولُ_يقول_سببَه_ولا_يُكتب_صفراً_ولا_عملة(): void
    {
        $x = Figure::amount(null, 'د.ك', 'لم يُستورد بعد');
        $this->assertFalse($x->isKnown());
        $this->assertSame('غير معلوم: لم يُستورد بعد', $x->text());
        $this->assertSame('<span class="fig nil">غير معلوم <small>لم يُستورد بعد</small></span>', $x->toHtml());
        $this->assertSame('غير معلوم', (string) Figure::amount('', 'د.ك'));
        $this->assertTrue(Figure::amount(0, 'د.ك')->isKnown(), 'والصفرُ معلوم');
    }

    public function test_رقمُ_سجلِّ_المقاييس_يحمل_سببَه_معه(): void
    {
        $this->assertSame('1,234.500 د.ك', Figure::of(Metric::ok(Money::of('1234.5', 'KWD')))->text());
        $this->assertSame('1,234.50 USD', Figure::of(Money::of('1234.5', 'USD'))->text());
        $this->assertSame('غير معلوم: ' . Unavailable::text(Unavailable::NEVER_SYNCED), Figure::of(Metric::unavailable(Unavailable::NEVER_SYNCED))->text());
        $this->assertFalse(Figure::of(null)->isKnown());
    }

    public function test_التقديرُ_والمدى_لا_يُقرآن_رقماً_حصل(): void
    {
        $this->assertSame('900.000 د.ك (تقدير: من متوسط ثلاثة أشهر)', Figure::amount(900, 'د.ك')->estimated('من متوسط ثلاثة أشهر')->text());
        $this->assertStringContainsString('<small>تقدير: من متوسط ثلاثة أشهر</small>', Figure::amount(900, 'د.ك')->estimated('من متوسط ثلاثة أشهر')->toHtml());
        $this->assertSame(Figure::UNKNOWN, Figure::unknown()->estimated('أيّ شيء')->state, 'ما لا يُعرف لا يصير تقديراً بوصفه تقديراً');
        $this->assertSame('بين −50.000 و900.000 د.ك', Figure::range(-50, 900, 'د.ك')->text());
        $this->assertSame('<span class="fig">بين <bdi dir="ltr">1.00</bdi> و<bdi dir="ltr">2.00</bdi> <small>دولار</small> <small>أربعٌ من كلِّ خمس</small></span>', Figure::range(1, 2, 'دولار', 'أربعٌ من كلِّ خمس')->toHtml());
    }

    /** ما يكتبه الناسُ في اسم العملة أو السبب نصٌّ لا ترميز */
    public function test_لا_ترميزَ_من_نصٍّ_مكتوب(): void
    {
        foreach ([Figure::amount(1, '<b>د.ك'), Figure::amount(null, null, '<script>x'), Figure::amount(1, 'د.ك')->estimated('<img src=x>'), Figure::range(1, 2, '<i>', '<u>')] as $f) {
            $this->assertDoesNotMatchRegularExpression('/<(b|script|img|i|u)[ >]/', $f->toHtml());
        }
    }

    public function test_التوجيهُ_في_القالب(): void
    {
        $this->assertSame('<span class="fig"><bdi dir="ltr">12.345</bdi> <small>د.ك</small></span>', trim(Blade::render('@money($v, $c)', ['v' => 12.345, 'c' => 'د.ك'])));
        $this->assertSame('<span class="fig nil">غير معلوم <small>لا سعر</small></span>', trim(Blade::render('@money($v, $c, "لا سعر")', ['v' => null, 'c' => 'د.ك'])));
        $this->assertStringContainsString('<bdi dir="ltr">5.00</bdi>', Blade::render('{{ $f }}', ['f' => Figure::amount(5, 'دولار')]), 'ويُطبع كائناً بلا ترميزٍ مضاعف');
    }

    private function change(array $data): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $this->view('partials.change', $data)));
    }

    /** السهمُ مخفيٌّ عن القارئ الشاشيّ، ومكانَه كلمة؛ فالاتجاهُ لا يحمله لونٌ ولا شكلٌ وحدَه */
    public function test_شارةُ_التغيّر_سهمٌ_وإشارةٌ_وكلمة(): void
    {
        $up = $this->change(['dir' => 'up', 'delta' => '+120.000', 'unit' => 'د.ك', 'pct' => '+12.50']);
        $this->assertStringContainsString('<i aria-hidden="true">▲</i><span class="vh">زاد</span>', $up);
        $this->assertStringContainsString('<bdi dir="ltr">+120.000</bdi> <small>د.ك</small> <bdi dir="ltr">(+12.50%)</bdi>', $up);
        $this->assertStringContainsString('class="chg "', $up, 'بلا قولٍ أيُّهما أحسن لا لونَ ولا حُكم');

        $down = $this->change(['dir' => 'down', 'pct' => '−3', 'good' => 'down']);
        $this->assertStringContainsString('▼', $down);
        $this->assertStringContainsString('نقص، وهو أحسن', $down);
        $this->assertStringContainsString('class="chg ok"', $down);
        $this->assertStringContainsString('<bdi dir="ltr">−3%</bdi>', $down);

        $this->assertStringContainsString('زاد، وهو أسوأ', $this->change(['dir' => 'up', 'pct' => '+3', 'good' => 'down']));
        $flat = $this->change(['dir' => 'flat', 'delta' => '0.000', 'good' => 'up']);
        $this->assertStringContainsString('>=</i><span class="vh">بلا تغيّر</span>', $flat);
        $this->assertStringContainsString('class="chg "', $flat, 'ولا حُكمَ على ما لم يتغيّر');
        // والفرقُ نفسُه عدداً يكفي: لا تُكتب «▲ 0%»
        foreach (['▲' => 2.5, '▼' => -1, '>=<' => 0] as $mark => $d) $this->assertStringContainsString($mark, $this->change(['dir' => $d, 'pct' => (string) $d]));
    }
}
