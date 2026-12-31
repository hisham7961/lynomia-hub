<?php

namespace Tests\Feature\HiddenFields;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Support\HiddenFields\Doors;
use Tests\Support\HiddenFields\Exceptions;
use Tests\Support\HiddenFields\MasksReader;
use Tests\Support\HiddenFields\World;
use Tests\TestCase;

/** ما استُثني من `SweepGuardTest`: لكلِّ بابٍ سببُه، وما لا يتبدّل في عالَمه مُثبَتٌ هنا بدلاً منه */
class SweepExceptionsTest extends TestCase
{
    use Doors, InteractsWithMobileAuth, MasksReader;

    public function test_every_exception_is_a_real_door_named_once_with_a_reason(): void
    {
        $doors = array_map(fn ($m) => "m.show $m", array_keys(hub_modules()));
        foreach (Route::getRoutes() as $r) if (in_array('GET', $r->methods(), true)) $doors[] = $r->getName() ?: $r->uri();
        $opened = [...Exceptions::closed(), ...Exceptions::silent(), ...array_merge(...array_values(Exceptions::SKIPPED))];
        $this->assertSame($opened, array_values(array_unique($opened)), 'بابٌ في موضعين: لا يُفتح ولا يقول شيئاً معاً');
        $this->assertSame([], array_values(array_diff([...$opened, ...array_keys(Exceptions::gates()), ...array_keys(Exceptions::owed())], $doors)), 'أبوابٌ لم تعد موجودة');
        // وبابٌ لا يتغيّر بالمزروع قد يُغلَق بحجب أصله: صفحةُ التحسين تُغلَق بحال مهمّته، ولا تعرض من المزروع شيئاً
        $shut = array_values(array_diff($opened, Exceptions::silent()));
        $this->assertSame([], array_values(array_intersect($shut, array_keys(Exceptions::gates()))));
        $this->assertSame([], array_values(array_intersect($opened, array_keys(Exceptions::owed()))));

        $why = [...array_keys(Exceptions::SKIPPED), ...array_keys(Exceptions::CLOSED), ...array_keys(Exceptions::SILENT), ...array_column(Exceptions::GATES, 0), ...array_keys(Exceptions::OWED)];
        foreach ($why as $reason) $this->assertGreaterThan(8, mb_strlen(trim((string) $reason)), "سببٌ لا يقول شيئاً: «{$reason}»");
        $names = [];
        foreach (hub_modules() as $m => $def) foreach ($def['fields'] as $f) $names[] = "$m.{$f['key']}";
        $said = array_map(fn ($c) => explode('#', $c)[0], array_merge(...array_values(Exceptions::gates()), ...array_values(Exceptions::owed())));
        $this->assertSame([], array_values(array_diff($said, $names)), 'حقولٌ لم تعد في السجلّ');
    }

    /**
     * ثلاثةُ حقولٍ تقرّر ما للقارئ (مهمّةٌ خاصّةٌ به، وسياسةٌ عليه إقرارُها، ومقالٌ عليه قراءتُه) فلا تتبدّل في عالَم
     * المسح (`World::DECIDES`). فهنا: ما طُلب منه يبقى مطلوباً، والحقلُ نفسُه لا تقوله صفحةٌ لمن حُجب عنه.
     */
    public function test_what_is_asked_of_the_reader_stays_and_the_field_that_asks_is_not_shown(): void
    {
        $this->travelTo(now()->setTime(10, 0));   // ساعةٌ واقفة: «حُدّث منذ ثانية» لا يفرّق بين الصفحتين
        $this->seedCore();
        $this->assertSame(['tasks.private', 'policies.ackRequired', 'kb.mustRead'], (new \ReflectionClass(World::class))->getConstant('DECIDES'));

        foreach (['tasks' => ['private', ['title' => 'مهمّةٌ للقارئ', 'status' => 'جديدة']], 'policies' => ['ackRequired', ['title' => 'سياسةٌ للقارئ', 'status' => 'مسودة', 'ver' => '1.0']],
            'kb' => ['mustRead', ['title' => 'مقالٌ للقارئ', 'status' => 'مسودة']]] as $m => [$key, $row]) {
            $class = 'App\\Models\\' . hub_mod($m)['model'];
            $col = collect(hub_mod($m)['fields'])->firstWhere('key', $key)['col'];
            foreach ([[$this->reader([$m => [$key]], ['exp']), true], [$this->reader([], ['exp']), false]] as [$u, $masked]) {
                $id = $class::create($row + ($m === 'tasks' ? ['assignee_id' => $u->id] : []))->id;
                [$api, $phone] = [['Authorization' => 'Bearer ' . $this->apiToken($u)], $this->bearer($this->mobileLogin($u)['access_token'])];
                $seen = [];
                foreach ([0, 0, 1] as $value) {   // والأولى تترك أثرَها: حضوراً، وقفلَ تحريرٍ على السجلّ
                    auth()->forgetGuards();
                    DB::table(hub_mod($m)['table'])->where('id', $id)->update([$col => $value]);
                    foreach (["/m/$m", "/m/$m/$id", "/m/$m/$id/edit", "/m/$m/export"] as $url) $seen[$value][$url] = $this->plainly($this->seenBy($u, $url));
                    auth()->forgetGuards();
                    $seen[$value]['api'] = $this->plainly((string) $this->getJson("/api/v1/$m/$id", $api)->assertOk()->getContent());
                    auth()->forgetGuards();
                    $seen[$value]['mobile'] = $this->plainly((string) $this->getJson("/api/mobile/v1/$m/$id", $phone)->assertOk()->getContent());
                }
                $moved = array_keys(array_filter($seen[0], fn ($page, $url) => $page !== $seen[1][$url], ARRAY_FILTER_USE_BOTH));
                if ($masked) $this->assertSame([], $moved, "$m.$key محجوبٌ وتغيّرت به هذه الصفحات");
                else $this->assertContains("/m/$m/$id", $moved, "$m.$key ظاهرٌ ولا تقوله صفحةُ سجلِّه: فالاختبارُ أعمى");
            }
            if ($m === 'tasks') continue;
            // والمطلوبُ منه يصله وإن حُجب عنه الحقلُ الذي يطلبه
            DB::table(hub_mod($m)['table'])->where('id', $id)->update(['status' => $m === 'kb' ? 'منشور' : 'سارية', $col => 1]);
            $this->assertShows($this->seenBy($this->reader([$m => [$key]]), '/'), [], [$row['title']], "$m.$key");
        }
    }

    private function plainly(string $body): string
    {
        return (string) preg_replace('/"?updated_at"?\W+[\d\-: TZ.]+/', '', self::plain($body));
    }
}
