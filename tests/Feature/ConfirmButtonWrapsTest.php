<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * الضغطةُ الأولى على زرٍّ يطلب التأكيد تضع السؤالَ مكان نصّه (`arm()` في `app.js`). وكان السؤالُ يُكتب في سطرٍ واحد
 * فيمدُّ الصفحةَ عرضاً حتى ٣١٠ بكسل على ١٠٢٤، ويخرج آخرُه، وفيه «اضغط للتأكيد»، من الشاشة.
 * القياسُ بالمتصفّح في تقرير الدفعة؛ وهذا يمسك القاعدةَ التي تمنع عودته.
 */
class ConfirmButtonWrapsTest extends TestCase
{
    /** @return array<string, string> كلُّ قاعدةٍ آخرُ محدِّدها يطابق النمط: «الملف · المحدِّد» ⇒ تصريحاتها */
    private function rules(string $subject): array
    {
        $found = [];
        foreach (array_merge(glob(public_path('css/*.css')) ?: [], glob(public_path('css/pages/*.css')) ?: []) as $file) {
            $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($file));
            preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $all, PREG_SET_ORDER);
            foreach ($all as [, $selectors, $body]) {
                foreach (preg_split('/,(?![^(]*\))/', $selectors) ?: [] as $one) {
                    // ما بين قوسي `:not()` و`:has()` شرطٌ لا هدف
                    $bare = trim((string) preg_replace('/:(?:not|has)\([^)]*\)/', '', $one));
                    if (preg_match($subject, $bare)) {
                        $found[basename($file) . ' · ' . trim($one)] = str_replace(' ', '', $body);
                    }
                }
            }
        }

        return $found;
    }

    public function test_سؤالُ_التأكيد_يلتفّ_في_مكانه_ولا_يمدّ_الصفحة(): void
    {
        $armed = $this->rules('/\.confirming$/');
        $this->assertArrayHasKey('app.css · .confirming', $armed, 'القاعدةُ التي يلبسها الزرُّ بعد الضغطة الأولى اختفت');

        $rule = $armed['app.css · .confirming'];
        foreach ([
            'white-space:normal!important' => '`.btn` في الشرائط يمنع الالتفافَ بمحدِّدٍ أقوى، فبلا !important يعود السطرُ الواحد',
            'max-width:100%' => 'بلا حدٍّ يتّسع الزرُّ بقدر السؤال',
            'overflow-wrap:anywhere' => 'السؤالُ يحمل أسماءً يكتبها الناس، وقد تطول بلا فراغٍ واحد',
            'display:inline-block!important' => 'الزرُّ صندوقٌ مرن، فيصير السؤالُ و«اضغط للتأكيد» عمودين ضيّقين',
        ] as $say => $why) {
            $this->assertStringContainsString($say, $rule, $why);
        }

        foreach ($armed as $where => $body) {
            $this->assertStringNotContainsString('nowrap', $body, "{$where} يعيد السؤالَ سطراً واحداً");
        }
    }

    public function test_شريطُ_أفعال_البطاقة_يلتفّ_حين_يُسأل_فيه(): void
    {
        $acts = $this->rules('/\.fx-acts$/');

        $this->assertStringContainsString('flex-wrap:wrap', $acts['ux-faces.css · .fx-acts:has(.confirming)'] ?? '',
            'أيقوناتُ البطاقة ثلاثٌ في سطر، فالسؤالُ بلا التفافٍ يدفع أخواتِه خارج الشاشة');
    }

    /** الحارسان أعلاه يحرسان الصنفَ الذي يضعه السكربت فعلاً، لا اسماً قديماً */
    public function test_السكربتُ_يضع_الصنفَ_المحروس(): void
    {
        $this->assertStringContainsString("btn.classList.add('confirming')", (string) file_get_contents(public_path('js/app.js')));
    }
}
