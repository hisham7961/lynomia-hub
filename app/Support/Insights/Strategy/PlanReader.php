<?php

namespace App\Support\Insights\Strategy;

use App\Models\Role;
use App\Models\User;

/**
 * هويّةُ حساب الخطة، في الذاكرة لا في القاعدة (نمطُ `DigestIdentity`): قراءةٌ فقط وعلى شركةٍ واحدة.
 *
 * نتيجةُ الهدف تُقرأ بنطاق القارئ، فيختلف رقمُها من شخصٍ إلى آخر. والخطةُ رقمُها واحدٌ للجميع وفي المراجعة
 * المحفوظة، فيُحسب بهذه الهويّة، ثم لا يُعرض إلا على من يقرأ مصدرَه (`PlanView`).
 */
final class PlanReader
{
    public static function user(string $companyId): User
    {
        $role = new Role(['name' => 'حساب الخطة (خدمة)', 'scope' => 'all', 'flags' => [], 'matrix' => array_map(fn () => ['v' => 1, 'a' => 0, 'e' => 0, 'd' => 0], hub_modules())]);
        $role->is_owner = false;

        $u = new User(['name' => 'حساب الخطة', 'email' => 'plan-reader@service.invalid']);
        $u->account_type = 'internal';
        $u->companies = [$companyId];
        $u->clients = [];
        $u->setRelation('role', $role);

        return $u;
    }
}
