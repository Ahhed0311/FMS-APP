<?php

namespace Tests\Feature;

use App\Console\Commands\ProtectProjectFiles;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The rules that stop the web server handing out the project's own files,
 * and the command that writes them into a server's .htaccess.
 *
 * Two things can go wrong here and both are expensive. A rule that is too
 * wide turns away a page or an upload the client needs. An edit that damages
 * the file takes the whole site down, because every request reads it. So the
 * tests pin which paths the rules look at, and that the command changes
 * nothing in the file but its own block - and undoes itself when the site
 * stops answering.
 *
 * What a web server actually does with the rules was checked against a real
 * Apache serving this project (56 paths, before and after); that cannot run
 * here, so these tests hold the text of the rules still instead.
 */
class ProtectProjectFilesTest extends TestCase
{
    private ProtectProjectFiles $command;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->command = new ProtectProjectFiles();
        $this->folder = sys_get_temp_dir() . '/htaccess-test-' . uniqid();
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->folder) as $name) {
            if ($name !== '.' && $name !== '..') {
                unlink($this->folder . '/' . $name);
            }
        }
        rmdir($this->folder);

        parent::tearDown();
    }

    public function test_the_rules_go_directly_after_rewrite_engine_on_indented_like_it(): void
    {
        $lines = explode("\n", $this->command->protect($this->serverFile()));
        $engine = array_search('    RewriteEngine On', $lines, true);
        $count = count($this->command->rules());

        $this->assertSame('    ' . ProtectProjectFiles::BEGIN, $lines[$engine + 1]);
        $this->assertSame('    ' . ProtectProjectFiles::END, $lines[$engine + $count]);

        foreach (array_slice($lines, $engine + 1, $count) as $line) {
            $this->assertTrue($line === '' || str_starts_with($line, '    '), "not indented: [$line]");
        }
    }

    /** cPanel's own PHP handler lines must survive untouched - they pick the PHP version. */
    public function test_nothing_else_in_the_file_is_touched(): void
    {
        $original = $this->serverFile();
        $protected = $this->command->protect($original);

        $this->assertStringContainsString('AddHandler application/x-httpd-ea-php83 .php .php8 .phtml', $protected);
        $this->assertSame($original, $this->command->unprotect($protected));
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $once = $this->command->protect($this->serverFile());

        $this->assertSame($once, $this->command->protect($once));
    }

    public function test_windows_line_endings_are_kept(): void
    {
        $original = str_replace("\n", "\r\n", $this->serverFile());
        $protected = $this->command->protect($original);

        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $protected));
        $this->assertSame($original, $this->command->unprotect($protected));
    }

    public function test_a_file_with_no_rewrite_engine_line_is_refused(): void
    {
        $this->assertNull($this->command->protect("Options -Indexes\n"));
    }

    /** Cutting from a BEGIN to the end of the file would cut the routing rules out too. */
    public function test_a_block_that_was_never_closed_is_not_cut_out(): void
    {
        $damaged = "RewriteEngine On\n" . ProtectProjectFiles::BEGIN . "\nRewriteRule ^ index.php [L]\n";

        $this->assertSame($damaged, $this->command->unprotect($damaged));
    }

    /** The copy in the repository and the rules the command writes are the same text. */
    public function test_the_repository_copy_carries_exactly_these_rules(): void
    {
        $repository = file_get_contents(base_path('.htaccess'));

        $this->assertStringContainsString(ProtectProjectFiles::BEGIN, $repository);
        $this->assertSame($repository, $this->command->protect($repository));
    }

    public function test_the_rules_look_at_project_files(): void
    {
        $paths = [
            'storage/logs/laravel.log', 'storage', 'storage/framework/sessions/abc', 'vendor/autoload.php',
            'app/Models/Vehicle.php', 'bootstrap/cache/config.php', 'config/app.php', 'database/migrations/x.php',
            'resources/views/login.blade.php', 'routes/web.php', 'tests/TestCase.php', 'docs/notes.md',
            'composer.json', 'composer.lock', 'composer.phar', 'composer-setup.php', 'artisan', 'package.json',
            'package-lock.json', 'phpunit.xml', 'vite.config.js', 'README.md', 'backup.sql', 'site.zip', 'old.bak',
            'error_log', '.gitignore', '.git/config', '.env.bak',
        ];

        foreach ($paths as $path) {
            $this->assertTrue($this->looksAt($path), "should be covered: $path");
        }
    }

    public function test_the_rules_leave_pages_assets_and_uploads_alone(): void
    {
        $paths = [
            '', 'login', 'index.php', 'alerts', 'admin/vehicles', 'vehicleMaintenances', 'master-warehouse/config',
            'assets/css/all.min.css', 'public/assets/css/all.min.css', 'public/index.php', 'public/privacy.html',
            'public/uploads/drivers/1750_cnic.jpg', 'uploads/drivers/1750_cnic.jpg', 'public/uploads/vehicles/tax.pdf',
            'robots.txt', 'favicon.ico', 'storages/x.jpg', 'application/form', 'vendors', 'configuration',
            'reports/2026.zip', 'public/uploads/draft/vehicles/a.zip',
        ];

        foreach ($paths as $path) {
            $this->assertFalse($this->looksAt($path), "should be left alone: $path");
        }
    }

    /** SSL renewal fetches a file from /.well-known/, so that one dot folder stays open. */
    public function test_the_well_known_folder_is_excused_from_the_dot_rule(): void
    {
        $rules = $this->command->rules();
        $dotRule = array_search('RewriteRule (^|/)\. - [F]', $rules, true);

        $this->assertNotFalse($dotRule);
        $this->assertSame('RewriteCond %{REQUEST_URI} !^/\.well-known/', $rules[$dotRule - 1]);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $file = $this->written($this->serverFile());

        $this->artisan('htaccess:protect', ['--dry-run' => true] + $this->against($file))
            ->expectsOutputToContain('Would add these lines')
            ->assertSuccessful();

        $this->assertSame($this->serverFile(), file_get_contents($file));
        $this->assertSame([], glob($this->folder . '/htaccess-backup-*'));
    }

    public function test_it_adds_the_rules_and_keeps_a_copy_of_the_old_file(): void
    {
        Http::fakeSequence()
            ->push('', 200)->push('', 206)->push('', 206)->push('', 200)->push('', 206)
            ->push('', 200)->push('', 403)->push('', 403)->push('', 403)->push('', 403);
        $file = $this->written($this->serverFile());

        $this->artisan('htaccess:protect', $this->against($file))
            ->expectsOutputToContain('Rules added.')
            ->assertSuccessful();

        $this->assertSame($this->command->protect($this->serverFile()), file_get_contents($file));

        $copies = glob($this->folder . '/htaccess-backup-*');
        $this->assertCount(1, $copies);
        $this->assertSame($this->serverFile(), file_get_contents($copies[0]));
    }

    /** The page answered 200 before the change and 500 after it. */
    public function test_it_puts_the_old_file_back_when_the_site_stops_answering(): void
    {
        Http::fakeSequence()
            ->push('', 200)->push('', 206)->push('', 206)->push('', 200)->push('', 206)
            ->push('', 500)->push('', 500)->push('', 500)->push('', 500)->push('', 500);
        $file = $this->written($this->serverFile());

        $this->artisan('htaccess:protect', $this->against($file))
            ->expectsOutputToContain('the old file was put back')
            ->assertFailed();

        $this->assertSame($this->serverFile(), file_get_contents($file));
    }

    /** Only a site that was answering before can be said to have been broken by the change. */
    public function test_a_site_that_was_already_down_is_not_blamed_on_the_rules(): void
    {
        Http::fakeSequence()
            ->push('', 500)->push('', 500)->push('', 500)->push('', 500)->push('', 500)
            ->push('', 500)->push('', 500)->push('', 500)->push('', 500)->push('', 500);
        $file = $this->written($this->serverFile());

        $this->artisan('htaccess:protect', $this->against($file))->assertSuccessful();

        $this->assertSame($this->command->protect($this->serverFile()), file_get_contents($file));
    }

    public function test_remove_takes_the_rules_out_again(): void
    {
        Http::fake();
        $file = $this->written($this->command->protect($this->serverFile()));

        $this->artisan('htaccess:protect', ['--remove' => true] + $this->against($file))
            ->expectsOutputToContain('Rules removed.')
            ->assertSuccessful();

        $this->assertSame($this->serverFile(), file_get_contents($file));
    }

    public function test_no_check_asks_the_site_nothing(): void
    {
        Http::fake();
        $file = $this->written($this->serverFile());

        $this->artisan('htaccess:protect', ['--no-check' => true] + $this->against($file))->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame($this->command->protect($this->serverFile()), file_get_contents($file));
    }

    public function test_a_file_it_cannot_place_the_rules_in_is_left_alone(): void
    {
        $file = $this->written("Options -Indexes\n");

        $this->artisan('htaccess:protect', $this->against($file))->assertFailed();

        $this->assertSame("Options -Indexes\n", file_get_contents($file));
        $this->assertSame([], glob($this->folder . '/htaccess-backup-*'));
    }

    /** Does any rule's pattern match this path? The on-disk conditions are not applied. */
    private function looksAt(string $path): bool
    {
        foreach ($this->command->rules() as $rule) {
            if (preg_match('/^RewriteRule (\S+) - \[([A-Z,]+)\]$/', $rule, $parts)
                && preg_match('~' . $parts[1] . '~' . (str_contains($parts[2], 'NC') ? 'i' : ''), $path)) {
                return true;
            }
        }

        return false;
    }

    private function written(string $contents): string
    {
        $file = $this->folder . '/.htaccess';
        file_put_contents($file, $contents);

        return $file;
    }

    /** @return array<string, string> */
    private function against(string $file): array
    {
        return ['--file' => $file, '--backup-dir' => $this->folder, '--check-url' => 'https://fleet.test/login'];
    }

    /** A root .htaccess as a cPanel server holds it: the routing rules, then cPanel's handler lines. */
    private function serverFile(): string
    {
        return <<<'HTACCESS'
<IfModule mod_rewrite.c>
    <IfModule mod_negotiation.c>
        Options -MultiViews -Indexes
    </IfModule>

    RewriteEngine On

    # Handle Authorization Header
    RewriteCond %{HTTP:Authorization} .
    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]

    # Send Requests To Front Controller...
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteRule ^ index.php [L]
</IfModule>

# php -- BEGIN cPanel-generated handler, do not edit
<IfModule mime_module>
  AddHandler application/x-httpd-ea-php83 .php .php8 .phtml
</IfModule>
# php -- END cPanel-generated handler, do not edit

HTACCESS;
    }
}
