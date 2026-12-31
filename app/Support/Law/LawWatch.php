<?php

namespace App\Support\Law;

use App\Models\Company;
use App\Models\LegalCase;
use App\Models\LegalEntity;
use App\Models\LegalLetter;
use App\Models\User;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\KeptWatch;

/**
 * تنبيهُ ما فات أو اقترب في الملف القانوني (`LawDates::due`)، على راصد الالتزامات القائم وفي دورته اليومية.
 *
 * لكلِّ قسمٍ راصدُه وقرّاؤه: من يقرأ القضايا لا يُقال له كم في المراسلات، ونهايةُ الولاية من الخاصّ فلا يعرفها إلا من يقرؤه. ولا مهمّةَ
 * تُقترح: لكلِّ موعدٍ سجلُّه وصاحبُه.
 */
final class LawWatch extends KeptWatch
{
    /** مجالُ تنبيه الولايات، وبابُه `EntityScope::privateCompanyIds` (`MirrorAudience`) */
    public const TERMS = 'law.' . LawDates::TERMS;

    private const NEAR = [LegalCase::MODULE => 'يقترب: ', LegalLetter::MODULE => 'يقترب موعدُ الردّ: ', LawDates::TERMS => 'تنتهي قريباً: '];

    private const LATE = [LegalCase::MODULE => 'فات موعدُه: ', LegalLetter::MODULE => 'تأخّر الردّ: ', LawDates::TERMS => 'انتهت: '];

    /** @param value-of<LawDates::PARTS> $part */
    public function __construct(private readonly string $part) {}

    /** راصدٌ لكلِّ قسم @return list<self> */
    public static function each(): array
    {
        return array_map(fn (string $p) => new self($p), LawDates::PARTS);
    }

    public function feature(): string
    {
        return EntityScope::FEATURE;
    }

    public function domain(): string
    {
        return 'law.' . $this->part;
    }

    public function kind(): string
    {
        return '';
    }

    public function module(): string
    {
        return $this->part === LawDates::TERMS ? 'companies' : $this->part;
    }

    protected function followUp(): ?CaseFollowUp
    {
        return null;
    }

    protected function all(string $companyId): array
    {
        if ($this->part === LawDates::TERMS && $this->readers($companyId) === []) return [];
        $out = [];
        foreach (LawDates::due(null, [$companyId], [$this->part]) as $d) {
            $late = $d['state'] === DutyJudge::LATE;
            // ما قيل عنه «يقترب» يُقال مرّةً أخرى حين يفوت، والموعدُ الجديدُ خبرٌ جديد ولو كُتب في أسبوع ما قبله
            $out[$d['key'] . ':' . $d['deadline'] . ($late ? ':late' : ':soon')] = ['rank' => $late ? 0 : 1, 'title' => ($late ? self::LATE : self::NEAR)[$this->part] . $d['title'], 'subject' => mb_substr($d['title'], 0, 120), 'body' => $d['kind'] . ' ' . $d['deadline'] . '.' . ($d['why'] === '' ? '' : ' ' . $d['why'] . '.'),
                'severity' => $late ? 'high' : 'medium', 'owner_id' => $d['owner_id']] + ($d['id'] === null ? ['link' => parse_url($d['url'], PHP_URL_PATH) . '#director'] : ['module' => $d['module'], 'record_id' => $d['id'], 'fields' => $d['fields']]);
        }

        return $out;
    }

    /** نهايةُ الولاية لمن يقرأ الخاصَّ من هذه الشركة. ومن له في الكيان نفسِه شركتان يُقال له مرّةً واحدة */
    protected function readers(string $companyId): array
    {
        if ($this->part !== LawDates::TERMS) return parent::readers($companyId);
        $e = LegalEntity::whereHas('verified', fn ($l) => $l->where('company_id', $companyId))->orderBy('id')->get()->get(0);
        $all = $e === null ? [] : EntityScope::openCompanies($e);
        $out = [];
        foreach (User::with('role')->where('status', User::STATUS_ACTIVE)->orderBy('id')->get() as $u) {
            /** @var User $u */
            if ((EntityScope::privateCompanyIds($u, $all)[0] ?? null) === $companyId) $out[] = (string) $u->id;
        }

        return $out;
    }

    /** سطرُ ما زاد على العشرة يفتح القائمةَ التي فيها البقيّة */
    protected function list(string $companyId): string
    {
        return $this->part === LawDates::TERMS ? route('law.index', [], false) : route('m.index', $this->part, false);
    }
}
