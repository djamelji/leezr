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
        $this->adversarial(false);
    }

    /** ADR-974 — the same verdicts when the registry owners were read in one batch (prefetch) : a fact, never a decision */
    public function test_the_batched_registry_read_gives_exactly_the_same_verdicts(): void
    {
        $this->adversarial(true);
    }

    /** ADR-974 — registry reads grow with the number of batches, not with the number of documents */
    public function test_registry_reads_depend_on_batches_not_documents(): void
    {
        $paths = array_map(fn ($i) => "expenses/1/doc-$i.pdf", range(1, 1200));
        foreach (array_chunk($paths, 300) as $chunk) {
            DB::table('stored_files')->insert(array_map(fn ($p) => ['company_id' => self::COMPANY, 'disk' => 'local', 'path' => $p, 'path_hash' => StoredFile::hashOf('local', $p),
                'size_bytes' => 1, 'category' => 'documents', 'purpose' => 'optional', 'created_at' => now(), 'updated_at' => now()], $chunk));
        }
        $disk = Storage::disk('local');
        foreach ($paths as $p) {
            $disk->put($p, 'x');
        }
        $reads = 0;
        DB::listen(function ($q) use (&$reads) {
            if (str_contains($q->sql, 'stored_files')) {
                $reads++;
            }
        });
        $files = new FileInclusion(new ExtractSink($this->zip), self::COMPANY, ['expenses/{company}/']);
        $included = 0;
        foreach (array_chunk($paths, 500) as $batch) { // as DocumentsExtract : one prefetch per batch of 500
            $files->prefetch($batch);
            foreach ($batch as $p) {
                $included += $files->include($p, null, 'files/'.md5($p)) === FileInclusion::INCLUDED ? 1 : 0;
            }
        }
        $this->assertSame(1200, $included);
        $this->assertSame(3, $reads, '1 200 documents in 3 batches : 3 registry reads (it was 1 200)');
    }

    private function adversarial(bool $prefetch): void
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
        $registryReads = 0;
        DB::listen(function ($q) use (&$registryReads) {
            if (str_contains($q->sql, 'stored_files')) {
                $registryReads++;
            }
        });
        if ($prefetch) {
            $files->prefetch(array_keys($cases));
        }
        $got = [];
        foreach ($cases as $path => [$sha, $expected]) {
            $got[$path] = $files->include($path, $sha, 'files/'.md5($path).'.pdf');
        }
        $this->assertSame(array_map(fn ($c) => $c[1], $cases), $got);
        if ($prefetch) {
            $this->assertSame(1, $registryReads, 'one grouped registry read for the batch, none per file');
            // a path outside the prefetched batch is read on its own (never answered from a stale batch) — separate instance,
            // so the declared counts below stay those of the cases
            $other = new FileInclusion(new ExtractSink(new ZipArchive), self::COMPANY, ['expenses/{company}/']);
            $other->prefetch(['expenses/1/ok.pdf']);
            $this->assertSame(FileInclusion::FOREIGN, $other->include('expenses/1/registered-elsewhere.pdf', null, 'files/again.pdf'));
            $this->assertSame(3, $registryReads, 'the batch read, then the out-of-batch path read on its own');
        }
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
