<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * **الاستيرادُ من أودو إلى Hub** — قسمُه في شاشة خوادم أودو: شركاتُ كلِّ حسابٍ في أودو، وربطُها بشركات Hub،
 * وتفعيلُ القدرة لكلِّ شركةٍ بسبب، والاستيرادُ الآن. للمالك وحده كسائر الشاشة.
 */
class OdooSourceController extends Controller
{
    /** أقصى زمنٍ يُنتظر في الشاشة. وما بقي تُكمله المهمّةُ المجدولة من موضعه */
    private const NOW_SECONDS = 20;

    public const AUDIT_DISCOVER = 'اكتشاف شركات أودو';
    public const AUDIT_LINK = 'ربط شركة أودو';
    public const AUDIT_IMPORT = 'استيراد أودو الآن';

    /** ما يُفعَّل لكلِّ شركة */
    public const CAPABILITIES = [MirrorScope::FEATURE => 'المبيعات', 'sources.odoo_books' => 'الدفاتر', 'sources.odoo_supply' => 'المخزون والمشتريات'];

    private function gate(): void
    {
        abort_unless(hub_is_owner(), 403, 'مصادرُ المبيعات للمالكين فقط');
    }

    /** خادمٌ بمعرّفه، أو `default`: صفُّه يُنشأ هنا قبل أوّل استيرادٍ منه. وnull = لم تكتمل بياناتُ الافتراضي */
    private function source(string $id): ?OdooConnection
    {
        return $id === 'default' ? DefaultConnection::adopt() : OdooConnection::servers()->findOrFail($id);
    }

    private function noDefault(): RedirectResponse
    {
        return $this->back()->withErrors(['sources' => OdooConnection::extended() ? 'أكمل بياناتِ الاتصال الافتراضي أوّلاً: الرابطَ والقاعدةَ والمستخدم والمفتاح' : 'الاستيرادُ من الاتصال الافتراضي متاحٌ بعد تشغيل هجرات القاعدة']);
    }

    public function discover(string $id): RedirectResponse
    {
        $this->gate();
        if (($c = $this->source($id)) === null) return $this->noDefault();
        if (! $c->active) return $this->back()->withErrors(['sources' => 'الاتصالُ «' . $c->name . '» معطّل — فعّله أولاً']);
        $r = MirrorSync::discover($c);
        if ($r['status'] !== 'done') return $this->back()->withErrors(['sources' => '«' . $c->name . '» — ' . $r['error']]);
        $n = OdooCompany::query()->where('connection_id', $c->id)->whereNull('removed_at')->count();
        hub_audit(self::AUDIT_DISCOVER, 'settings', null, $c->name, ['company_id' => null, 'after' => ['companies' => $n]]);

        return $this->back()->with('ok', 'في «' . $c->name . '» ' . $n . ' شركة — اربط كلَّ واحدةٍ بشركتها في Hub');
    }

    public function map(Request $r, string $id): RedirectResponse
    {
        $this->gate();
        if ($stop = hub_require_stepup(route('integrations.odoo', absolute: false))) return $stop;   // ينقل مبيعاتِ شركةٍ إلى أخرى
        $s = OdooCompany::query()->whereIn('connection_id', OdooConnection::query()->select('id'))->findOrFail($id);
        $to = hub_str($r->input('company_id')) ?: null;
        $hub = $to === null ? null : Company::query()->find($to);
        if ($to !== null && ! $hub) return $this->back()->withErrors(['sources' => 'اختر شركةً من القائمة']);
        if ($to !== null && $s->removed_at !== null) return $this->back()->withErrors(['sources' => 'لم تعد «' . $s->name . '» ظاهرةً في أودو — أعد الاكتشاف']);

        if ($to !== null && ($twin = self::twin($s)) !== null) {
            return $this->back()->withErrors(['sources' => '«' . $s->name . '» مربوطةٌ أصلاً من حساب «' . $twin->name . '» على القاعدة نفسِها — ربطُها مرّتين يجمع كلَّ بيعٍ مرّتين']);
        }

        $was = $s->company_id;
        if ($was === $to) return $this->back();
        $s->forceFill(['company_id' => $to, 'mapped_by' => $to ? $r->user()->id : null, 'mapped_at' => $to ? now() : null])->save();
        hub_audit(self::AUDIT_LINK, 'companies', $to ?? $was, $s->name, ['before' => ['company_id' => $was], 'after' => ['company_id' => $to]]);

        return $this->back()->with('ok', $hub ? 'رُبطت «' . $s->name . '» بشركة «' . $hub->name_ar . '»' : 'أُلغي ربطُ «' . $s->name . '» — خرجت من الأرقام');
    }

