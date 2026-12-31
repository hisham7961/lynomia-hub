<?php

namespace App\Traits;

use App\Support\Access\CompanyAuthority;
use Illuminate\Database\Eloquent\Builder;

/**
 * **آخرُ سؤالٍ قبل القاعدة** لمن دخل بصلاحية شركةٍ بعينها: لأيِّ شركةٍ هذا السجلّ، قبل الكتابة وبعدها؟
 *
 * هنا لا في الأبواب، ولا في أحداث النموذج: كلُّ كتابةٍ على سجلٍّ واحد تمرّ بهاتين الطريقتين، ومنها `saveQuietly`
 * والحذفُ والاستعادةُ والزيادة. وما يكتب جملةً أو خاماً (`DB::table`) لا يمرّ هنا، فبابُه يُراجَع قبل أن يُكتب في
 * `config/hub_company_rights.php`.
 */
trait CompanyGate
{
    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query)
    {
        CompanyAuthority::writing($this, false);

        return parent::setKeysForSaveQuery($query);
    }

    /** @return array<string, mixed> */
    protected function getAttributesForInsert()
    {
        CompanyAuthority::writing($this, true);

        return parent::getAttributesForInsert();
    }
}
