<?php

namespace App\Models\Fabric;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * مفتاحٌ عند مصدرٍ أو في مرآة أودو، ولماذا يقوم على شيء. رابطٌ أو سؤالٌ أو رفض، ولا يُمحى.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/FabricEntityLink.php
 *
 * @property int $id
 * @property string $company_id
 * @property string $kind
 * @property int $fabric_entity_id
 * @property string $origin
 * @property ?string $connect_source_id
 * @property string $key
 * @property string $state
 * @property string $way
 * @property string $rule
 * @property int $rule_version
 * @property string $sureness
 * @property list<array<string, scalar|null>> $evidence
 * @property list<array<string, scalar|null>> $against
 * @property string $mark
 * @property array<string, string> $told
 * @property ?string $worth
 * @property ?string $currency
 * @property ?string $decided_by
 * @property ?string $decided_at
 * @property ?string $why
 * @property string $valid_from
 * @property ?string $valid_to
 * @property ?string $live_key
 */
class FabricEntityLink extends Model
{
    public const LINKED = 'linked';

    public const PROPOSED = 'proposed';

    public const REJECTED = 'rejected';

    public const UNDONE = 'undone';

    public $timestamps = false;

    protected $table = 'fabric_entity_links';

    protected $guarded = ['*'];

    protected $casts = ['fabric_entity_id' => 'integer', 'rule_version' => 'integer', 'evidence' => 'array', 'against' => 'array', 'told' => 'array'];

    public function ref(): string
    {
        return "{$this->origin}|{$this->key}";
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
