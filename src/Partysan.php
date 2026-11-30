<?php

namespace Blemli\Partysan;

use Blemli\Partysan\Audit\AuditScanner;
use Blemli\Partysan\Audit\Scanners\ComposerScanner;
use Blemli\Partysan\Audit\Scanners\DockerScanner;
use Blemli\Partysan\Audit\Scanners\EndOfLifeScanner;
use Blemli\Partysan\Audit\Scanners\NodeScanner;
use Blemli\Partysan\Rename\Plugins\ClearCachesPlugin;
use Blemli\Partysan\Rename\Plugins\ComposePlugin;
use Blemli\Partysan\Rename\Plugins\ComposerPlugin;
use Blemli\Partysan\Rename\Plugins\DirectoryPlugin;
use Blemli\Partysan\Rename\Plugins\EnvFilesPlugin;
use Blemli\Partysan\Rename\Plugins\ForgePlugin;
use Blemli\Partysan\Rename\Plugins\GitHubPlugin;
use Blemli\Partysan\Rename\Plugins\HerdPlugin;
use Blemli\Partysan\Rename\Plugins\IdePlugin;
use Blemli\Partysan\Rename\Plugins\KamalPlugin;
use Blemli\Partysan\Rename\Plugins\NamespacePlugin;
use Blemli\Partysan\Rename\Plugins\OnePasswordPlugin;
use Blemli\Partysan\Rename\Plugins\ReadmePlugin;
use Blemli\Partysan\Rename\Plugins\ResidualScanPlugin;
use Blemli\Partysan\Rename\RenamePlugin;

class Partysan
{
    /** @var list<class-string<RenamePlugin>> */
    public const RENAME_PLUGINS = [
        EnvFilesPlugin::class,
        ComposerPlugin::class,
        ReadmePlugin::class,
        NamespacePlugin::class,
        KamalPlugin::class,
        ComposePlugin::class,
        OnePasswordPlugin::class,
        ForgePlugin::class,
        IdePlugin::class,
        GitHubPlugin::class,
        ResidualScanPlugin::class,
        ClearCachesPlugin::class,
        DirectoryPlugin::class,
        HerdPlugin::class,
    ];

    /** @var list<class-string<AuditScanner>> */
    public const AUDIT_SCANNERS = [
        ComposerScanner::class,
        NodeScanner::class,
        DockerScanner::class,
        EndOfLifeScanner::class,
    ];

    /** @var list<class-string<RenamePlugin>|RenamePlugin> */
    protected array $renamePlugins = [];

    /** @var list<class-string<AuditScanner>|AuditScanner> */
    protected array $auditScanners = [];

    /**
     * Register additional audit scanners, e.g. from another package's service provider.
     *
     * @param  class-string<AuditScanner>|AuditScanner  ...$scanners
     */
    public function auditScanner(string|AuditScanner ...$scanners): static
    {
        foreach ($scanners as $scanner) {
            $this->auditScanners[] = $scanner;
        }

        return $this;
    }

    /**
     * Built-in scanners, plus those from config('partysan.audit.scanners') and
     * auditScanner(), instantiated in registration order. A later scanner
     * with the same key replaces an earlier one.
     *
     * @return list<AuditScanner>
     */
    public function auditScanners(): array
    {
        $configured = config('partysan.audit.scanners', []);

        $all = array_merge(self::AUDIT_SCANNERS, is_array($configured) ? $configured : [], $this->auditScanners);
        $scanners = [];

        foreach ($all as $scanner) {
            $instance = is_string($scanner) ? app($scanner) : $scanner;

            if (! $instance instanceof AuditScanner) {
                throw new \InvalidArgumentException(sprintf('[%s] is not an audit scanner.', is_string($scanner) ? $scanner : get_debug_type($scanner)));
            }

            $scanners[$instance->key()] = $instance;
        }

        return array_values($scanners);
    }

    /**
     * Register additional rename plugins, e.g. from another package's service provider.
     *
     * @param  class-string<RenamePlugin>|RenamePlugin  ...$plugins
     */
    public function renamePlugin(string|RenamePlugin ...$plugins): static
    {
        foreach ($plugins as $plugin) {
            $this->renamePlugins[] = $plugin;
        }

        return $this;
    }

    /**
     * Built-in plugins, plus those from config('partysan.rename.plugins') and
     * renamePlugin(), instantiated and sorted by order.
     *
     * @return list<RenamePlugin>
     */
    public function renamePlugins(): array
    {
        $configured = config('partysan.rename.plugins', []);

        $all = array_merge(self::RENAME_PLUGINS, is_array($configured) ? $configured : [], $this->renamePlugins);
        $plugins = [];

        foreach ($all as $plugin) {
            $instance = is_string($plugin) ? app($plugin) : $plugin;

            if (! $instance instanceof RenamePlugin) {
                throw new \InvalidArgumentException(sprintf('[%s] is not a rename plugin.', is_string($plugin) ? $plugin : get_debug_type($plugin)));
            }

            $plugins[$instance->key()] = $instance;
        }

        $plugins = array_values($plugins);

        usort($plugins, fn (RenamePlugin $a, RenamePlugin $b) => $a->order() <=> $b->order());

        return $plugins;
    }
}
