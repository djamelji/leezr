<?php

namespace Tests\Feature;

use App\Core\Rules\RuleDefinitionRegistry;
use App\Modules\Platform\Markets\Rules\RuleConsumerRegistry;
use Tests\TestCase;

/** ADR-958.1 — the declared map « rule → engine → function » stays true to the code that reads the rules. */
class Adr958RuleConsumerRegistryTest extends TestCase
{
    private static function source(string $class): string
    {
        return (string) file_get_contents((new \ReflectionClass($class))->getFileName());
    }

    private static function bare(string $declared): string
    {
        return rtrim(explode('@', explode('.', $declared, 2)[1])[0], '*');
    }

    public function test_every_declared_key_is_read_by_its_consumer(): void
    {
        foreach (RuleConsumerRegistry::CONSUMERS as $class => $c) {
            $this->assertArrayHasKey($c['feature'], RuleConsumerRegistry::FEATURE_TIER, $class);
            $this->assertContains($c['effect'], RuleConsumerRegistry::EFFECTS, $class);
            foreach ($c['keys'] as $k) {
                if (str_contains($k, '@')) {
                    $this->assertArrayHasKey(explode('@', $k)[1], RuleConsumerRegistry::FEATURE_TIER, "$class $k");
                }
            }
            $src = self::source($class);
            foreach ($c['keys'] as $k) {
                $this->assertStringContainsString(self::bare($k), $src, "$class declares $k but its source never names it");
            }
        }
    }

    public function test_every_defined_rule_named_by_a_covered_consumer_is_declared_for_it(): void
    {
        foreach (RuleConsumerRegistry::CONSUMERS as $class => $c) {
            $src = self::source($class);
            foreach (RuleDefinitionRegistry::all() as $d) {
                if (preg_match("/['\"]".preg_quote($d['rule_key'], '/')."['\"]/", $src)) {
                    $this->assertNotEmpty(array_filter(RuleConsumerRegistry::consumersOf($d['domain'], $d['rule_key']), fn ($x) => $x['consumer'] === class_basename($class)),
                        "$class reads {$d['domain']}.{$d['rule_key']} without declaring it");
                }
            }
        }
    }

    public function test_priority_and_unknown_coverage(): void
    {
        $this->assertSame(1, RuleConsumerRegistry::tier(RuleConsumerRegistry::consumersOf('workforce', 'annual_leave_days')));
        $this->assertSame(1, RuleConsumerRegistry::tier(RuleConsumerRegistry::consumersOf('workforce_payroll', 'contribution_chomage')));
        $this->assertSame(2, RuleConsumerRegistry::tier(RuleConsumerRegistry::consumersOf('workforce', 'rest_daily_min')));
        $this->assertSame(1, RuleConsumerRegistry::tier(RuleConsumerRegistry::consumersOf('workforce_payroll', 'salary_minimum.hourly.2', true)));
        $this->assertNull(RuleConsumerRegistry::tier(RuleConsumerRegistry::consumersOf('workforce', 'never_read_anywhere')));
        // a convention provision matches on its key, a market rule needs its domain too
        $this->assertSame([], RuleConsumerRegistry::consumersOf('other_domain', 'annual_leave_days'));
        $this->assertNotSame([], RuleConsumerRegistry::consumersOf('other_domain', 'annual_leave_days', true));
    }
}
