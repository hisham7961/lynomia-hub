<?php

namespace App\Support\Insights\Strategy\Presence;

use App\Models\Task;
use App\Models\User;
use App\Models\Website;
use App\Support\Insights\Strategy\Refuses;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\Remediation;
use App\Support\Ops\Uptime;
use Illuminate\Support\Facades\DB;

/** ما يُصلَح بضغطةٍ من صفحة الحضور، وكلُّه كتابةٌ في سجل الموقع القائم نفسِه */
final class PresenceDesk
{
    use Refuses;

    public const AUDIT_ACTION = 'الحضور الرقمي';

    /** يفعّل مراقبَ Hub القائم لموقعٍ لا يُراقَب */
    public static function watch(User $u, string $companyId, string $id): Website
    {
        return self::write($u, $companyId, $id, 'monitorOn', function (Website $w) {
            if ($w->monitor_on) return;
            $gate = hub_outbound_ok((string) Uptime::urlOf('websites', $w));
            self::refuse(! $gate['ok'] && empty($gate['nameless']), 'لا يُفحص هذا العنوان: ' . $gate['why'], 'site');
            $w->monitor_on = true;
        });
    }

    /** يكتب في السجل نهايةَ الشهادة التي قُرئت من الموقع. `$seen` ما كان أمام من ضغط */
    public static function takeCert(User $u, string $companyId, string $id, string $seen): Website
    {
        return self::write($u, $companyId, $id, 'sslExpiry', function (Website $w) use ($seen) {
            $to = SiteReading::many([(string) $w->id])[$w->id]->certTo?->toDateString();
            self::refuse($to !== $seen, 'تغيّر ما قُرئ من الموقع منذ فتحت الصفحة. راجعه ثم اكتبه.', 'site');
            $w->setAttribute('ssl_expiry', $to);
        });
    }

    /** موقعٌ بلا شركةٍ يُنسب إلى هذه الشركة. وما له شركةٌ لا يُنقل من هنا */
    public static function own(User $u, string $companyId, string $id): Website
    {
        SectionAccess::demandWrite(SectionAccess::PRESENCE, $u, $companyId);

        return DB::transaction(function () use ($u, $companyId, $id) {
            $w = self::locked($u, $id);
            self::refuse($w->company_id !== null, 'نُسب هذا الموقعُ إلى شركةٍ قبلك.', 'site');
            $w->setAttribute('company_id', $companyId);
            $w->save();

            return $w;
        });
    }

    /** مهمةٌ لموقعٍ فيه ما يحتاج عملاً. الضغطةُ الثانية تفتح المهمةَ نفسَها @return array{task: Task, created: bool} */
    public static function task(User $u, string $companyId, string $id): array
    {
        $s = collect(PresenceBook::sites($u, $companyId))->firstWhere('id', $id);
        abort_if($s === null, 404);

        return Remediation::open(['kind' => 'presence', 'module' => 'websites', 'record' => $id, 'key' => "presence:site:{$id}", 'title' => "موقع «{$s['name']}»", 'body' => trim($s['said'] . ($s['cert'] !== null && $s['cert']['near'] ? ' الشهادة: ' . $s['cert']['said'] : '')),
            'company_id' => $companyId, 'project_id' => null, 'name' => $s['name'], 'link' => PresenceWatch::link($companyId, $id)], [], $u);
    }

    /** @param callable(Website): void $do */
    private static function write(User $u, string $companyId, string $id, string $field, callable $do): Website
    {
        SectionAccess::demandWrite(SectionAccess::PRESENCE, $u, $companyId);

        return DB::transaction(function () use ($u, $companyId, $id, $field, $do) {
            $w = self::locked($u, $id);
            abort_if($w->company_id !== $companyId, 404);
            abort_if(hub_field_mode($u, 'websites', $field) !== '', 403, 'هذا الحقلُ لا يعدّله دورُك.');
            $do($w);
            $w->save();

            return $w;
        });
    }

    /** سجلُّ الموقع مقفولاً لمن يقرؤه، أو ٤٠٤ */
    private static function locked(User $u, string $id): Website
    {
        $q = Website::query()->whereKey($id);
        $q->lockForUpdate();
        $w = $q->first();
        if ($w === null || ! hub_read('websites', $u)?->where('id', $id)->exists()) abort(404);

        return $w;
    }
}
