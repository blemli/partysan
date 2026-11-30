<?php

use Blemli\Partysan\Audit\AuditContext;
use Blemli\Partysan\Audit\Scanners\DockerScanner;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->originalBasePath = base_path();
    $this->project = sys_get_temp_dir().'/partysan-audit-'.uniqid();

    File::ensureDirectoryExists($this->project);
    $this->app->setBasePath($this->project);

    Process::preventStrayProcesses();

    // The end-of-life scanner always applies; by default it knows no product.
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([], 404)]);
});

function releases(array $products): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(function ($request) use ($products) {
        $product = basename($request->url(), '.json');

        return isset($products[$product]) ? Http::response($products[$product]) : Http::response([], 404);
    });
}

afterEach(function () {
    $this->app->setBasePath($this->originalBasePath);
    File::deleteDirectory($this->project);
});

function composerProject(string $root): void
{
    File::put("{$root}/composer.json", '{}');
    File::put("{$root}/composer.lock", json_encode([
        'packages' => [['name' => 'vendor/http', 'version' => 'v5.4.0']],
        'packages-dev' => [['name' => 'vendor/templates', 'version' => '3.0.0']],
    ]));
}

function composerReport(): string
{
    return json_encode([
        'advisories' => [
            'vendor/http' => [[
                'advisoryId' => 'PKSA-1111',
                'packageName' => 'vendor/http',
                'title' => 'CVE-2026-0001: Host header injection',
                'cve' => 'CVE-2026-0001',
                'link' => 'https://example.com/cve-2026-0001',
                'severity' => 'critical',
            ]],
            'vendor/templates' => [[
                'advisoryId' => 'PKSA-2222',
                'packageName' => 'vendor/templates',
                'title' => 'Sandbox bypass',
                'cve' => null,
                'link' => 'https://example.com/pksa-2222',
                'severity' => null,
            ]],
        ],
        'abandoned' => [],
    ]);
}

function npmReport(): string
{
    return json_encode([
        'auditReportVersion' => 2,
        'vulnerabilities' => [
            'parser' => [
                'name' => 'parser',
                'severity' => 'critical',
                'via' => [
                    ['source' => 1, 'name' => 'parser', 'title' => 'Prototype pollution', 'url' => 'https://github.com/advisories/GHSA-aaaa-bbbb-cccc', 'severity' => 'moderate', 'range' => '<1.2.3'],
                    ['source' => 2, 'name' => 'parser', 'title' => 'Remote code execution', 'url' => 'https://github.com/advisories/GHSA-dddd-eeee-ffff', 'severity' => 'critical', 'range' => '<1.2.6'],
                ],
                'nodes' => ['node_modules/parser'],
                'fixAvailable' => ['name' => 'parser', 'version' => '1.2.8', 'isSemVerMajor' => false],
            ],
            'bundler' => [
                'name' => 'bundler',
                'severity' => 'critical',
                'via' => ['parser'],
                'nodes' => ['node_modules/bundler'],
                'fixAvailable' => true,
            ],
        ],
    ]);
}

it('reports composer advisories with the locked version and fails', function () {
    composerProject($this->project);
    Process::fake(['*composer*audit*' => Process::result(composerReport(), exitCode: 1)]);

    $this->artisan('audit')
        ->expectsOutputToContain('CVE-2026-0001')
        ->expectsOutputToContain('PKSA-2222')
        ->expectsOutputToContain('Found 2 issues (1 critical, 1 unknown)')
        ->assertFailed();

    Process::assertRan(fn ($process) => $process->command === ['composer', 'audit', '--format=json', '--no-interaction', '--no-plugins', '--no-scripts', '--locked']);
});

it('passes when nothing is found', function () {
    composerProject($this->project);
    Process::fake(['*composer*audit*' => Process::result('{"advisories":[],"abandoned":[]}')]);

    $this->artisan('audit')
        ->expectsOutputToContain('No known vulnerabilities or end-of-life runtimes found')
        ->assertSuccessful();
});

