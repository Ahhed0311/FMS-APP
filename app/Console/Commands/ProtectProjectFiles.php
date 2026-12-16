<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Stop the web server handing out the project's own files.
 *
 * On the servers this runs on, the web root is the project root - not
 * public/ - so every real file in it can be fetched or run by URL. On
 * 1 December 2026 the live site was serving storage/logs/laravel.log and
 * composer.json to anyone who asked, and running vendor/autoload.php and
 * composer-setup.php on request. The fix is a block of rewrite rules at the
 * top of the root .htaccess.
 *
 * The .htaccess on a server is not the one in the repository: cPanel writes
 * its own PHP handler lines into it, and they differ from server to server.
 * So the file must never be replaced by upload. This command edits the
 * server's own copy in place instead. It keeps a copy of the old file outside
 * the web root, checks that the site still answers afterwards, and puts the
 * old file back by itself if it does not.
 *
 *   php artisan htaccess:protect --dry-run   show what would be added
 *   php artisan htaccess:protect             add the rules
 *   php artisan htaccess:protect --remove    take them out again
 *
 * A broken .htaccess breaks the website, not this command, so --remove still
 * works when the site does not.
 */
class ProtectProjectFiles extends Command
{
    public const BEGIN = '# BEGIN project file protection - added by "php artisan htaccess:protect"';

    public const END = '# END project file protection';

    /** Paths that must be refused once the rules are in. Checked after writing. */
    private const MUST_BE_REFUSED = ['composer.json', 'storage/logs/laravel.log', 'vendor/autoload.php', '.gitignore'];

    /** The host's firewall turns away requests that do not look like a browser. */
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

    protected $signature = 'htaccess:protect
                            {--dry-run : Show what would be added without touching anything}
                            {--remove : Take the rules out again}
                            {--file= : The .htaccess to edit (default: the one in the project root)}
                            {--backup-dir= : Where to keep the copy of the old file (default: the folder above the project)}
                            {--check-url= : A page that must keep working (default: APP_URL/login)}
                            {--no-check : Do not test the site before and after}';

    protected $description = 'Refuse web requests for the project\'s own files (logs, vendor, composer files) in the root .htaccess';

    /**
     * The rules, one line each, without indentation.
     *
     * Only mod_rewrite is used, and only the directives the site's routing
     * already depends on - so if the site works at all, these parse.
     *
     * The first two rules refuse a path only when it names something that
     * exists on disk. A URL that names nothing here falls through to the
     * routing rules as before, which is what keeps application routes and
     * the /storage/... upload mapping working. Nothing under public/ is
     * touched: that folder has its own .htaccess, and assets and uploads
     * are only ever served from it.
     *
     * @return array<int, string>
     */
    public function rules(): array
    {
        return [
            self::BEGIN,
            '# The web root is the project root, so without these rules every real',
            '# file in the framework folders can be fetched or run by URL: the',
            '# Laravel log, composer files, vendor scripts. Only paths that exist on',
            '# disk are refused, so routes and uploads are untouched, and nothing',
            '# under public/ is affected. Remove with: php artisan htaccess:protect --remove',
            'RewriteCond %{REQUEST_FILENAME} -f [OR]',
            'RewriteCond %{REQUEST_FILENAME} -d',
            'RewriteRule ^(app|bootstrap|config|database|docs|node_modules|resources|routes|storage|tests|vendor)(/|$) - [F,NC]',
            '',
            'RewriteCond %{REQUEST_FILENAME} -f',
            'RewriteRule ^(artisan|composer-setup\.php|composer\.(json|lock|phar)|package(-lock)?\.json|phpunit\.xml|vite\.config\.js|README\.md|[^/]+\.(log|sql|zip|gz|tgz|tar|bak|old|sqlite))$ - [F,NC]',
            '',
            '# PHP error logs, wherever PHP writes them.',
            'RewriteRule (^|/)error_log$ - [F]',
            '',
            '# Dot files and dot folders: .git, .gitignore, editor settings, copies of',
            '# .env. /.well-known/ stays open - renewing the SSL certificate needs it.',
            'RewriteCond %{REQUEST_URI} !^/\.well-known/',
            'RewriteRule (^|/)\. - [F]',
            self::END,
        ];
    }

