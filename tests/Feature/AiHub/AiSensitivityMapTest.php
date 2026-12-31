<?php

namespace Tests\Feature\AiHub;

use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\Sensitivity;
use Tests\TestCase;

/**
 * (C-013) `config/ai_sensitivity.php` يصف كلَّ ما في النظام. حقلٌ أو أداةٌ أو ميزةٌ جديدة تُسقط هذا الملفَّ باسمها حتى
 * تُكتب درجتُها، وهي حتى ذلك «مقيدة».
 */
class AiSensitivityMapTest extends TestCase
{
    /** @return array<string, list<string>> الوحدة ⇒ كلُّ حقلٍ مكتوبٍ لها، بالتكرار إن تكرّر */
    private function written(): array
    {
        $out = [];
        foreach ((array) config('ai_sensitivity.modules') as $m => $levels) {
            $this->assertSame([], array_diff(array_keys($levels), C::levels()), 'درجةٌ لا نعرفها في ' . $m);
            $out[$m] = array_merge(...array_values(array_map(fn (string $s) => preg_split('/\s+/', trim($s)), $levels)));
        }

        return $out;
    }

    public function test_كلُّ_وحدةٍ_وحقلٍ_له_درجةٌ_واحدة(): void
    {
        $written = $this->written();
        $missing = $stale = $twice = [];
        foreach (hub_modules() as $m => $def) {
            $keys = array_column($def['fields'], 'key');
            foreach (array_diff($keys, $written[$m] ?? []) as $k) $missing[] = "$m.$k";
            foreach (array_diff($written[$m] ?? [], $keys) as $k) $stale[] = "$m.$k";
            foreach (array_count_values($written[$m] ?? []) as $k => $n) if ($n > 1) $twice[] = "$m.$k";
        }
        $this->assertSame([], $missing, 'بلا درجة، فهي «مقيدة». أضفها إلى config/ai_sensitivity.php');
        $this->assertSame([], $stale, 'حقولٌ لم تعد في السجلّ');
        $this->assertSame([], $twice);
        $this->assertSame([], array_diff(array_keys($written), array_keys(hub_modules())), 'وحداتٌ لم تعد في السجلّ');
        $this->assertGreaterThan(1000, array_sum(array_map('count', $written)));
    }

    /** ما يحجبه النظامُ أصلاً عن أكثر الأدوار لا يكون هنا «داخلياً» */
    public function test_الحقولُ_الحسّاسةُ_والأسرارُ_لا_تنزل(): void
    {
        foreach ((array) config('hub_field_sec') as $m => $keys) {
            foreach ((array) $keys as $k) $this->assertContains(Sensitivity::field($m, $k), [C::CONFIDENTIAL, C::RESTRICTED], "$m.$k");
        }
        $secrets = 0;
        foreach (hub_modules() as $m => $def) {
            foreach ($def['fields'] as $f) {
                if ($f['type'] !== 'sec') continue;
                $secrets++;
                $this->assertSame(C::RESTRICTED, Sensitivity::field($m, $f['key']), "$m.{$f['key']}");
            }
        }
        $this->assertGreaterThan(3, $secrets);
        foreach (['phone', 'email', 'civilId', 'iban', 'salary', 'passport', 'leaveBal'] as $k) $this->assertSame(C::RESTRICTED, Sensitivity::field('hr', $k), $k);
        foreach (preg_split('/\s+/', (string) config('ai_sensitivity.people')) as $m) $this->assertNotNull(hub_mod($m), $m);
    }

    public function test_كلُّ_أداةٍ_في_اسأل_Hub_لها_درجة(): void
    {
        $fromRows = ['hub_list', 'hub_record', 'hub_search', 'hub_semantic', 'hub_findings', 'hub_waiting', 'hub_proposals', 'hub_impact'];
        $listed = array_keys((array) config('ai_sensitivity.tools'));
        $this->assertSame([], array_values(array_diff(AskTools::names(), $fromRows, $listed)), 'أداةٌ بلا درجة. أضفها إلى config/ai_sensitivity.php');
        $this->assertSame([], array_values(array_diff($listed, AskTools::names())), 'أدواتٌ لم تعد قائمة');
        foreach ((array) config('ai_sensitivity.tools') as $t => $l) $this->assertTrue(C::known($l), $t);
    }

