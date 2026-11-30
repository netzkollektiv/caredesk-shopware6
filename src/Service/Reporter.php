<?php

declare(strict_types=1);

namespace Up2Date\Shopware6\Service;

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
        if (!$this->config->getBool('Up2Date.config.enabled')) {
            return 'deaktiviert';
        }
        $endpoint = trim((string) $this->config->get('Up2Date.config.endpoint'));
        $token = trim((string) $this->config->get('Up2Date.config.token'));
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
            throw new \RuntimeException('up2date antwortete mit ' . $status . ' ' . $response);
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

        return [
            'system' => [
                'type' => 'shopware6',
                'version' => ltrim($version, 'v'),
                'edition' => null,
            ],
            'platform' => array_filter([
                'php' => PHP_VERSION,
                'mysql' => $database['mysql'] ?? null,
                'mariadb' => $database['mariadb'] ?? null,
            ]),
            'components' => array_merge($plugins, $libraries),
        ];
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
