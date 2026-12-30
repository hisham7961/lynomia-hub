<?php

namespace App\Support\Platform\Modules;

use App\Models\User;

/**
 * **أعمدةٌ ليست حقولاً معلنةً ويحكمها حقلٌ معلن.** قناعُ الحقول يمشي على سجلّ الوحدة، فعمودٌ خارجَه يمرّ خاماً لمن حُجب
 * عنه معناه: مهمّةٌ بيد موظفٍ رقميٍّ مسؤولُها هو، فيُحجب بحجب «المسؤول». ومن أضاف عموداً كهذا يكتبه هنا.
 */
final class GovernedColumns
{
    /** الوحدةُ ⇒ العمودُ ⇒ الحقلُ الذي يحكمه. و`name` في المهامّ مفتاحُ قيد التدقيق وحدَه: اسمُ من أُسندت إليه */
    private const BY = ['tasks' => ['assignee_deployment_id' => 'assigneeId', 'name' => 'assigneeId']];

    /** ما لا يصل هذا القارئَ منها. والقراءةُ فقط ليست حجباً @return list<string> */
    public static function hidden(?User $u, string $module): array
    {
        return array_keys(array_filter(self::BY[$module] ?? [], fn (string $field) => hub_field_mode($u, $module, $field) === 'hide'));
    }
}
