<?php

namespace Tests\Feature\AskHub;

use App\Models\Role;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * **السرُّ لا يبلغ النموذج** — مهما كان دورُ السائل.
 *
 * الحقلُ من نوع `sec` مخزَّنٌ مشفّراً ويفكّه النموذجُ عند القراءة، ورؤيتُه على الشاشة تمرّ
 * بعلم الأسرار والتصعيد وأثر الكشف. وأداةُ «اسأل Hub» كانت تقرؤه كأيِّ نصٍّ فتُسلّمه لمزوّد
 * الذكاء صريحاً. والاختبارُ يمرّ على **كلِّ** حقلٍ سرّيٍّ في السجلّ، فوحدةٌ تُضاف غداً تدخله
 * من تلقاء نفسها.
 */
class AskSecretFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = 'Blue-Horse-77-Lantern';

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $modules = array_keys(config('hub.modules'));
        $role = Role::create(['name' => 'سائلٌ واسع', 'scope' => 'all',
            'flags' => [AskPolicy::FLAG => 1, 'secrets' => 1, 'copysec' => 1],
            'matrix' => collect($modules)->mapWithKeys(fn ($m) => [$m => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]])->all()]);
        $this->boss = User::create(['name' => 'سائل', 'email' => 'sec@ask.local', 'password' => 'Secret!2026x',
            'role_id' => $role->id, 'status' => 'نشط', 'password_changed_at' => now()]);
        $this->actingAs($this->boss);
    }

    /** كلُّ عمودٍ سرّيّ: نوعُه `sec` في السجلّ أو مُعلَنٌ في `AUDIT_SECRET` @return list<array{0:string,1:string,2:string,3:string}> */
    private function secrets(): array
    {
        $out = [];
        foreach (hub_modules() as $key => $def) {
            $class = '\\App\\Models\\' . ($def['model'] ?? '');
            if (empty($def['model']) || ! class_exists($class)) continue;
            $audit = defined("$class::AUDIT_SECRET") ? $class::AUDIT_SECRET : [];
            foreach ($def['fields'] as $f) {
                $col = (string) ($f['col'] ?? $f['key']);
                if (($f['type'] ?? '') === 'sec' || in_array($col, $audit, true)) $out[] = [$key, $class, (string) $f['key'], $col];
            }
        }

        return $out;
    }

    public function test_no_tool_hands_a_secret_to_the_model(): void
    {
        $secrets = $this->secrets();
        $this->assertGreaterThanOrEqual(4, count($secrets), 'السجلُّ فقد حقولَه السرّيّة أو تغيّر شكلُه');

        foreach ($secrets as [$module, $class, $key, $col]) {
            $def = hub_mod($module);
            $name = (string) ($def['display'] ?? 'name');
            $display = (string) (collect($def['fields'])->firstWhere('key', $name)['col'] ?? $name);
            $rec = $class::create([$display => 'سجلُّ الاختبار 771234', $col => self::MARK]);
            $this->assertSame(self::MARK, $rec->fresh()->{$col}, "$module.$key لا يُقرأ — فالاختبارُ لا يختبر شيئاً");

            $this->assertNotContains($key, AskTools::catalog($this->boss)[$module]['fields'], "$module.$key في فهرس الأدوات");
            foreach ([
                ['hub_record', ['module' => $module, 'id' => (string) $rec->id]],
                ['hub_list', ['module' => $module]],
                ['hub_search', ['q' => '771234']],
                ['hub_search', ['q' => self::MARK]],
            ] as [$tool, $args]) {
                $json = json_encode(AskTools::run($tool, $args, $this->boss, 4000), JSON_UNESCAPED_UNICODE);
                $this->assertStringNotContainsString(self::MARK, $json, "$tool سلّم $module.$key");
            }

            // ولا يُستدَلّ على السرّ بالترشيح عليه
            foreach (['hub_list', 'hub_count'] as $tool) {
                $r = AskTools::run($tool, ['module' => $module,
                    'filters' => [['field' => $key, 'op' => 'contains', 'value' => 'e']]], $this->boss);
                $this->assertFalse($r['ok'], "$tool رشّح على $module.$key");
            }
        }
    }
}