    /** خيارٌ في قائمةٍ يقول إن السجلَّ راتبُ أحدٍ أو إجازتُه: إمّا الوحدةُ عن أشخاصٍ، وإمّا مكتوبٌ في `raises`، وإمّا ممّا نُظر فيه هنا بسببه */
    public function test_كلُّ_خيارٍ_عن_راتبٍ_أو_إجازةٍ_أو_مرضٍ_محسوم(): void
    {
        $seen = [
            'budgets.cat = رواتب وأتعاب' => 'ميزانيةُ بندٍ لا راتبُ أحد',
            'policies.cat = إجازات' => 'سياسةٌ عامة',
            'requests.reqType = توظيف' => 'طلبُ وظيفةٍ لا موظف',
            'kb.cat = تعليمات موظفين' => 'مقالةُ شرح',
            'okrs.level = موظف' => 'مستوى الهدف',
            'autos.trigger = موظف جديد' => 'محفّزُ أتمتة',
            'deps.depType = موظف' => 'نوعُ ما يعتمد عليه',
        ];
        $people = preg_split('/\s+/', (string) config('ai_sensitivity.people'));
        $open = $raised = [];
        foreach (hub_modules() as $m => $def) {
            foreach ($def['fields'] as $f) {
                foreach ((array) ($f['options'] ?? []) as $o) {
                    if (in_array($m, $people, true) || ! is_string($o) || ! preg_match('/راتب|رواتب|أجور|إجاز|(?<!م)مرض(?!ّ|ية)|مرضية|سلفة|مكافأة|إنذار|استقال|(?<!\p{L})موظف|توظيف/u', $o)) continue;
                    if (Sensitivity::field($m, $f['key']) === C::RESTRICTED) continue;
                    if (\Illuminate\Support\Str::contains($o, Sensitivity::raises($m)[$f['col'] ?? $f['key']] ?? [])) $raised[] = "$m.{$f['key']}";
                    elseif (! isset($seen["$m.{$f['key']} = $o"])) $open[] = "$m.{$f['key']} = $o";
                }
            }
        }
        sort($raised);
        $this->assertSame([], $open, 'أضف الحقلَ إلى raises في config/ai_sensitivity.php، أو اكتب هنا لماذا لا يخصّ شخصاً');
        $this->assertSame(['approvals.type', 'fin.cat', 'recur.cat'], $raised);
    }

    /** ما في `numbers` لا يُعدّ ما فيه هاتفاً، فلا يُكتب فيه إلا اسمُ حقلِ مستندٍ قائم */
    public function test_حقولُ_أرقام_المستندات_قائمةٌ_وليست_لشخص(): void
    {
        $keys = [];
        foreach (hub_modules() as $m => $def) foreach ($def['fields'] as $f) $keys[$f['key']][] = Sensitivity::field($m, $f['key']);
        foreach (preg_split('/\s+/', (string) config('ai_sensitivity.numbers')) as $k) {
            $this->assertArrayHasKey($k, $keys, $k);
            $this->assertNotContains(C::RESTRICTED, $keys[$k], $k . ': حقلٌ مقيدٌ لا يُعفى رقمُه');
        }
    }