    /**
     * The file with the rules in it, placed directly after "RewriteEngine On"
     * and indented like that line. Null when the file has no such line, since
     * then there is no safe place to put them.
     *
     * Running it on a file that already has the rules replaces them, so the
     * result is the same however many times it is run.
     */
    public function protect(string $htaccess): ?string
    {
        $eol = str_contains($htaccess, "\r\n") ? "\r\n" : "\n";
        $lines = explode("\n", str_replace("\r\n", "\n", $this->unprotect($htaccess)));

        foreach ($lines as $index => $line) {
            if (!preg_match('/^(\s*)RewriteEngine\s+On\s*$/i', $line, $match)) {
                continue;
            }

            $block = array_map(fn (string $rule) => $rule === '' ? '' : $match[1] . $rule, $this->rules());
            array_splice($lines, $index + 1, 0, $block);

            return implode($eol, $lines);
        }

        return null;
    }

    /**
     * The file without the rules - exactly as it was before they were added.
     */
    public function unprotect(string $htaccess): string
    {
        $eol = str_contains($htaccess, "\r\n") ? "\r\n" : "\n";
        $kept = [];
        $inside = false;

        foreach (explode("\n", str_replace("\r\n", "\n", $htaccess)) as $line) {
            if (!$inside && trim($line) === self::BEGIN) {
                $inside = true;
            } elseif ($inside) {
                $inside = trim($line) !== self::END;
            } else {
                $kept[] = $line;
            }
        }

        // A BEGIN with no END is somebody's half-finished edit. Dropping
        // everything after it would drop the site's routing rules with it.
        return $inside ? $htaccess : implode($eol, $kept);
    }