it('only shows critical vulnerabilities with --critical', function () {
    composerProject($this->project);
    File::put("{$this->project}/package.json", '{}');
    File::put("{$this->project}/package-lock.json", json_encode(['packages' => ['node_modules/parser' => ['version' => '1.2.0']]]));

    Process::fake([
        '*composer*audit*' => Process::result(composerReport(), exitCode: 1),
        '*npm*audit*' => Process::result(npmReport(), exitCode: 1),
        '*node*--version*' => Process::result('v22.1.0'),
    ]);

    Artisan::call('audit', ['--critical' => true, '--json' => true]);
    $result = json_decode(Artisan::output(), true);

    expect(array_column($result['findings'], 'id'))->toBe(['CVE-2026-0001', 'GHSA-dddd-eeee-ffff'])
        ->and($result['summary']['critical'])->toBe(2)
        ->and($result['hidden'])->toBe(2);
});

it('passes with --critical when nothing critical is found', function () {
    composerProject($this->project);
    Process::fake(['*composer*audit*' => Process::result(json_encode([
        'advisories' => ['vendor/http' => [['advisoryId' => 'PKSA-1', 'packageName' => 'vendor/http', 'title' => 'Minor leak', 'cve' => 'CVE-2026-0002', 'severity' => 'medium']]],
    ]), exitCode: 1)]);

    $this->artisan('audit', ['--critical' => true])
        ->expectsOutputToContain('1 below [critical] not shown')
        ->assertSuccessful();
});

it('filters by --severity', function () {
    composerProject($this->project);
    File::put("{$this->project}/package.json", '{}');
    File::put("{$this->project}/package-lock.json", '{}');

    Process::fake([
        '*composer*audit*' => Process::result(composerReport(), exitCode: 1),
        '*npm*audit*' => Process::result(npmReport(), exitCode: 1),
        '*node*--version*' => Process::result('v22.1.0'),
    ]);

    Artisan::call('audit', ['--severity' => 'moderate', '--json' => true]);

    expect(array_column(json_decode(Artisan::output(), true)['findings'], 'id'))
        ->toBe(['CVE-2026-0001', 'GHSA-dddd-eeee-ffff', 'GHSA-aaaa-bbbb-cccc']);
});

it('rejects an invalid severity', function () {
    Process::fake();

    $this->artisan('audit', ['--severity' => 'scary'])
        ->expectsOutputToContain('Invalid severity [scary]')
        ->assertFailed();
});

it('audits npm packages with installed and fixed versions', function () {
    File::put("{$this->project}/package.json", '{}');
    File::put("{$this->project}/package-lock.json", json_encode(['packages' => ['node_modules/parser' => ['version' => '1.2.0']]]));
    Process::fake(['*npm*audit*' => Process::result(npmReport(), exitCode: 1), '*node*--version*' => Process::result('v22.1.0')]);

    Artisan::call('audit', ['--json' => true, '--no-dev' => true]);
    $findings = json_decode(Artisan::output(), true)['findings'];

    expect($findings)->toHaveCount(2)
        ->and($findings[0])->toMatchArray(['source' => 'npm', 'package' => 'parser', 'version' => '1.2.0', 'fixed_in' => '1.2.8', 'severity' => 'critical']);

    Process::assertRan(fn ($process) => $process->command === ['npm', 'audit', '--json', '--omit=dev']);
});

