<?php

namespace Tests\Feature;

use App\Core\Audit\AuditAction;
use App\Core\Audit\CompanyAuditLog;
use App\Core\Auth\TwoFactorCredential;
use App\Core\Auth\TwoFactorService;
use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\DataExtract\ExtractCapacity;
use App\Core\Markets\MarketRegistry;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\Modules\ModuleRegistry;
use App\Core\Plans\PlanRegistry;
use App\Modules\Core\DataExport\CompanyDataExportService;
use App\Modules\Core\DataExport\Download\DownloadSlots;
use App\Modules\Core\DataExport\Download\DownloadTickets;
use App\Modules\Core\DataExport\Download\VolumeFile;
use App\Modules\Core\DataExport\Download\VolumeStream;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\DownloadsCompanyExports;
use Tests\TestCase;

/**
 * ADR-974.8 (P1c-5.9) — secure download of an extraction : recent strong authentication (RecentStepUp), one-time ticket
 * consumed by a native form POST, integrity proved BEFORE the first byte from ONE handle, a final authorisation point
 * right before the first byte, bounded simultaneous streams, and an accounting that tells started from completed.
 * Through the real routes and middleware, on archives built by the real builder.
 */
class Adr9748SecureDownloadTest extends TestCase
{
    use DownloadsCompanyExports, RefreshDatabase;

    private Company $company;

    private User $owner;

