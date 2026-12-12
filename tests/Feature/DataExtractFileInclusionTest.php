<?php

namespace Tests\Feature;

use App\Core\DataExtract\ExtractSink;
use App\Core\DataExtract\FileInclusion;
use App\Core\Storage\StoredFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * P1b-4 ter (ADR-966) — the ONE file inclusion rule against adversarial references : similar tenant ids, the tenant id in
 * an unexpected segment, manipulated paths, a symbolic link out of the storage, no registry entry, a registry
 * contradicting the path, a registry entry of another company, altered bytes — each one never shipped, with its own status.
 */
class DataExtractFileInclusionTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 1;

    private ZipArchive $zip;

    private string $zipPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        \App\Core\Modules\ModuleRegistry::sync();
        \App\Core\Markets\MarketRegistry::sync();
        \App\Core\Plans\PlanRegistry::sync();
        Storage::fake('local');
        foreach ([1, 2, 10] as $id) { // companies 1 and 10 : similar ids
            \App\Core\Models\Company::forceCreate(['id' => $id, 'name' => "C$id", 'slug' => "c$id", 'plan_key' => 'pro', 'jobdomain_key' => 'logistique', 'market_key' => 'FR']);
        }
        config(['company_lifecycle.export.max_document_bytes' => 1024 * 1024]);
        $this->zipPath = tempnam(sys_get_temp_dir(), 'fi-test-');
        $this->zip = new ZipArchive;
        $this->zip->open($this->zipPath, ZipArchive::OVERWRITE);
    }

    protected function tearDown(): void
    {
        @unlink($this->zipPath);
        parent::tearDown();
    }

    private function register(string $path, int $company): void
    {
        DB::table('stored_files')->insert(['company_id' => $company, 'disk' => 'local', 'path' => $path, 'path_hash' => StoredFile::hashOf('local', $path), 'size_bytes' => 1,
            'category' => 'documents', 'purpose' => 'optional', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_every_adversarial_reference_gets_its_own_status_and_is_never_shipped(): void
    {
        $disk = Storage::disk('local');
        foreach (['expenses/1/ok.pdf', 'expenses/10/similar.pdf', 'archive/1/expenses/x.pdf', 'expenses/1/registered-elsewhere.pdf', 'expenses/2/registered-here.pdf',
            'shared/registered.pdf', 'shared/nothing.pdf', 'expenses/1/altered.pdf', 'expenses/1/file'] as $p) {
            $disk->put($p, "content of $p");
        }
        $this->register('expenses/1/registered-elsewhere.pdf', 2);   // the registry names another company
        $this->register('expenses/2/registered-here.pdf', self::COMPANY); // registry says us, the path names company 2 : contradiction
        $this->register('shared/registered.pdf', self::COMPANY);       // no convention, registry proves it
        $outside = sys_get_temp_dir().'/fi-outside-'.uniqid().'.pdf';
        file_put_contents($outside, 'SECRET OUTSIDE THE STORAGE');
        @mkdir($disk->path('expenses/1'), 0777, true);
        symlink($outside, $disk->path('expenses/1/link.pdf'));

        $sink = new ExtractSink($this->zip);
        $files = new FileInclusion($sink, self::COMPANY, ['expenses/{company}/']);
        $cases = [
            'expenses/1/ok.pdf' => [null, FileInclusion::INCLUDED],
            'expenses/10/similar.pdf' => [null, FileInclusion::FOREIGN],          // 10 is not 1
            'archive/1/expenses/x.pdf' => [null, FileInclusion::UNPROVEN],        // the id, but not at the declared position
            'expenses/1/registered-elsewhere.pdf' => [null, FileInclusion::FOREIGN],
            'expenses/2/registered-here.pdf' => [null, FileInclusion::FOREIGN],   // the registry cannot override the path
            'shared/registered.pdf' => [null, FileInclusion::INCLUDED],
            'shared/nothing.pdf' => [null, FileInclusion::UNPROVEN],
            'expenses/1/altered.pdf' => [hash('sha256', 'the recorded content'), FileInclusion::ALTERED],
            'expenses/1/../1/ok.pdf' => [null, FileInclusion::UNSAFE],
            'expenses//1/ok.pdf' => [null, FileInclusion::UNSAFE],
            '/expenses/1/ok.pdf' => [null, FileInclusion::UNSAFE],
            'expenses/1/./ok.pdf' => [null, FileInclusion::UNSAFE],
            "expenses/1/ok.pdf\0.txt" => [null, FileInclusion::UNSAFE],
            'expenses/1/link.pdf' => [null, FileInclusion::UNSAFE],              // a symbolic link out of the storage
            'expenses/1/gone.pdf' => [null, FileInclusion::MISSING],
            'expenses/1' => [null, FileInclusion::MISSING], // a directory is not a file
        ];
        $got = [];
        foreach ($cases as $path => [$sha, $expected]) {
            $got[$path] = $files->include($path, $sha, 'files/'.md5($path).'.pdf');
        }
        $this->assertSame(array_map(fn ($c) => $c[1], $cases), $got);
        $files->declare('test', 'file', 'index.csv');
        $this->zip->close();
        @unlink($outside);

        $zip = new ZipArchive;
        $zip->open($this->zipPath);
        $shipped = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $shipped[] = $zip->getFromIndex($i);
        }
        sort($shipped);
        $this->assertSame(['content of expenses/1/ok.pdf', 'content of shared/registered.pdf'], $shipped, 'only the proven, safe, intact files are in the archive');
        $this->assertEqualsCanonicalizing([
            ['part' => 'test', 'reason' => FileInclusion::FOREIGN, 'count' => 3], ['part' => 'test', 'reason' => FileInclusion::UNPROVEN, 'count' => 2],
            ['part' => 'test', 'reason' => FileInclusion::ALTERED, 'count' => 1], ['part' => 'test', 'reason' => FileInclusion::UNSAFE, 'count' => 6],
            ['part' => 'test', 'reason' => FileInclusion::MISSING, 'count' => 2],
        ], $sink->missing);
    }
}
