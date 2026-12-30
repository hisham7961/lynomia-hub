<?php

namespace App\Support\Ai\Proposals;

use App\Models\AiProposal;
use App\Models\User;
use Illuminate\Support\Collection;

/** فعلٌ يُحكم على اقتراحاته المعروضة معاً: استعلاماتُه لا تزيد بعددها. والقرارُ نفسُه يبقى بـ`canAct` و`stale` واحداً واحداً */
interface JudgedTogether
{
    /** ما يعتمده هذا القارئُ الآن وما زال قائماً @param Collection<int, AiProposal> $ps @return list<string> معرّفاتُها */
    public function openAmong(User $u, Collection $ps): array;
}