it('uses the package manager that owns the lockfile', function () {
    File::put("{$this->project}/package.json", '{}');
    File::put("{$this->project}/pnpm-lock.yaml", '');

    Process::fake(['*node*--version*' => Process::result('v22.1.0'), '*pnpm*audit*' => Process::result(json_encode([
        'advisories' => ['7' => [
            'module_name' => 'parser',
            'severity' => 'high',
            'title' => 'Remote code execution',
            'url' => 'https://github.com/advisories/GHSA-dddd-eeee-ffff',
            'cves' => ['CVE-2026-0003'],
            'patched_versions' => '>=1.2.6',
            'findings' => [['version' => '1.2.0', 'paths' => ['parser']]],
        ]],
    ]), exitCode: 1)]);

    Artisan::call('audit', ['--json' => true]);

    expect(json_decode(Artisan::output(), true)['findings'][0])
        ->toMatchArray(['source' => 'pnpm', 'id' => 'CVE-2026-0003', 'version' => '1.2.0', 'fixed_in' => '>=1.2.6', 'severity' => 'high']);
});

it('notes a package.json without a lockfile instead of failing', function () {
    File::put("{$this->project}/package.json", '{}');
    Process::fake();

    $this->artisan('audit', ['--without' => 'eol'])
        ->expectsOutputToContain('has no lockfile')
        ->assertSuccessful();

    Process::assertNothingRan();
});

it('fails with a clear message when a tool is missing', function () {
    composerProject($this->project);
    Process::fake(['*composer*audit*' => Process::result(errorOutput: 'sh: composer: command not found', exitCode: 127)]);

    $this->artisan('audit')
        ->expectsOutputToContain('[composer] is not installed')
        ->assertFailed();
});

it('fails when a tool does not answer with a report', function () {
    composerProject($this->project);
    Process::fake(['*composer*audit*' => Process::result(errorOutput: 'curl error 6 while downloading the advisories', exitCode: 2)]);

    $this->artisan('audit')
        ->expectsOutputToContain('curl error 6')
        ->assertFailed();
});

it('collects images from dockerfiles, compose files and the deploy config', function () {
    File::put("{$this->project}/Dockerfile", <<<'DOCKER'
        ARG PHP_VERSION=8.4
        ARG REGISTRY
        FROM --platform=linux/amd64 php:${PHP_VERSION}-fpm AS base
        FROM node:22-alpine AS assets
        FROM base AS runtime
        FROM ${REGISTRY}/tools:1
        FROM scratch
        DOCKER);

    File::put("{$this->project}/compose.yaml", <<<'YAML'
        services:
          app:
            build: .
            image: myapp:latest
          db:
            image: "mysql:8.4" # pinned
          cache:
            image: redis:${REDIS_TAG:-7}
          search:
            image: search:${SEARCH_TAG}
        YAML);

    File::ensureDirectoryExists("{$this->project}/config");
    File::put("{$this->project}/config/deploy.yml", <<<'YAML'
        service: myapp
        image: vendor/myapp
        accessories:
          queue:
            image: valkey/valkey:8
        YAML);

    $context = new AuditContext($this->project);

    expect((new DockerScanner)->images($context))->toBe(['php:8.4-fpm', 'node:22-alpine', 'mysql:8.4', 'redis:7', 'valkey/valkey:8'])
        ->and($context->notes())->toHaveCount(2);
});

it('scans images with trivy', function () {
    File::put("{$this->project}/Dockerfile", "FROM php:8.4-fpm\n");

    Process::fake([
        '*trivy*--version*' => Process::result('Version: 0.60.0'),
        '*trivy*image*' => Process::result(json_encode(['Results' => [[
            'Target' => 'php:8.4-fpm (debian 12)',
            'Vulnerabilities' => [[
                'VulnerabilityID' => 'CVE-2026-0004',
                'PkgName' => 'libssl3',
                'InstalledVersion' => '3.0.1',
                'FixedVersion' => '3.0.2',
                'Severity' => 'CRITICAL',
                'Title' => 'Buffer overflow',
                'PrimaryURL' => 'https://example.com/CVE-2026-0004',
            ]],
        ]]])),
    ]);

    Artisan::call('audit', ['--json' => true]);

    expect(json_decode(Artisan::output(), true)['findings'][0])->toMatchArray([
        'source' => 'docker php:8.4-fpm', 'package' => 'libssl3', 'version' => '3.0.1', 'fixed_in' => '3.0.2', 'id' => 'CVE-2026-0004', 'severity' => 'critical',
    ]);
});

