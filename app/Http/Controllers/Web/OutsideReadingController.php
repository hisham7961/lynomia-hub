<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Platform\SchemaCache;
use App\Support\Research\Limits\DayLimits;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Rules\ReadingStop;
use App\Support\Research\Rules\Sites;
use App\Support\Research\Way\Door;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * القراءةُ من الإنترنت، للمالك وحده: يوقفها كلَّها أو يعيدها، ويمنع موقعاً أو يأذن به، ويضع حدَّ كلِّ شركة، ويرى ما قُرئ اليوم (C-050).
 */
class OutsideReadingController extends Controller
{
    public const AUDIT_SITE = 'حكم موقع خارجي';

    public const AUDIT_LIMIT = 'حد قراءة شركة';

    private const STANDINGS = ['open' => 'يُقرأ كغيره', 'allowed' => 'مأذون به بالاسم', 'closed' => 'ممنوع'];

    public function index(Request $r)
    {
        $this->gate($r->user());
        abort_unless(ReadingStop::ready() && Sites::ready() && DayLimits::ready() && SchemaCache::hasTable(DayLimits::OF_COMPANIES), 404);
        $companies = DB::table('companies')->whereNull('deleted_at')->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all();
        $used = DayLimits::used(['all', ...array_map(static fn ($id) => "c:{$id}", array_keys($companies))]);
        $own = DB::table(DayLimits::OF_COMPANIES)->pluck('a_day', 'company_id')->all();
        $sites = DB::table(Sites::TABLE)->orderByRaw("case standing when 'closed' then 0 when 'allowed' then 1 else 2 end")->orderByDesc('read_at')->orderBy('host')->limit(100)
            ->get(['host', 'standing', 'why', 'gap_seconds', 'robots_seconds', 'rests_until', 'failures', 'read_at'])->all();
        $today = DayLimits::used(array_map(static fn ($s) => "h:{$s->host}", $sites));
        $stop = ReadingStop::standing();

        return view('outside.index', [
            'stop' => $stop, 'by' => $stop?->placed_by ? DB::table('users')->where('id', $stop->placed_by)->value('name') : null, 'off' => config('hub.outbound', 'on') === 'off',
            'all' => [$used['all'], DayLimits::all()], 'usual' => DayLimits::companyDefault(), 'of' => DayLimits::site(), 'gap' => Sites::gap(), 'standings' => self::STANDINGS,
            'companies' => array_map(static fn ($id, $n) => ['id' => $id, 'name' => $n, 'used' => $used["c:{$id}"], 'most' => (int) ($own[$id] ?? DayLimits::companyDefault()), 'own' => isset($own[$id]) ? (int) $own[$id] : null], array_keys($companies), $companies),
            'sites' => array_map(static fn ($s) => ['s' => $s, 'used' => $today["h:{$s->host}"], 'rests' => $s->rests_until !== null && now()->lt($s->rests_until)], $sites),
            'held' => SchemaCache::hasTable(Door::TABLE) ? DB::table(Door::TABLE)->whereIn('result', array_keys(Manners::OURS))->where('created_at', '>=', today())->selectRaw('result, count(*) as n')->groupBy('result')->orderBy('result')->pluck('n', 'result')->all() : [],
            'ours' => Manners::OURS,
        ]);
    }

    public function stop(Request $r): RedirectResponse
    {
        $this->gate($r->user());
        $d = $r->validate(['why' => ['required', 'string', 'max:300']], ['why.required' => 'اكتب سببَ الإيقاف: يبقى معه']);
        ReadingStop::stop($r->user(), trim($d['why']));

        return $this->back('توقّفت كلُّ قراءةٍ من الإنترنت، وما كان في وسط صفحةٍ يقف عند طلبه التالي');
    }

    public function go(Request $r): RedirectResponse
    {
        $this->gate($r->user());
        ReadingStop::go($r->user());

        return $this->back('عادت القراءةُ من الإنترنت');
    }

    public function site(Request $r): RedirectResponse
    {
        $this->gate($r->user());
        abort_unless(Sites::ready(), 404);
        $d = $r->validate(['host' => ['required', 'string', 'max:300'], 'standing' => ['required', 'in:' . implode(',', array_keys(self::STANDINGS))], 'gap' => ['nullable', 'integer', 'min:1', 'max:3600'], 'why' => ['required', 'string', 'max:300']],
            ['host.required' => 'اكتب الموقع', 'why.required' => 'اكتب السبب: يبقى مع القرار', 'gap.*' => 'بين طلبين من ثانيةٍ إلى ٣٦٠٠']);
        $host = Sites::of(str_contains($d['host'], '://') ? trim($d['host']) : 'https://' . trim($d['host']));
        if (! preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z0-9-]{2,}$/', $host)) return redirect()->route('outside.index')->withInput()->withErrors(['host' => 'هذا ليس اسمَ موقعٍ صحيحاً. مثاله: example.com']);
        DB::transaction(static function () use ($host, $d, $r): void {
            Sites::known($host);
            DB::table(Sites::TABLE)->where('host', $host)->update(['standing' => $d['standing'], 'why' => trim($d['why']), 'gap_seconds' => $d['gap'] ?? null, 'decided_by' => $r->user()->id, 'decided_at' => now(), 'updated_at' => now()]);
            hub_audit(self::AUDIT_SITE, null, null, $host, ['after' => ['standing' => $d['standing'], 'gap' => $d['gap'] ?? null], 'reason' => trim($d['why'])]);
        });

        return $this->back("حُفظ الحكمُ في {$host}: " . self::STANDINGS[$d['standing']]);
    }

    /** حدُّ شركة. والفارغُ يعيدها إلى الحدِّ العامّ، والصفرُ يعني ألّا يُقرأ لها شيء */
    public function limit(Request $r): RedirectResponse
    {
        $this->gate($r->user());
        abort_unless(SchemaCache::hasTable(DayLimits::OF_COMPANIES), 404);
        $d = $r->validate(['company' => ['required', 'string'], 'a_day' => ['nullable', 'integer', 'min:0', 'max:100000']], ['a_day.*' => 'الحدُّ من صفرٍ إلى ١٠٠٠٠٠']);
        $name = DB::table('companies')->where('id', $d['company'])->whereNull('deleted_at')->value('name_ar');
        abort_if($name === null, 404);
        $most = isset($d['a_day']) ? (int) $d['a_day'] : null;
        DB::transaction(static function () use ($d, $most, $name, $r): void {
            if ($most === null) DB::table(DayLimits::OF_COMPANIES)->where('company_id', $d['company'])->delete();
            else DB::table(DayLimits::OF_COMPANIES)->updateOrInsert(['company_id' => $d['company']], ['a_day' => $most, 'written_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            hub_audit(self::AUDIT_LIMIT, 'companies', $d['company'], (string) $name, ['after' => ['a_day' => $most]]);
        });

        return $this->back($most === null ? "عادت {$name} إلى الحدِّ العامّ" : "حُفظ حدُّ {$name}");
    }

    private function gate(User $u): void
    {
        abort_unless(ReadingStop::mayTurn($u), 403, 'القراءةُ من الإنترنت يحكمها المالكُ وحده');
    }

    private function back(string $said): RedirectResponse
    {
        return redirect()->route('outside.index')->with('ok', $said);
    }
}