    public function handle(): int
    {
        $path = $this->option('file') ?: base_path('.htaccess');
        $removing = (bool) $this->option('remove');

        if (!is_file($path)) {
            $this->error("There is no .htaccess at $path. Nothing was changed.");

            return self::FAILURE;
        }

        $current = (string) file_get_contents($path);
        $new = $removing ? $this->unprotect($current) : $this->protect($current);

        if ($new === null) {
            $this->error('This .htaccess has no "RewriteEngine On" line, so there is no safe place to put the rules. Nothing was changed.');

            return self::FAILURE;
        }

        if ($new === $current) {
            $this->info($removing ? 'The rules are not in this file. Nothing to remove.' : 'The rules are already in place. Nothing to do.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->preview($path, $new, $removing);

            return self::SUCCESS;
        }

        $backup = $this->backup($current);

        if ($backup === null) {
            $this->error('Could not save a copy of the current file, so nothing was changed. Pass a writable folder with --backup-dir.');

            return self::FAILURE;
        }

        $this->line("Copy of the old file: $backup");

        $before = $this->statuses();
        $this->write($path, $new);
        $after = $this->statuses();

        if ($this->siteBroke($before, $after)) {
            $this->write($path, $current);
            $this->error('The site stopped answering after the change (' . $this->show($before['site']) . ' -> ' . $this->show($after['site']) . '), so the old file was put back. Nothing is changed.');

            return self::FAILURE;
        }

        $this->info($removing ? 'Rules removed.' : 'Rules added.');
        $this->report($before, $after, $removing);

        return self::SUCCESS;
    }

    private function preview(string $path, string $new, bool $removing): void
    {
        $this->warn('Dry run - nothing will be written.');

        if ($removing) {
            $this->line("Would take the project file protection rules out of $path.");

            return;
        }

        $lines = preg_split('/\r\n|\n/', $new);
        $start = array_search(self::BEGIN, array_map('trim', $lines), true);

        $this->line("Would add these lines to $path, directly after line $start (\"" . trim($lines[$start - 1]) . '"):');
        $this->newLine();

        foreach (array_slice($lines, $start, count($this->rules())) as $line) {
            $this->line($line);
        }
    }

    /**
     * Keep the current file somewhere the web server does not serve.
     */
    private function backup(string $contents): ?string
    {
        $folder = rtrim($this->option('backup-dir') ?: dirname(base_path()), '/');
        $file = $folder . '/htaccess-backup-' . date('Ymd-His');

        return @file_put_contents($file, $contents) === false ? null : $file;
    }

    /**
     * Swap the file in one step, so no request ever reads half of it.
     */
    private function write(string $path, string $contents): void
    {
        $temporary = $path . '.tmp-' . getmypid();

        if (@file_put_contents($temporary, $contents) !== false) {
            @chmod($temporary, fileperms($path) & 0777);

            if (@rename($temporary, $path)) {
                return;
            }

            @unlink($temporary);
        }

        file_put_contents($path, $contents);
    }

    /**
     * What the site answers right now: the page that must keep working, then
     * the files that must stop being served. Empty when checking is off.
     *
     * @return array<string, int|null>  null means no answer at all
     */
    private function statuses(): array
    {
        if ($this->option('no-check')) {
            return [];
        }

        $page = $this->option('check-url') ?: rtrim((string) config('app.url'), '/') . '/login';
        $root = preg_replace('#^(https?://[^/]+).*$#i', '$1', $page);

        $statuses = ['site' => $this->status($page)];

        foreach (self::MUST_BE_REFUSED as $file) {
            $statuses[$file] = $this->status($root . '/' . $file);
        }

        return $statuses;
    }

    /**
     * One byte is asked for, not the file: the log can be large, and its
     * contents are nobody's business here. Redirects are followed, so a
     * site that sends http to https is judged by where it ends up.
     */
    private function status(string $url): ?int
    {
        try {
            return Http::withHeaders(['User-Agent' => self::USER_AGENT, 'Range' => 'bytes=0-0'])
                ->connectTimeout(5)
                ->timeout(15)
                ->get($url)
                ->status();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Only a site that was answering before can be said to have stopped.
     */
    private function siteBroke(array $before, array $after): bool
    {
        $was = $before['site'] ?? null;
        $now = $after['site'] ?? null;

        return $was !== null && $was < 500 && ($now === null || $now >= 500);
    }

    private function report(array $before, array $after, bool $removing): void
    {
        $undo = 'php artisan htaccess:protect' . ($removing ? '' : ' --remove');

        if ($after === []) {
            $this->warn("The site was not checked. Open it in a browser now. To undo: $undo");

            return;
        }

        $rows = [];
        $stillServed = false;

        foreach ($after as $what => $status) {
            if ($what === 'site') {
                $verdict = $status === null ? 'NO ANSWER' : ($status >= 500 ? 'ERROR' : 'answering');
            } elseif ($removing || $status === null) {
                $verdict = '';
            } elseif (in_array($status, [403, 404], true)) {
                $verdict = 'refused';
            } else {
                $verdict = 'STILL SERVED';
                $stillServed = true;
            }

            $rows[] = [$what === 'site' ? 'the site itself' : $what, $this->show($before[$what] ?? null), $this->show($status), $verdict];
        }

        $this->table(['', 'before', 'after', ''], $rows);

        if ($after['site'] === null) {
            $this->warn('This server could not reach its own site, so open the site in a browser now.');
        }

        if ($stillServed) {
            $this->warn('Some files are still being served: the rules are in the file but this server is not applying them. They do no harm. Send this output on.');
        }

        $this->line("To undo: $undo");
    }

    private function show(?int $status): string
    {
        return $status === null ? 'no answer' : (string) $status;
    }
}