    /** كلُّ اسم ميزةٍ يُمرَّر إلى `GovernedCompletion::authorize` في `app/` مكتوبٌ بدرجته */
    public function test_كلُّ_ميزةٍ_تنادي_نموذجاً_لها_درجة(): void
    {
        $names = ['ask', 'probe', 'benchmark'];   // تمرّ بمولِّد السؤال أو بالفحص، لا بـ`authorize`
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() !== 'php' || $f->getFilename() === 'GovernedCompletion.php') continue;
            $code = (string) file_get_contents($f->getPathname());
            preg_match_all('/GovernedCompletion::authorize\((?:[^,()]|\([^()]*\))+,(?:[^,()]|\([^()]*\))+,\s*([\w:\\\\]+)/u', $code, $m);
            $this->assertCount(substr_count($code, 'GovernedCompletion::authorize('), $m[1], $f->getFilename() . ': نداءٌ لم يُقرأ اسمُ ميزته');
            $class = 'App\\' . str_replace(['/', '.php'], ['\\', ''], substr($f->getPathname(), strlen(app_path()) + 1));
            foreach ($m[1] as $const) {
                [$of, $name] = explode('::', $const);
                $names[] = (string) (new \ReflectionClassConstant($of === 'self' ? $class : 'App\\Support\\Ai\\Routing\\' . $of, $name))->getValue();
            }
        }
        $names = array_values(array_unique($names));
        sort($names);
        $listed = array_keys((array) config('ai_sensitivity.features'));
        sort($listed);
        $this->assertSame($names, $listed);
        $this->assertGreaterThan(12, count($names), 'المسحُ لم يجد المنادين');
    }

    public function test_ما_لا_نعرفه_مقيد(): void
    {
        $this->assertSame(C::RESTRICTED, Sensitivity::field('clients', 'cf_جديد'));
        $this->assertSame(C::RESTRICTED, Sensitivity::field('وحدة', 'name'));
        $this->assertSame(C::RESTRICTED, Sensitivity::feature('ميزة'));
        $this->assertSame(C::RESTRICTED, Sensitivity::result(['tool' => 'hub_جديدة', 'rows' => []]));
        config()->set('ai_sensitivity.features.ask', 'سري جداً');
        $this->assertSame(C::RESTRICTED, Sensitivity::feature('ask'), 'خطأٌ في الملفّ لا يفتح باباً');
    }

    /** الدرجةُ ممّا حُمل لا من الوحدة: صفٌّ بلا الهاتف ليس صفّاً به */
    public function test_درجةُ_النتيجة_من_حقولها_المملوءة(): void
    {
        $list = fn (array $row) => Sensitivity::result(['tool' => 'hub_list', 'module' => 'hr', 'rows' => [$row]]);

        $this->assertSame(C::CONFIDENTIAL, $list(['id' => 'x', 'name' => 'سامر', 'phone' => '']));
        $this->assertSame(C::RESTRICTED, $list(['id' => 'x', 'name' => 'سامر', 'phone' => '0790001122']));
        $this->assertSame(C::PUBLIC, Sensitivity::result(['tool' => 'hub_list', 'module' => 'hr', 'rows' => []]), 'لا صفَّ فلا شيءَ حُمل');
        $this->assertSame(C::INTERNAL, Sensitivity::result(['tool' => 'hub_count', 'module' => 'hr', 'rows' => [], 'count' => 4]));
        $this->assertSame(C::CONFIDENTIAL, Sensitivity::result(['tool' => 'hub_search', 'rows' => [['module' => 'servers', 'name' => 'خادم'], ['module' => 'clients', 'name' => 'عميل']]]));
        $this->assertSame(C::RESTRICTED, Sensitivity::result(['tool' => 'hub_findings', 'module' => null, 'rows' => [['module' => 'leaves', 'finding' => '…']]]));
        $this->assertSame(C::CONFIDENTIAL, Sensitivity::about('servers'));
        $this->assertSame(C::CONFIDENTIAL, Sensitivity::name('changeorders'), 'حقلُ العرض باسم عموده');
    }

    public function test_الترتيبُ_والسقفُ_المجهول(): void
    {
        $this->assertSame([false, false, true, true], [C::exceeds(C::PUBLIC, C::INTERNAL), C::exceeds(C::INTERNAL, C::INTERNAL), C::exceeds(C::CONFIDENTIAL, C::INTERNAL), C::exceeds(C::PUBLIC, 'غير معروف')]);
        $this->assertTrue(C::exceeds('غير معروفة', C::RESTRICTED));
        $this->assertSame([C::PUBLIC, C::CONFIDENTIAL, C::RESTRICTED], [C::highest(), C::highest(C::INTERNAL, C::CONFIDENTIAL, C::PUBLIC), C::highest(C::PUBLIC, 'غير معروفة')]);
    }
}
