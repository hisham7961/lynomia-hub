<?php

namespace App\Support\Insights\Duties;

use App\Models\Policy;
use App\Models\User;

/** ما يقوله الحكمُ بجانب الحالة المكتوبة في قائمة السجلّ (`/m/…`)، للشركات المفعَّلة وحدَها، بقراءةٍ واحدةٍ للصفحة */
final class Rulings
{
    /**
     * @param  iterable<object>  $rows  صفوفُ الصفحة
     * @return array<string, array{label: string, tone: string, why: ?string, days: ?int, zone: ?string}>
     */
    public static function of(string $module, iterable $rows, ?User $u): array
    {
        if ($u === null) return [];
        if ($module === Policy::MODULE) return array_map(fn () => ['label' => Written::CLAIMED, 'tone' => 'wn', 'why' => null, 'days' => null, 'zone' => null], hub_field_mode($u, $module, 'status') === 'hide' ? [] : Written::claimed($rows));
        if (! isset(DutyBook::SOURCES[$module])) return [];

        return array_map(fn (array $d) => ['label' => DutyJudge::STATES[$d['state']], 'tone' => DutyJudge::TONES[$d['state']], 'why' => $d['why'], 'days' => $d['days'],
            'zone' => match (true) {
                $d['state'] === DutyJudge::LATE => 'late',
                $d['state'] === DutyJudge::SOON || DutyWatch::unproven($d) => 'hot',
                $d['state'] === DutyJudge::OK => 'safe',
                default => 'none',
            }], DutyBook::verdicts($module, $rows, $u));
    }
}
