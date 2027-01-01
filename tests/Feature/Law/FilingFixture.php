<?php

namespace Tests\Feature\Law;

use App\Models\Company;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\LegalEntity;
use App\Models\User;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Http\UploadedFile;

/** سجلُّ امتثالٍ في شركةٍ مفعَّلة، ومن يُعدّ ومن يعتمد */
trait FilingFixture
{
    use RuleFixture;

    protected ComplianceItem $item;

    protected LegalEntity $firm;

    protected User $clerk;

    protected User $boss;

    protected function bootFilings(): void
    {
        $this->bootRules();
        foreach ([DutyBook::FEATURE, FilingBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->co->id, true, 'تجربة');
        $this->linked($this->firm = $this->entity(), $this->co);
        $this->item = $this->duty();
        $this->clerk = $this->filer();
        $this->boss = $this->filer(['v' => 1, 'approve' => 1]);
    }

    /** @param array<string, mixed> $a */
    protected function duty(array $a = []): ComplianceItem
    {
        return ComplianceItem::create($a + ['title' => 'إقرارٌ تجريبيّ', 'kind' => 'ضريبة', 'authority' => 'جهةٌ تجريبية', 'company_id' => $this->co->id, 'status' => 'مطلوب إجراء', 'due' => '2027-04-15']);
    }

    /** ينقله المالك: من تحدّه شركاتُه لا يضع سجلّاً في غيرها (`RecordLimits`). ثم يعود من كان يعمل */
    protected function moveTo(Company $c): void
    {
        $was = auth()->user();
        $this->actingAs($this->owner);
        $this->item->fresh()->update(['company_id' => $c->id]);
        if ($was !== null) $this->actingAs($was);
    }

    /** @param array<string, int> $rights @param array<string, int>|null $law @param list<string>|null $only */
    protected function filer(array $rights = ['v' => 1, 'e' => 1, 'attach' => 1], ?array $law = null, ?array $only = null): User
    {
        return $this->person($law ?? self::READ, $only, ['matrix' => [ComplianceItem::MODULE => $rights]]);
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    protected function said(array $in = []): array
    {
        return $in + ['from' => '2027-01-01', 'to' => '2027-02-28', 'basis' => 'person', 'said_by' => 'محاسبُ الشركة', 'said_where' => 'رسالتُه في 2027-03-01', 'summary' => 'إقرارُ الشهرين'];
    }

    protected function pdf(string $name = 'إقرار.pdf', string $inside = 'ما سيُقدَّم'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n" . $inside);
    }

    /** @param array<string, mixed> $in */
    protected function opened(array $in = []): ComplianceFiling
    {
        $this->actingAs($this->clerk);

        return FilingDesk::open($this->clerk, $this->item->id, $this->said($in), $this->pdf());
    }

    protected function waiting(): ComplianceFiling
    {
        return FilingDesk::send($this->clerk, $this->opened());
    }

    protected function decidedOn(?ComplianceFiling $f = null): ComplianceFiling
    {
        $f = ($f ?? $this->waiting())->fresh();
        $this->actingAs($this->boss);
        $f = $this->unasked(fn () => FilingDesk::approve($this->boss, $f, FilingBook::seen($f, $this->item->fresh())));
        $this->actingAs($this->clerk);

        return $f;
    }

    protected function filed(?ComplianceFiling $f = null): ComplianceFiling
    {
        return FilingDesk::record($this->clerk, $f ?? $this->decidedOn(), $this->pdf('إيصال.pdf', 'إيصالُ الجهة'), ['filed_on' => '2027-03-10', 'reference' => 'R-77', 'next_due' => '2027-06-15']);
    }
}