it('falls back to docker scout', function () {
    File::put("{$this->project}/Dockerfile", "FROM php:8.4-fpm\n");

    Process::fake([
        '*trivy*--version*' => Process::result(exitCode: 127),
        '*grype*version*' => Process::result(exitCode: 127),
        '*docker*scout*version*' => Process::result('version: v1.24.0'),
        '*docker*scout*cves*' => Process::result(json_encode(['runs' => [['tool' => ['driver' => ['rules' => [[
            'id' => 'CVE-2026-0005',
            'shortDescription' => ['text' => 'CVE-2026-0005: Cleartext transmission'],
            'helpUri' => 'https://example.com/CVE-2026-0005',
            'properties' => [
                'cvssV3_severity' => 'LOW',
                'fixed_version' => '7.80.0-r6',
                'purls' => ['pkg:apk/alpine/curl@7.80.0-r1?os_name=alpine&os_version=3.15'],
            ],
        ]]]], 'results' => []]]])),
    ]);

    Artisan::call('audit', ['--json' => true]);

    expect(json_decode(Artisan::output(), true)['findings'][0])->toMatchArray([
        'package' => 'curl', 'version' => '7.80.0-r1', 'fixed_in' => '7.80.0-r6', 'id' => 'CVE-2026-0005', 'severity' => 'low', 'title' => 'Cleartext transmission',
    ]);
});

it('fails when images exist but no image scanner is installed', function () {
    File::put("{$this->project}/Dockerfile", "FROM php:8.4-fpm\n");

    Process::fake([
        '*trivy*--version*' => Process::result(exitCode: 127),
        '*grype*version*' => Process::result(exitCode: 127),
        '*docker*scout*version*' => Process::result(exitCode: 1),
    ]);

    $this->artisan('audit')
        ->expectsOutputToContain('no image scanner')
        ->assertFailed();
});

it('keeps scanning when one image fails', function () {
    File::put("{$this->project}/Dockerfile", "FROM private/base:1\nFROM php:8.4-fpm\n");

    Process::fake([
        '*trivy*--version*' => Process::result('Version: 0.60.0'),
        '*trivy*image*private/base:1*' => Process::result(errorOutput: 'FATAL pull access denied', exitCode: 1),
        '*trivy*image*php:8.4-fpm*' => Process::result('{"Results":[]}'),
    ]);

    $this->artisan('audit')
        ->expectsOutputToContain('could not scan [private/base:1]')
        ->assertFailed();

    Process::assertRan(fn ($process) => in_array('php:8.4-fpm', $process->command, true));
});

it('honours --only and --without', function () {
    composerProject($this->project);
    File::put("{$this->project}/Dockerfile", "FROM php:8.4-fpm\n");
    Process::fake(['*composer*audit*' => Process::result('{"advisories":[]}')]);

    $this->artisan('audit', ['--without' => 'docker'])->assertSuccessful();
    $this->artisan('audit', ['--only' => 'composer'])->assertSuccessful();

    $this->artisan('audit', ['--only' => 'cobol'])
        ->expectsOutputToContain('Unknown scanner [cobol]')
        ->assertFailed();
});

it('has nothing to audit when no selected scanner applies', function () {
    Process::fake();

    $this->artisan('audit', ['--only' => 'composer,npm,docker'])
        ->expectsOutputToContain('Nothing to audit')
        ->assertSuccessful();
});

it('reports runtimes that are past their end of life', function () {
    Carbon::setTestNow('2026-06-15');
    Process::fake();

    $php = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

    releases(['php' => [
        ['cycle' => '99.0', 'eol' => '2030-12-31', 'lts' => false],
        ['cycle' => $php, 'eol' => '2026-01-31', 'lts' => false],
    ]]);

    Artisan::call('audit', ['--json' => true]);
    $findings = json_decode(Artisan::output(), true)['findings'];

    expect($findings)->toHaveCount(1)
        ->and($findings[0])->toMatchArray([
            'source' => 'eol', 'package' => 'php', 'id' => "EOL-php-{$php}", 'severity' => 'high', 'fixed_in' => '99.0',
            'title' => 'End of life since 2026-01-31: no more security fixes',
        ]);
});

