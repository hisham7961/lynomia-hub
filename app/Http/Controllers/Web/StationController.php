<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Station;
use App\Models\StationAssignment;
use App\Models\User;
use App\Support\Assets\Custody;
use App\Support\Platform\FlowRunner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **المحطات — المقعدُ الدائم** (Work OS · الطور F · WP-F.1 · §25–27).
 *
 * الـCRUD/العرض/التصدير تخدمها `ModuleController` (وحدةُ `stations` في السجل)؛ هذا
 * المتحكّمُ يضيف ما لا يقدر عليه المحرّكُ العامّ فقط:
 *
 *   · **`s/{code}`** — مسحُ ملصق المحطة: كودٌ ← صفحتُها. مُنطَّقٌ كغيره (خارجَ
 *     الشركة ٤٠٤ لا كشفَ وجود)، **داخلَ auth** (QR يتطلّب دخولاً) — نظيرُ
 *     `CustodyController::byCode` (`c/{code}`) حرفاً.
 *   · **الإسناد/الإخلاء** — تغييرُ شاغلِ المقعد عبر **معاملةٍ مقفلةٍ مُدقَّقة** (نمطُ
 *     `Custody::move` DB::transaction): تكتب صفَّ تاريخٍ في `station_assignments`
 *     **وتحدّث** `stations.current_employee_id` معاً، فلا يتغيّر مقعدٌ بلا أثر. هذا
 *     هو الطريقُ الوحيدُ لكتابة `current_employee_id` (الحقلُ مقفلٌ في السجل عن CRUD).
 *
 * **الحرّاسُ على كلّ مسار (لا إخفاءَ رابط):**
 *   · `hub_can('stations', v/e)` — الصلاحيةُ من مصفوفة الدور.
 *   · عزلُ الشركة: `hub_scope(Station::query(),'stations')->findOrFail` — لمحطةِ
 *     شركةٍ أجنبيةٍ ٤٠٤ (IDOR).
 *   · العميلُ (`account_type=client`) ٤٠٤ على كلّ مسارٍ هنا: `PortalGuard` قائمةٌ
 *     بيضاء، والمحطاتُ **ليست** فيها — فوق المصفوفة (داخليّةٌ فقط).
 */
class StationController extends Controller
{
    /** المحطةُ بنطاق القارئ — بوّابةُ العزل: شركةٌ أجنبيةٌ ٤٠٤ لا كشفَ وجود */
    protected function scoped(?string $id): Station
    {
        abort_unless(filled($id), 404);

        return hub_scope(Station::query(), 'stations')->findOrFail($id);
    }

    /**
     * مسحُ الملصق: كودٌ ← صفحةُ المحطة. مُنطَّقٌ كغيره — وكودٌ خارج نطاق القارئ
     * يردّ ٤٠٤ لا صفحةً ولا رسالةً تُثبت وجودَه (نظيرُ `CustodyController::byCode`).
     */
    public function byCode(string $code)
    {
        abort_unless(hub_can(auth()->user(), 'stations', 'v'), 403, 'لا تملك عرض المحطات');

        $s = hub_scope(Station::query(), 'stations')->where('code', $code)->firstOrFail();

        return redirect()->route('m.show', ['stations', $s->id]);
    }

    /**
     * إسنادُ المحطة لموظف — **معاملةٌ واحدةٌ مقفلة** (نمطُ `Custody::move`): تُقفل
     * المحطةُ (`lockForUpdate`) فلا يسندها معالجان معاً، ثم تُكتب حركةُ الإسناد
     * ويُحدَّث `current_employee_id` — الأثرُ والحالةُ معاً أو لا شيء.
     */
    public function assign(Request $r, string $id)
    {
        abort_unless(hub_can(auth()->user(), 'stations', 'e'), 403, 'لا تملك تعديل المحطات');
        $station = $this->scoped($id);

        $d = $r->validate([
            'user_id' => ['required', 'uuid', 'exists:users,id'],
            'note'    => ['nullable', 'string'],
            // **عهدةُ الشاغلِ تتبعه — بخيارٍ لا إجبار** (بلاغُ المالك · §30)
            'move_custody' => ['nullable'],
        ]);

        // داخليّةٌ فقط: لا يُسنَد مقعدٌ داخليٌّ لحساب عميل (يُحسَم بالتصنيف الصلب لا الاستنتاج)
        $user = User::find($d['user_id']);
        if (! $user || hub_is_client($user)) {
            throw ValidationException::withMessages(['user_id' => 'المحطاتُ داخليّةٌ — لا تُسنَد لحساب عميل']);
        }

        // **المُسنَدُ ضمنَ نطاقِ شركاتِ القارئ** (Permissions 360 · 12.5): قارئٌ معزولٌ على
        // شركاتٍ لا يُسنِدُ مقعدَه لمستخدمٍ من شركةٍ أخرى (المحطةُ منطَّقةٌ بـscoped، والمُسنَدُ
        // يُنطَّق كذلك). مستخدمٌ بلا شركةٍ (نطاقٌ شامل) يمرّ.
        if (($cids = hub_company_ids()) !== null) {
            $uco = \App\Support\Access\CompanyGrants::listed($user);
            if ($uco !== null && ! array_intersect($uco, $cids)) {
                throw ValidationException::withMessages(['user_id' => 'هذا المستخدمُ خارجَ نطاقِ شركاتك']);
            }
        }

        DB::transaction(function () use ($station, $user, $d) {
            // إقفالُ الصفِّ يمنع سباقَ الإسناد المتزامن (نمطُ الحركة المقفلة)
            $locked = Station::whereKey($station->id)->lockForUpdate()->firstOrFail();

            StationAssignment::create([
                'station_id' => $locked->id,
                'user_id'    => $user->id,
                'company_id' => $locked->company_id,
                'action'     => 'assign',
                'at'         => now(),
                'note'       => isset($d['note']) && $d['note'] !== '' ? hub_fit((string) $d['note'], 500) : null,
                'by_id'      => auth()->id(),
            ]);

            $locked->current_employee_id = $user->id;
            $locked->save();
            $station->setRawAttributes($locked->getAttributes(), true);
        });

        hub_audit('إسناد محطة', 'stations', $station->id, (string) $station->code,
            ['after' => ['user_id' => $user->id]]);
        $this->fire('assigned', $station);

        $moved = $this->moveHeldCustody($station, $user, (bool) ($d['move_custody'] ?? false));

        $msg = 'أُسنِدت المحطةُ «' . $station->code . '» إلى ' . $user->name;
        if ($moved > 0) $msg .= ' — ونُقلت ' . $moved . ' من عهدتِه إلى المقعد';

        return redirect()->route('m.show', ['stations', $station->id])->with('ok', $msg);
    }

