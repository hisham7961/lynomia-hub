<?php

namespace App\Models\Fabric;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * استعلامٌ يقرأ ولا يكتب: التحديثُ والحذفُ بالجملة لا يمرّان بأحداث النموذج، فيُمنعان هنا.
 *
 * @extends Builder<FabricRecord>
 */
class KeptBuilder extends Builder
{
    public const WHY = 'حالةٌ قالها مصدرٌ لا تُعدَّل ولا تُحذف';

    /** ما يكتب ويمرّ إلى باني الاستعلام بلا دالّةٍ هنا */
    private const WRITES = ['insert', 'insertorignore', 'insertgetid', 'insertusing', 'insertorignoreusing', 'updatefrom', 'updateorinsert', 'truncate', 'incrementeach', 'decrementeach'];

    public function update(array $values): never
    {
        throw new LogicException(self::WHY);
    }

    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        throw new LogicException(self::WHY);
    }

    public function delete(): never
    {
        throw new LogicException(self::WHY);
    }

    public function forceDelete(): never
    {
        throw new LogicException(self::WHY);
    }

    public function increment($column, $amount = 1, array $extra = []): never
    {
        throw new LogicException(self::WHY);
    }

    public function decrement($column, $amount = 1, array $extra = []): never
    {
        throw new LogicException(self::WHY);
    }

    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), self::WRITES, true)) throw new LogicException(self::WHY);

        return parent::__call($method, $parameters);
    }
}
