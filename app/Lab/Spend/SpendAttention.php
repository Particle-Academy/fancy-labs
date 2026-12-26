<?php

declare(strict_types=1);

namespace App\Lab\Spend;

/**
 * The "Needs you?" banner's spend source (App\Lab\Attention\OwnerAttention):
 * every alert that fired and nobody has acknowledged yet, newest first.
 */
final class SpendAttention
{
    public function __construct(private readonly SpendAlerts $alerts = new SpendAlerts) {}

    /** @return list<array{kind: string, text: string, href: string}> */
    public function items(): array
    {
        $this->alerts->evaluate();

        return array_map(static fn (array $f): array => [
            'kind' => 'spend',
            'text' => sprintf('look at spend: %s fired (%s spent of a $%s level %s)', SpendAlerts::describe($f),
                '$'.number_format($f['spent_usd'], 2), number_format($f['limit_usd'], 2), Period::label($f['period'])),
            'href' => '/spend#alert-firing-'.$f['id'],
        ], $this->alerts->firings(50, unacknowledgedOnly: true));
    }
}
