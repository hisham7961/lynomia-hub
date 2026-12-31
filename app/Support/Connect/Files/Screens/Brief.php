<?php

namespace App\Support\Connect\Files\Screens;

use App\Models\Connect\ConnectImport;
use App\Models\User;
use App\Support\Connect\Files\Sentences;
use Carbon\CarbonInterface;

/**
 * ما يُقال عن ملفٍّ في سطرٍ واحد: للقائمة ولأعلى صفحته. أنّه جاء وكم سطراً فيه يراه من يحضر الملفّات، وأيّامُه وحسابُه لمن يقرأ
 * ما هو عنه وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Controllers/Api/V1/Enterprise/Files/FileController.php (brief)
 *
 * @phpstan-type Who array{by: ?string, at: CarbonInterface}
 * @phpstan-type Row array{id: int, name: string, source: ?string, kind: ?string, format: string, state: string, said: string, tone: string, is_at_work: bool, why: ?string, rows: array<string, int>, from: ?string, to: ?string, account: ?string, brought: ?Who, looked: ?Who, taken: ?Who, undone: ?Who}
 */
final class Brief
{
    /** لونُ الحال في النظام. والكلمةُ بجانبه دائماً */
    private const TONES = [
        ConnectImport::LOOKING => 'i', ConnectImport::TAKING => 'i', ConnectImport::UNDOING => 'i', ConnectImport::LOOKED => 'wn', ConnectImport::TAKEN => 'ok', ConnectImport::STOPPED => 'bad',
    ];

    /**
     * @param  bool  $mayRead  أيقرأ القارئُ ما هو عنه
     * @return Row
     */
    public static function of(ConnectImport $import, bool $mayRead): array
    {
        return [
            'id' => (int) $import->id, 'name' => $import->file_name, 'source' => $import->source?->name, 'kind' => $import->kind === null ? null : Sentences::kind($import->kind), 'format' => Sentences::of('formats', $import->format),
            'state' => $import->state, 'said' => Sentences::of('states', $import->state), 'tone' => self::TONES[$import->state] ?? '', 'is_at_work' => in_array($import->state, ConnectImport::AT_WORK, true), 'why' => Sentences::why($import->state_why),
            'rows' => ['read' => $import->rows_read, 'fresh' => $import->rows_fresh, 'changed' => $import->rows_changed, 'same' => $import->rows_same, 'older' => $import->rows_older, 'refused' => $import->rows_refused, 'gone' => $import->rows_gone],
            'from' => $mayRead ? $import->covers_from?->toDateString() : null, 'to' => $mayRead ? $import->covers_to?->toDateString() : null, 'account' => $mayRead ? $import->account_hint : null,
            'brought' => self::who($import->broughtBy, $import->created_at), 'looked' => self::who($import->lookedBy, $import->looked_at), 'taken' => self::who($import->takenBy, $import->taken_at), 'undone' => self::who($import->undoneBy, $import->undone_at),
        ];
    }

    /** @return Who|null */
    private static function who(?User $by, ?CarbonInterface $at): ?array
    {
        return $at === null ? null : ['by' => $by?->name, 'at' => $at];
    }
}
