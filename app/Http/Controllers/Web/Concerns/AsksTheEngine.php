<?php

namespace App\Http\Controllers\Web\Concerns;

use App\Models\Company;
use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Life\NotSo;
use App\Support\Connect\Runs\RunRefused;
use App\Support\Connect\Said;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * أبوابُ «الموصلات». الترتيبُ في كلٍّ منها: الحقُّ (٤٠٣ ثمّ ٤٠٤)، فتأكيدُ الهويّة حيث يلزم، فالفعل.
 *
 * وما منعه المحرّكُ يعود جملتَه إلى الصفحة نفسِها ومعه ما كُتب في الحقول، إلا السرّ: لا يعود إلى حقلٍ ولا يُكتب في جلسة.
 * فلا يُنادى `validate()` على طلبٍ فيه `secrets`: ما يرفضه يكتب المدخلاتِ كلَّها في الجلسة.
 */
trait AsksTheEngine
{
    /** من يرى حساباتِ المصادر وصحّتَها */
    protected function reader(Request $r): User
    {
        $user = $r->user();
        $no = Keepers::denied($user instanceof User ? $user : null);

        return $no === null && $user instanceof User ? $user : abort(403, (string) $no);
    }

    /** من يديرها: المالكُ أو من مُنح ذلك بعينه */
    protected function keeper(Request $r): User
    {
        $user = $this->reader($r);
        abort_unless(hub_can($user, Keepers::MODULE, Keepers::KEY), 403, 'إدارة حسابات المصادر لمن مُنح هذا الحق');

        return $user;
    }

    /**
     * يُفعل، ثمّ يعود الشخصُ إلى حيث كان ومعه ما وقع.
     *
     * @param  Closure(): mixed  $do  يعيد جملةَ ما وقع، أو جواباً كاملاً
     * @param  ?string  $to  إلى أين بعد أن يقع
     * @param  ?string  $from  أين كان، حيث لا تُفتح صفحتُه مرّةً أخرى: ما يُعرض فيه السرُّ جوابٌ لطلبٍ لا عنوانَ له
     */
    protected function tell(Closure $do, ?string $to = null, ?string $from = null): mixed
    {
        try {
            $said = $do();
        } catch (NotSo|RunRefused|Refused $not) {
            return $this->refused($not, $from);
        }
        $to ??= $from;

        return is_string($said) ? ($to === null ? back() : redirect()->to($to))->with('ok', $said) : $said;
    }

    /** ما يخصّ حقلاً يُكتب عنده، وما يخصّ الفعلَ كلَّه جملةً فوق الصفحة */
    private function refused(NotSo|RunRefused|Refused $not, ?string $from): RedirectResponse
    {
        $of = $said = [];
        foreach ($not instanceof NotSo ? $not->problems : [] as $one) {
            $field = Said::field($one);
            if ($field !== null) $of[(str_starts_with($one, 'secret') ? 'secrets.' : 'settings.').$field][] = Said::problem($one);
            elseif ($one === 'name_missing') $of['name'][] = Said::problem($one);
            else $said[] = Said::problem($one);
        }
        if (! $not instanceof NotSo) $said[] = $not instanceof RunRefused ? $not->getMessage() : Said::why($not->why, $not->detail);
        $back = ($from === null ? back() : redirect()->to($from))->withInput(request()->except('secrets'))->withErrors($of);
        if ($said !== []) $back->with('err', implode(' ', array_unique($said)));

        return $not instanceof NotSo && $not->sources !== [] ? $back->with('like', ['why' => $not->problems[0], 'ids' => $not->sources]) : $back;
    }

    /**
     * المصادرُ التي ذكرها المنعُ الأخير («يشبه هذا») ولماذا. وما لا يراه القارئُ منها يُعدّ ولا يُسمّى.
     *
     * @return array{why: string, those: array<string, string>, hidden: int}|null
     */
    protected function like(User $user): ?array
    {
        $like = (array) session('like', []);
        $ids = array_filter((array) ($like['ids'] ?? []), is_string(...));
        if ($ids === []) return null;
        $all = ConnectSource::whereKey($ids)->orderBy('name')->orderBy('id')->get();
        $seen = $all->isEmpty() ? [] : Keepers::readers($user, array_values(array_unique($all->pluck('company_id')->map(strval(...))->all())));
        $those = $all->filter(static fn (ConnectSource $one): bool => in_array((string) $one->company_id, $seen, true));

        return ['why' => hub_str($like['why'] ?? ''), 'those' => $those->pluck('name', 'id')->all(), 'hidden' => $all->count() - $those->count()];
    }

    /**
     * الشركاتُ التي يُسند إليها هذا الشخصُ ويربط لها.
     *
     * @return array<string, string> أسماؤها بمعرّفها
     */
    protected static function keeps(User $user): array
    {
        $ids = Keepers::companies($user);

        return $ids === [] ? [] : Company::query()->whereIn('id', $ids)->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all();
    }

    /** يومٌ كما يرسله حقلُ التاريخ، أو فارغ. وما ليس يوماً يُقال */
    protected static function day(Request $r, string $field): ?CarbonImmutable
    {
        $told = trim(hub_str($r->input($field)));
        if ($told === '') return null;
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $told) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $told) : null;
        // الثلاثون من شباط يصير يوماً آخر ولا يُقال
        abort_unless($day instanceof CarbonImmutable && $day->format('Y-m-d') === $told, 422, 'اكتب التاريخ يوماً صحيحاً');

        return $day;
    }

    /** رقمُ صفٍّ كما في العنوان. ويُنظر فيه بعد الحقّ لا قبله: من لا حقَّ له يُقال له ذلك أيّاً كان ما كتب */
    protected static function number(string $told): int
    {
        return ctype_digit($told) ? (int) $told : abort(404);
    }
}
