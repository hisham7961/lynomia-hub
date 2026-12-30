<?php

namespace Tests\Feature\HiddenFields;

use App\Http\Controllers\Web\RoleController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/**
 * **المحجوبُ ليس صفراً.** حجبُ الحقل يُفرغ القائمةَ والعدّادَ خلفه، فتقول الشاشةُ «لا شيء» وهي لا تعلم.
 *
 * كلُّ سطر: [الشاشة، المحجوب، ما لا يُقال لمن حُجب عنه، ما يُقال له]. ومن يرى الحقلَ لا يُقال له شيءٌ من ذلك، ولا
 * يتبدّل عليه ما كان يقرؤه حين لا شيءَ حقاً.
 */
class HiddenIsNotZeroTest extends TestCase
{
    use MasksReader;

    private const CASES = [
        ['/compliance-board', 'compliance.due', '<small>0</small>', '<small>محجوب</small>'],
        ['/w/finance', 'subs.renew', 'لا شيء يستحق أو ينتهي خلال', 'محجوب عن دورك: الاشتراكات'],
        ['/w/finance', 'subs.renew', '<b>0</b><span>يستحق أو ينتهي', '<b>محجوب</b><span>يستحق أو ينتهي'],
        ['/', 'tasks.due', 'لا شيء متأخر', '1 موعدُها محجوب عن دورك'],
        ['/me', 'tasks.due', 'بلا موعد', 'موعدُه محجوب عن دورك<b>1</b>'],
        ['/admin/control', 'okrs.due', 'ولا هدفاً حرجاً متأخّراً', 'أهداف فات موعدها.</p>'],
        ['/recommendations', 'okrs.due', 'لا توصيات الآن — لا خدمات', 'أهداف فات موعدها.</p>'],
    ];

    public function test_a_hidden_field_is_said_hidden_not_none(): void
    {
        $this->seedCore();
        $wrong = [];
        foreach (self::CASES as [$url, $hide, $gone, $said]) {
            [$module, $key] = explode('.', $hide);
            foreach (['blind' => [$module => [$key]], 'sees' => []] as $who => $rules) {
                $html = $this->page($rules, $url);
                if (str_contains($html, $said) !== ($who === 'blind')) $wrong[] = "$url — $hide " . ($who === 'blind' ? 'محجوبٌ ولم يُقل' : 'ظاهرٌ وقيل') . " «{$said}»";
                if (str_contains($html, $gone)) $wrong[] = "$url — $hide " . ($who === 'blind' ? 'محجوبٌ' : 'ظاهرٌ وله ما يُعدّ') . " وقيل «{$gone}»";
            }
        }
        $this->assertSame([], $wrong, implode("\n", $wrong));
    }

    /** صفحةُ قارئٍ له مهمّةٌ فات موعدُها، وعند شركته ما يستحقّ قريباً */
    private function page(array $hide, string $url): string
    {
        $u = $this->reader($hide, array_keys(RoleController::FLAGS));
        $day = fn (int $n) => now()->addDays($n)->toDateString();
        foreach ([
            'tasks' => ['title' => 'مهمة الواحة', 'assignee_id' => $u->id, 'status' => 'قيد التنفيذ', 'due' => $day(-3)],
            'subscriptions' => ['service' => 'خدمة الواحة', 'status' => 'نشط', 'renew' => $day(5)],
            'compliance_items' => ['title' => 'تجديد الرخصة', 'status' => 'سارٍ', 'due' => $day(3)],
            'objectives' => ['title' => 'هدف الشركة', 'status' => 'قيد التنفيذ', 'level' => 'الشركة', 'due' => $day(-9)],
        ] as $t => $row) {
            DB::table($t)->delete();
            DB::table($t)->insert($row + ['id' => (string) Str::uuid(), 'version' => 1, 'created_at' => now()->subDays(40), 'updated_at' => now()->subDays(40)]);
        }

        // بلا مسافاتٍ بين الوسوم
        return trim((string) preg_replace(['/>\s+/', '/\s+</', '/\s+/'], ['>', '<', ' '], $this->seenBy($u, $url)));
    }
}