it('warns shortly before the end of life and stays quiet for supported releases', function () {
    Carbon::setTestNow('2026-06-15');
    Process::fake();

    $php = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
    $laravel = (string) (int) app()->version();

    releases([
        'php' => [['cycle' => $php, 'eol' => '2026-07-15']],
        'laravel' => [['cycle' => $laravel, 'eol' => '2029-01-01']],
    ]);

    Artisan::call('audit', ['--json' => true]);
    $findings = json_decode(Artisan::output(), true)['findings'];

    expect($findings)->toHaveCount(1)
        ->and($findings[0])->toMatchArray(['severity' => 'low', 'title' => 'End of life on 2026-07-15 (in 30 days)']);
});

it('checks the release in docker image tags', function () {
    Carbon::setTestNow('2026-06-15');
    Process::fake();
    File::put("{$this->project}/compose.yaml", <<<'YAML'
        services:
          db:
            image: registry.example.com/vendor/postgres:12.4-alpine
          cache:
            image: redis:latest
          proxy:
            image: nginx:1.27
        YAML);

    releases([
        'postgresql' => [['cycle' => '18', 'eol' => '2030-11-14'], ['cycle' => '12', 'eol' => '2024-11-21']],
        'nginx' => [['cycle' => '1.27', 'eol' => false]],
        'redis' => [['cycle' => '7.4', 'eol' => true]],
    ]);

    Artisan::call('audit', ['--json' => true, '--only' => 'eol']);
    $findings = json_decode(Artisan::output(), true)['findings'];

    expect($findings)->toHaveCount(1)
        ->and($findings[0])->toMatchArray([
            'package' => 'registry.example.com/vendor/postgres:12.4-alpine', 'version' => '12.4', 'id' => 'EOL-postgresql-12', 'fixed_in' => '18',
        ]);
});

it('fails when the release dates cannot be fetched', function () {
    Process::fake();
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('down', 503)]);

    $this->artisan('audit', ['--only' => 'eol'])
        ->expectsOutputToContain('answered with status 503')
        ->assertFailed();
});

it('ignores a finding for a week with --ignore', function () {
    Carbon::setTestNow('2026-06-15');
    composerProject($this->project);
    Process::fake(['*composer*audit*' => Process::result(composerReport(), exitCode: 1)]);

    Artisan::call('audit', ['--json' => true, '--ignore' => 'cve-2026-0001, PKSA-2222']);
    $result = json_decode(Artisan::output(), true);

    expect($result['findings'])->toBe([])
        ->and($result['ignored'])->toBe(['CVE-2026-0001' => '2026-06-22', 'PKSA-2222' => '2026-06-22'])
        ->and(json_decode(File::get("{$this->project}/.audit-ignore.json"), true))
        ->toBe(['PKSA-2222' => '2026-06-22', 'cve-2026-0001' => '2026-06-22']);

    // Still quiet the day before, and passing.
    Carbon::setTestNow('2026-06-21');
    $this->artisan('audit')->expectsOutputToContain('Ignored: CVE-2026-0001 (until 2026-06-22)')->assertSuccessful();

    // Back after a week.
    Carbon::setTestNow('2026-06-22');
    $this->artisan('audit')->expectsOutputToContain('Found 2 issues')->assertFailed();
});

it('fails on an unreadable ignore list', function () {
    Process::fake();
    File::put("{$this->project}/.audit-ignore.json", 'not json');

    $this->artisan('audit')
        ->expectsOutputToContain('is not valid JSON')
        ->assertFailed();
});

