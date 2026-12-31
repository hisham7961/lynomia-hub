<?php

namespace App\Support\Insights;

use App\Support\Documents\Privilege;
use App\Support\Platform\Modules\FieldMask;
use App\Support\Platform\Modules\ModuleGate;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **سجلُّ النشاط كما يحقُّ للقارئ** — القاعدةُ التي كانت داخل ودجة «آخر النشاطات» وحدَها،
 * استُخرجت ليقرأ بها الجوالُ (`ops/activity`) والودجةُ معاً: وحدةٌ لا يراها لا يظهر
 * نشاطُها، والمحدودُ بشركاتٍ لا يرى غيرَها، والمنطَّقُ بمشاريعَ يرى فعلَه أو ما جرى فيها.
 */
final class ActivityFeed
{
    public static function query($u): Builder
    {
        $q = DB::table('audits')
            ->leftJoin('users', 'users.id', '=', 'audits.user_id')
            ->select('audits.*', 'users.name as user_name');

        // وحدة لا يراها المستخدم لا يظهر نشاطها: اسم السجل وحده تسريب
        $visible = array_values(array_filter(array_keys(hub_modules()), fn ($m) => hub_can($u, $m, 'v') && ($m !== 'endpoints' || hub_fleet_ok($u))));
        // ووحدةٌ وراء قدرة: ما جرى في شركاتها المفعَّلة وحدَها
        foreach ($visible as $m) {
            if (($on = ModuleGate::companies($m)) !== null) $q->where(fn ($w) => $w->whereNull('audits.module')->orWhere('audits.module', '!=', $m)->orWhereIn('audits.company_id', $on));
        }
        // وقيدٌ بلا وحدةٍ حدثُ نظامٍ (دخولٌ فاشلٌ باسمه وعنوانه): لحامل علم التدقيق، ولغيره ما فعله هو
        $q->where(fn ($w) => $w->whereIn('audits.module', $visible)
            ->orWhere(fn ($s) => $s->whereNull('audits.module')->when(! hub_flag($u, 'audit'), fn ($o) => $o->where('audits.user_id', $u->id))));

        // عزل الشركات: القيد المعدوم الشركة يُحجب عن المحدود؛ وقبل ترحيل العمود نقصرها على
        // نشاط المستخدم نفسه (لا تسريبَ ولا انهيار)
        if (($cids = hub_company_ids($u)) !== null) {
            if (SchemaCache::hasColumn('audits', 'company_id')) $q->whereIn('audits.company_id', $cids);
            else $q->where('audits.user_id', $u->id);
        }

        // النطاق المشاريعي: فعلُه هو، أو ما جرى في مشاريعه
        if (hub_scoped($u)) {
            $ids = $u->visibleProjectIds();
            $q->where(fn ($w) => $w->where('audits.user_id', $u->id)->orWhereIn('audits.project_id', $ids));
        }

        return Privilege::audits($q, $u);
    }

    /** أسماءُ السجلّات في القيود كما يحقّ للقارئ: ما حُجب عنه في شاشة السجلّ لا يقرؤه في نشاطه */
    public static function named(Collection $rows, $u = null): Collection
    {
        foreach ($rows as $a) {
            if ((string) $a->name !== '') $a->name = FieldMask::entry($a->module, $a->action, $a->name, $u);
        }

        return $rows;
    }
}
