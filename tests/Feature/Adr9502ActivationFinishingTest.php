<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * ADR-950.2 (F + G) — activation finishing : no internal rule key on screen, the best-fit convention said (never
 * pre-selected), the SIRET typed once, signup wording consistent with the Home, translated activity, single choices
 * preselected, the same option names on every step, the module wizard counts its real steps.
 */
class Adr9502ActivationFinishingTest extends TestCase
{
    private function locale(string $l): array
    {
        return json_decode(file_get_contents(resource_path("js/plugins/i18n/locales/{$l}.json")), true);
    }

    public function test_rule_keys_are_never_shown_raw(): void
    {
        $card = file_get_contents(resource_path('js/pages/company/workforce/employees/_RegulatoryContextCard.vue'));
        $this->assertStringContainsString("t('c21.ruleParts.other')", $card, 'an unknown family reads « Disposition », never the key');
        $this->assertStringContainsString('ctx.value?.scope_labels?.[x]', $card, 'a sub-sector reads as published, never its slug');
        $this->assertStringContainsString("\$out['scope_labels']", file_get_contents(app_path('Modules/Workforce/Contract/RegulatoryContext.php')));
        $this->assertStringNotContainsString(': k)', $card);
        foreach (['fr', 'en'] as $l) {
            $c21 = $this->locale($l)['c21'];
            foreach (['salary_minimum', 'classification', 'daily_rest_min_hours', 'weekly_rest_min_hours', 'overtime_premium', 'exceptional_leave', 'notice_period'] as $k) {
                $this->assertNotEmpty($c21['ruleKeys'][$k] ?? null, "{$l}: c21.ruleKeys.{$k}");
            }
            foreach (['hourly', 'annual', 'other'] as $k) {
                $this->assertNotEmpty($c21['ruleParts'][$k] ?? null, "{$l}: c21.ruleParts.{$k}");
            }
        }
    }

    public function test_signup_is_consistent_and_asks_each_thing_once(): void
    {
        $conv = file_get_contents(resource_path('js/pages/register/_RegisterStepConvention.vue'));
        $this->assertStringContainsString('data-test="register-convention-best"', $conv);
        $this->assertStringNotContainsString('choice.value =', $conv, 'the best fit is said, never chosen for the company');

        $reg = file_get_contents(resource_path('js/pages/register/index.vue'));
        $this->assertStringContainsString("dynamicFieldValues.value = { ...dynamicFieldValues.value, siret: digits }", $reg);
        $this->assertStringContainsString('if (n === 1 && !selectedJobdomain.value)', $reg);
        $this->assertStringContainsString('.map(a => moduleName(a.key, a.name))', $reg);
        $this->assertStringContainsString(':convention-label="summaryConvention"', $reg, 'the convention is recalled in the summary');
        // MF-6 : no fixed logo over the form any more — the logo and sign-in sit in the flow's own bar (never overlapping)
        $this->assertStringContainsString('<header class="lzr-flow__bar">', $reg, 'the logo lives in the flow bar, not fixed over the hero');
        $this->assertStringContainsString('data-test="register-summary-convention"', file_get_contents(resource_path('js/pages/register/_RegisterStepSummary.vue')));
        $this->assertStringContainsString('à confirmer', $this->locale('fr')['register']['intelligent']['conventionBestFit'], 'a recommendation, not a validation');
        $this->assertStringContainsString('dataText(jd.description)', file_get_contents(resource_path('js/pages/register/_RegisterStepIndustry.vue')));

        $fr = $this->locale('fr');
        $this->assertStringNotContainsString('documents demandés', $fr['register']['intelligent']['documents'], 'available ≠ required (ADR-819)');
        $this->assertNotEmpty($fr['catalogTexts']['Transport, fleet management, dispatch'] ?? null);
    }

    public function test_planning_and_module_wizard_finishing(): void
    {
        $page = file_get_contents(resource_path('js/pages/company/workforce/planning/index.vue'));
        $this->assertStringContainsString('employeeItems.value.length === 1', $page);
        $this->assertStringContainsString('localIsoDate(new Date(Date.now() + 86400000))', $page);
        $wiz = file_get_contents(resource_path('js/pages/company/modules/_ModuleSetupWizard.vue'));
        $this->assertStringContainsString("settingSteps.length ? 'moduleSetup.intro' : 'moduleSetup.introShort'", $wiz);
        foreach (['fr', 'en'] as $l) {
            $this->assertNotEmpty($this->locale($l)['moduleSetup']['introShort'] ?? null);
        }
    }
}