it('audits another directory with --path', function () {
    Carbon::setTestNow('2026-06-15');
    $package = "{$this->project}/packages/toolkit";

    File::ensureDirectoryExists($package);
    File::put("{$package}/composer.json", '{}');
    File::put("{$package}/composer.lock", json_encode(['packages' => [
        ['name' => 'vendor/http', 'version' => 'v5.4.0'],
        ['name' => 'illuminate/support', 'version' => 'v9.52.16'],
    ]]));

    Process::fake(['*composer*audit*' => Process::result(composerReport(), exitCode: 1)]);
    releases(['laravel' => [['cycle' => '13', 'eol' => '2028-03-17'], ['cycle' => '9', 'eol' => '2024-02-06']]]);

    Artisan::call('audit', ['--json' => true, '--path' => $package, '--ignore' => 'PKSA-2222']);
    $result = json_decode(Artisan::output(), true);

    expect(array_column($result['findings'], 'id'))->toBe(['CVE-2026-0001', 'EOL-laravel-9'])
        ->and(File::exists("{$package}/.audit-ignore.json"))->toBeTrue()
        ->and(File::exists("{$this->project}/.audit-ignore.json"))->toBeFalse();

    Process::assertRan(fn ($process) => $process->path === realpath($package));
});

it('rejects a --path that is not a directory', function () {
    Process::fake();

    $this->artisan('audit', ['--path' => "{$this->project}/missing"])
        ->expectsOutputToContain('is not a directory')
        ->assertFailed();
});

it('only accepts plain image references', function (string $image, bool $valid) {
    expect(preg_match(DockerScanner::REFERENCE, $image) === 1)->toBe($valid);
})->with([
    ['php:8.4-fpm', true],
    ['valkey/valkey:8', true],
    ['registry.example.com:5000/vendor/my_app:1.0', true],
    ['localhost:5000/tools', true],
    ['alpine@sha256:'.str_repeat('a', 64), true],
    ['--config=/tmp/evil.yaml', false],
    ['dir:/etc', false],
    ['fs://etc', false],
    ['registry://alpine', false],
    ['../archive.tar', false],
    ['alpine:3 --debug', false],
]);

it('skips what is not an image reference', function () {
    File::put("{$this->project}/compose.yaml", <<<'YAML'
        services:
          db:
            image: --config=/tmp/evil.yaml
          files:
            image: dir:/etc
          cache:
            image: redis:7
        YAML);

    $context = new AuditContext($this->project);

    expect((new DockerScanner)->images($context))->toBe(['redis:7'])
        ->and($context->notes())->toHaveCount(2);
});

it('names the source explicitly when an image name looks like a grype source', function () {
    config()->set('partysan.audit.docker.scanner', 'grype');
    File::put("{$this->project}/Dockerfile", "FROM file:1\nFROM php:8.4-fpm\n");

    Process::fake([
        '*grype*version*' => Process::result('grype 0.90.0'),
        '*grype*' => Process::result('{"matches":[]}'),
    ]);

    $this->artisan('audit', ['--only' => 'docker'])->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['grype', 'registry:file:1', '--output', 'json', '--quiet']);
    Process::assertRan(fn ($process) => $process->command === ['grype', 'php:8.4-fpm', '--output', 'json', '--quiet']);
});

it('leaves dockerfiles of nested checkouts alone', function () {
    File::put("{$this->project}/Dockerfile", "FROM php:8.4-fpm\n");
    File::ensureDirectoryExists("{$this->project}/work/copy/docker");
    File::put("{$this->project}/work/copy/.git", 'gitdir: elsewhere');
    File::put("{$this->project}/work/copy/Dockerfile", "FROM php:8.1-fpm\n");
    File::put("{$this->project}/work/copy/docker/Dockerfile", "FROM php:8.0-fpm\n");

    expect((new DockerScanner)->images(new AuditContext($this->project)))->toBe(['php:8.4-fpm']);
});

