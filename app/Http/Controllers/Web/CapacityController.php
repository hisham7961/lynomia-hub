<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\Modules\ProjectLens;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** القدرات والاستغلال + خريطة أثر الاعتماديات */
class CapacityController extends Controller
{
    protected function gate(): void
    {
        abort_unless(hub_monitor_group('opsAnalytics'),
            403, 'هذه اللوحة للمالكين ومن يحمل صلاحية المتابعة');
        // كل لوحات هذا المتحكم تجمع عبر المنشأة كلها بمخبّأ عام — تُمنع عن المعزول
        hub_org_analytics_guard();
    }

    public function index(Request $r)
    {
        $this->gate();

        return view('capacity', [
            // hub_str: نصٌّ حرٌّ من الرابط يصل Carbon::parse فيرمي غير ملتقط (v2.325)
            'c' => hub_capacity(hub_str($r->query('from')) ?: null, hub_str($r->query('to')) ?: null, hub_lens()['id']), 'lens' => hub_lens(),
        ]);
    }

    /** جودة البرمجيات لكل تطبيق */
    public function quality()
    {
        $this->gate();

        return view('quality_apps', ['apps' => hub_app_quality((bool) request()->query('fresh'), hub_lens()['id']),
            'lens' => hub_lens()]);
    }

    /**
     * مركزُ التوصيات — رُقّي إلى **مركز الفعل**: نفسُ الإشارات المحسوبة (لا محرّكٌ
     * ثانٍ) مع **تصرّفٍ عليها** (إقرار/تأجيل/رفض) عبر `ActionCenter`، ومجمّعةً بالكيان،
     * ومعها «ما ينتظرني» من الصندوق القائم. العنوانُ والحالةُ الفارغةُ محفوظان.
     */
    public function recommendations()
    {
        $this->gate();

        return view('recommendations', [
            'ac'   => \App\Support\Insights\ActionCenter::feed((bool) request()->query('fresh'), hub_lens()['id']),
            'lens' => hub_lens(),
        ]);
    }

    /** تصرّفٌ بإشارةٍ في مركز الفعل: إقرار/تأجيل/رفض/إعادةُ فتح — يُحرَس بأنها في صفّ المستخدم */
    public function recAct(Request $r)
    {
        $this->gate();

        $skey = hub_str($r->input('skey'));
        $do   = hub_str($r->input('do'));
        if (! in_array($do, ['ack', 'snooze', 'dismiss', 'reopen'], true)) {
            return back()->with('err', 'إجراءٌ غير معروف');
        }
        // العدسةُ النشطة (مُحقَّقةُ النطاق في hub_lens: تعود null لمشروعٍ خارج نطاقه)
        // تُمرَّر ليُطابِق الحارسُ الصفَّ الذي رآه المستخدم تحت `?p=PID`.
        $ok = \App\Support\Insights\ActionCenter::disposition($skey, $do, hub_str($r->input('until')) ?: null, hub_str($r->input('note')) ?: null, hub_lens()['id']);

        return back()->with($ok ? 'ok' : 'err',
            $ok ? '✔️ سُجّل تصرّفُك على الإشارة' : 'تعذّر — الإشارةُ ليست في صفّك أو زالت');
    }

