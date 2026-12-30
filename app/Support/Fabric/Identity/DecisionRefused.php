<?php

namespace App\Support\Fabric\Identity;

use RuntimeException;

/**
 * قرارٌ لم يُنفَّذ، ولماذا. `$status`: ٤٠٩ حيث سبقه غيرُه، و٤٠٣ حيث طرفٌ لا يراه، و٤٢٢ لما سوى ذلك.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Identity/DecisionRefused.php
 */
final class DecisionRefused extends RuntimeException
{
    private const SAYS = [
        'without_a_reason' => 'اكتب السبب: يبقى مع القرار ويقرؤه من بعدك',
        'answered_already' => 'أجاب عنه غيرُك قبلك. أعد فتحَ الصفحة لترى ما قرّر',
        'changed_meanwhile' => 'تغيّر ما قرأتَه. أعد فتحَ الصفحة وانظر ثانية',
        'being_looked_at' => 'المطابقةُ تعمل الآن على هذا النوع. أعد المحاولةَ بعد لحظات',
        'not_alike' => 'لا يُجاب عن أسئلةٍ معاً إلا إن وجدتها قاعدةٌ واحدةٌ بالدليل نفسِه، ولا شيءَ يعارض أيّاً منها',
        'not_these_links' => 'اختر بعضَ المفاتيح لا كلَّها: ما يُفصل يصير شيئاً وحدَه',
        'undone_already' => 'هذا القرارُ رُجع عنه من قبل',
        'decided_on_since' => 'قُرّر شيءٌ فوق هذا القرار. ارجع عن الأحدث أوّلاً',
        'is_the_same' => 'هما شيءٌ واحدٌ أصلاً',
        'is_unknown' => 'لا يوجد في هذه الشركة شيءٌ بهذا الرقم',
        'hidden_side' => 'أحدُ الطرفين لا يظهر لك، فلا تقرّر فيه',
    ];

    public function __construct(public readonly string $why, public readonly int $status = 422)
    {
        parent::__construct(self::SAYS[$why] ?? $why);
    }
}