it('retries from the registry when docker scout cannot read the local copy of an image', function () {
    config()->set('partysan.audit.docker.scanner', 'scout');
    File::put("{$this->project}/Dockerfile", "FROM php:8.4-fpm\n");

    Process::fake([
        '*docker*scout*version*' => Process::result('version: v1.24.0'),
        '*docker*scout*cves*image://php:8.4-fpm*' => Process::result(errorOutput: "...Storing image for indexing\n\e[31mERROR\e[0m failed to copy image: content digest not found", exitCode: 1),
        '*docker*scout*cves*registry://php:8.4-fpm*' => Process::result('{"runs":[]}'),
    ]);

    $this->artisan('audit', ['--only' => 'docker'])->assertSuccessful();
});

it('shows the last lines of a failing tool, where the reason is', function () {
    config()->set('partysan.audit.docker.scanner', 'scout');
    File::put("{$this->project}/Dockerfile", "FROM php:8.4-fpm\n");

    Process::fake([
        '*docker*scout*version*' => Process::result('version: v1.24.0'),
        '*docker*scout*cves*' => Process::result(errorOutput: "i New version available\n...Pulling\n\e[31mERROR\e[0m pull access denied", exitCode: 1),
    ]);

    $this->artisan('audit', ['--only' => 'docker'])
        ->expectsOutputToContain('ERROR pull access denied')
        ->assertFailed();
});

it('fixes only what the severity filter reports and audits again', function () {
    composerProject($this->project);

    $after = json_decode(composerReport(), true);
    unset($after['advisories']['vendor/http']);

    Process::fake([
        '*composer*update*' => Process::result('updated'),
        '*composer*audit*' => Process::sequence()
            ->push(Process::result(composerReport(), exitCode: 1))
            ->push(Process::result(json_encode($after), exitCode: 1)),
    ]);

    Artisan::call('audit', ['--high' => true, '--fix' => true, '--json' => true]);
    $result = json_decode(Artisan::output(), true);

    expect(array_column($result['fixed'], 'id'))->toBe(['CVE-2026-0001'])
        ->and($result['findings'])->toBe([])
        ->and($result['hidden'])->toBe(1);

    // The advisory without a severity is below --high, so its package is left alone.
    Process::assertRan(fn ($process) => $process->command === ['composer', 'update', 'vendor/http', '--with-dependencies', '--no-interaction']);
});

it('fixes node packages with the package manager that owns the lockfile', function () {
    File::put("{$this->project}/package.json", '{}');
    File::put("{$this->project}/package-lock.json", '{}');

    Process::fake([
        '*node*--version*' => Process::result('v22.1.0'),
        '*npm*update*' => Process::result('updated'),
        '*npm*audit*' => Process::sequence()
            ->push(Process::result(npmReport(), exitCode: 1))
            ->push(Process::result('{"vulnerabilities":{}}')),
    ]);

    $this->artisan('audit', ['--fix' => true])
        ->expectsOutputToContain('Fixed 2 issues')
        ->assertSuccessful();

    Process::assertRan(fn ($process) => $process->command === ['npm', 'update', 'parser']);
});

it('reports a fix that did not work', function () {
    composerProject($this->project);

    Process::fake([
        '*composer*update*' => Process::result(errorOutput: 'Your requirements could not be resolved', exitCode: 2),
        '*composer*audit*' => Process::result(composerReport(), exitCode: 1),
    ]);

    $this->artisan('audit', ['--fix' => true])
        ->expectsOutputToContain('could not fix')
        ->assertFailed();
});

it('does not touch anything with --fix when nothing is reported', function () {
    composerProject($this->project);
    Process::fake(['*composer*audit*' => Process::result(composerReport(), exitCode: 1)]);

    $this->artisan('audit', ['--fix' => true, '--ignore' => 'CVE-2026-0001,PKSA-2222'])->assertSuccessful();

    Process::assertDidntRun(fn ($process) => in_array('update', (array) $process->command, true));
});