    /** الشركةُ نفسُها (الخادمُ والقاعدةُ والرقم) مربوطةٌ عبر حسابِ قراءةٍ آخر؟ */
    private static function twin(OdooCompany $s): ?OdooConnection
    {
        $where = fn (?OdooConnection $c) => $c === null ? null : [strtolower((string) parse_url((string) $c->url, PHP_URL_HOST)), rtrim((string) parse_url((string) $c->url, PHP_URL_PATH), '/'), trim((string) $c->db)];
        $mine = $where(OdooConnection::query()->find($s->connection_id));
        $others = OdooCompany::query()->where('odoo_id', $s->odoo_id)->where('id', '!=', $s->id)->whereNotNull('company_id')->whereNull('removed_at')->pluck('connection_id');

        foreach ($others->unique()->sort() as $id) {
            $c = OdooConnection::query()->find($id);
            if ($c !== null && $where($c) === $mine) return $c;
        }

        return null;
    }

    public function feature(Request $r): RedirectResponse
    {
        $this->gate();
        if ($stop = hub_require_stepup(route('integrations.odoo', absolute: false))) return $stop;
        // زرٌّ لكلِّ قدرةٍ بسببٍ واحدٍ مكتوب: «القدرة:١» تفعيلٌ و«القدرة:٠» إيقاف
        if (preg_match('/^([a-z._]+):([01])$/', hub_str($r->input('switch')), $m)) $r->merge(['feature' => $m[1], 'enabled' => $m[2]]);
        $d = $r->validate(['feature' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(self::CAPABILITIES))], 'company_id' => ['required', 'string', 'max:36'], 'enabled' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:300']],
            [], ['feature' => 'القدرة', 'company_id' => 'الشركة', 'enabled' => 'الحالة', 'reason' => 'السبب']);
        $hub = Company::query()->findOrFail($d['company_id']);
        $on = (bool) $d['enabled'];
        if ($on && MirrorScope::linkedIds((string) $hub->id) === []) {
            return $this->back()->withErrors(['sources' => 'اربط بشركة «' . $hub->name_ar . '» شركةً من أودو أولاً']);
        }
        if (trim($d['reason']) === '') return $this->back()->withErrors(['sources' => 'اكتب سببَ القرار']);
        $key = $d['feature'] ?? MirrorScope::FEATURE;
        $what = self::CAPABILITIES[$key];
        if ($on && $key !== MirrorScope::FEATURE && ! CompanyFeatures::on(MirrorScope::FEATURE, $hub->id)) {
            return $this->back()->withErrors(['sources' => 'فعّل مبيعات «' . $hub->name_ar . '» أولاً، ثم فعّل ' . $what]);
        }
        CompanyFeatures::set($r->user(), $key, $hub->id, $on, $d['reason']);

        return $this->back()->with('ok', $on ? 'فُعّل استيرادُ ' . $what . ' لشركة «' . $hub->name_ar . '» — يبدأ مع التشغيلة القادمة أو بزرّ «استورد الآن»'
            : 'أُوقف استيرادُ ' . $what . ' وعرضُها لشركة «' . $hub->name_ar . '»، وبقي ما استُورد محفوظاً');
    }

    public function sync(string $id): RedirectResponse
    {
        $this->gate();
        if (($c = $this->source($id)) === null) return $this->noDefault();
        $r = MirrorSync::run($c, self::NOW_SECONDS);
        hub_audit(self::AUDIT_IMPORT, 'settings', null, $c->name, ['company_id' => null, 'after' => ['status' => $r['status'], 'read' => array_sum(array_column($r['entities'], 'read'))]]);

        return match ($r['status']) {
            'done' => $this->back()->with('ok', 'اكتمل استيرادُ «' . $c->name . '»'),
            'partial' => $this->back()->with('ok', 'استُورد جزءٌ من «' . $c->name . '» وتُكمله المهمّةُ المجدولة من موضعه'),
            'off' => $this->back()->withErrors(['sources' => 'لا شركةَ مربوطةً مفعَّلةً في «' . $c->name . '»، أو الاتصالُ معطّلٌ أو ناقصُ الإعدادات']),
            default => $this->back()->withErrors(['sources' => '«' . $c->name . '» — ' . $r['error']]),
        };
    }

    private function back(): RedirectResponse
    {
        return redirect()->to(route('integrations.odoo') . '#sources');
    }
}