    private CompanyDataExportService $service;

    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        ModuleRegistry::sync();
        MarketRegistry::sync();
        PlanRegistry::sync();
        Storage::fake('local');
        Notification::fake();
        $this->company = Company::create(['name' => 'Download 9748', 'slug' => 'download-9748', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $this->owner = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        $this->service = app(CompanyDataExportService::class);
        $this->lockPath = sys_get_temp_dir().'/leezr-test-lock-'.Str::random(10).'/generation.lock';
        config(['company_lifecycle.export.machine_lock' => $this->lockPath, 'queue.default' => 'database']);
        ExtractCapacity::$freeSpace = fn () => (float) PHP_INT_MAX;
    }

    protected function tearDown(): void
    {
        ExtractCapacity::$freeSpace = null;
        VolumeFile::$afterVerification = null;
        VolumeStream::$aborted = null;
        VolumeStream::$heartbeatSeconds = 10;
        VolumeStream::$chunkBytes = 262144;
        Carbon::setTestNow();
        @unlink($this->lockPath);
        @rmdir(dirname($this->lockPath));
        parent::tearDown();
    }

    // ── fixtures ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** an archive built and published by the real path ; several volumes when $multi */
    private function export(bool $multi = false, ?int $recipient = null): CompanyDataExport
    {
        $c = $this->company->id;
        if ($multi) {
            DB::table('company_audit_logs')->insert(array_map(fn ($i) => ['id' => sprintf('01JDL%021d', $i), 'company_id' => $c, 'actor_id' => $this->owner->id, 'actor_type' => 'user',
                'action' => 'member.updated', 'target_type' => 'employee', 'target_id' => (string) $i, 'severity' => 'info', 'created_at' => now()->subMinutes($i)], range(1, 400)));
            config(['company_lifecycle.export.volume_target_bytes' => 3000]);
        }
        $e = CompanyDataExport::create(['company_id' => $c, 'requested_by_user_id' => $this->owner->id, 'status' => CompanyDataExport::PENDING, 'disk' => 'local',
            'dispatch_token' => Str::random(8)] + ($recipient ? ['recipient_user_id' => $recipient, 'origin' => CompanyDataExport::ORIGIN_EXCEPTIONAL] : []));
        $this->service->deliver($e->id, $e->dispatch_token);
        config(['company_lifecycle.export.volume_target_bytes' => null]);

        return tap($e->fresh(), fn ($e) => $this->assertContains($e->status, CompanyDataExport::AVAILABLE, (string) $e->error));
    }

    private function volume(CompanyDataExport $e, int|string $which = 1): CompanyDataExportVolume
    {
        return $which === 'index' ? $e->volumes()->where('role', 'index')->sole() : $e->volumes()->where('role', 'data')->where('number', $which)->sole();
    }

    private function ticket(User $u, CompanyDataExport $e, ?string $volume = null): array
    {
        return $this->downloader($u, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket", $volume ? ['volume' => $volume] : [])->assertCreated()->json();
    }

    /** the browser's native form POST : ticket in the body, company in the query, never the ticket in a URL */
    private function consume(User $u, array $t)
    {
        $this->browserOf($u, $this->company->id);

        return $this->post($t['action'], ['ticket' => $t['ticket'], '_token' => $t['csrf']]);
    }

    private function results(CompanyDataExport $e): array
    {
        return CompanyAuditLog::where('action', AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED)->where('target_id', (string) $e->id)->orderBy('created_at')->orderBy('id')
            ->get()->pluck('metadata.result')->all();
    }

    private function member(array $perms = []): User
    {
        $u = User::factory()->create();
        $role = \App\Company\RBAC\CompanyRole::create(['company_id' => $this->company->id, 'key' => 'r'.Str::random(5), 'name' => 'Membre']);
        $this->company->memberships()->create(['user_id' => $u->id, 'role' => 'user', 'company_role_id' => $role->id]);

        return $u;
    }

    // ── the native path ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_ticket_lets_the_browser_download_natively_once_with_private_headers_and_a_complete_accounting(): void
    {
        $e = $this->export();
        $t = $this->ticket($this->owner, $e);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{64}$/', $t['ticket']);
        $this->assertSame('/api/company/data-exports/download?company_id='.$this->company->id, $t['action'], 'the ticket never travels in a URL');
        $this->assertNotNull(DB::table('company_data_export_download_tickets')->where('token_hash', hash('sha256', $t['ticket']))->first(), 'only its digest is stored');
        $this->assertSame(0, DB::table('company_data_export_download_tickets')->where('token_hash', $t['ticket'])->count());

        $r = $this->consume($this->owner, $t)->assertOk();
        foreach (['Referrer-Policy' => 'no-referrer', 'Accept-Ranges' => 'none', 'X-Content-Type-Options' => 'nosniff', 'Content-Type' => 'application/zip'] as $h => $v) {
            $this->assertSame($v, $r->headers->get($h), $h);
        }
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $this->assertSame((string) $this->volume($e)->size_bytes, $r->headers->get('Content-Length'));
        $this->assertSame($this->volume($e)->sha256, hash('sha256', $r->streamedContent()));
        $this->assertSame(['requested', 'started', 'completed'], $this->results($e));
        $this->assertSame(1, $e->fresh()->download_count);
        $this->assertSame(0, DB::table('company_data_export_streams')->count(), 'the slot is released');

        // replayed : nothing
        $this->consume($this->owner, $t)->assertForbidden()->assertJsonPath('reason', 'ticket_invalid');
        $this->assertSame(1, $e->fresh()->download_count);
    }

    public function test_a_ticket_is_bound_to_its_person_session_company_time_and_attempt(): void
    {
        $e = $this->export();
        $other = User::factory()->create();
        $this->company->memberships()->create(['user_id' => $other->id, 'role' => 'owner']);

        // another person, even an owner of the same company : refused, and the ticket stays usable by its holder
        $t = $this->ticket($this->owner, $e);
        $this->consume($other, $t)->assertForbidden()->assertJsonPath('reason', 'ticket_invalid');
        // another session of the SAME person (another browser) : refused too
        $this->exportBrowsers[$this->owner->id] = Str::random(40);
        $this->consume($this->owner, $t)->assertForbidden();
        $this->assertNull(DB::table('company_data_export_download_tickets')->where('token_hash', hash('sha256', $t['ticket']))->value('consumed_at'), 'never burnt by someone else');

        // another company : the same person, owner elsewhere, presenting it there
        $elsewhere = Company::create(['name' => 'Ailleurs', 'slug' => 'ailleurs-9748', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        $elsewhere->memberships()->create(['user_id' => $this->owner->id, 'role' => 'owner']);
        unset($this->steppedUp[$this->owner->id]);
        $t = $this->ticket($this->owner, $e);
        $this->browserOf($this->owner, $elsewhere->id);
        $this->post('/api/company/data-exports/download?company_id='.$elsewhere->id, ['ticket' => $t['ticket'], '_token' => $t['csrf']])->assertForbidden();
        $this->assertNull(DB::table('company_data_export_download_tickets')->where('token_hash', hash('sha256', $t['ticket']))->value('consumed_at'), 'never burnt in another company');

        // the same session presented under another person (the binding never rests on the session alone)
        $session = app('session')->driver();
        $session->setId(Str::random(40));
        [$token] = DownloadTickets::issue($e, '1', $this->owner->id, $session);
        $this->assertNull(DownloadTickets::consume($token, $other->id, $this->company->id, $session));
        $this->assertNull(DownloadTickets::consume($token, $this->owner->id, $elsewhere->id, $session));
        $this->assertNotNull(DownloadTickets::consume($token, $this->owner->id, $this->company->id, $session), 'still intact for its holder');

        // expired (60 s)
        $t = $this->ticket($this->owner, $e);
        Carbon::setTestNow(now()->addSeconds(61));
        $this->consume($this->owner, $t)->assertForbidden()->assertJsonPath('reason', 'ticket_invalid');
        Carbon::setTestNow();

        // another attempt published since : the pass is void
        $t = $this->ticket($this->owner, $e);
        CompanyDataExport::whereKey($e->id)->update(['attempt' => $e->attempt + 1]);
        $this->consume($this->owner, $t)->assertForbidden()->assertJsonPath('reason', 'ticket_invalid');
        $this->assertSame(0, $e->fresh()->download_count);
    }

    public function test_a_ticket_serves_exactly_its_volume_and_one_strong_authentication_covers_every_volume(): void
    {
        $e = $this->export(multi: true);
        $this->assertGreaterThan(2, $e->volumes()->count());
        $steps = 0;
        foreach (['2', 'index', '1'] as $which) {
            $t = $this->ticket($this->owner, $e, $which);
            $steps++;
            $v = $this->volume($e, $which === 'index' ? 'index' : (int) $which);
            $this->assertSame($v->sha256, hash('sha256', $this->consume($this->owner, $t)->assertOk()->streamedContent()), "volume $which");
        }
        $this->assertCount(1, $this->steppedUp, 'one proof for every volume');
        $this->assertSame(3, $e->fresh()->download_count);
        $this->postJson("/api/company/data-exports/{$e->id}/download-ticket", ['volume' => ['1']])->assertStatus(422)->assertJsonPath('reason', 'volume_invalid'); // never an array
    }

    // ── strong authentication ──────────────────────────────────────────────────────────────────────────────────────

    public function test_a_recent_strong_authentication_is_required_and_never_extended_by_a_download(): void
    {
        $e = $this->export();
        $this->browserOf($this->owner, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertForbidden()->assertJsonPath('reason', 'step_up_required');
        $this->getJson("/api/company/data-exports/{$e->id}/download")->assertForbidden()->assertJsonPath('reason', 'step_up_required');
        $this->getJson('/api/company/data-exports/step-up')->assertOk()->assertJsonPath('factor', 'password')->assertJsonPath('valid_until', null);
        $this->postJson('/api/company/data-exports/step-up', ['password' => 'wrong'])->assertUnprocessable();
        $until = $this->postJson('/api/company/data-exports/step-up', ['password' => 'password'])->assertOk()->json('valid_until');

        // valid when the ticket is issued, expired when it is consumed : refused (the window never slides)
        Carbon::setTestNow(now()->addSeconds(\App\Core\Auth\RecentStepUp::window() - 5));
        $t = $this->browserOf($this->owner, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertCreated()->json();
        $this->consume($this->owner, $t)->assertOk()->streamedContent();
        $this->assertSame($until, $this->browserOf($this->owner, $this->company->id)->getJson('/api/company/data-exports/step-up')->json('valid_until'), 'a download never extends it');
        $t = $this->browserOf($this->owner, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertCreated()->json();
        Carbon::setTestNow(now()->addSeconds(10));
        $this->consume($this->owner, $t)->assertForbidden()->assertJsonPath('reason', 'step_up_required');
    }

    public function test_an_account_with_a_second_factor_proves_itself_with_a_fresh_code_and_failures_are_bounded(): void
    {
        $e = $this->export();
        $svc = app(TwoFactorService::class);
        $svc->enable($this->owner);
        $g = new Google2FA;
        $secret = TwoFactorCredential::where('authenticatable_id', $this->owner->id)->where('authenticatable_type', User::class)->first()->secret;
        $svc->confirm($this->owner, $g->getCurrentOtp($secret));
        TwoFactorCredential::where('authenticatable_id', $this->owner->id)->update(['last_totp_timestep' => intdiv(time(), 30) - 2]);

        $this->browserOf($this->owner, $this->company->id)->getJson('/api/company/data-exports/step-up')->assertJsonPath('factor', 'totp');
        $this->postJson('/api/company/data-exports/step-up', ['password' => 'password'])->assertUnprocessable()->assertJsonValidationErrors('code'); // the password is not enough
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/company/data-exports/step-up', ['code' => '000000'])->assertUnprocessable();
        }
        $this->postJson('/api/company/data-exports/step-up', ['code' => $g->getCurrentOtp($secret)])->assertStatus(429)->assertJsonPath('reason', 'step_up_locked');
        app('cache')->flush(); // the lockout window passed (the rate limiter keeps its counters in the cache)
        TwoFactorCredential::where('authenticatable_id', $this->owner->id)->update(['last_totp_timestep' => intdiv(time(), 30) - 2]);
        $this->postJson('/api/company/data-exports/step-up', ['code' => $g->getCurrentOtp($secret)])->assertOk();
        $t = $this->browserOf($this->owner, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertCreated()->json();
        $this->consume($this->owner, $t)->assertOk();
    }

    public function test_the_proof_dies_with_a_logout_a_replaced_second_factor_and_a_second_factor_enabled_after_it(): void
    {
        $e = $this->export();
        $status = fn () => $this->browserOf($this->owner, $this->company->id)->getJson('/api/company/data-exports/step-up')->json('valid_until');

        // logout : the session keeps no proof
        $this->downloader($this->owner, $this->company->id);
        $this->assertNotNull($status());
        $this->browserOf($this->owner, $this->company->id)->postJson('/api/logout')->assertSuccessful();
        $this->actingAs($this->owner, 'web');
        $this->assertNull($status(), 'a logout ends the proof');

        // a password proof, then a second factor enabled : refused at once (its code is now required)
        unset($this->steppedUp[$this->owner->id]);
        $this->downloader($this->owner, $this->company->id);
        $svc = app(TwoFactorService::class);
        $svc->enable($this->owner);
        $g = new Google2FA;
        $credential = fn () => TwoFactorCredential::where('authenticatable_id', $this->owner->id)->where('authenticatable_type', User::class)->first();
        $svc->confirm($this->owner, $g->getCurrentOtp($credential()->secret));
        $this->assertNull($status());
        $this->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertForbidden()->assertJsonPath('reason', 'step_up_required');
        // the client cannot pick the weaker factor
        $this->postJson('/api/company/data-exports/step-up', ['password' => 'password'])->assertUnprocessable();
        $this->assertNull($status());

        // a code proof, then the second factor replaced : the old proof does not survive its credential
        TwoFactorCredential::where('authenticatable_id', $this->owner->id)->update(['last_totp_timestep' => intdiv(time(), 30) - 2]);
        $this->postJson('/api/company/data-exports/step-up', ['code' => $g->getCurrentOtp($credential()->secret)])->assertOk();
        $this->assertNotNull($status());
        $credential()->delete();
        $svc->enable($this->owner->fresh());
        $svc->confirm($this->owner->fresh(), $g->getCurrentOtp($credential()->secret));
        $this->assertNull($status(), 'a replaced credential voids the proof it produced');
    }

    // ── the exceptional recipient ──────────────────────────────────────────────────────────────────────────────────

    public function test_the_exceptional_recipient_downloads_their_own_archive_only_without_any_billing_right(): void
    {
        $recipient = $this->member();
        $theirs = $this->export(recipient: $recipient->id);
        $owners = $this->export();
        $t = $this->ticket($recipient, $theirs);
        $this->consume($recipient, $t)->assertOk()->streamedContent();
        $this->assertContains('completed', $this->results($theirs));
        $this->downloader($recipient, $this->company->id)->postJson("/api/company/data-exports/{$owners->id}/download-ticket")->assertForbidden();
        $this->getJson('/api/company/lifecycle')->assertForbidden(); // still no billing right

        // a recipient whose membership is suspended after the ticket : refused at consumption
        $t = $this->ticket($recipient, $theirs);
        $this->company->memberships()->where('user_id', $recipient->id)->update(['suspended_at' => now()]);
        $this->assertContains($this->consume($recipient, $t)->status(), [403]);
    }

    // ── integrity before the first byte ────────────────────────────────────────────────────────────────────────────

    public function test_an_unreachable_file_is_refused_without_being_recorded_damaged_and_served_once_back(): void
    {
        $e = $this->export();
        $other = $this->export(); // another extraction, another volume, the same storage
        $v = $this->volume($e);
        $disk = Storage::disk('local');
        $original = $disk->get($v->path);
        $root = rtrim($disk->path(''), '/');
        $served = 0;
        $cases = [
            // [how it is lost, how it comes back, status, reason, Retry-After]
            'file gone' => [fn () => $disk->delete($v->path), fn () => $disk->put($v->path, $original), 409, 'volume_missing', null],
            'area not there' => [fn () => rename($disk->path('company-exports'), $disk->path('company-exports.away')), fn () => rename($disk->path('company-exports.away'), $disk->path('company-exports')), 409, 'volume_missing', null],
            'storage root not mounted' => [fn () => rename($root, $root.'.away'), fn () => rename($root.'.away', $root), 503, 'storage_unavailable', '60'],
        ];
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) { // root reads through any permission
            $cases['no permission to read'] = [fn () => chmod($disk->path($v->path), 0), fn () => chmod($disk->path($v->path), 0644), 503, 'volume_unreadable', null];
        }
        foreach ($cases as $case => [$lose, $back, $status, $reason, $retry]) {
            $lose();
            foreach ([1, 2, 3] as $click) { // signalled once, not once per click
                $r = $this->consume($this->owner, $this->ticket($this->owner, $e))->assertStatus($status)->assertJsonPath('reason', $reason);
                $this->assertSame($retry, $r->headers->get('Retry-After'), $case);
                $this->assertStringNotContainsString(substr($original, 0, 4), (string) $r->getContent());
            }
            if ($reason === 'storage_unavailable') { // the whole storage : one alert, whichever volume is asked for
                $this->consume($this->owner, $this->ticket($this->owner, $other))->assertStatus(503);
                $this->assertNull(\App\Core\Alerts\PlatformAlert::where('type', $reason)->sole()->target_id);
            }
            $this->assertNull($v->fresh()->integrity_failed_at, "$case : what cannot be read is not proven damaged");
            $alerts = \App\Core\Alerts\PlatformAlert::where('source', 'data_extract')->where('type', $reason)->get();
            $this->assertCount(1, $alerts, "$case : one alert, not one per click");
            $this->assertSame(['critical', 'active'], [$alerts[0]->severity, $alerts[0]->status]);
            $this->assertStringNotContainsString($v->path, json_encode($alerts[0]->toArray()), 'never a path in the alert');
            $severities = CompanyAuditLog::where('action', AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED)->where('target_id', (string) $e->id)
                ->orderBy('created_at')->orderBy('id')->get()->filter(fn ($l) => ($l->metadata['result'] ?? null) === $reason)->pluck('severity')->values()->all();
            $this->assertSame($case === 'area not there' ? ['critical', 'warning', 'warning', 'warning', 'warning', 'warning'] : ['critical', 'warning', 'warning'], $severities,
                "$case : every attempt audited, critical only when the alert is raised (the same cause on the same volume is already open)");
            $this->assertSame($served, count(array_keys($this->results($e), 'started')), "$case : not one stream started");
            $back();
            $this->assertSame(hash('sha256', $original), hash('sha256', $this->consume($this->owner, $this->ticket($this->owner, $e))->assertOk()->streamedContent()), "$case : back, served whole");
            $served++;
        }
        // closed by an operator then lost again : reopened, critical again
        \App\Core\Alerts\PlatformAlert::where('type', 'volume_missing')->update(['status' => 'resolved', 'resolved_at' => now()]);
        $disk->delete($v->path);
        $this->consume($this->owner, $this->ticket($this->owner, $e))->assertStatus(409);
        $this->assertSame('active', \App\Core\Alerts\PlatformAlert::where('type', 'volume_missing')->sole()->status);
        $this->assertSame($served, $e->fresh()->download_count, 'only the served ones are counted');
    }

    public function test_a_file_not_exactly_the_published_one_is_never_sent_and_is_recorded_not_deleted(): void
    {
        foreach (['size' => 'volume_unavailable', 'content' => 'integrity_mismatch', 'link' => 'volume_unavailable'] as $case => $reason) {
            $e = $this->export();
            $v = $this->volume($e);
            $disk = Storage::disk('local');
            $original = $disk->get($v->path);
            match ($case) {
                'size' => $disk->put($v->path, $original.'x'),
                'content' => $disk->put($v->path, substr_replace($original, $original[10] === 'A' ? 'B' : 'A', 10, 1)), // same size, other bytes
                'link' => (function () use ($disk, $v, $original) { // the published path is now a link to an identical copy
                    $disk->put($copy = 'company-exports/'.$this->company->id.'/elsewhere.zip', $original);
                    unlink($disk->path($v->path));
                    symlink($disk->path($copy), $disk->path($v->path));
                })(),
            };
            $t = $this->ticket($this->owner, $e);
            $r = $this->consume($this->owner, $t)->assertStatus(409)->assertJsonPath('reason', $reason);
            $this->assertStringNotContainsString(substr($original, 0, 4), (string) $r->getContent(), "$case : not one byte of the file");
            $this->assertSame($reason, $v->fresh()->integrity_reason, $case);
            $this->assertSame(0, $e->fresh()->download_count, $case);
            $this->assertNotContains('started', $this->results($e), $case);
            $this->assertContains($reason, $this->results($e), "$case : audited");
            $this->assertSame('archive_damaged', $this->downloader($this->owner, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertStatus(409)->json('reason'), "$case : no longer offered");
            $listed = collect($this->getJson('/api/company/lifecycle')->assertOk()->json('exports'))->firstWhere('id', $e->id);
            $this->assertSame('damaged', $listed['integrity'], "$case : the closure screen knows it, without reading the file");
            if ($case !== 'missing') {
                $this->assertTrue($disk->exists($v->path), "$case : kept as found");
            }
        }
    }

    public function test_a_volume_recorded_outside_its_company_area_is_never_opened(): void
    {
        $e = $this->export();
        $v = $this->volume($e);
        $foreign = 'company-exports/'.($this->company->id + 1).'/x/volume.zip';
        Storage::disk('local')->put($foreign, Storage::disk('local')->get($v->path)); // the very same bytes, elsewhere
        CompanyDataExportVolume::whereKey($v->id)->update(['path' => $foreign]);
        $this->downloader($this->owner, $this->company->id)->getJson("/api/company/data-exports/{$e->id}/download")->assertNotFound()->assertJsonPath('reason', 'not_found');
        $this->assertNull($v->fresh()->integrity_failed_at, 'refused by the admission : nothing opened, nothing recorded as damaged');
    }

    public function test_the_verified_handle_is_streamed_even_if_the_path_is_swapped_and_an_in_place_change_is_detected(): void
    {
        // a path swapped after the verification : the bytes sent are those of the verified inode
        $e = $this->export();
        $v = $this->volume($e);
        $disk = Storage::disk('local');
        $published = $disk->get($v->path);
        VolumeFile::$afterVerification = function ($volume) use ($disk) {
            rename($disk->path($volume->path), $disk->path($volume->path).'.old');
            file_put_contents($disk->path($volume->path), 'SWAPPED');
        };
        $t = $this->ticket($this->owner, $e);
        $this->assertSame($published, $this->consume($this->owner, $t)->assertOk()->streamedContent());
        $this->assertSame('completed', last($this->results($e)));

        // the SAME inode modified during the transfer (outside the protocol) : the end of the stream sees it, recorded
        $e = $this->export();
        $v = $this->volume($e);
        VolumeFile::$afterVerification = function ($volume) use ($disk) {
            $f = fopen($disk->path($volume->path), 'r+');
            fseek($f, 20);
            fwrite($f, 'XXXX');
            fclose($f);
        };
        $t = $this->ticket($this->owner, $e);
        $this->consume($this->owner, $t)->assertOk()->streamedContent();
        $this->assertSame('failed', last($this->results($e)));
        $this->assertSame('modified_during_transfer', $v->fresh()->integrity_reason);
        $this->assertSame(0, $e->fresh()->download_count, 'never counted as completed');
    }

    // ── the final authorisation point ──────────────────────────────────────────────────────────────────────────────

    public function test_a_revocation_or_a_lost_right_during_the_verification_refuses_before_the_first_byte(): void
    {
        $e = $this->export();
        $t = $this->ticket($this->owner, $e);
        VolumeFile::$afterVerification = fn () => $this->service->revoke($e->fresh());
        $r = $this->consume($this->owner, $t)->assertStatus(410);
        $this->assertNotContains('started', $this->results($e), 'refused at the final point, before any byte');
        $this->assertSame(0, DB::table('company_data_export_streams')->count());

        // revoked after the ticket was issued (the common case) : refused at consumption
        VolumeFile::$afterVerification = null;
        $e = $this->export();
        $t = $this->ticket($this->owner, $e);
        $this->service->revoke($e->fresh());
        $this->consume($this->owner, $t)->assertStatus(410);
    }

    public function test_a_revocation_during_the_transfer_stops_it_before_its_next_emission(): void
    {
        $e = $this->export();
        VolumeStream::$heartbeatSeconds = 0;
        VolumeStream::$chunkBytes = 1024;
        $revoked = false;
        VolumeStream::$aborted = function () use ($e, &$revoked) {
            if (! $revoked) {
                $revoked = true;
                $this->service->revoke($e->fresh()); // the files are released : the open handle still reads its inode
            }

            return false;
        };
        $t = $this->ticket($this->owner, $e);
        $this->assertSame(1024, strlen($this->consume($this->owner, $t)->assertOk()->streamedContent()));
        $this->assertSame('no_longer_available', CompanyAuditLog::where('target_id', (string) $e->id)->where('action', AuditAction::COMPANY_DATA_EXPORT_DOWNLOADED)->get()->last()->metadata['stopped'] ?? null);
        $this->assertSame(0, $e->fresh()->download_count);
        $this->assertSame(0, DB::table('company_data_export_streams')->count());
    }

    public function test_a_ticket_is_never_flashed_into_the_session(): void
    {
        $this->assertContains('ticket', (fn () => $this->dontFlash)->call(app(\Illuminate\Contracts\Debug\ExceptionHandler::class)));
    }

    public function test_a_document_withdrawn_is_refused_at_the_final_point_and_on_head_even_after_a_light_first_look(): void
    {
        $e = $this->export();
        $t = $this->ticket($this->owner, $e); // issued while everything was receivable
        $manifest = $e->manifest;
        $manifest['delivered_documents'] = [...($manifest['delivered_documents'] ?? []), 'member_documents#999999']; // gone since
        CompanyDataExport::whereKey($e->id)->update(['manifest' => json_encode($manifest)]);
        $r = $this->consume($this->owner, $t)->assertForbidden()->assertJsonPath('reason', 'exposure_withdrawn');
        $this->assertNotContains('started', $this->results($e), 'refused before the first byte');
        $this->assertSame(0, DB::table('company_data_export_streams')->count());
        $this->downloader($this->owner, $this->company->id);
        $this->call('HEAD', "/api/company/data-exports/{$e->id}/download", [], $this->prepareCookiesForRequest(), [], $this->transformHeadersToServerVars($this->defaultHeaders))->assertForbidden();
        $this->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertForbidden()->assertJsonPath('reason', 'exposure_withdrawn');
    }

    public function test_head_answers_the_headers_after_the_same_admission_and_never_counts(): void
    {
        $e = $this->export();
        $head = fn () => $this->call('HEAD', "/api/company/data-exports/{$e->id}/download", [], $this->prepareCookiesForRequest(), [], $this->transformHeadersToServerVars($this->defaultHeaders));
        $this->browserOf($this->owner, $this->company->id);
        $head()->assertForbidden(); // no strong authentication
        $stranger = $this->member();
        $this->downloader($stranger, $this->company->id);
        $r = $head()->assertForbidden(); // not delivered to them : nothing about the file
        $this->assertNull($r->headers->get('Content-Disposition'));
        $this->assertNotSame((string) $this->volume($e)->size_bytes, $r->headers->get('Content-Length'));
        $this->downloader($this->owner, $this->company->id);
        $r = $head()->assertOk();
        $this->assertSame((string) $this->volume($e)->size_bytes, $r->headers->get('Content-Length'));
        $this->assertSame('', $r->getContent());
        $this->assertSame([], $this->results($e), 'neither counted nor audited as a transfer');
        $this->assertSame(0, $e->fresh()->download_count);
    }

    public function test_an_interrupted_download_is_recorded_as_such_and_releases_its_slot(): void
    {
        $e = $this->export();
        VolumeStream::$aborted = fn () => true;
        $t = $this->ticket($this->owner, $e);
        $this->consume($this->owner, $t)->assertOk()->streamedContent();
        $this->assertSame(['requested', 'started', 'interrupted'], $this->results($e));
        $this->assertSame(0, $e->fresh()->download_count);
        $this->assertSame(0, DB::table('company_data_export_streams')->count());
    }

    // ── simultaneous streams ───────────────────────────────────────────────────────────────────────────────────────

    public function test_simultaneous_streams_are_bounded_and_a_dead_process_is_reclaimed(): void
    {
        config(['company_lifecycle.export.download.per_export' => 1]);
        $e = $this->export();
        $held = DownloadSlots::acquire($e, $this->owner->id);
        $this->assertIsString($held);
        $t = $this->ticket($this->owner, $e);
        $r = $this->consume($this->owner, $t)->assertStatus(429)->assertJsonPath('reason', 'too_many_downloads');
        $this->assertSame('30', $r->headers->get('Retry-After'));

        // the holder died without releasing : once its heartbeat is stale, the slot is reclaimed
        DB::table('company_data_export_streams')->where('token', $held)->update(['heartbeat_at' => now()->subSeconds(301)]);
        $t = $this->ticket($this->owner, $e);
        $this->consume($this->owner, $t)->assertOk()->streamedContent();
        $this->assertSame(0, DB::table('company_data_export_streams')->count());

        // a stream whose slot was reclaimed while it ran (a suspended process presumed dead) stops before its next
        // emission : at most the chunk already in flight, never the rest ; the limit is never exceeded by an expiry
        VolumeStream::$heartbeatSeconds = 0;
        VolumeStream::$chunkBytes = 1024;
        VolumeStream::$aborted = function () {
            DB::table('company_data_export_streams')->delete();

            return false;
        };
        $t = $this->ticket($this->owner, $e);
        $this->assertSame(1024, strlen($this->consume($this->owner, $t)->assertOk()->streamedContent()), 'one chunk, then it stops');
        $this->assertSame('interrupted', last($this->results($e)));
        $last = CompanyAuditLog::where('target_id', (string) $e->id)->get()->last()->metadata;
        $this->assertSame(['slot_reclaimed', 1024], [$last['stopped'] ?? null, $last['sent_bytes'] ?? null]);
        VolumeStream::$aborted = null;
        VolumeStream::$chunkBytes = 262144;

        // per company, and in total
        config(['company_lifecycle.export.download.per_export' => 9, 'company_lifecycle.export.download.per_company' => 1]);
        $a = DownloadSlots::acquire($e, $this->owner->id);
        $this->assertSame('too_many_downloads', DownloadSlots::acquire($this->export(), $this->owner->id)['reason']);
        DownloadSlots::release($a);
        config(['company_lifecycle.export.download.per_company' => 9, 'company_lifecycle.export.download.global' => 1]);
        $a = DownloadSlots::acquire($e, $this->owner->id);
        $this->assertSame('too_many_downloads', DownloadSlots::acquire($e, $this->owner->id)['reason']);
    }

    // ── historical archives ────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_archive_without_a_published_digest_is_never_served(): void
    {
        $e = $this->export();
        CompanyDataExportVolume::where('company_data_export_id', $e->id)->delete(); // as before ADR-974.4 : nothing recorded to prove it
        $this->downloader($this->owner, $this->company->id)->postJson("/api/company/data-exports/{$e->id}/download-ticket")->assertForbidden()->assertJsonPath('reason', 'regeneration_required');
        $this->getJson("/api/company/data-exports/{$e->id}/download")->assertForbidden()->assertJsonPath('reason', 'regeneration_required');
        $this->assertContains('refused_unverifiable', $this->results($e));
        $this->assertTrue(Storage::disk('local')->exists($e->path), 'kept, never altered');
    }

    // ── real races (MySQL) ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_real_races_one_consumption_per_ticket_and_never_more_streams_than_allowed(): void
    {
        if (DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('real concurrency needs MySQL and pcntl (SQLite serialises its writers by construction)');
        }
        $conn = 'race9748';
        config(['database.connections.'.$conn => config('database.connections.'.DB::getDefaultConnection())]);
        $default = DB::getDefaultConnection();
        $db = DB::connection($conn);
        $tag = Str::lower(Str::random(6));
        $company = $db->table('companies')->insertGetId(['name' => 'Race '.$tag, 'slug' => 'race-9748-'.$tag, 'status' => 'active', 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'created_at' => now(), 'updated_at' => now()]);
        $user = $db->table('users')->insertGetId(['first_name' => 'R', 'last_name' => 'Ace', 'email' => "race-$tag@example.test", 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $export = $db->table('company_data_exports')->insertGetId(['company_id' => $company, 'requested_by_user_id' => $user, 'status' => 'ready', 'disk' => 'local', 'attempt' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $session = app('session')->driver();
        $session->setId(Str::random(40));
        DB::setDefaultConnection($conn);
        [$token] = DownloadTickets::issue(CompanyDataExport::on($conn)->find($export), '1', $user, $session);
        DB::setDefaultConnection($default);
        config(['company_lifecycle.export.download.per_export' => 1]);
        $dir = sys_get_temp_dir().'/adr9748-race-'.Str::random(6);
        mkdir($dir);
        try {
            foreach (['ticket', 'slot'] as $race) {
                $startAt = microtime(true) + 1.0;
                DB::disconnect($conn);
                $pids = [];
                foreach (['a', 'b', 'c'] as $who) {
                    $pid = pcntl_fork();
                    if ($pid === 0) {
                        DB::purge($conn);
                        DB::setDefaultConnection($conn);
                        usleep((int) max(0, ($startAt - microtime(true)) * 1_000_000));
                        try {
                            $r = $race === 'ticket'
                                ? (DownloadTickets::consume($token, $user, $company, $session) ? 'taken' : 'refused')
                                : (is_string(DownloadSlots::acquire(CompanyDataExport::on($conn)->find($export), $user)) ? 'taken' : 'refused');
                        } catch (\Throwable $e) {
                            $r = 'error: '.class_basename($e).' '.Str::limit($e->getMessage(), 200);
                        }
                        file_put_contents("$dir/$race-$who", $r);
                        posix_kill(getmypid(), SIGKILL);
                    }
                    $pids[] = $pid;
                }
                foreach ($pids as $pid) {
                    pcntl_waitpid($pid, $status);
                }
                clearstatcache();
                $results = array_map(fn ($w) => @file_get_contents("$dir/$race-$w"), ['a', 'b', 'c']);
                $this->assertSame(['refused', 'refused', 'taken'], (function ($r) {
                    sort($r);

                    return $r;
                })($results), "$race : exactly one wins ".json_encode($results));
            }
            DB::purge($conn);
            $this->assertSame(1, DB::connection($conn)->table('company_data_export_streams')->where('company_data_export_id', $export)->count());
        } finally {
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
            DB::setDefaultConnection($default);
            $c = DB::connection($conn);
            $c->table('company_data_export_streams')->where('company_id', $company)->delete();
            $c->table('company_data_export_download_tickets')->where('company_id', $company)->delete();
            $c->table('company_data_exports')->where('id', $export)->delete();
            $c->table('users')->where('id', $user)->delete();
            $c->table('companies')->where('id', $company)->delete();
        }
    }
}
