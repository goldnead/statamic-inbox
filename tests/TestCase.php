<?php

namespace Goldnead\StatamicInbox\Tests;

use Goldnead\StatamicInbox\ServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Statamic\Facades\CP\Nav;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;
    use RefreshDatabase;

    protected string $addonServiceProvider = ServiceProvider::class;

    /** @var list<callable> Nav::extend() callbacks bootAddon() registered. */
    public array $navCallbacks = [];

    /** Where this test's roles.yaml and groups.yaml go; removed again in tearDown. */
    private ?string $usersDirectory = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The fixtures are dated 20 to 24 September 2026.
        Carbon::setTestNow(Carbon::parse('2026-09-25 12:00:00', 'UTC'));

        // Role and user permissions need the pro edition.
        config()->set('statamic.editions.pro', true);

        // AddonTestCase swaps Nav for a strict mock; let bootAddon() extend it
        // and keep the callback, so a test can run it against a stand-in builder.
        Nav::shouldReceive('extend')->andReturnUsing(function ($callback) {
            $this->navCallbacks[] = $callback;
        });

        // Statamic runs bootAddon() inside a booted callback Testbench never
        // fires; run it the way that callback would.
        $this->app->getProvider(ServiceProvider::class)?->bootAddon();

        // Statamic's booted callback already ran bootAddon() before the Nav
        // mock above existed, so the nav callback went to the real builder.
        // Register it once more against the mock, where a test can reach it.
        $this->app->getProvider(ServiceProvider::class)?->registerNavigation();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();

        if ($this->usersDirectory !== null && is_dir($this->usersDirectory)) {
            (new Filesystem)->deleteDirectory($this->usersDirectory);
        }
    }

    /**
     * Registered here, not by a `migrate` call in setUp(): Testbench runs this
     * before RefreshDatabase opens its transaction. DDL inside that transaction
     * commits it implicitly under MySQL.
     *
     * The siblings' migrations are listed by hand: the addon manifest names
     * only this package, so Statamic never boots theirs here. brand-context and
     * suppression load their own from a plain boot(), leadhub from its
     * provider, but listing them keeps the bed independent of that detail.
     */
    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../vendor/goldnead/statamic-brand-context/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/goldnead/statamic-leadhub/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/goldnead/statamic-suppression/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function getPackageProviders($app)
    {
        return [
            ...parent::getPackageProviders($app),
            \Goldnead\BrandContext\ServiceProvider::class,
            \Goldnead\Suppression\ServiceProvider::class,
            \Goldnead\Leadhub\ServiceProvider::class,
        ];
    }

    /**
     * The CP routes as Statamic mounts them: inside core's authenticated CP
     * group, under /cp, named statamic.cp.*. Statamic pushes addon routes from
     * its booted callback, which runs after Testbench has loaded routes, so the
     * bed mounts the same file itself.
     */
    protected function defineRoutes($router): void
    {
        if (! file_exists(__DIR__.'/../routes/cp.php')) {
            return;
        }

        $router->middleware(['statamic.cp', 'statamic.cp.authenticated'])
            ->prefix('cp')
            ->name('statamic.cp.')
            ->group(__DIR__.'/../routes/cp.php');
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->testingConnection());
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        // Neither UTC nor a zone the fixtures use: a date that forgets its
        // timezone must show up as a failure, not coincide with the answer.
        $app['config']->set('app.timezone', 'America/Chicago');
        $app['config']->set('brand-context.multi_brand', false);

        $app['config']->set('leadhub.storage.driver', 'eloquent');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from', ['address' => 'noreply@example.test', 'name' => 'Test']);
        $app['config']->set('filesystems.disks.local.root', sys_get_temp_dir().'/inbox-test-'.getmypid());

        // Roles and groups live in YAML files. By default those are the files
        // in the Testbench skeleton under vendor/, which every run adds to and
        // nothing removes. Statamic builds one stache index per role, so the
        // suite got slower with every run. A directory of its own per test
        // keeps it at the speed of its first run.
        $this->usersDirectory = sys_get_temp_dir().'/inbox-roles-'.getmypid().'-'.uniqid();
        $app['config']->set('statamic.users.repositories.file.paths.roles', $this->usersDirectory.'/roles.yaml');
        $app['config']->set('statamic.users.repositories.file.paths.groups', $this->usersDirectory.'/groups.yaml');
    }

    /**
     * In-memory SQLite by default; DB_DRIVER=mysql runs the identical suite
     * against a real server (phpunit.mysql.xml), which is the only place the
     * unique index the message dedupe rests on is really exercised.
     *
     * @return array<string, mixed>
     */
    protected function testingConnection(): array
    {
        if (env('DB_DRIVER', 'sqlite') !== 'mysql') {
            return [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ];
        }

        return [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'inbox_test'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ];
    }
}
