<?php

namespace Tests\Feature\HiddenFields;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\HiddenFields\PremierWorld;
use Tests\Support\HiddenFields\Sweep;
use Tests\TestCase;

/**
 * **الحارسُ الدائم:** لا بابَ قراءةٍ (GET) يقول حقلاً محجوباً: لا قيمتَه، ولا رقماً أو ترتيباً أو لوناً أو نصّاً بُني عليه.
 *
 * يفتح أبوابَ التطبيق كلَّها كما هي في سجلِّ المسارات، بكلِّ وحداته وحقوله؛ فالبابُ الجديدُ والحقلُ الجديدُ يدخلانه
 * بلا سطرٍ هنا. كيف يقيس: `Tests\Support\HiddenFields\Sweep`. وما استُثني وسببُه: `Exceptions`.
 *
 * **وإن سقط** فالرسالةُ تسمّي البابَ ورابطَه، والحقلَ إن طُبعت قيمتُه، وما كان في الصفحة وما صار. والعلاجُ من
 * `App\Support\Platform\Modules\FieldMask` (وأيّامُ الحضور من `DayMask`)، لا بسطرٍ في الاستثناءات.
 *
 * **ويعمل على SQLite وحدها:** الحجبُ في PHP لا في المحرّك، وترتيبُ ما تتساوى قيمُه قرعةٌ على MySQL، فتختلف صفحتان بلا
 * تسرّب. ولتشغيله عليها عمداً: `SWEEP_ENGINE=any`.
 */
class SweepGuardTest extends TestCase
{
    use Sweep;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'sqlite' && getenv('SWEEP_ENGINE') !== 'any') $this->markTestSkipped('الحجبُ في PHP لا في المحرّك، فيكفيه SQLite');
    }

    /** @return array<string, array{0: \Closure(string, string): bool}> */
    public static function shares(): array
    {
        $api = fn (string $u) => str_starts_with($u, 'api/');
        $module = fn (string $u) => str_contains($u, '{module}');
        $premier = fn (string $n) => preg_match(PremierWorld::DOORS, $n) === 1;

        return [
            'صفحةُ السجلّ في كلِّ وحدة' => [fn (string $n, string $u) => $n === 'm.show'],
            'بقيّةُ شاشات الوحدات: قائمةٌ ولوحٌ ونموذجٌ وتصدير' => [fn (string $n, string $u) => $module($u) && ! $api($u) && $n !== 'm.show' && ! $premier($n)],
            'الشاشاتُ الخاصّة' => [fn (string $n, string $u) => ! $module($u) && ! $api($u) && ! $premier($n)],
            'الواجهاتُ البرمجيّةُ والجوال' => [fn (string $n, string $u) => $api($u) && ! $premier($n)],
            'أقسامُ الشركة: دفاترُها ومبيعاتُها ومخزونُها وخطّتُها والتزاماتُها' => [fn (string $n, string $u) => $premier($n)],
        ];
    }

    #[DataProvider('shares')]
    public function test_no_door_says_a_hidden_field(\Closure $mine): void
    {
        $this->sweep($mine);
    }
}
