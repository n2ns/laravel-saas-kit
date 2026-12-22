<?php

namespace N2ns\SaasKit\Tests;

use Illuminate\Filesystem\Filesystem;
use N2ns\SaasKit\Console\InstallCommand;

class InstallCommandTest extends TestCase
{
    private ?string $applicationPath = null;

    public function test_install_command_is_registered(): void
    {
        $this->assertInstanceOf(InstallCommand::class, $this->app->make(InstallCommand::class));
    }

    public function test_install_without_force_leaves_existing_files_alone(): void
    {
        $app = $this->freshApplication();

        $this->artisan('saas-kit:install')->assertFailed();

        $this->assertSame('original', file_get_contents($app.'/routes/web.php'));
        $this->assertFileDoesNotExist($app.'/app/Services/StripeService.php');
    }

    public function test_install_with_force_replaces_the_skeleton_and_merges_composer_json(): void
    {
        $app = $this->freshApplication();

        $this->artisan('saas-kit:install', ['--force' => true])->assertSuccessful();

        $this->assertFileEquals(__DIR__.'/../stubs/root/routes/web.php', $app.'/routes/web.php');
        $this->assertFileExists($app.'/app/Services/StripeService.php');
        $this->assertFileExists($app.'/.env.example');
        $this->assertFileDoesNotExist($app.'/app/Http/Controllers/OldController.php');
        $this->assertSame('KEEP=1', file_get_contents($app.'/.env'));

        $composer = json_decode((string) file_get_contents($app.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('acme/site', $composer['name']);
        $this->assertSame('app/', $composer['autoload']['psr-4']['App\\']);
        $this->assertContains('app/Helpers/helpers.php', $composer['autoload']['files']);
    }

    public function test_template_files_are_packaged(): void
    {
        $root = realpath(__DIR__.'/../stubs/root');

        $this->assertNotFalse($root);
        $this->assertFileExists($root.'/app/Providers/AppServiceProvider.php');
        $this->assertFileExists($root.'/app/Providers/Filament/AdminPanelProvider.php');
        $this->assertFileExists($root.'/.env.example');
        $this->assertFileExists($root.'/.env.testing');
        $this->assertFileExists($root.'/routes/web.php');
        $this->assertFileExists($root.'/routes/api.php');
        $this->assertFileExists($root.'/app/Console/Commands/EnsurePassportSocialClientCommand.php');
        $this->assertFileExists($root.'/resources/views/home.blade.php');
        $this->assertFileExists($root.'/database/migrations/0001_01_01_000000_create_identity_tables.php');
    }

    public function test_template_deploys_with_passport_social_client_guardrail(): void
    {
        $root = realpath(__DIR__.'/../stubs/root');

        $this->assertNotFalse($root);
        $this->assertStringContainsString(
            'php artisan passport:ensure-social-client',
            (string) file_get_contents($root.'/scripts/deploy-production.sh'),
        );
    }

    public function test_package_exposes_test_script(): void
    {
        $composer = json_decode(
            (string) file_get_contents(__DIR__.'/../composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $this->assertSame('phpunit', $composer['scripts']['test'] ?? null);
        $this->assertArrayNotHasKey('version', $composer);
    }

    public function test_template_has_no_built_in_mcp_routes(): void
    {
        $routes = (string) file_get_contents(__DIR__.'/../stubs/root/routes/api.php');

        $this->assertStringNotContainsString("prefix('mcp')", $routes);
        $this->assertFileDoesNotExist(__DIR__.'/../stubs/root/app/Http/Controllers/Api/Mcp/BlogPostController.php');
    }

    protected function tearDown(): void
    {
        if ($this->applicationPath !== null) {
            (new Filesystem)->deleteDirectory($this->applicationPath);
        }

        parent::tearDown();
    }

    /**
     * Points base_path() at a small Laravel-like application in the temp directory.
     */
    private function freshApplication(): string
    {
        $path = $this->applicationPath = sys_get_temp_dir().'/saas-kit-'.uniqid();
        $files = [
            'routes/web.php' => 'original',
            'app/Http/Controllers/OldController.php' => '<?php',
            '.env' => 'KEEP=1',
            'composer.json' => json_encode(['name' => 'acme/site', 'autoload' => ['psr-4' => ['App\\' => 'app/']]]),
        ];

        foreach ($files as $file => $content) {
            (new Filesystem)->ensureDirectoryExists(dirname("{$path}/{$file}"));
            file_put_contents("{$path}/{$file}", $content);
        }

        $this->app->setBasePath($path);

        return $path;
    }
}
