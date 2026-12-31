<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetCustody;
use App\Support\Access\RecordReads;
use App\Support\Assets\Custody;
use App\Support\Assets\CustodyFacts;
use App\Support\Assets\CustodyHandover;
use App\Support\Assets\CustodyInsights;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Documents\Qr;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * **قسمُ العهد: كتالوجٌ وملصقٌ وورقةُ مواصفاتٍ وتصريحُ خروج.**
 *
 * وحدةُ الأصول كانت قائمةً مسطّحةً كبقيّة الوحدات — تصلح لتسجيل صفٍّ لا لإدارة
 * عهدة. وما ينقصها ليس حقولاً بل **مسارات**:
 *
 *   · **الكتالوج**: أصنافٌ بكودها الأساسي وأعدادها، يُفتح الصنفُ فيُرى ما فيه،
 *     ثم العنصرُ فتُرى تفاصيلُه. من العامّ إلى الخاصّ — لا بحثٌ عن اسمٍ يُتذكَّر.
 *   · **الملصق (٤٠×٣٠ مم)**: كودُ العهدة وQR يُمسح فيفتح سجلّ الأصل. الجهازُ
 *     الذي لا يحمل رقمَنا يُعرَف بسيريال مصنعه — فإذا استُبدل ضاع أثرُه كلُّه.
 *   · **ورقة A5**: المواصفاتُ الداخلية (معالجُ السيرفر، وIMEI الهاتف) مع نموذج
 *     تسليمٍ بتوقيع — تُطبَع وتُرفَق بالجهاز أو بملف الموظف.
 *   · **تصريحُ النقل/الخروج**: ورقةٌ مرقّمةٌ لها موعدُ عودةٍ يُتابَع، تُربَط
 *     بطلب توقيعٍ إلكترونيّ فتصير حجّةً لا كلاماً.
 *
 * وكلُّ مسارٍ هنا يمرّ بالبوّابتين: `hub_can` على وحدة الأصول، و`hub_scope` +
 * نطاقِ الشركة النشطة على الاستعلام — فلا يُطبَع ملصقُ أصلٍ خارج نطاق القارئ
 * ولا تُقرأ مواصفاتُه من رابطٍ يُخمَّن.
 */
class CustodyController extends Controller
{
    /** أقصى ملصقاتٍ في الطلب الواحد — ورقةٌ كاملةٌ من الملصقات ولا فيضَ ذاكرة */
    public const LABEL_MAX = 60;

    /**
     * الأصلُ بنطاق القارئ وصلاحيته — بوّابةُ كل مسارٍ هنا.
     *
     * `$fine` (Permissions 360 · 12.4): مفتاحٌ دقيقٌ بديلٌ يفتحُ الطريقَ لمن لا يملكُ
     * رايةَ `e` الجامعة. إضافةٌ لا كسر: حاملُ `e` يمرّ كما كان (مفتاحٌ رئيس)، ومن
     * يملكُ المفتاحَ الدقيقَ وحدَه (أمينُ عهدةٍ مثلاً) يمرّ لهذه العمليةِ دون سواها.
     */
    protected function asset(string $id, string $op = 'v', ?string $fine = null): Asset
    {
        return CustodyHandover::asset($id, $op, $fine);   // البوّابةُ الواحدة (الويب والجوال)
    }

    /* ────────── الكتالوج: أصناف ← عناصر ← تفاصيل ────────── */

    public function catalog()
    {
        abort_unless(hub_can(auth()->user(), 'assets', 'v'), 403, 'لا تملك عرض الأصول والعهد');

        return view('custody.catalog', [
            'cats'    => Custody::catalog(),
            'overdue' => Custody::overdue(),
            'cur'     => setting('app.currency', 'د.ك'),
        ]);
    }