    /**
     * إخلاءُ المحطة — يُفرّغ الشاغلَ ويكتب حركةَ إخلاءٍ تحفظ من كان يجلس، في المعاملةِ
     * المقفلةِ نفسها. حركةُ الإخلاء تبقى أثراً بعد مغادرة الموظف.
     */
    /**
     * **عهدةُ الشاغلِ تتبعه إلى مقعدِه** (بلاغُ المالك: «لا تنتقل عهدُ الشخص للمحطة»).
     *
     * النظامُ كان يملك القطعتَين ولا يملك السلك: `assets.holder_id` و
     * `assets.station_id` عمودان **منفصلان** ومقفلان خلفَ `Custody` المُدقَّقة،
     * و`Custody::assignStation()` مكتوبةٌ وتعمل — ولم يكن أحدٌ يستدعيها عند
     * إسنادِ الموظّف. فيُسنَد المقعدُ ويبقى حاسوبُه مسجَّلاً «بلا مقعد».
     *
     * **وبخيارٍ لا إجبار** (§30: «أصلٌ يُسنَد لموظفٍ أو لمحطةٍ أو لكليهما — لا
     * إجبار»): هاتفٌ محمولٌ لا يُثبَّت على مكتب. والنقلُ يمرّ بـ`Custody` نفسِها
     * فيُقيَّد في دفترِ العهدة صفّاً صفّاً — أثرٌ لا تغييرٌ صامت.
     *
     * والحدودُ صريحة: **عهدةُ الشاغلِ وحدَه**، وفي **نطاقِ قارئٍ** يملك تعديلَ
     * الأصول، وما ليس على هذا المقعدِ أصلاً — وسقفٌ يمنع دفعةً هاربة.
     */
    protected function moveHeldCustody(Station $station, User $user, bool $requested): int
    {
        if (! $requested) return 0;
        if (! hub_can(auth()->user(), 'assets', 'e')) return 0;

        $held = hub_scope(Asset::query(), 'assets')
            ->whereNull('deleted_at')
            ->where('holder_id', $user->id)
            ->where(fn ($q) => $q->whereNull('station_id')->orWhere('station_id', '!=', $station->id))
            ->orderBy('id')->limit(200)->get();

        $n = 0;
        foreach ($held as $asset) {
            Custody::assignStation($asset, (string) $station->id, now()->toDateString(),
                'نقلٌ مع إسنادِ المقعد «' . $station->code . '»');
            $n++;
        }

        if ($n > 0) {
            hub_audit('نقل عهدة مع إسناد محطة', 'stations', $station->id, (string) $station->code,
                ['after' => ['user_id' => $user->id, 'assets_moved' => $n]]);
        }

        return $n;
    }

    public function vacate(Request $r, string $id)
    {
        abort_unless(hub_can(auth()->user(), 'stations', 'e'), 403, 'لا تملك تعديل المحطات');
        $station = $this->scoped($id);

        $d = $r->validate(['note' => ['nullable', 'string']]);

        DB::transaction(function () use ($station, $d) {
            $locked = Station::whereKey($station->id)->lockForUpdate()->firstOrFail();

            StationAssignment::create([
                'station_id' => $locked->id,
                // من كان يجلس — يُحفَظ في صفِّ الإخلاء فلا يضيع بتفريغ current_employee_id
                'user_id'    => $locked->current_employee_id,
                'company_id' => $locked->company_id,
                'action'     => 'vacate',
                'at'         => now(),
                'note'       => isset($d['note']) && $d['note'] !== '' ? hub_fit((string) $d['note'], 500) : null,
                'by_id'      => auth()->id(),
            ]);

            $locked->current_employee_id = null;
            $locked->save();
            $station->setRawAttributes($locked->getAttributes(), true);
        });

        hub_audit('إخلاء محطة', 'stations', $station->id, (string) $station->code);
        $this->fire('vacated', $station);

        return redirect()->route('m.show', ['stations', $station->id])
            ->with('ok', 'أُخليت المحطةُ «' . $station->code . '»');
    }

    /** بثُّ الحدث الدلاليّ — لا يكسر العمليةَ الأصلية أبداً (نمطُ CustodyPostingService) */
    protected function fire(string $event, Station $station): void
    {
        try {
            FlowRunner::fire($event, 'stations', $station);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
