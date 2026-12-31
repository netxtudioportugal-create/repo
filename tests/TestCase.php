<?php

namespace Tests;

use App\Enums\ItemStatus;
use App\Models\Item;
use App\Models\Learner;
use App\Services\ItemImporter;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase {
        refreshDatabase as private wipeAndMigrate;
    }

    /**
     * phpunit.xml forces in-memory SQLite. The CI PostgreSQL job (GitHub Actions, CI_TEST_DB=pgsql)
     * instead uses its own throwaway service container, whose settings are fixed here and never
     * read from DB_* variables, so no server's database settings can lead the tests elsewhere.
     */
    public function createApplication()
    {
        $app = parent::createApplication();

        if (self::onCiPostgres()) {
            $app['config']->set('database.default', 'pgsql');
            $app['config']->set('database.connections.pgsql', array_merge($app['config']->get('database.connections.pgsql'), [
                'url' => null, 'host' => '127.0.0.1', 'port' => 5432,
                'database' => 'flow', 'username' => 'flow', 'password' => 'flow',
            ]));
        }

        return $app;
    }

    private static function onCiPostgres(): bool
    {
        return getenv('GITHUB_ACTIONS') === 'true' && getenv('CI_TEST_DB') === 'pgsql';
    }

    /**
     * Tests wipe the database they run on. They run only on an in-memory SQLite database, or on
     * the CI PostgreSQL service container, never on a server database (staging or production).
     */
    public function refreshDatabase(): void
    {
        $connection = DB::connection();
        $sqliteInMemory = $connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:';
        $ciPostgres = self::onCiPostgres() && $connection->getDriverName() === 'pgsql'
            && $connection->getConfig('host') === '127.0.0.1' && $connection->getDatabaseName() === 'flow';
        if (! app()->environment('testing') || ! ($sqliteInMemory || $ciPostgres)) {
            fwrite(STDERR, PHP_EOL.'Tests stopped: they run only on an in-memory SQLite database, or on the CI PostgreSQL service (APP_ENV=testing). This one is '
                .$connection->getDriverName().' "'.$connection->getDatabaseName().'" ('.app()->environment().'). Nothing was touched.'.PHP_EOL);
            exit(1);
        }

        $this->wipeAndMigrate();
    }

    protected function seedBank(): void
    {
        $this->seed(DatabaseSeeder::class);
    }

    /** Tasks and domains only, for tests that import files step by step. */
    protected function seedTaxonomy(): void
    {
        $this->seed(TaxonomySeeder::class);
    }

    protected function readJson(string $path): array
    {
        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }

    protected function pilotStep(int $step, string $batch = 'ethics'): array
    {
        return $this->readJson(config("examprep.pilot.batches.{$batch}.path")."/step-{$step}.json");
    }

    /** Serve a copy of a batch step that carries the written authorization of its dry run. */
    protected function authorizeStep(string $batch, int $step, array $authorization = ['authorized_by' => 'Americo Silva, MS, BCBA, IBA', 'authorized_on' => '2026-12-23', 'reference' => 'Test authorization']): void
    {
        $dir = sys_get_temp_dir().'/pilot-'.$batch.'-'.uniqid();
        mkdir($dir);
        foreach (glob(config("examprep.pilot.batches.{$batch}.path").'/*.json') as $path) {
            copy($path, $dir.'/'.basename($path));
        }
        $file = $this->pilotStep($step, $batch);
        $file['write_authorization'] = $authorization;
        file_put_contents("{$dir}/step-{$step}.json", json_encode($file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        config(["examprep.pilot.batches.{$batch}.path" => $dir]);
    }

    protected function importFile(array $file, bool $dryRun = false): array
    {
        return app(ItemImporter::class)->import($file, $dryRun);
    }

    protected function release(string ...$codes): void
    {
        Item::whereIn('code', $codes)->update(['status' => ItemStatus::Released->value]);
    }

    protected function learner(): Learner
    {
        $learner = Learner::forceCreate(['locale' => 'en-US', 'acknowledged_at' => now()]);
        $this->withCookie(config('examprep.learner_cookie'), $learner->id);

        return $learner;
    }
}
