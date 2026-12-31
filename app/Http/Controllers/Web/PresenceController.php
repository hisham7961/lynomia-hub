<?php

namespace App\Http\Controllers\Web;

use App\Support\Insights\Strategy\Presence\PresenceBook;
use App\Support\Insights\Strategy\Presence\PresenceDesk;
use App\Support\Insights\Strategy\Presence\PresenceWatch;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Http\Request;

/** الحضورُ الرقمي لشركة: مواقعُها وحساباتُها وعلاماتُها. المنطقُ في `App\Support\Insights\Strategy\Presence\*` */
class PresenceController extends StrategySectionController
{
    protected const SECTION = SectionAccess::PRESENCE;

    protected const NAMES = ['site' => 'الموقع', 'seen' => 'نهاية الشهادة'];

    public function index(Request $r)
    {
        $u = $this->reader($r);
        [$companies, $company] = $this->companies($r, $u);
        $all = $company === null ? null : PresenceBook::of($u, $company);
        $mayWrite = $company !== null && SectionAccess::mayWrite(self::SECTION, $u, $company);

        return view('presence.index', ['companies' => $companies, 'company' => $company, 'all' => $all, 'needs' => $all === null ? [] : PresenceBook::needs($all), 'stand' => $all === null ? null : PresenceBook::stand($all['sites']),
            'ownerless' => $company === null ? ['rows' => [], 'more' => 0] : PresenceBook::ownerless($u), 'mayWrite' => $mayWrite, 'mayTask' => hub_can($u, 'tasks', 'a'), 'mayWatch' => $mayWrite && hub_field_mode($u, 'websites', 'monitorOn') === '', 'mayCert' => $mayWrite && hub_field_mode($u, 'websites', 'sslExpiry') === '',
            // «افحص الآن» بابُه القائمُ نفسُه (`MonitorController`)
            'mayCheck' => hub_can($u, 'websites', 'e') && (! setting('monitor.allow_private') || hub_is_owner($u)), 'maySite' => hub_can($u, 'websites', 'a')]);
    }

    public function act(Request $r)
    {
        $u = $this->reader($r);
        [, $company] = $this->companies($r, $u);
        abort_if($company === null, 404);
        $id = $this->read($r, ['site' => ['required', 'uuid']])['site'];
        $said = match (hub_str($r->input('do'))) {
            'watch' => [PresenceDesk::watch($u, $company, $id), 'صار الموقعُ مراقَباً. يُفحص كلَّ خمس دقائق، وأولُ نتيجةٍ بعد قليل.'][1],
            'cert' => [PresenceDesk::takeCert($u, $company, $id, $this->read($r, ['seen' => ['required', 'date_format:Y-m-d']])['seen']), 'كُتبت نهايةُ الشهادة في سجل الموقع.'][1],
            'own' => [PresenceDesk::own($u, $company, $id), 'صار الموقعُ لهذه الشركة.'][1],
            'task' => PresenceDesk::task($u, $company, $id)['created'] ? 'فُتحت مهمةٌ لهذا الموقع' : 'له مهمةٌ مفتوحة من قبل',
            default => abort(422),
        };

        return redirect()->to(PresenceWatch::link($company, $id))->with('ok', $said);
    }
}
