<?php

namespace App\Support\Sources\Odoo;

use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Insights\Commerce\CustomerWatch;
use App\Support\Insights\Commerce\StockWatch;
use App\Support\Insights\Sales\SalesWatch;
use App\Support\Ops\AlertEngine;
use App\Support\Sources\RemovedSource;
use Illuminate\Support\Facades\DB;

/**
 * **مسحُ ما استُورد من اتصالٍ وحذفُه** — خطوةٌ صريحةٌ وحدَها، بعد أن يُرفض الحذفُ ويُقال كم فيه.
 *
 * تحت قفل الاستيراد من قبل القراءة: ما يجري استيرادُه لا يُمسح. يُعلَّم الاتصالُ في معاملةٍ واحدة (يقف، ويُمحى مفتاحُه
 * وإذنُه، ويُحفظ أيُّ شركاتٍ كان يغذّي)، فتقول الشاشاتُ «المصدرُ حُذف» من تلك اللحظة. ثم تُمحى الصفوفُ دفعةً دفعةً
 * حتى ينفد الوقت، ويُكملها `hub:odoo-sync` من حيث وقفت.
 *
 * وللاتصال الافتراضيّ يُمسح ما استُورد وحدَه: بياناتُه في الإعدادات وبطاقاتُه باقيةٌ كما هي، ويُكتب له صفٌّ جديد
 * بتفاصيله نفسِها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/ConnectionRetention.php
 */
final class ConnectionPurge
{
    public const AUDIT_ORDER = 'مسح بيانات اتصال أودو';
    public const AUDIT_DONE = 'اكتمل مسح بيانات اتصال أودو';

    /** أقصى زمنٍ يُنتظر في الشاشة */
    public const NOW_SECONDS = 20;

    private const BATCH = 1000;

    /** ما يُمسح بهذا المعرّف: خادمٌ (ولو حُذف قديماً وبقيت بياناتُه)، أو `default`. null = لا بياناتَ تُمسح */
    public static function target(string $id): ?OdooConnection
    {
        if (! OdooConnection::extended()) return null;
        $c = $id === 'default' ? OdooConnection::adopted() : OdooConnection::withTrashed()->whereNull('adopted_from')->find($id);

        return $c !== null && ConnectionData::any($c->id) ? $c : null;
    }

    /** شركاتُ Hub التي تُقرأ أرقامُها منه @return list<string> */
    public static function companies(string $connectionId): array
    {
        return OdooCompany::query()->where('connection_id', $connectionId)->whereNotNull('company_id')->distinct()->orderBy('company_id')->pluck('company_id')->map('strval')->all();
    }

    /** حُذف أو أُمر بمسحه وبقيت منه صفوف @return list<array{c: OdooConnection, left: array<string, int>}> */
    public static function leftovers(): array
    {
        if (! OdooConnection::extended()) return [];
        // الشركاتُ أوّلُ ما يُستورد وآخرُ ما يُمحى: وجودُها يغني عن سؤال كلِّ جدولٍ عن كلِّ اتصالٍ محذوف
        $rows = OdooConnection::onlyTrashed()->whereNull('purged_at')->where(fn ($q) => $q->whereNotNull('purge_at')->orWhereIn('id', OdooCompany::query()->select('connection_id')))
            ->orderBy('name')->orderBy('id')->get();
        $out = [];
        foreach ($rows as $c) $out[] = ['c' => $c, 'left' => ConnectionData::counts($c->id)];

        return $out;
    }

    /** @return string done · partial (يُكمله المجدول) · busy (استيرادٌ جارٍ، ولم يُمسح شيء) */
    public static function order(OdooConnection $c, int $seconds = self::NOW_SECONDS): string
    {
        $companies = [];
        $r = MirrorSync::locked($c->id, $seconds + 120, function () use ($c, $seconds, &$companies) {
            $companies = self::mark($c->id);

            return ['status' => self::sweep($c->id, microtime(true) + $seconds) ? 'done' : 'partial'];
        });
        foreach ($companies as $id) self::tell($id);

        return $r['status'];
    }

    /** يُكمل ما لم يكتمل من مسحٍ سابق @return array<string, string> اسمُ الاتصال ⇒ done · partial · busy */
    public static function resume(int $seconds): array
    {
        $out = [];
        $until = microtime(true) + $seconds;
        if (! OdooConnection::extended()) return $out;
        foreach (OdooConnection::onlyTrashed()->whereNotNull('purge_at')->whereNull('purged_at')->orderBy('purge_at')->orderBy('id')->get() as $c) {
            if (microtime(true) >= $until) break;
            $out[(string) $c->name] = MirrorSync::locked($c->id, $seconds + 120, fn () => ['status' => self::sweep($c->id, $until) ? 'done' : 'partial'])['status'];
        }

        return $out;
    }

    /** يقف الاتصالُ ويُعلَّم، ولم يُمحَ صفٌّ بعد @return list<string> شركاتُ Hub التي كان يغذّيها */
    private static function mark(string $id): array
    {
        return DB::transaction(function () use ($id) {
            $c = OdooConnection::withTrashed()->lockForUpdate()->findOrFail($id);
            $companies = self::companies($id);
            $before = ConnectionData::counts($id);
            $twin = $c->fromSettings() ? $c->replicate(['purge_at', 'purged_at', 'purged_companies', 'deleted_at']) : null;

            $c->forceFill(['purge_at' => $c->purge_at ?? now(), 'purged_companies' => array_values(array_unique([...($c->purged_companies ?? []), ...$companies])),
                'active' => false, 'key_cipher' => null, 'adopted_from' => null])->save();
            if (! $c->trashed()) $c->delete();
            if ($twin !== null) $twin->save();
            else PrivateRoute::drop($id);
            // الربطُ يُلغى معها: شركةٌ مربوطةٌ بمصدرٍ محذوف ليست مربوطة
            OdooCompany::query()->where('connection_id', $id)->update(['company_id' => null, 'mapped_by' => null, 'mapped_at' => null, 'removed_at' => now(), 'updated_at' => now()]);
            hub_audit(self::AUDIT_ORDER, 'settings', null, $c->name, ['before' => ['rows' => $before, 'companies' => $companies]]);

            return $companies;
        });
    }

    /** @return bool اكتمل؟ */
    private static function sweep(string $id, float $until): bool
    {
        foreach (array_keys(ConnectionData::TABLES) as $table) {
            do {
                if (microtime(true) >= $until) return false;
                $n = DB::table($table)->where('connection_id', $id)->limit(self::BATCH)->delete();
            } while ($n === self::BATCH);
        }
        $c = OdooConnection::withTrashed()->findOrFail($id);
        $c->forceFill(['purged_at' => now()])->save();
        hub_audit(self::AUDIT_DONE, 'settings', null, $c->name);

        return true;
    }

    /** ما كان مفتوحاً من تنبيهاتها على أرقامه يُغلق بسببه، ويُسحب اقتراحُه. والمهمّةُ التي فتحها إنسانٌ تبقى له */
    private static function tell(string $companyId): void
    {
        if (($why = RemovedSource::note($companyId)) === null) return;
        rescue(fn () => SalesWatch::check($companyId));
        rescue(fn () => BooksWatch::check($companyId));
        rescue(fn () => (new StockWatch())->check($companyId));
        rescue(fn () => (new CustomerWatch())->check($companyId));
        foreach (['sales', 'books'] as $part) AlertEngine::settle(SourceCheck::key($part, $companyId), $why);
    }
}
