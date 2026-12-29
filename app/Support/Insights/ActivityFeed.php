<?php

namespace App\Support\Insights;

use App\Support\Platform\SchemaCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **سجلُّ النشاط كما يحقُّ للقارئ** — القاعدةُ التي كانت داخل ودجة «آخر النشاطات» وحدَها،
 * استُخرجت بلا تغييرٍ ليقرأ بها الجوالُ (`ops/activity`) والودجةُ معاً: وحدةٌ لا يراها لا يظهر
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
        $visible = array_values(array_filter(array_keys(hub_modules()), fn ($m) => hub_can($u, $m, 'v')));
        $q->where(fn ($w) => $w->whereNull('audits.module')->orWhereIn('audits.module', $visible));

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

        return $q;
    }
}