    /**
     * خريطة الأثر: تُقلب سجل الاعتماديات رأساً على عقب —
     * بدل «على ماذا يعتمد نظامي» تعرض «ماذا يسقط إن سقط هذا العنصر».
     */
    public function impact()
    {
        $this->gate();
        abort_unless(Schema::hasTable('dependencies'), 404, 'وحدة الاعتماديات غير مثبّتة');

        // العدسة تدخل **قبل** limit(500): ترشيحٌ بعده يُخفي اعتماديات المشروع
        // الواقعة خارج أول ٥٠٠ صف. والطريق ثلاثي: مباشرةً، أو عبر تطبيقها، أو سيرفرها.
        $lens = hub_lens();
        // من حُجبت عنه حالةُ الاعتماديّة لا تقول له القائمةُ أيُّها ملغى
        $q = DB::table('dependencies')->whereNull('deleted_at')
            ->when(! FieldMask::hidden('deps', 'status'), fn ($w) => $w->whereNotIn('status', ['ملغاة', 'مُستبدَلة']));
        if ($lens['on'] && ! ProjectLens::blind('deps')) {
            $pid = $lens['id'];
            $q->where(fn ($w) => $w->where('project_id', $pid)
                ->orWhereIn('app_id', fn ($sub) => $sub->select('id')->from('applications')->where('project_id', $pid))
                ->orWhereIn('server_id', fn ($sub) => $sub->select('id')->from('servers')->where('project_id', $pid)));
        }
        $deps = FieldMask::rows('deps', $q->limit(500)->get());

        /*
         * **صلاحيّةُ الوحدةِ قبل تسميةِ سجلّها** (L5-03 · v2.557) — نظيرُ ما فُرض
         * في رادارِ الانتهاءات: «الرادارُ كان يُرشَّح بالنطاق وحدَه، فيسرد أسماءَ
         * سجلاتٍ من وحداتٍ لا يملك المستخدمُ رؤيتَها أصلاً».
         *
         * وخريطةُ أثرِ الاعتماديّات تُسمّي **خمسَ وحدات**، وبوّابةُ اللوحةِ رايةُ
         * `opsAnalytics` وحدَها — لا صلاحيّةُ أيٍّ منها. فحاملُ الرايةِ بلا
         * `hr:v` كان يقرأ اسمَ الموظّف، وبلا `apps:v` اسمَ التطبيق… ورابطُ كلٍّ
         * منها يردّ ٤٠٣ عند النقر.
         *
         * وذلك يخالف ثابتَ المنصّةِ المكتوبَ في `helpers.php:524`: «رؤيةُ المركزِ
         * في الشريطِ تطابق بوّابةَ متحكّمه — **فلا رابطٌ يظهر ثم يُصَدُّ ٤٠٣**».
         * ونظيرتُها `field.dashboard` تشترط `hr:v` **مع** الراية (سطر 583)، فهذه
         * وحدَها من شذَّت.
         *
         * والعلاجُ لا يُفرّغ اللوحة: الأرقامُ والقدراتُ تبقى كما هي، ولا يسقط إلّا
         * **اسمُ** سجلٍّ من وحدةٍ لا يراها القارئ.
         */
        $named = fn (string $ref, array $ids) => hub_can(auth()->user(), $ref, 'v')
            ? hub_ref_labels($ref, $ids) : [];

        $projects = $named('projects',  $deps->pluck('project_id')->all());
        $apps     = $named('apps',      $deps->pluck('app_id')->all());
        $servers  = $named('servers',   $deps->pluck('server_id')->all());
        $sups     = $named('suppliers', $deps->pluck('supplier_id')->all());
        $emps     = $named('hr',        $deps->pluck('emp_id')->all());

        $rank = ['حرجة' => 4, 'عالية' => 3, 'متوسطة' => 2, 'منخفضة' => 1];
        $nodes = [];

        // الخريطةُ مجموعةٌ باسم العنصر: من حُجب عنه الاسمُ لا خريطةَ له
        $blind = FieldMask::hidden('deps', 'depName');
        foreach ($blind ? [] : $deps as $d) {
            // العنصر المعتمَد عليه: اسمه الصريح أو اسم المورد/الموظف المرتبط
            $target = trim((string) ($d->dep_name ?: ($sups[$d->supplier_id] ?? '') ?: ($emps[$d->emp_id] ?? '')));
            if ($target === '') continue;
            // المفتاح بالاسم وحده: العنصر واحد ولو صنّفه مُدخِلان تصنيفين مختلفين،
            // ودمجهما هو المقصود — «ماذا يسقط إن سقط KNET» لا «إن سقط KNET كـAPI».
            $k = mb_strtolower(preg_replace('/\s+/u', ' ', $target));

            $dependents = array_values(array_filter([
                $projects[$d->project_id] ?? null,
                $apps[$d->app_id] ?? null,
                $servers[$d->server_id] ?? null,
            ]));

            $nodes[$k] ??= ['name' => $target, 'types' => [],
                            'crit' => 0, 'critLabel' => '', 'dependents' => [], 'impacts' => [],
                            'fallback' => null, 'rto' => null, 'ids' => []];

            $n = &$nodes[$k];
            if ($d->dep_type && ! in_array($d->dep_type, $n['types'], true)) $n['types'][] = $d->dep_type;
            $n['dependents'] = array_values(array_unique(array_merge($n['dependents'], $dependents)));
            if ($d->impact) $n['impacts'][] = $d->impact;
            if ($d->fallback && ! $n['fallback']) $n['fallback'] = $d->fallback;
            if ($d->rto_hours !== null && ($n['rto'] === null || $d->rto_hours < $n['rto'])) $n['rto'] = (int) $d->rto_hours;
            if (($rank[$d->criticality] ?? 0) > $n['crit']) { $n['crit'] = $rank[$d->criticality] ?? 0; $n['critLabel'] = (string) $d->criticality; }
            $n['ids'][] = $d->id;
            unset($n);
        }

        // نقاط الفشل المفردة: حرجة أو يعتمد عليها أكثر من عنصر
        $nodes = collect($nodes)->values()
            ->sortByDesc(fn ($n) => [$n['crit'], count($n['dependents'])])->values();

        return view('impact', [
            'lens'  => $lens,
            'nodes' => $nodes, 'blind' => $blind,
            'noDeps' => $noDeps = FieldMask::hidden('deps', ['projectId', 'appId', 'serverId']),
            // نقطةُ الفشل من الأهمية وعددِ المعتمدين: من حُجب عنه أحدُهما لا يُعطى عدداً ناقصاً
            'spof'  => $noDeps || FieldMask::hidden('deps', 'criticality') ? null
                : $nodes->filter(fn ($n) => $n['crit'] >= 4 || count($n['dependents']) > 1)->count(),
        ]);
    }
}
