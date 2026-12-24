<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;

/** @param array<string, string> $files */
function cpanelDeployedPaths(array $files, string $runtime, string $webDirectory = '/public'): array
{
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture($files), webDirectory: $webDirectory),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/site',
            'runtime' => ['type' => $runtime, 'install_dependencies' => false],
            'environment' => ['variables' => ['APP_KEY' => 'private-key']],
        ]),
    ))->toBeTrue();

    return $client->uploadedPaths;
}

test('application sources inside the document root are not public', function (): void {
    $paths = cpanelDeployedPaths(['public/index.php' => '<?php', 'config.yml' => 'secret'], 'php');

    expect($paths)->toHaveKeys(['site/app/.env', 'site/app/config.yml', 'site/app/.htaccess'])
        ->and($paths['site/app/.htaccess'])
        ->toContain('Require all denied')
        ->toContain('RewriteRule !^public(/|$) - [F]')
        ->and($paths)->not->toHaveKey('site/.htaccess');
});

test('an existing application htaccess file is kept', function (): void {
    $paths = cpanelDeployedPaths(['public/index.php' => '<?php', '.htaccess' => 'Options -Indexes'], 'php');

    expect($paths['site/app/.htaccess'])->toContain('Require all denied')->toContain('Options -Indexes');
});

test('layouts without a private application directory are unchanged', function (string $runtime, string $webDirectory): void {
    $paths = cpanelDeployedPaths(['public/index.php' => '<?php'], $runtime, $webDirectory);

    expect(\array_filter(\array_keys($paths), static fn (string $path): bool => \str_ends_with($path, '.htaccess')))->toBeEmpty();
})->with(['project served from its root' => ['static', '/'], 'passenger application' => ['nodejs', '/public']]);

test('the manifest in the document root omits php settings and raw task data', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'git']);
    $client->responses['uapi:VersionControl:retrieve'] = $client->success([
        ['repository_root' => '/home/shipper/.shipper/repositories/sample/production'],
    ]);
    $task = ['task_id' => 'current', 'timestamps' => ['succeeded' => 5]];
    $client->responses['uapi:VersionControlDeployment:create'] = $client->success($task);
    $client->responses['uapi:VersionControlDeployment:retrieve'] = $client->success([$task + ['command' => 'private-value']]);

    expect($provider->apply(
        new CpanelTestProject('.', ['url' => 'https://github.com/shippercli/sample.git']),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/site',
            'runtime' => [
                'type' => 'php', 'version' => '8.4', 'install_dependencies' => false,
                'php_ini' => ['sendmail_path' => 'private-value'],
            ],
        ]),
    ))->toBeTrue();

    $manifest = $client->uploadedFiles['.shipper-manifest.json'];
    $decoded = \json_decode($manifest, true);
    expect($manifest)->not->toContain('private-value')
        ->and($decoded['runtime']['version'])->toBe('8.4')
        ->and($decoded['deployment']['repository_root'])->toEndWith('/sample/production')
        ->and($decoded['deployment']['task'])->toBe($task);
});

test('release archives are readable by the account owner only', function (): void {
    $home = \sys_get_temp_dir().'/shipper-backup-'.\bin2hex(\random_bytes(6));
    \mkdir($home.'/site', 0755, true);
    \mkdir($home.'/.shipper/releases/sample/production', 0755, true);
    \file_put_contents($home.'/site/.env', 'APP_KEY=private-key');
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman', 'home_directory' => $home]);
    $client->responseQueues['uapi:Fileman:get_file_content'] = [
        $client->success(['content' => '{"project":"sample","profile":"production","deploy_path":"/site"}']),
        $client->success(['content' => "0\n"]),
    ];
    $client->responses['api2:Cron:add_line'] = $client->success([['linekey' => '1']]);

    expect($provider->apply(new CpanelTestProject(cpanelProviderFixture()), new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/site',
        'runtime' => ['type' => 'static'],
        'cpanel' => ['backup_before_deploy' => true],
    ])))->toBeTrue();
    \exec('umask 022; '.cpanelProviderCalls($client, 'api2', 'Cron', 'add_line')[0]['parameters']['command']);

    $archives = \glob($home.'/.shipper/releases/sample/production/*.tar.gz') ?: [];
    expect($archives)->toHaveCount(1)
        ->and(\fileperms($archives[0]) & 0777)->toBe(0600);
});