    /**
     * صنفٌ واحدٌ وما فيه. المفتاحُ في الرابط **كودُ الصنف** (LT · SV) لا اسمُه:
     * رابطٌ لاتينيٌّ ثابتٌ يُرسَل ويُحفَظ، والاسمُ العربيّ يُعاد ترميزه في كل
     * متصفّحٍ بشكل. وكودُ الاحتياط يجمع ما لا صنفَ له وما ليس في السجل — فلا
     * يسقط أصلٌ من الكتالوج لأن صنفَه كُتب يدوياً أو حُذف من التعريف.
     */
    public function category(Request $r, string $code)
    {
        abort_unless(hub_can(auth()->user(), 'assets', 'v'), 403, 'لا تملك عرض الأصول والعهد');

        abort_unless(Custody::byType(), 403, 'صنفُ العهدة محجوب عن دورك، والصفحةُ مقسومةٌ به');

        $types = CustodyFacts::typesOf($code);
        $q = Custody::scoped();
        // «أخرى» تشمل المسجَّل باسمها، وما تُرك بلا صنف، وما كُتب صنفاً خارج السجل — القاعدةُ
        // الواحدةُ في `CustodyFacts::filterType` يقرؤها التحليلُ أيضاً فلا يختلف العدّان
        abort_unless(CustodyFacts::filterType($q, $code), 404, 'لا صنف بهذا الكود');

        // الحقائقُ الحتميّةُ بنطاق القارئ وحقوله — قبل مرشّحات البحث (تصف الصنفَ لا نتيجةَ البحث)
        $facts = CustodyFacts::compute(clone $q, auth()->user(), $code);

        // والمرشِّحُ بحقلٍ محجوبٍ لا يعمل: نتيجتُه تقول قيمتَه
        $no = fn (string $k) => FieldMask::hidden('assets', $k);
        if ($term = trim(hub_str($r->input('q')))) $q->search($term);
        if (($st = $no('status') ? '' : hub_str($r->input('status'))) !== '') $q->where('status', $st);
        if (($h = $no('holderId') ? '' : hub_str($r->input('holder'))) !== '') {
            $h === '-' ? $q->whereNull('holder_id') : $q->where('holder_id', $h);
        }

        // الكودُ ترتيبٌ دلاليّ: تسلسلُه يتبع الصنفَ والسنة، والمفتاحُ فاصلُ
        // تعادلٍ حاسم كي لا تُقرع الصفحاتُ بين المحرّكين على قيمٍ متساوية.
        $rows = $q->orderBy($no('code') ? 'name' : 'code')->orderBy('id')->paginate(30)->withQueryString();
        FieldMask::rows('assets', $rows);

        $holders = hub_ref_labels('users', $rows->pluck('holder_id')->filter()->unique()->all());

        return view('custody.category', [
            'cat'     => Custody::cat($types[0] ?? 'أخرى'),
            'code'    => $code,
            'rows'    => $rows,
            'holders' => $holders,
            'cur'     => setting('app.currency', 'د.ك'),
            'q'       => $term, 'status' => $st, 'holder' => $h,
            'statuses' => collect(hub_mod('assets')['fields'])->firstWhere('key', 'status')['options'] ?? [],
            'facts'   => $facts,
            'insight' => CustodyInsights::panel(auth()->user(), $code),
        ]);
    }

    /**
     * **«تحديث التحليل»** — توليدٌ فوريٌّ لتحليل الذكاء لهذا الصنف ولو لم تتغيّر حقائقُه.
     *
     * لمن يرى التحليلَ (يرى الصنفَ كلَّه) **ويملك** تعديلَ الأصول أو إسنادَ العهدة أو المالك؛ ومحدودُ
     * المعدّل على المسار، ومُدقَّق. والإخفاقُ يُقال بصدقٍ ويبقى التحليلُ السابق.
     */
    public function refreshInsight(string $code)
    {
        abort_unless(CustodyInsights::canRefresh(auth()->user()), 403, 'لا تملك تحديثَ تحليل هذا الصنف');
        abort_unless(CustodyFacts::filterType(Custody::scoped(), $code), 404, 'لا صنف بهذا الكود');

        $r = CustodyInsights::refresh($code, force: true);
        hub_audit(CustodyInsights::AUDIT_REFRESH, 'assets', null, $code, ['after' => ['result' => $r['action']]]);

        return match ($r['action']) {
            'generated' => back()->with('ok', '✨ حُدِّث تحليلُ الذكاء لهذا الصنف'),
            'empty'     => back()->with('err', 'لا عهدةَ في هذا الصنف ليُحلَّل'),
            'off'       => back()->with('err', 'تعذّر التحديث: ' . $r['code']),
            default     => back()->with('err', 'تعذّر التحديث — ' . AskFailures::message((string) $r['code']) . ' (بقي التحليلُ السابق)'),
        };
    }

