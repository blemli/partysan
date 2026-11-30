<?php

namespace Blemli\Partysan\Audit\Scanners;

use Blemli\Partysan\Audit\AuditContext;
use Blemli\Partysan\Audit\AuditException;
use Blemli\Partysan\Audit\AuditScanner;
use Blemli\Partysan\Audit\Finding;
use Blemli\Partysan\Audit\Severity;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\Finder;

/**
 * Docker images the project builds on or runs next to: the base images of
 * every Dockerfile, the images of compose services and of kamal accessories,
 * plus config('partysan.audit.docker.images'). Scanned with trivy, grype or
 * docker scout, whichever is installed.
 */
class DockerScanner implements AuditScanner
{
    /** @var array<string, list<string>> scanner => command proving it is installed */
    public const SCANNERS = [
        'trivy' => ['trivy', '--version'],
        'grype' => ['grype', 'version'],
        'scout' => ['docker', 'scout', 'version'],
    ];

    /**
     * [registry[:port]/]name[/name...][:tag][@algorithm:digest]
     */
    public const REFERENCE = '~^(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::\d+)?/)?[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*(?:/[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*)*(?::[A-Za-z0-9_][A-Za-z0-9_.-]{0,127})?(?:@[a-z0-9]+:[a-f0-9]{32,})?$~';

    /**
     * Prefixes grype reads as "where to load from" rather than as an image
     * name; `file:1` is a legal image reference and a local file to grype.
     */
    public const GRYPE_SCHEMES = '/^(?:dir|file|docker|docker-archive|oci-archive|oci-dir|singularity|podman|containerd|registry|sbom|purl):/';

    public function key(): string
    {
        return 'docker';
    }

    public function applies(AuditContext $context): bool
    {
        return $this->configuredImages() !== []
            || $this->dockerfiles($context) !== []
            || $this->yamlFiles($context) !== [];
    }

    public function scan(AuditContext $context): array
    {
        $images = $this->images($context);

        if ($images === []) {
            return [];
        }

        $scanner = $this->scanner($context, count($images));
        $total = count($images);
        $reports = $this->reports($context, $scanner, $images, 0, $total);

        // docker scout exports the local copy of an image first, which fails
        // when that copy is incomplete; the registry still has all of it.
        if ($scanner === 'scout' && $retry = array_keys(array_filter($reports, fn ($report) => $report instanceof AuditException))) {
            $reports = array_replace($reports, $this->reports($context, 'scout', $retry, $total - count($retry), $total, 'registry://'));
        }

        $findings = [];

        foreach ($images as $image) {
            $report = $reports[$image];

            if ($report instanceof AuditException) {
                // One image that cannot be pulled must not hide the others.
                $context->fail("docker: could not scan [{$image}]: {$report->getMessage()}");

                continue;
            }

            $found = match ($scanner) {
                'trivy' => $this->trivy($image, $report),
                'grype' => $this->grype($image, $report),
                'scout' => $this->scout($image, $report),
            };

            foreach ($found as $finding) {
                $findings[$finding->source.'|'.$finding->package.'|'.$finding->version.'|'.$finding->id] ??= $finding;
            }
        }

        return array_values($findings);
    }

    /**
     * Scan the images side by side and decode what the scanner printed.
     *
     * @param  'trivy'|'grype'|'scout'  $scanner
     * @param  list<string>  $images
     * @return array<string, array<array-key, mixed>|AuditException>
     */
    protected function reports(AuditContext $context, string $scanner, array $images, int $done, int $total, string $source = 'image://'): array
    {
        $commands = [];

        foreach ($images as $image) {
            $commands[$image] = match ($scanner) {
                'trivy' => ['trivy', 'image', '--quiet', '--scanners', 'vuln', '--format', 'json', $image],
                // Name the source explicitly when the image name itself looks like one.
                'grype' => ['grype', preg_match(self::GRYPE_SCHEMES, $image) === 1 ? "registry:{$image}" : $image, '--output', 'json', '--quiet'],
                // image:// is scout's default source (local copy, else registry),
                // spelled out so that no part of the name can be taken for
                // another one (fs://, archive://, sbom://).
                'scout' => ['docker', 'scout', 'cves', '--format', 'sarif', $source.$image],
            };
        }

        $results = $context->concurrently(
            $commands,
            (int) config('partysan.audit.docker.concurrency', 4),
            fn (array $finished, array $running) => $context->progress(
                $done + count($finished),
                $total,
                $running === [] ? '' : ($source === 'registry://' ? 'retrying from the registry: ' : 'scanning ').implode(', ', $running),
            ),
        );

        $reports = [];

        foreach ($results as $image => $result) {
            if ($result instanceof AuditException) {
                $reports[$image] = $result;

                continue;
            }

            $reports[$image] = AuditContext::decode($result->output())
                ?? new AuditException($context->describeFailure($commands[$image], $result));
        }

        return $reports;
    }

