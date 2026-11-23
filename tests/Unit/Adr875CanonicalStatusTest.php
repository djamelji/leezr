<?php

namespace Tests\Unit;

use App\Core\Fields\CanonicalFieldSource;
use App\Core\Workforce\Employee;
use PHPUnit\Framework\TestCase;

/** ADR-875 — the HR status of the field catalogue is a projection of the employee lifecycle, never a free field. */
class Adr875CanonicalStatusTest extends TestCase
{
    public function test_employee_status_is_canonical_and_projected_from_the_lifecycle(): void
    {
        $this->assertSame('employment', CanonicalFieldSource::editorOf('employee_status'));
        $e = new Employee(['status' => 'terminated']);
        $this->assertSame('inactive', CanonicalFieldSource::value('employee_status', $e));
        $e->status = 'active';
        $this->assertSame('active', CanonicalFieldSource::value('employee_status', $e));
    }
}