    /* ────────── الطباعة: ملصقٌ ٤٠×٣٠ مم وورقةُ مواصفاتٍ A5 ────────── */

    public function label(Request $r, string $id)
    {
        $a = $this->asset($id);
        // الملصقُ يُطبع بكوده ورمزُه يحمله: بلا الكود لا ملصق
        abort_if(FieldMask::hidden('assets', 'code'), 403, 'كودُ العهدة محجوب عن دورك، والملصقُ يُطبع به');
        RecordReads::saw('assets', (string) $a->id, 'print');
        $copies = max(1, min(self::LABEL_MAX, (int) $r->input('copies', 1)));

        return view('custody.label', [
            'a'      => FieldMask::rows('assets', clone $a),
            'cat'    => $this->catOf($a),
            'copies' => $copies,
            // **رابطٌ قصيرٌ عمداً** (`/c/{code}`): الرمزُ على ملصقٍ ٤٠×٣٠ مم لا
            // يتّسع لمعرّفٍ عشوائيّ بستٍّ وثلاثين خانة — تتضاعف وحداتُ الرمز
            // فلا يقرؤه ماسحٌ ولا هاتف. والمسحُ يفتح سجلّ العهدة مباشرةً.
            'qr'     => Qr::svg(route('custody.code', $a->code), 220),
            'org'    => setting('app.company', setting('app.name', 'Lynomia')),
        ]);
    }

    /**
     * مسحُ الملصق: كودٌ ← سجلُّ عهدته. مُنطَّقٌ كغيره — وكودٌ خارج نطاق القارئ
     * يردّ ٤٠٤ لا صفحةَ سجلٍّ ولا رسالةً تُثبت وجودَه.
     */
    public function byCode(string $code)
    {
        abort_unless(hub_can(auth()->user(), 'assets', 'v'), 403, 'لا تملك عرض الأصول والعهد');

        $a = Custody::scoped()->where('code', $code)->firstOrFail();

        return redirect()->route('m.show', ['assets', $a->id]);
    }

    public function spec(string $id)
    {
        $a = $this->asset($id);
        RecordReads::saw('assets', (string) $a->id, 'print');

        return view('custody.spec', [
            'a'       => FieldMask::rows('assets', clone $a),
            'cat'     => $this->catOf($a),
            // قالبُ المواصفات من الصنف: أسماؤها («المعالج»، «IMEI») تقول الصنفَ المحجوب
            'specs'   => Custody::byType() ? Custody::specRows($a) : [],
            'holder'  => $a->holder_id && ! FieldMask::hidden('assets', 'holderId') ? (hub_ref_labels('users', [$a->holder_id])[$a->holder_id] ?? null) : null,
            'history' => Custody::history($a->id, 8),
            'qr'      => Qr::svg(route('m.show', ['assets', $a->id]), 150),
            'org'     => setting('app.company', setting('app.name', 'Lynomia')),
            'logo'    => setting('app.logo'),
            'cur'     => setting('app.currency', 'د.ك'),
            // الثمنُ حقلٌ قد يُحجب بقيود الدور — والورقةُ تُطبَع وتُوزَّع، فالحجبُ
            // فيها ألزمُ منه على الشاشة لا أهون.
            'seesPrice' => Custody::seesPrice(),
        ]);
    }

    /** صنفُ الأصل كما يُطبع: اسمُه وكودُه ورمزُه، أو «محجوب عن دورك» */
    private function catOf(Asset $a): array
    {
        return Custody::byType() ? Custody::cat($a->type) : ['name' => FieldMask::TEXT, 'code' => '', 'icon' => '📦', 'specs' => []];
    }