    /**
     * @return 'trivy'|'grype'|'scout'
     */
    protected function scanner(AuditContext $context, int $images): string
    {
        $preferred = config('partysan.audit.docker.scanner');

        if (is_string($preferred) && $preferred !== '') {
            $preferred = strtolower($preferred) === 'docker scout' ? 'scout' : strtolower($preferred);

            if (! isset(self::SCANNERS[$preferred])) {
                throw new AuditException("Unknown image scanner [{$preferred}]. Supported: ".implode(', ', array_keys(self::SCANNERS)).'.');
            }

            if (! $context->available(self::SCANNERS[$preferred])) {
                throw new AuditException("The configured image scanner [{$preferred}] is not installed.");
            }

            return $preferred;
        }

        foreach (self::SCANNERS as $scanner => $probe) {
            if ($context->available($probe)) {
                return $scanner;
            }
        }

        throw new AuditException("Found {$images} docker image(s) but no image scanner. Install trivy, grype or docker scout, or skip them with --without=docker.");
    }

    /**
     * @param  array<array-key, mixed>  $report
     * @return list<Finding>
     */
    protected function trivy(string $image, array $report): array
    {
        $findings = [];

        foreach ((array) ($report['Results'] ?? []) as $result) {
            foreach ((array) ($result['Vulnerabilities'] ?? []) as $vulnerability) {
                $findings[] = new Finding(
                    source: "docker {$image}",
                    package: (string) ($vulnerability['PkgName'] ?? 'unknown'),
                    id: (string) ($vulnerability['VulnerabilityID'] ?? 'unknown'),
                    severity: Severity::parse($vulnerability['Severity'] ?? null),
                    title: (string) ($vulnerability['Title'] ?? ''),
                    version: isset($vulnerability['InstalledVersion']) ? (string) $vulnerability['InstalledVersion'] : null,
                    fixedIn: ($vulnerability['FixedVersion'] ?? '') !== '' ? (string) $vulnerability['FixedVersion'] : null,
                    url: is_string($vulnerability['PrimaryURL'] ?? null) ? $vulnerability['PrimaryURL'] : null,
                );
            }
        }

        return $findings;
    }

    /**
     * @param  array<array-key, mixed>  $report
     * @return list<Finding>
     */
    protected function grype(string $image, array $report): array
    {
        $findings = [];

        foreach ((array) ($report['matches'] ?? []) as $match) {
            $vulnerability = (array) ($match['vulnerability'] ?? []);
            $artifact = (array) ($match['artifact'] ?? []);
            $fixes = array_filter((array) ($vulnerability['fix']['versions'] ?? []), 'is_string');

            $findings[] = new Finding(
                source: "docker {$image}",
                package: (string) ($artifact['name'] ?? 'unknown'),
                id: (string) ($vulnerability['id'] ?? 'unknown'),
                severity: Severity::parse($vulnerability['severity'] ?? null),
                title: (string) strtok((string) ($vulnerability['description'] ?? ''), "\n"),
                version: isset($artifact['version']) ? (string) $artifact['version'] : null,
                fixedIn: $fixes === [] ? null : implode(', ', $fixes),
                url: is_string($vulnerability['dataSource'] ?? null) ? $vulnerability['dataSource'] : null,
            );
        }

        return $findings;
    }

