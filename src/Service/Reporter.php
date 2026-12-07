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
        private readonly string $projectDir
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
        return (string) $response;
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
            'components' => array_merge($plugins, $libraries),
        ];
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
     * @return list<array{kind: string, name: string, version: string, package: string|null, source: string, enabled: bool}>
     */
    private function plugins(): array
    {
        $components = [];
        $result = $this->pluginRepository->search(new Criteria(), Context::createDefaultContext());
        /** @var PluginEntity $plugin */
        foreach ($result as $plugin) {
            $package = method_exists($plugin, 'getComposerName') ? $plugin->getComposerName() : null;
            $components[] = [
                'kind' => 'module',
                'name' => $plugin->getName(),
                'version' => $plugin->getVersion() ?? '0.0.0',
                'package' => is_string($package) && $package !== '' ? $package : null,
                'source' => 'composer',
                'enabled' => $plugin->getActive(),
            ];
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