    /* ────────── المواصفات الداخلية ────────── */

    public function saveSpecs(Request $r, string $id)
    {
        $a = $this->asset($id, 'e');

        $specs = Custody::sanitizeSpecs($a->type, (array) $r->input('specs', []));
        $a->specs = $specs ?: null;
        $a->save();

        hub_audit('تحديث مواصفات العهدة', 'assets', $a->id, (string) $a->name);

        return back()->with('ok', '💾 حُفظت المواصفات الداخلية — تُطبَع في ورقة A5');
    }

    /* ────────── ربطُ العهدة بمستخدم: تسليمٌ واسترداد ────────── */

    public function handover(Request $r, string $id)
    {
        $a = $this->asset($id, 'e', 'custodyAssign');

        // القاعدةُ والأثرُ في السكّة الواحدة (`CustodyHandover`) — يسلكها الجوالُ حرفاً
        $d = $r->validate(CustodyHandover::handoverRules(), [], CustodyHandover::HANDOVER_LABELS);
        CustodyHandover::handover($a, $d);

        return back()->with('ok', '🤲 سُجّل التسليم — أضِف إقرار الاستلام من بطاقة الإقرار ليصير إثباتاً موقّعاً');
    }

    public function recover(Request $r, string $id)
    {
        $a = $this->asset($id, 'e', 'custodyAssign');
        CustodyHandover::assertHeld($a);

        $d = $r->validate(CustodyHandover::recoverRules(), [], CustodyHandover::RECOVER_LABELS);
        CustodyHandover::recover($a, $d);

        return back()->with('ok', '📦 سُجّل الاسترداد — عاد الأصل «متاحاً» بلا حائز');
    }

    /* ────────── تغييرُ حالة الأصل: مقفلٌ يُكتَب عبر Custody وحدَها (§29–31 · C11) ────────── */