    /**
     * @param  array<array-key, mixed>  $report
     * @return list<Finding>
     */
    protected function scout(string $image, array $report): array
    {
        $findings = [];

        foreach ((array) ($report['runs'] ?? []) as $run) {
            foreach ((array) ($run['tool']['driver']['rules'] ?? []) as $rule) {
                $properties = (array) ($rule['properties'] ?? []);
                $id = (string) ($rule['id'] ?? 'unknown');
                $title = (string) preg_replace('/^'.preg_quote($id, '/').':?\s*/', '', (string) ($rule['shortDescription']['text'] ?? ''));

                foreach ((array) ($properties['purls'] ?? ['']) as $purl) {
                    [$package, $version] = $this->parsePurl((string) $purl);

                    $findings[] = new Finding(
                        source: "docker {$image}",
                        package: $package,
                        id: $id,
                        severity: Severity::parse($properties['cvssV3_severity'] ?? ($properties['tags'][0] ?? null)),
                        title: $title,
                        version: $version,
                        fixedIn: ($properties['fixed_version'] ?? '') !== '' && $properties['fixed_version'] !== 'not fixed' ? (string) $properties['fixed_version'] : null,
                        url: is_string($rule['helpUri'] ?? null) ? $rule['helpUri'] : null,
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * pkg:apk/alpine/curl@7.80.0-r1?os_name=alpine => [curl, 7.80.0-r1]
     * pkg:npm/%40scope/name@1.0.0 => [@scope/name, 1.0.0]
     *
     * @return array{string, string|null}
     */
    protected function parsePurl(string $purl): array
    {
        // For OS packages the namespace is just the distribution; for
        // everything else (npm scopes, go modules) it is part of the name.
        $coordinates = (string) strtok(preg_replace('/^pkg:(?:(?:apk|deb|rpm)\/[^\/]+|[^\/]+)\//', '', $purl) ?? $purl, '?#');
        $at = strrpos($coordinates, '@');

        $name = rawurldecode($at === false ? $coordinates : substr($coordinates, 0, $at));
        $version = $at === false ? null : rawurldecode(substr($coordinates, $at + 1));

        return [$name === '' ? 'unknown' : $name, $version];
    }

    /**
     * @return list<string>
     */
    public function images(AuditContext $context): array
    {
        $images = $this->configuredImages();

        foreach ($this->dockerfiles($context) as $file) {
            $images = array_merge($images, $this->dockerfileImages($context, $file));
        }

        foreach ($this->yamlFiles($context) as $file) {
            $images = array_merge($images, $this->yamlImages($context, $file));
        }

        $valid = [];

        // Image names come from files in the audited directory and end up as
        // an argument of the scanner, so only a plain image reference passes:
        // no options ("-..."), no paths and no source schemes ("dir:/", "fs://").
        foreach (array_unique($images) as $image) {
            if (preg_match(self::REFERENCE, $image) === 1) {
                $valid[] = $image;
            } else {
                $context->note("docker: skipped [{$image}]: not a valid image reference.");
            }
        }

        return $valid;
    }

    /** @return list<string> */
    protected function configuredImages(): array
    {
        return array_values(array_filter((array) config('partysan.audit.docker.images', []), fn ($image) => is_string($image) && $image !== ''));
    }

    /** @return list<string> */
    protected function dockerfiles(AuditContext $context): array
    {
        $finder = Finder::create()
            ->files()
            ->in($context->basePath)
            ->depth('< 4')
            ->ignoreDotFiles(false)
            ->ignoreVCS(true)
            ->ignoreUnreadableDirs()
            ->exclude(['vendor', 'node_modules', 'storage'])
            ->name(['Dockerfile', 'Dockerfile.*', '*.Dockerfile', 'Containerfile', 'Containerfile.*'])
            ->notName(['*.dockerignore'])
            ->sortByName();

        $files = [];

        foreach ($finder as $file) {
            // A directory with its own .git (a worktree, a submodule, a nested
            // clone) is another checkout, not part of this project.
            $directory = $file->getRelativePath();
            $nested = false;

            while ($directory !== '' && $directory !== '.') {
                if (file_exists($context->path($directory.'/.git'))) {
                    $nested = true;

                    break;
                }

                $directory = dirname($directory);
            }

            if (! $nested) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Compose files in the project root and the kamal deploy config(s).
     *
     * @return list<string>
     */
    protected function yamlFiles(AuditContext $context): array
    {
        $kamal = (string) config('partysan.kamal.config', 'config/deploy.yml');
        $kamal = preg_replace('/\.ya?ml$/', '', $kamal) ?? $kamal;

        $files = [];

        foreach (['compose*.yml', 'compose*.yaml', 'docker-compose*.yml', 'docker-compose*.yaml', "{$kamal}*.yml", "{$kamal}*.yaml"] as $pattern) {
            $files = array_merge($files, File::glob($context->path($pattern)) ?: []);
        }

        return array_values(array_unique(array_filter($files, fn ($file) => File::isFile($file))));
    }

    /**
     * Base images of every build stage, with ARG defaults filled in.
     *
     * @return list<string>
     */
    protected function dockerfileImages(AuditContext $context, string $file): array
    {
        $contents = (string) preg_replace('/\\\\\R\s*/', ' ', File::get($file));
        $arguments = [];
        $stages = [];
        $images = [];

        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if (preg_match('/^\s*ARG\s+([A-Za-z_][A-Za-z0-9_]*)=(\S+)/i', $line, $match) === 1) {
                $arguments[$match[1]] = trim($match[2], '"\'');

                continue;
            }

            if (preg_match('/^\s*FROM\s+(?:--\S+\s+)*(\S+)(?:\s+AS\s+(\S+))?/i', $line, $match) !== 1) {
                continue;
            }

            $image = $this->resolve($match[1], $arguments);

            // `FROM build AS runtime` refers to an earlier stage, `scratch` is empty.
            $internal = $image === 'scratch' || in_array(strtolower((string) $image), $stages, true);

            if (isset($match[2])) {
                $stages[] = strtolower($match[2]);
            }

            if ($internal) {
                continue;
            }

            if ($image === null) {
                $context->note("docker: skipped [{$match[1]}] in {$this->relative($context, $file)}: it depends on a build argument without a default.");

                continue;
            }

            $images[] = $image;
        }

        return $images;
    }

    /**
     * `image:` entries of a compose or kamal file. Skipped: top-level entries
     * (kamal's own app image) and services that also have a `build:`, both of
     * which are built from a Dockerfile whose base images are scanned instead.
     *
     * @return list<string>
     */
    protected function yamlImages(AuditContext $context, string $file): array
    {
        $lines = preg_split('/\R/', File::get($file)) ?: [];
        $images = [];

        foreach ($lines as $index => $line) {
            if (preg_match('/^(\s+)image:\s*(.+?)\s*$/', $line, $match) !== 1) {
                continue;
            }

            $indent = strlen($match[1]);

            if ($this->hasSibling($lines, $index, $indent, 'build')) {
                continue;
            }

            $raw = trim((string) preg_replace('/\s+#.*$/', '', $match[2]), '"\'');
            $image = $this->resolve($raw, []);

            if ($image === null || str_contains($image, '<%')) {
                $context->note("docker: skipped [{$raw}] in {$this->relative($context, $file)}: it depends on a variable without a default.");

                continue;
            }

            $images[] = $image;
        }

        return $images;
    }

    /**
     * @param  list<string>  $lines
     */
    protected function hasSibling(array $lines, int $index, int $indent, string $key): bool
    {
        foreach ([-1, 1] as $direction) {
            for ($i = $index + $direction; isset($lines[$i]); $i += $direction) {
                $line = $lines[$i];

                if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                    continue;
                }

                $current = strlen($line) - strlen(ltrim($line));

                if ($current < $indent) {
                    break;
                }

                if ($current === $indent && preg_match('/^\s*'.preg_quote($key, '/').':/', $line) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Fill in ${VAR}, $VAR and ${VAR:-default}; null when a variable stays unknown.
     *
     * @param  array<string, string>  $variables
     */
    protected function resolve(string $value, array $variables): ?string
    {
        $unresolved = false;

        // PREG_UNMATCHED_AS_NULL keeps every group present, whichever branch matched.
        $resolved = preg_replace_callback(
            '/\$\{([A-Za-z_][A-Za-z0-9_]*)(?::?-([^}]*))?\}|\$([A-Za-z_][A-Za-z0-9_]*)/',
            function (array $match) use ($variables, &$unresolved) {
                $name = $match[1] ?? $match[3] ?? '';
                $default = $match[2] ?? '';
                $value = $variables[$name] ?? ($default !== '' ? $default : null);

                if ($value === null) {
                    $unresolved = true;

                    return '';
                }

                return $value;
            },
            $value,
            flags: PREG_UNMATCHED_AS_NULL,
        );

        return $unresolved || ! is_string($resolved) || $resolved === '' ? null : $resolved;
    }

    protected function relative(AuditContext $context, string $file): string
    {
        return ltrim(str_replace($context->basePath, '', $file), '/\\');
    }
}
