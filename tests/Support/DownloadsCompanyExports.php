<?php

namespace Tests\Support;

use App\Core\DataExport\CompanyDataExport;
use App\Core\DataExport\CompanyDataExportVolume;
use App\Core\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * ADR-974.8 (P1c-5.9) — retrieving an extraction as the SPA does : each person has their own browser (a stateful
 * Sanctum session, its own session cookie), proves a recent strong authentication once (password : factory accounts
 * have no second factor), then downloads. Factory accounts use the factory password.
 */
trait DownloadsCompanyExports
{
    /** @var array<int, string> user id → session id of their browser */
    private array $exportBrowsers = [];

    /** @var array<int, true> */
    private array $steppedUp = [];

    /** $user's browser, on $companyId, with a recent strong authentication (done once per person) */
    protected function downloader(User $user, int $companyId, bool $stepUp = true): static
    {
        $this->browserOf($user, $companyId);
        if ($stepUp && ! isset($this->steppedUp[$user->id])) {
            $this->postJson('/api/company/data-exports/step-up', ['password' => 'password'])->assertOk();
            $this->steppedUp[$user->id] = true;
            $this->browserOf($user, $companyId);
        }

        return $this;
    }

    protected function browserOf(User $user, int $companyId): static
    {
        app('auth')->forgetGuards();
        // a test reuses ONE session store across its requests, and start() MERGES the session read into the attributes
        // already in memory : another browser would inherit the previous person's session (every real request starts
        // empty). Only the memory is cleared : each session's data stays in the handler, saved at the end of its request.
        app('session')->driver()->flush();
        $sid = $this->exportBrowsers[$user->id] ??= Str::random(40);

        return $this->actingAs($user, 'web')->withHeader('Referer', 'http://localhost/')->withCredentials()
            ->withCookie(config('session.cookie'), $sid)->withHeaders(['X-Company-Id' => $companyId, 'X-Locale' => 'fr']);
    }

    /** back to a plain API client (no session cookie, no Referer) : what the other helpers of a test expect */
    protected function leaveBrowser(): static
    {
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->withCredentials = false;
        unset($this->defaultHeaders['Referer']);
        app('session')->driver()->flush();

        return $this;
    }

    /** the session of $user's browser (as the server holds it) */
    protected function browserSession(User $user)
    {
        $session = app('session')->driver();
        $session->setId($this->exportBrowsers[$user->id]);
        $session->start();

        return $session;
    }

    /**
     * A fixture export holding a file : its single volume is PUBLISHED as the builder does (attempt, path, size,
     * SHA-256 of the bytes at publication). Without it, an archive is one from before ADR-974.4 : never downloadable.
     */
    protected function publishSingleVolume(CompanyDataExport $export): CompanyDataExportVolume
    {
        $disk = Storage::disk($export->disk ?: 'local');

        return CompanyDataExportVolume::create(['company_data_export_id' => $export->id, 'attempt' => (int) $export->attempt, 'role' => CompanyDataExportVolume::DATA,
            'number' => 1, 'name' => basename($export->path), 'disk' => $export->disk ?: 'local', 'path' => $export->path,
            'size_bytes' => $disk->size($export->path), 'sha256' => hash('sha256', $disk->get($export->path)), 'entries' => 0]);
    }
}