    /**
     * تغييرُ حالة الأصل — الحالةُ حقلٌ **مقفل** (لا يُكتَب من النموذج العامّ ولا من
     * سحب الكانبان)، فتغييرُها يمرّ هنا: `Custody::transition` تتحقّق من مشروعيّة
     * الانتقال (خريطةُ الحالات) في معاملةٍ مقفلةٍ وتكتب صفَّ حركةٍ يحفظ «من ← إلى».
     * انتقالٌ غير مشروع ⟵ ٤٢٢ لا كتابةَ صامتة.
     */
    public function changeStatus(Request $r, string $id)
    {
        $a = $this->asset($id, 'e', 'assetStatus');

        $d = $r->validate([
            'status' => ['required', 'string', Rule::in(\App\Support\Assets\Custody::STATUSES)],
            'at'     => 'required|date',
            'note'   => 'nullable|string|max:500',
        ], [], ['status' => 'الحالة', 'at' => 'التاريخ', 'note' => 'ملاحظة']);

        $from = (string) $a->status;
        try {
            \App\Support\Assets\Custody::transition($a, $d['status'], substr($d['at'], 0, 10), $d['note'] ?? null);
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        hub_audit('تغيير حالة أصل', 'assets', $a->id, (string) $a->name,
            ['before' => ['الحالة' => $from ?: '—'], 'after' => ['الحالة' => $d['status']]]);

        return back()->with('ok', '🔧 حُدِّثت الحالة إلى «' . $d['status'] . '»');
    }

    /* ────────── إسنادُ الأصل لمحطةٍ (أو إخلاؤه) — عبر Custody وحدَها ────────── */

    /**
     * إسنادُ الأصل لمحطةٍ أو إخلاؤه منها — `station_id` حقلٌ **مقفل** يُكتَب عبر
     * `Custody::assignStation` المقفلة المُدقَّقة وحدَها. المحطةُ تُنطَّق بشركة القارئ
     * (`hub_scope`) فلا يُسنَد الأصلُ لمحطةِ شركةٍ أجنبية، والإسنادُ لا يمسّ الحائزَ
     * ولا الحالة (لا إجبار §30). `station_id` فارغاً = إخلاءٌ من المحطة.
     */
    public function assignStation(Request $r, string $id)
    {
        $a = $this->asset($id, 'e', 'assetStation');

        $d = $r->validate([
            'station_id' => ['nullable', 'uuid'],
            'at'         => 'required|date',
            'note'       => 'nullable|string|max:500',
        ], [], ['station_id' => 'المحطة', 'at' => 'التاريخ', 'note' => 'ملاحظة']);

        $stationId = null;
        if (! empty($d['station_id'])) {
            // المحطةُ بنطاق القارئ وشركته — محطةٌ أجنبيةٌ لا تُقبل (لا ٤٠٤ يكشف، بل تحقّقٌ)
            $station = hub_company_scope(hub_scope(\App\Models\Station::query(), 'stations'), 'stations')
                ->find($d['station_id']);
            if (! $station) {
                throw \Illuminate\Validation\ValidationException::withMessages(
                    ['station_id' => 'المحطةُ غير موجودةٍ في نطاقك']);
            }
            $stationId = $station->id;
        }

        $was = $a->station_id;
        \App\Support\Assets\Custody::assignStation($a, $stationId, substr($d['at'], 0, 10), $d['note'] ?? null);

        hub_audit($stationId ? 'إسناد أصل لمحطة' : 'إخلاء أصل من محطة', 'assets', $a->id, (string) $a->name,
            ['before' => ['المحطة' => $was ?: '—'], 'after' => ['المحطة' => $stationId ?: '—']]);

        return back()->with('ok', $stationId
            ? '🪑 أُسنِد الأصل إلى المحطة'
            : '📤 أُخلي الأصل من المحطة');
    }

    /* ────────── تصاريحُ النقل والخروج ────────── */

    public function permit(Request $r, string $id)
    {
        $a = $this->asset($id, 'e', 'custodyAssign');

        $d = $r->validate([
            'kind'   => ['required', Rule::in(Custody::PERMITS)],
            'at'     => 'required|date',
            'due'    => 'nullable|date',
            'userId' => ['nullable', 'string', Rule::exists('users', 'id')->whereNull('deleted_at')],
            'to'     => 'nullable|string|max:300',
            'note'   => 'nullable|string|max:500',
        ], [], ['kind' => 'نوع التصريح', 'at' => 'التاريخ', 'due' => 'موعد العودة',
                'userId' => 'المنقول إليه', 'to' => 'الجهة/الموقع', 'note' => 'السبب']);

        // النقلُ بلا منقولٍ إليه ليس نقلاً: كان يُقبل فيُفرَّغ الحائزُ صامتاً
        abort_if($d['kind'] === 'نقل' && empty($d['userId']), 422,
            'النقل يحتاج مَن تُنقل إليه العهدة — وإن أردت ردَّها للمخزن فاستعمل «استرداد».');
        // الخروجُ المؤقت بلا موعدِ عودةٍ خروجٌ بلا متابعة — وهو أصلُ العطل
        abort_if($d['kind'] === 'خروج مؤقت' && empty($d['due']), 422,
            'الخروج المؤقت يحتاج موعدَ عودةٍ متوقّعاً — بلا موعدٍ لا يُتابَع ما لم يعد.');
        abort_if(! empty($d['due']) && substr($d['due'], 0, 10) < substr($d['at'], 0, 10), 422,
            'موعد العودة قبل تاريخ الخروج — راجع التاريخين.');

        $p = Custody::permit($a, $d['kind'], [
            'at'     => substr($d['at'], 0, 10),
            'due'    => ! empty($d['due']) ? substr($d['due'], 0, 10) : null,
            'userId' => $d['kind'] === 'نقل' ? $d['userId'] : null,
            'to'     => $d['to'] ?? null,
            'note'   => $d['note'] ?? null,
        ]);

        hub_audit('تصريح ' . $d['kind'], 'assets', $a->id, (string) $a->name,
            ['after' => ['رقم التصريح' => $p->permit_no, 'الجهة' => $p->to_loc ?: '—',
                         'العودة' => $p->due?->toDateString() ?: '—']]);

        if ($d['kind'] === 'نقل' && ! empty($d['userId'])) {
            hub_notify($d['userId'], 'custody',
                '🔁 نُقلت إليك عهدة: ' . \Illuminate\Support\Str::limit((string) $a->name, 60)
                . ' (' . $a->code . ') — تصريح ' . $p->permit_no, 'assets', $a->id);
        }

        return redirect()->route('custody.permit.doc', [$a->id, $p->id])
            ->with('ok', '📄 صدر التصريح ' . $p->permit_no . ' — اطبعه ووقّعه، أو أرسله للتوقيع الإلكتروني');
    }

    /** ورقةُ التصريح: تُطبَع وتُوقَّع وتُبرَز عند البوابة */
    public function permitDoc(string $id, string $permitId)
    {
        $a = $this->asset($id);
        $p = $this->permitOf($a, $permitId);
        RecordReads::saw('assets', (string) $a->id, 'print');

        $sign = $p->sign_id ? \App\Models\SignRequest::find($p->sign_id) : null;

        return view('custody.permit', [
            'a'    => FieldMask::rows('assets', clone $a),
            'p'    => $p,
            'cat'  => $this->catOf($a),
            'to'   => $p->user_id ? FieldMask::text('assets', 'holderId', hub_ref_labels('users', [$p->user_id])[$p->user_id] ?? null) : null,
            'by'   => $p->by_id ? (hub_ref_labels('users', [$p->by_id])[$p->by_id] ?? null) : null,
            'sign' => $sign,
            'qr'   => Qr::svg(route('custody.permit.doc', [$a->id, $p->id]), 150),
            'org'  => setting('app.company', setting('app.name', 'Lynomia')),
            'logo' => setting('app.logo'),
        ]);
    }

    /** تسجيلُ عودة ما خرج مؤقتاً — تصريحٌ لا يُغلق يبقى سارياً أبداً */
    public function permitReturn(Request $r, string $id, string $permitId)
    {
        $a = $this->asset($id, 'e', 'custodyAssign');
        $p = $this->permitOf($a, $permitId);
        abort_if($p->status !== 'ساري', 422, 'هذا التصريح مُغلقٌ سلفاً');

        $d = $r->validate(['at' => 'required|date', 'note' => 'nullable|string|max:300'],
            [], ['at' => 'تاريخ العودة', 'note' => 'ملاحظة']);

        Custody::closePermit($p, substr($d['at'], 0, 10), $d['note'] ?? null);
        hub_audit('عودة عهدة بتصريح', 'assets', $a->id, (string) $a->name,
            ['after' => ['التصريح' => $p->permit_no, 'العودة' => substr($d['at'], 0, 10)]]);

        return back()->with('ok', '✅ سُجّلت العودة وأُغلق التصريح ' . $p->permit_no);
    }

    public function permitCancel(string $id, string $permitId)
    {
        $a = $this->asset($id, 'e', 'custodyAssign');
        $p = $this->permitOf($a, $permitId);
        abort_if($p->status !== 'ساري', 422, 'هذا التصريح مُغلقٌ سلفاً');

        $p->status = 'ملغى';
        $p->save();
        hub_audit('إلغاء تصريح عهدة', 'assets', $a->id, (string) $a->name,
            ['after' => ['التصريح' => $p->permit_no]]);

        return back()->with('ok', '🚫 أُلغي التصريح ' . $p->permit_no . ' — ويبقى في السجل أثراً');
    }

    /** تصريحٌ يخصّ **هذا** الأصل وحده: معرّفٌ من أصلٍ آخر لا يُقرأ من رابطٍ يُخمَّن */
    protected function permitOf(Asset $a, string $permitId): AssetCustody
    {
        return AssetCustody::where('asset_id', $a->id)
            ->whereIn('action', Custody::PERMITS)->findOrFail($permitId);
    }
}
