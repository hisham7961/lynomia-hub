<?php

namespace App\Models\Connect;

use App\Casts\Day;
use Illuminate\Database\Eloquent\Model;

/**
 * ما بلغته أسئلةُ شهرٍ إلى حسابٍ بالسعر الذي يسمّيه بيانُه. محسوبٌ هنا، وليس ما حاسب به المزوّد.
 *
 * @property int $id
 * @property string $company_id
 * @property string $connect_account_id
 * @property \Carbon\CarbonImmutable $month
 * @property string $currency
 * @property int $questions
 * @property string $amount
 *
 * الأصل: premier-dash bcbd06372 backend/app/Models/ConnectSpending.php
 */
class ConnectSpending extends Model
{
    protected $table = 'connect_spendings';

    protected $guarded = ['id'];

    protected $casts = ['month' => Day::class, 'questions' => 'integer', 'amount' => 'decimal:6'];
}
