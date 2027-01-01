<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** جدولُ أعمال الاجتماع ومحضرُه لمن دُعي إليه من الموظفين الرقميين */
final class MeetingMatterTool extends MatterTool
{
    public const KEY = 'hub_meeting';

    private const FIELDS = ['title' => 'meeting', 'dt' => 'at', 'agenda' => 'agenda', 'notes' => 'minutes', 'decs' => 'decisions_written'];

    public function key(): string
    {
        return self::KEY;
    }

    protected function module(): string
    {
        return 'meetings';
    }

    protected function about(): string
    {
        return 'الاجتماعُ الذي دُعيت إليه: موضوعُه وجدولُ أعماله ومحضرُه. تكتب ورقةً يقرؤها الحاضرون، والقرارُ لإنسان.';
    }

    protected function find(User $u, string $id): ?Model
    {
        return hub_can($u, 'meetings', 'v') && hub_field_mode($u, 'meetings', 'title') !== 'hide' ? hub_scope(Meeting::query(), 'meetings', $u)->where('id', $id)->first() : null;
    }

    protected function read(User $u, Model $row): array
    {
        $out = $hid = [];
        foreach (self::FIELDS as $f => $as) {
            if (hub_field_mode($u, 'meetings', $f) === 'hide') {
                $hid[] = $f;
                continue;
            }
            $v = $f === 'dt' ? ($row->getAttribute('dt')?->format('Y-m-d H:i')) : self::text($row->getAttribute($f));
            if ($v !== null) $out[$as] = $v;
        }

        return ['rows' => [$out], 'note' => 'كتبه الناس، ولم تُقَس أرقامُه.' . ($hid === [] ? '' : ' وبعضُه لا يظهر لك، فلا تقل إنه لم يُكتب.'), 'seen' => ['fields' => array_values(array_diff(array_keys(self::FIELDS), $hid))]];
    }

    public function stillVisible(User $u, array $seen): bool
    {
        if ($this->find($u, (string) ($seen['id'] ?? '')) === null) return false;
        foreach ((array) ($seen['fields'] ?? []) as $f) if (hub_field_mode($u, 'meetings', (string) $f) === 'hide') return false;

        return true;
    }
}
