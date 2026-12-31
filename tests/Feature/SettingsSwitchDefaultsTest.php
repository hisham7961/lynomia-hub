<?php

namespace Tests\Feature;

use App\Support\Platform\Settings;
use Tests\TestCase;

/** مفتاحٌ افتراضُه «مفعَّل» ولم يُضبط: يُعرض مفعَّلاً، وحفظُ الصفحة بلا تغييرٍ لا يُطفئه */
class SettingsSwitchDefaultsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->actingAs($this->owner);
    }

    /** @return array<string, string> كلُّ مفتاحِ تبديلٍ يُكتب من الصفحة، وافتراضُه */
    private static function switches(): array
    {
        $out = [];
        foreach ((array) config('hub_settings.groups') as $items) foreach ($items as $key => $m) if (($m['type'] ?? '') === 'onoff' && empty($m['readonly'])) $out[$key] = (string) $m['default'];

        return $out;
    }

    /** ما يرسله المتصفّحُ لو ضُغط «حفظ» والصفحةُ كما فُتحت @return array<string, string> */
    private function untouched(): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8">' . $this->get(route('settings.edit'))->assertOk()->getContent());
        $sent = [];
        foreach ((new \DOMXPath($dom))->query('//form[@action="' . route('settings.update') . '"]//input[@name] | //form[@action="' . route('settings.update') . '"]//textarea[@name]') as $i) {
            if (! $i instanceof \DOMElement || $i->getAttribute('type') === 'file') continue;
            if (! in_array($i->getAttribute('type'), ['checkbox', 'radio'], true) || $i->hasAttribute('checked')) $sent[$i->getAttribute('name')] = $i->nodeName === 'textarea' ? $i->textContent : $i->getAttribute('value');
        }

        return $sent;
    }

    public function test_حفظُ_الصفحة_كما_فُتحت_لا_يبدّل_مفتاحاً(): void
    {
        $before = array_map(fn (string $k) => Settings::effective($k)['effective'], array_combine(array_keys(self::switches()), array_keys(self::switches())));
        $this->assertGreaterThan(5, count(array_filter($before, fn ($v) => $v === '1')), 'فيها مفعَّلٌ افتراضاً لم يُضبط');

        $this->post(route('settings.update'), $this->untouched())->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($before, array_map(fn (string $k) => Settings::effective($k)['effective'], array_combine(array_keys($before), array_keys($before))));
    }

    public function test_وما_أُطفئ_يُعرض_مطفأً_ويبقى(): void
    {
        $this->post(route('settings.update'), array_diff_key($this->untouched(), ['ask_memory' => 1]))->assertSessionHasNoErrors();
        $this->assertSame('0', Settings::effective('ask.memory')['effective']);

        $again = $this->untouched();
        $this->assertArrayNotHasKey('ask_memory', $again);
        $this->post(route('settings.update'), $again)->assertSessionHasNoErrors();
        $this->assertSame('0', Settings::effective('ask.memory')['effective']);
    }
}
