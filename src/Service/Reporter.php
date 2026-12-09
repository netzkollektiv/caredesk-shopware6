<?php

declare(strict_types=1);

namespace Caredesk\Shopware6\Service;

use Composer\InstalledVersions;
use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Plugin\PluginEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;

class Reporter
{
    public function __construct(
        private readonly EntityRepository $pluginRepository,
        private readonly SystemConfigService $config,
        private readonly Connection $connection,
        private readonly string $projectDir,
        // Services of the Shopware security plugin (SwagPlatformSecurity), null when it is not active.
        private readonly ?object $securityState = null,
        private readonly ?object $securityStatus = null,
        private readonly ?object $securityFeed = null
    ) {
    }

    public function send(): string
    {
        if (!$this->config->getBool('Caredesk.config.enabled')) {
            return 'deaktiviert';
        }
        $endpoint = trim((string) $this->config->get('Caredesk.config.endpoint'));
        $token = trim((string) $this->config->get('Caredesk.config.token'));
        if ($endpoint === '' || $token === '') {
            throw new \RuntimeException('Endpunkt oder Token fehlt.');
        }
        $startedAt = time();
        $payload = json_encode($this->collect(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $handle = curl_init($endpoint);
        if ($handle === false) {
            throw new \RuntimeException('curl konnte nicht gestartet werden.');
        }
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
        ]);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($response === false || $status < 200 || $status >= 300) {
            throw new \RuntimeException('caredesk antwortete mit ' . $status . ' ' . $response);
        }
        $this->rememberStart($startedAt);
        return (string) $response;
    }

    /**
     * When the last successful report began collecting, as a Unix time. Kept under var/, which
     * survives cache:clear, so queued deploy reports can tell whether one already covered them.
     */
    public function lastStartedAt(): ?int
    {
        $value = @file_get_contents($this->stateFile());
        return is_string($value) && ctype_digit(trim($value)) ? (int) trim($value) : null;
    }

