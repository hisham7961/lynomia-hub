<?php

namespace App\Models\Connect;

use Illuminate\Database\Eloquent\Model;

/**
 * موصلٌ وهو يُكتب: كتبه شخص، أو اقتُرح من وصفٍ منشور. لا يُقرأ به شيء. فإذا سُلِّم صار نسخة.
 *
 * @property int $id
 * @property string $company_id
 * @property string $key
 * @property string $came_from
 * @property string $state
 * @property array<string, mixed> $told
 * @property list<array<string, mixed>>|null $lines ما اقتُرح، سطراً سطراً، وما قال فيه شخص
 * @property array<string, mixed>|null $left_out ما لم يؤخذ من الوصف: أعدادٌ بأسبابها
 * @property array<string, array<string, mixed>>|null $proven
 * @property list<string> $authors
 * @property ?int $follows_id
 * @property ?int $became_id
 * @property int $lock_version
 * @property string $created_by
 * @property ?\Illuminate\Support\Carbon $updated_at
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectProposal.php
 */
class ConnectProposal extends Model
{
    public const OPEN = 'open';

    public const WRITTEN = 'written';

    public const DROPPED = 'dropped';

    public const STATES = [self::OPEN, self::WRITTEN, self::DROPPED];

    public const BY_A_PERSON = 'person';

    public const FROM_A_CONTRACT = 'contract';

    public const FROM_A_DESCRIPTION = 'description';

    public const FROM_PAGES = 'pages';

    public const FROM_A_VERSION = 'version';

    public const ORIGINS = [self::BY_A_PERSON, self::FROM_A_CONTRACT, self::FROM_A_DESCRIPTION, self::FROM_PAGES, self::FROM_A_VERSION];

    protected $table = 'connect_proposals';

    protected $guarded = ['id'];

    protected $attributes = ['state' => self::OPEN, 'lock_version' => 1];

    protected $casts = ['told' => 'array', 'lines' => 'array', 'left_out' => 'array', 'proven' => 'array', 'authors' => 'array', 'follows_id' => 'integer', 'became_id' => 'integer', 'lock_version' => 'integer'];

    protected static function booted(): void
    {
        static::saving(static function (self $one): void {
            $one->setAttribute('open_key', $one->isOpen() ? $one->key : null);
        });
    }

    public function isOpen(): bool
    {
        return $this->state === self::OPEN;
    }
}
