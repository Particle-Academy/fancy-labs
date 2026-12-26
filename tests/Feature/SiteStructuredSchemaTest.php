<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteHarnessSessions;
use App\Lab\Sites\SiteImprovement;
use App\Lab\Sites\SiteReview;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Sites\SiteStructuredSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Facades\Prism;
use Tests\TestCase;

final class SiteStructuredSchemaTest extends TestCase
{
    use RefreshDatabase;

    public static function structuredModes(): array
    {
        return [
            'reviewer' => ['site_reviewer', 'site_review'],
            'improver' => ['site_improver', 'site_improve'],
        ];
    }

    #[DataProvider('structuredModes')]
    public function test_runtime_preflight_refuses_before_provider_reservation_or_ledger_mutation(string $mode, string $purpose): void
    {
        Http::preventStrayRequests();
        $fake = Prism::fake();
        $original = self::siteSchemas()[$mode][0];
        $numeric = $original;
        $numeric['properties']['unreviewed_field'] = ['type' => 'number', 'maximum' => 42];
        $unknown = $original;
        $unknown['unreviewed_keyword'] = true;
        $openObject = $original;
        $openObject['additionalProperties'] = true;
        foreach ([$numeric, $unknown, $openObject, null] as $definition) {
            $schema = $definition === null ? null : new class($definition) implements Schema
            {
                public function __construct(private array $definition) {}

                public function name(): string
                {
                    return 'unreviewed_schema';
                }

                public function toArray(): array
                {
                    return $this->definition;
                }
            };
            try {
                SiteHarnessSessions::open($mode, 'claude-sonnet-5-5',
                    new SiteSpendBudget('schema-refusal', 'page', 'claude-sonnet-5-5', $purpose),
                    new SiteHarnessContexts, null, $schema);
                $this->fail('A missing or unsupported structured schema was accepted.');
            } catch (SiteBudgetRefused $error) {
                $this->assertSame('schema_unsupported_by_provider', $error->code());
            }
            $fake->assertCallCount(0);
            Http::assertNothingSent();
            $this->assertDatabaseCount('site_budget_calls', 0);
            $this->assertDatabaseCount('spend_ledger', 0);
            $this->assertDatabaseCount('users', 0);
        }
    }

    public static function siteSchemas(): array
    {
        return [
            'site_reviewer' => [SiteReview::schema()->toArray()],
            'site_improver' => [SiteImprovement::schema()->toArray()],
        ];
    }

    /**
     * Anthropic structured outputs, JSON Schema limitations; read 2026-10-24:
     * https://platform.claude.com/docs/en/build-with-claude/structured-outputs#json-schema-limitations
     * Sites intentionally use only basic types, annotations, closed objects,
     * array items and scalar enums from that supported subset. New constructs
     * need review here; numeric/string/array bounds belong in host validators.
     * Property names and enum values are data, never schema keywords.
     */
    #[DataProvider('siteSchemas')]
    public function test_every_site_structured_schema_uses_the_documented_anthropic_subset(array $schema): void
    {
        $this->assertSame([], SiteStructuredSchema::violations($schema));
    }
}
