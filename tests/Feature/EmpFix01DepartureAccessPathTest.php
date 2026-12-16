<?php

namespace Tests\Feature;

use App\Modules\Workforce\Departures\DepartureAccess;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * EMP-FIX-01 (round 4, L1) — the departed person's personal surface is matched by whole path segment : a prefix opens
 * itself and what lies below it, never a sibling sharing its first letters (a future « …/work-incidents-export »).
 */
class EmpFix01DepartureAccessPathTest extends TestCase
{
    private static function allowed(string $path, string $method = 'GET'): bool
    {
        return DepartureAccess::personalRequest(Request::create('/'.$path, $method));
    }

    public function test_the_three_disciplinary_reads_stay_allowed(): void
    {
        foreach ([
            'api/workforce/me/work-incidents',
            'api/workforce/me/work-incidents/12/documents/3',
            'api/workforce/me/discipline-convocations/5/letter',
            'api/workforce/me/discipline-sanctions/7/letter',
        ] as $path) {
            $this->assertTrue(self::allowed($path), $path);
        }
    }

    public function test_a_sibling_sharing_the_first_letters_is_not_allowed(): void
    {
        foreach ([
            'api/workforce/me/work-incidents-export',
            'api/workforce/me/work-incidentsx/1',
            'api/workforce/me/discipline-convocations-all',
            'api/workforce/me/discipline-sanctions-summary',
            'api/workforce/me/documents-archive',
            'api/profile-export',
            'api/navigation',
            'api/notifications-admin',
            'api/workforce/me/generated-documents-bulk',
        ] as $path) {
            $this->assertFalse(self::allowed($path), $path);
        }
    }

    public function test_the_existing_surface_is_unchanged_and_writes_stay_refused(): void
    {
        foreach (['api/nav', 'api/notifications', 'api/notifications/unread-count', 'api/profile', 'api/profile/space', 'api/2fa/status',
            'api/workforce/me', 'api/workforce/me/documents', 'api/workforce/me/generated-documents', 'api/workforce/me/generated-documents/4/pdf',
            'api/workforce/signature/me'] as $path) {
            $this->assertTrue(self::allowed($path), $path);
        }
        $this->assertFalse(self::allowed('api/workforce/me/work-incidents/12/observations', 'POST'));
        $this->assertFalse(self::allowed('api/modules'));
        $this->assertFalse(self::allowed('api/live/config'));
        $this->assertFalse(self::allowed('api/realtime/stream'));
    }
}
