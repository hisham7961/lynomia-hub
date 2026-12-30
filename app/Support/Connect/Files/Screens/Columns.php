<?php

namespace App\Support\Connect\Files\Screens;

use App\Models\Connect\ConnectImport;
use App\Support\Connect\Files\ImportRefused;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Sentences;
use App\Support\Connect\Files\Shapes\Shape;
use App\Support\Connect\Files\Shapes\ShapeForm;

/**
 * استمارةُ معنى الأعمدة كما تُعرض: كلُّ عمودٍ بما يقف فيه وما يعنيه، ثم كلماتُه، ثم كيف تُكتب أيّامُه ومبالغُه. ومنطقُها في
 * {@see ShapeForm}، وهنا ما يراه الشخصُ منها.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/enterprise/files/FileShape.vue
 */
final class Columns
{
    /** كذا ممّا يقف في العمود يكفي ليُعرف */
    private const SHOWN = 3;

    /** الاستمارةُ التي تخصّ الملفَّ الآن: ممّا اقتُرح، أو ممّا يُقرأ به. ولا شيءَ حيث لم يُعرف بعدُ ما يمثّله السطر */
    public static function form(ConnectImport $import): ?ShapeForm
    {
        $kind = Kinds::find($import->mapping->kind ?? $import->kind);
        $base = $import->mapping->body ?? $import->found['proposal'] ?? null;

        return $kind === null || $base === null ? null : new ShapeForm($kind, $base, $import->found['headings'] ?? [], $import->found['left_out'] ?? []);
    }

    /**
     * @param  array{headings: list<string>, rows: list<list<string>>, words: array<string, list<string>>}  $table  {@see \App\Support\Connect\Files\Sample::raw()}
     * @param  array<string, mixed>  $old  ما أرسله الشخصُ ورُدّ إليه
     * @return array<string, mixed>|null
     */
    public static function of(ConnectImport $import, array $table, array $old): ?array
    {
        $form = self::form($import);
        if ($form === null) return null;

        // ما رُدّ يعود كما كتبه الشخص، ما دام عن الجدول نفسِه
        $mark = $form->mark($import->connect_mapping_id);
        $isBack = ($old['mark'] ?? null) === $mark;
        $said = $isBack ? $form->heard($old) : $form->asItStands();
        [$notes, $columns] = [$form->notes($said), []];
        foreach ($form->headings as $at => $heading) {
            $means = $said['means'][$heading] ?? [];
            $stands = array_values(array_unique(array_filter(array_column($table['rows'], $at), static fn (string $cell): bool => $cell !== '')));
            $columns[] = [
                'at' => $at, 'name' => $heading, 'stands' => array_slice($stands, 0, self::SHOWN), 'is_left_out' => in_array($heading, $form->leftOut, true), 'notes' => $notes[$heading] ?? [],
                'means' => $means[0] ?? '', 'more' => array_slice($means, 1),
            ];
        }

        try {
            $shape = $form->shape($said);
        } catch (ImportRefused) {
            $shape = null;
        }

        return [
            'mark' => $mark, 'kind' => $form->kind->key, 'name' => $isBack && is_string($old['name'] ?? null) ? $old['name'] : ($import->mapping->name ?? self::called($import)), 'used' => $import->mapping === null ? null : ['name' => $import->mapping->name, 'version' => $import->mapping->version],
            'columns' => $columns, 'choices' => $form->meanings->choices(), 'words' => $form->explaining($said, $table['words']), 'constants' => $form->constants($said),
            'days' => $said['days'], 'amounts' => $said['amounts'], 'currency' => $said['currency'],
            // ما رُدّ قيل سببُه فوقه
            'open' => $isBack || $shape === null ? [] : array_map(static fn (string $one): string => Sentences::problem('shape.' . $one), $shape->problems()),
            'asked' => ($shape ?? Shape::of($import->mapping->body ?? $import->found['proposal']))->asked(),
        ];
    }

    /** اسمٌ يُبدأ به: ما الجدولُ ومن أين يأتي */
    private static function called(ConnectImport $import): string
    {
        return mb_substr(implode(': ', array_filter([$import->kind === null ? null : Sentences::kind($import->kind), $import->source?->name])), 0, 160);
    }
}
