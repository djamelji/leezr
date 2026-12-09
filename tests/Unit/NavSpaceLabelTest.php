<?php

namespace Tests\Unit;

use App\Core\Navigation\NavBuilder;
use PHPUnit\Framework\TestCase;

/**
 * ADR-962.34 (H4.2, C-033) — an intent space shared by several entries carries the name their modules declare
 * (`spaceLabel`) only when they all declare the same one ; otherwise the generic space label stays. The Core reads a
 * key : it knows no business.
 */
class NavSpaceLabelTest extends TestCase
{
    private function compose(array $items): array
    {
        $m = new \ReflectionMethod(NavBuilder::class, 'composeSpaces');
        $m->setAccessible(true);

        return $m->invoke(null, [['key' => 'activity', 'titleKey' => 'nav.groups.activity', 'items' => $items]]);
    }

    private function item(string $key, ?string $spaceLabel): array
    {
        return ['key' => $key, 'title' => $key, 'to' => ['name' => $key], 'icon' => 'tabler-truck', 'permission' => null, 'tags' => [], 'children' => []]
            + ($spaceLabel ? ['spaceLabel' => $spaceLabel] : []);
    }

    public function test_entries_declaring_the_same_name_label_their_space_with_it(): void
    {
        $out = $this->compose([$this->item('a', 'nav.groups.logistics'), $this->item('b', 'nav.groups.logistics')]);

        $this->assertSame('nav.groups.logistics', $out[0]['items'][0]['labelKey']);
        $this->assertCount(2, $out[0]['items'][0]['children']);
    }

    public function test_mixed_or_missing_names_keep_the_generic_space_label(): void
    {
        $mixed = $this->compose([$this->item('a', 'nav.groups.logistics'), $this->item('b', 'nav.groups.other')]);
        $missing = $this->compose([$this->item('a', 'nav.groups.logistics'), $this->item('b', null)]);

        $this->assertSame('nav.groups.activity', $mixed[0]['items'][0]['labelKey']);
        $this->assertSame('nav.groups.activity', $missing[0]['items'][0]['labelKey']);
    }

    public function test_a_single_entry_keeps_its_own_label_and_no_entry_leaves_no_space(): void
    {
        $one = $this->compose([$this->item('a', 'nav.groups.logistics')]);
        $none = $this->compose([]);

        $this->assertArrayNotHasKey('labelKey', $one[0]['items'][0]);
        $this->assertSame([], array_values(array_filter($none, fn ($g) => ! empty($g['items']))));
    }
}
