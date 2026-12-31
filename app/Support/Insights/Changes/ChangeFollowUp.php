<?php

namespace App\Support\Insights\Changes;

use App\Models\User;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;

/**
 * مهمّةُ مراجعةٍ واحدةٌ لما تغيّر في مجموعة. ونصُّها ما يُفحص لا ما لوحظ: قد تُسند إلى من لا يرى المبالغَ ولا الأسماء.
 */
abstract class ChangeFollowUp extends CaseFollowUp
{
    abstract public function group(): string;

    /** @return array{title: string, checks: array<string, string>} `checks` ما يُفحص لكلِّ كاشف */
    abstract protected function says(): array;

    public static function for(string $group): self
    {
        return match ($group) {
            'books' => new BooksChangeFollowUp(),
            'customers' => new CustomerChangeFollowUp(),
            'sales' => new SalesChangeFollowUp(),
            'purchases' => new PurchaseChangeFollowUp(),
            default => throw new \InvalidArgumentException("مجموعةٌ غيرُ معروفة: {$group}"),
        };
    }

    public function watch(): CaseWatch
    {
        return new ChangeWatch($this->group());
    }

    protected function remedy(): string
    {
        return 'change';
    }

    protected function source(): string
    {
        return 'changes-watch';
    }

    protected function words(string $companyId, array $cases): ?array
    {
        if ($cases === []) return null;
        $x = $this->says();
        $about = array_filter($x['checks'], fn (string $what) => array_filter(array_keys($cases), fn ($k) => str_starts_with((string) $k, $what . ':')) !== [], ARRAY_FILTER_USE_KEY);

        return ['title' => $x['title'] . ' ' . self::company($companyId) . ' (' . count($cases) . ')', 'body' => implode("\n", $about) . "\n\nالأرقامُ والأسماءُ في الشاشة، لمن يملك رؤيتَها."];
    }

    protected function seen(User $u, string $companyId): array
    {
        return ChangeScreen::keys($u, $companyId, $this->group());
    }

    protected function screen(string $companyId, bool $absolute = true): string
    {
        return route('companychanges.index', ['company' => $companyId], $absolute);
    }
}
