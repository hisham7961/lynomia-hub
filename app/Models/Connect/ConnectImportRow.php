<?php

namespace App\Models\Connect;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * صفٌّ من ملفٍّ برقمه عند المصدر: ما قاله يقف مع الحقائق، وما لم يُقرأ يُسمّى سببُه وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectImportRow.php
 *
 * @property int $id
 * @property string $company_id
 * @property int $connect_import_id
 * @property string $connect_source_id
 * @property string $dataset
 * @property ?string $key
 * @property ?string $met_key
 * @property int $line
 * @property string $was
 * @property ?string $why
 * @property ?string $field
 * @property ?int $revision
 * @property ?string $said_at
 */
class ConnectImportRow extends Model
{
    /** هذا الملفُّ أوّلُ من جاء به */
    public const FRESH = 'fresh';

    /** كان هنا، وقال الملفُّ عنه الشيءَ نفسَه أو أحدث */
    public const KNOWN = 'known';

    public const REFUSED = 'refused';

    public const KINDS = [self::FRESH, self::KNOWN, self::REFUSED];

    public $timestamps = false;

    protected $table = 'connect_import_rows';

    protected $guarded = ['id'];

    protected $casts = ['line' => 'integer', 'revision' => 'integer', 'connect_import_id' => 'integer'];

    /** @return BelongsTo<ConnectImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(ConnectImport::class, 'connect_import_id');
    }
}