    private function rememberStart(int $startedAt): void
    {
        $file = $this->stateFile();
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }
        @file_put_contents($file, (string) $startedAt);
    }

    private function stateFile(): string
    {
        return $this->projectDir . '/var/caredesk/last-report';
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(): array
    {
        $version = InstalledVersions::getVersion('shopware/core') ?? '0.0.0';
        $database = $this->databaseVersion();
        $plugins = $this->plugins();
        $pluginPackages = [];
        foreach ($plugins as $plugin) {
            if ($plugin['package'] !== null) {
                $pluginPackages[$plugin['package']] = true;
            }
        }
        $libraries = array_values(array_filter(
            $this->composerPackages(),
            static fn (array $package): bool => !isset($pluginPackages[$package['package']])
        ));
        $components = $this->withInstallableVersions(array_merge($plugins, $libraries));

        $report = [
            'system' => [
                'type' => 'shopware6',
                'version' => ltrim($version, 'v'),
                'edition' => null,
            ],
            'platform' => array_filter([
                'php' => PHP_VERSION,
                'mysql' => $database['mysql'] ?? null,
                'mariadb' => $database['mariadb'] ?? null,
                'os' => $this->operatingSystem(),
                'kernel' => $this->kernel(),
            ]),
            'components' => $components,
        ];
        $patches = $this->securityPatches();
        if ($patches !== null) {
            $report['patches'] = $patches;
        }
        $domain = $this->domain();
        if ($domain !== null) {
            $report['domain'] = $domain;
        }
        $git = $this->gitState($this->projectDir);
        if ($git !== null) {
            $report['git'] = $git;
        }
        return $report;
    }

    /**
     * The fixes of the Shopware security plugin, reported like the Magento patches: every fix
     * that applies to this Shopware version, applied when it is switched on. A fix the core
     * already contains no longer applies, so it drops out of the list after a core update.
     * When the plugin's own update check rates a newer release as critical (a core security
     * release this shop lacks), that release counts as one open patch as well. A newer release
     * without that only shows as the plugin's latest version.
     * Null without the security plugin, so the report then carries no patch stand at all.
     *
     * @return list<array{id: string, applied: bool}>|null
     */
    private function securityPatches(): ?array
    {
        $state = $this->securityState;
        if ($state === null || !method_exists($state, 'getAvailableFixes') || !method_exists($state, 'getActiveFixes')) {
            return null;
        }
        try {
            $active = $state->getActiveFixes();
            $patches = [];
            foreach ($state->getAvailableFixes() as $fix) {
                if (!is_string($fix) || !method_exists($fix, 'getTicket')) {
                    continue;
                }
                $id = (string) $fix::getTicket();
                if ($id === '') {
                    continue;
                }
                $patches[$id] = ['id' => $id, 'applied' => in_array($fix, $active, true)];
            }
        } catch (\Throwable) {
            return null;
        }
        $critical = $this->criticalSecurityUpdate();
        if ($critical !== null) {
            $patches[$critical] = ['id' => $critical, 'applied' => false];
        }
        return array_values($patches);
    }

    /**
     * "SwagPlatformSecurity 4.0.19 (Shopware 6.7.17.1)" when the plugin's update check is critical, else null.
     */
    private function criticalSecurityUpdate(): ?string
    {
        $provider = $this->securityStatus;
        if ($provider === null || !method_exists($provider, 'getStatus')) {
            return null;
        }
        try {
            $status = $provider->getStatus();
        } catch (\Throwable) {
            return null;
        }
        $latest = $status->latestPluginVersion ?? null;
        $core = $status->latestCoreSecurityRelease ?? null;
        if (($status->level ?? 'none') !== 'critical' || !is_string($latest) || $latest === '') {
            return null;
        }
        return 'SwagPlatformSecurity ' . $latest . (is_string($core) && $core !== '' ? ' (Shopware ' . $core . ')' : '');
    }

    /**
     * The newest security plugin release in the installed major line (one line per Shopware minor),
     * from the feed the plugin's own update check reads. Null when the feed is unavailable.
     */
    private function latestSecurityPlugin(string $installed): ?string
    {
        $feed = $this->securityFeed;
        if ($feed === null || !method_exists($feed, 'getPluginReleases')) {
            return null;
        }
        try {
            $releases = $feed->getPluginReleases();
        } catch (\Throwable) {
            return null;
        }
        $line = explode('.', $installed)[0] . '.';
        $latest = null;
        foreach ($releases as $release) {
            if (is_string($release) && str_starts_with($release, $line)
                && ($latest === null || version_compare($release, $latest, '>'))) {
                $latest = $release;
            }
        }
        if ($latest === null) {
            return null;
        }
        return version_compare($latest, $installed, '>') ? $latest : $installed;
    }

    /**
     * Adds the version Composer would install to every package it manages, like the Magento
     * plugin does. Path packages (custom/plugins, static plugins) and plugins outside Composer
     * get none, so caredesk falls back to its own sources there. Packages come from the
     * project's own repositories in their order, so a package from a VCS repository is never
     * looked up at packages.shopware.com.
     *
     * @param list<array<string, mixed>> $components
     * @return list<array<string, mixed>>
     */
    private function withInstallableVersions(array $components): array
    {
        $managed = $this->composerManaged();
        if ($managed === []) {
            return $components;
        }
        $updates = $this->installableUpdates();
        if ($updates === null) {
            return $components;
        }
        foreach ($components as &$component) {
            $package = is_string($component['package'] ?? null) ? strtolower($component['package']) : null;
            if ($package === null || !isset($managed[$package]) || isset($component['latest'])) {
                continue;
            }
            $component['latest'] = $updates[$package] ?? ltrim((string) $component['version'], 'vV');
        }
        unset($component);
        return $components;
    }

    /**
     * Names of the installed Composer packages that come from a repository, not from a path.
     *
     * @return array<string, true>
     */
    private function composerManaged(): array
    {
        $path = $this->projectDir . '/vendor/composer/installed.json';
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        $managed = [];
        foreach (is_array($decoded) && isset($decoded['packages']) ? $decoded['packages'] : [] as $package) {
            if (!is_array($package) || !isset($package['name'])) {
                continue;
            }
            $dist = is_array($package['dist'] ?? null) ? ($package['dist']['type'] ?? null) : null;
            if ($dist === 'path') {
                continue;
            }
            $managed[strtolower((string) $package['name'])] = true;
        }
        return $managed;
    }

    /**
     * Versions this project's solver would install, keyed by package name. Packages missing
     * from the map stay on the installed version. Null means Composer could not be asked.
     *
     * @return array<string, string>|null
     */
    private function installableUpdates(): ?array
    {
        return $this->solverUpdates() ?? $this->outdatedUpdates();
    }

    /**
     * @return array<string, string>|null
     */
    private function solverUpdates(): ?array
    {
        $result = $this->composer('update --dry-run --no-interaction --no-ansi 2>&1');
        if ($result === null || $result['exit'] !== 0) {
            return null;
        }
        $output = $result['output'];
        if (!str_contains($output, 'Lock file operations:') && !str_contains($output, 'Nothing to modify in lock file')) {
            return null;
        }
        $versions = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^\s*-\s+Upgrading\s+(\S+)\s+\((.+)\s+=>\s+(.+)\)$/', $line, $match) !== 1) {
                continue;
            }
            $target = ltrim(trim($match[3]), 'vV');
            if ($target !== '') {
                $versions[strtolower($match[1])] = $target;
            }
        }
        return $versions;
    }

    /**
     * Fallback when the solver cannot run, e.g. with an exactly pinned shopware/core whose
     * dependencies are blocked by advisories. A newer major outside the installed version's
     * caret is not an installable update.
     *
     * @return array<string, string>|null
     */
    private function outdatedUpdates(): ?array
    {
        $result = $this->composer('outdated --all --format=json --no-interaction --no-ansi --no-plugins 2>/dev/null');
        if ($result === null || $result['exit'] !== 0) {
            return null;
        }
        $jsonStart = strpos($result['output'], '{');
        $decoded = json_decode($jsonStart === false ? '' : substr($result['output'], $jsonStart), true);
        $rows = is_array($decoded) && isset($decoded['installed']) && is_array($decoded['installed']) ? $decoded['installed'] : null;
        if ($rows === null) {
            return null;
        }
        $versions = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['name'])) {
                continue;
            }
            $status = (string) ($row['latest-status'] ?? '');
            if ($status === 'up-to-date' || $status === 'update-possible' || $status === 'cooldown') {
                continue;
            }
            $latest = isset($row['latest']) ? ltrim((string) $row['latest'], 'vV') : '';
            if ($latest !== '' && $latest !== '[none matched]') {
                $versions[strtolower((string) $row['name'])] = $latest;
            }
        }
        return $versions;
    }

    /**
     * Runs Composer in the project directory, at most three minutes.
     *
     * @return array{output: string, exit: int}|null
     */
    private function composer(string $arguments): ?array
    {
        $binary = $this->composerBinary();
        if ($binary === null || !function_exists('proc_open')) {
            return null;
        }
        $env = getenv();
        // Cron and PHP-FPM often run without HOME, which Composer needs for its cache.
        if (!isset($env['HOME']) && !isset($env['COMPOSER_HOME'])) {
            $env['COMPOSER_HOME'] = sys_get_temp_dir() . '/caredesk-composer';
        }
        $process = @proc_open(escapeshellarg($binary) . ' ' . $arguments, [1 => ['pipe', 'w']], $pipes, $this->projectDir, $env);
        if (!is_resource($process)) {
            return null;
        }
        stream_set_blocking($pipes[1], false);
        $output = '';
        $started = time();
        while (true) {
            $output .= (string) stream_get_contents($pipes[1]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (time() - $started > 180) {
                proc_terminate($process);
                fclose($pipes[1]);
                proc_close($process);
                return null;
            }
            usleep(200000);
        }
        $output .= (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        // proc_close() reports -1 once proc_get_status() has seen the exit; the status holds the code then.
        return ['output' => $output, 'exit' => $exit === -1 ? (int) ($status['exitcode'] ?? -1) : $exit];
    }

    private function composerBinary(): ?string
    {
        $candidates = [$this->projectDir . '/composer.phar'];
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '') {
                $candidates[] = rtrim($directory, '/') . '/composer';
            }
        }
        array_push($candidates, '/usr/local/bin/composer', '/usr/bin/composer', '/opt/homebrew/bin/composer');
        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private function domain(): ?string
    {
        try {
            $url = $this->connection->fetchOne('SELECT url FROM sales_channel_domain ORDER BY id ASC LIMIT 1');
        } catch (\Throwable) {
            return null;
        }
        if (!is_string($url) || $url === '') {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /**
     * @return list<array{kind: string, name: string, version: string, package: string|null, source: string, enabled: bool, latest?: string}>
     */
    private function plugins(): array
    {
        $components = [];
        $result = $this->pluginRepository->search(new Criteria(), Context::createDefaultContext());
        /** @var PluginEntity $plugin */
        foreach ($result as $plugin) {
            $package = method_exists($plugin, 'getComposerName') ? $plugin->getComposerName() : null;
            $component = [
                'kind' => 'module',
                'name' => $plugin->getName(),
                'version' => $plugin->getVersion() ?? '0.0.0',
                'package' => is_string($package) && $package !== '' ? $package : null,
                'source' => 'composer',
                'enabled' => $plugin->getActive(),
            ];
            if ($plugin->getName() === 'SwagPlatformSecurity') {
                $latest = $this->latestSecurityPlugin($component['version']);
                if ($latest !== null) {
                    $component['latest'] = $latest;
                }
            }
            $components[] = $component;
        }
        return $components;
    }

    /**
     * @return list<array{kind: string, name: string, version: string, package: string, source: string, enabled: bool}>
     */
    private function composerPackages(): array
    {
        $path = $this->projectDir . '/vendor/composer/installed.json';
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        $packages = is_array($decoded) && isset($decoded['packages']) ? $decoded['packages'] : [];
        $components = [];
        foreach ($packages as $package) {
            if (!is_array($package) || !isset($package['name'], $package['version'])) {
                continue;
            }
            $components[] = [
                'kind' => 'library',
                'name' => (string) $package['name'],
                'version' => ltrim((string) $package['version'], 'v'),
                'package' => (string) $package['name'],
                'source' => 'composer',
                'enabled' => true,
            ];
        }
        return $components;
    }

    /**
     * Git state of the installation, if it is a checkout: commit, branch, tag, commit date,
     * uncommitted changes and the remote without credentials. Without a .git directory a
     * REVISION file (Deployer, Capistrano) still gives the commit. Null when neither exists.
     */
    private function gitState($root)
    {
        $gitDir = null;
        $workTree = null;
        $dir = rtrim((string) $root, '/');
        for ($depth = 0; $depth < 4 && $dir !== '' && $gitDir === null; $depth++) {
            $candidate = $dir . '/.git';
            if (@is_dir($candidate)) {
                $gitDir = $candidate;
                $workTree = $dir;
            } elseif (@is_file($candidate)
                && preg_match('/^gitdir:\s*(.+)$/m', (string) @file_get_contents($candidate), $match)) {
                $target = trim($match[1]);
                $gitDir = $target[0] === '/' ? $target : $dir . '/' . $target;
                $workTree = $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        if ($gitDir === null) {
            $revision = @is_readable($root . '/REVISION') ? trim((string) @file_get_contents($root . '/REVISION')) : '';
            return preg_match('/^[0-9a-f]{7,40}$/i', $revision) ? ['commit' => strtolower($revision)] : null;
        }

        $state = [];
        $head = trim((string) @file_get_contents($gitDir . '/HEAD'));
        if (strpos($head, 'ref: ') === 0) {
            $ref = substr($head, 5);
            if (strpos($ref, 'refs/heads/') === 0) {
                $state['branch'] = substr($ref, 11);
            }
            $commit = $this->gitRef($gitDir, $ref);
        } else {
            $commit = $head;
        }
        if (is_string($commit) && preg_match('/^[0-9a-f]{40}$/i', $commit)) {
            $state['commit'] = strtolower($commit);
        }

        // The git binary adds what the files alone do not tell. Often missing on shop servers.
        $log = $this->gitRun($workTree, ['log', '-1', '--format=%H%x09%cI']);
        if ($log !== null && preg_match('/^([0-9a-f]{40})\t(\S+)/', $log, $match)) {
            $state['commit'] = $match[1];
            $state['committedAt'] = $match[2];
        }
        if (isset($state['commit'])) {
            $tag = $this->gitRun($workTree, ['describe', '--tags', '--exact-match', 'HEAD']);
            if ($tag !== null && $tag !== '') {
                $state['tag'] = substr($tag, 0, 120);
            }
            $status = $this->gitRun($workTree, ['status', '--porcelain', '--untracked-files=no']);
            if ($status !== null) {
                $state['dirty'] = $status !== '';
            }
        }
        $remote = $this->gitRemote($gitDir);
        if ($remote !== null) {
            $state['remote'] = $remote;
        }
        return isset($state['commit']) ? $state : null;
    }

    private function gitRef($gitDir, $ref)
    {
        // A worktree keeps its refs in the main repository named by commondir.
        $common = @is_file($gitDir . '/commondir') ? trim((string) @file_get_contents($gitDir . '/commondir')) : '';
        $dirs = [$gitDir];
        if ($common !== '') {
            $dirs[] = $common[0] === '/' ? $common : $gitDir . '/' . $common;
        }
        foreach ($dirs as $dir) {
            if (@is_file($dir . '/' . $ref)) {
                return trim((string) @file_get_contents($dir . '/' . $ref));
            }
            foreach ((array) @file($dir . '/packed-refs', FILE_IGNORE_NEW_LINES) as $line) {
                $parts = explode(' ', (string) $line, 2);
                if (count($parts) === 2 && $parts[1] === $ref) {
                    return $parts[0];
                }
            }
        }
        return null;
    }

    private function gitRemote($gitDir)
    {
        $common = @is_file($gitDir . '/commondir') ? trim((string) @file_get_contents($gitDir . '/commondir')) : '';
        $config = $common !== '' ? ($common[0] === '/' ? $common : $gitDir . '/' . $common) . '/config' : $gitDir . '/config';
        $section = '';
        foreach ((array) @file($config, FILE_IGNORE_NEW_LINES) as $line) {
            $line = trim((string) $line);
            if (preg_match('/^\[(.+)\]$/', $line, $match)) {
                $section = $match[1];
            } elseif ($section === 'remote "origin"' && preg_match('/^url\s*=\s*(.+)$/', $line, $match)) {
                // Never pass on credentials embedded in https://user:token@host/... URLs.
                $url = preg_replace('#^([a-z][a-z0-9+.-]*://)[^@/]+@#i', '$1', trim($match[1]));
                return substr((string) $url, 0, 300);
            }
        }
        return null;
    }

    /** Runs git with a 10 second limit; null when git is missing, disabled or fails. */
    private function gitRun($workTree, array $args)
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $command = 'git -c safe.directory=* -C ' . escapeshellarg($workTree);
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $deadline = microtime(true) + 10;
        while (true) {
            $output .= (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $output .= (string) stream_get_contents($pipes[1]);
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                return null;
            }
            usleep(20000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        return $status['exitcode'] === 0 ? trim($output) : null;
    }

    /**
     * Distribution and version from /etc/os-release, e.g. "Ubuntu 22.04.4" or "Debian GNU/Linux 12.5".
     * In a container this is the image, not the host. Null when nothing is readable.
     */
    private function operatingSystem(): ?string
    {
        $release = [];
        if (@is_readable('/etc/os-release')) {
            foreach ((array) @file('/etc/os-release', FILE_IGNORE_NEW_LINES) as $line) {
                if (preg_match('/^([A-Z_]+)=(.*)$/', (string) $line, $match)) {
                    $release[$match[1]] = trim($match[2], " \t\"'");
                }
            }
        }
        $name = isset($release['NAME']) ? $release['NAME'] : '';
        if ($name !== '') {
            $version = isset($release['VERSION_ID']) ? $release['VERSION_ID'] : '';
            // VERSION carries the point release on Ubuntu ("22.04.4 LTS"), debian_version on Debian.
            if (isset($release['VERSION']) && preg_match('/^\d+(\.\d+)+/', $release['VERSION'], $match)
                && strpos($match[0], $version) === 0) {
                $version = $match[0];
            }
            if (isset($release['ID']) && $release['ID'] === 'debian' && @is_readable('/etc/debian_version')) {
                $point = trim((string) @file_get_contents('/etc/debian_version'));
                if (preg_match('/^\d+(\.\d+)*$/', $point)) {
                    $version = $point;
                }
            }
            return substr(trim($name . ' ' . $version), 0, 80);
        }
        $family = defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY : PHP_OS;
        if ($family !== 'Linux' && function_exists('php_uname')) {
            return substr(trim($family . ' ' . php_uname('r')), 0, 80);
        }
        return null;
    }

    private function kernel(): ?string
    {
        if (!function_exists('php_uname')) {
            return null;
        }
        $release = trim((string) @php_uname('r'));
        return $release === '' ? null : substr($release, 0, 80);
    }

    /**
     * @return array{mysql?: string, mariadb?: string}
     */
    private function databaseVersion(): array
    {
        try {
            $version = (string) $this->connection->fetchOne('SELECT VERSION()');
        } catch (\Throwable) {
            return [];
        }
        if (stripos($version, 'mariadb') !== false) {
            return ['mariadb' => $version];
        }
        return $version === '' ? [] : ['mysql' => $version];
    }
}
