<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;

test('an unusable deployment archive leaves the live directory untouched', function (array $files, string $extraction, string $error): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    $client->responses['uapi:Fileman:list_files'] = $client->success([['file' => 'live.html']]);

    expect($provider->apply(new CpanelTestProject(cpanelProviderFixture($files)), new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/app',
        'runtime' => ['type' => 'static'],
        'cpanel' => ['archive_extraction' => $extraction],
    ])))->toBeFalse()
        ->and($provider->getLastError())->toContain($error)
        ->and(cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop'))->toBeEmpty();
})->with([
    'project without deployable files' => [[], 'auto', 'no deployable files'],
    'only excluded files' => [['.git/config' => ''], 'cron', 'no deployable files'],
    'unsupported extraction method' => [['index.html' => 'new'], 'zip', 'Unsupported cPanel archive extraction method'],
]);

test('a dangling symlink is skipped without failing the archive', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    $source = cpanelProviderFixture();
    \symlink('/nonexistent/shipper-target', $source.'/dangling');

    expect($provider->apply(new CpanelTestProject($source), new CpanelTestProfile([
        'domain' => 'app.example.com', 'deploy_path' => '/app', 'runtime' => ['type' => 'static'],
    ])))->toBeTrue()
        ->and($client->uploadedPaths)->toHaveKey('app/index.html')
        ->not->toHaveKey('app/dangling');
});

test('the uploaded archive is removed whether or not extraction succeeds', function (string $unzip, int $status): void {
    $home = \sys_get_temp_dir().'/shipper-extract-'.\bin2hex(\random_bytes(6));
    \mkdir($home.'/app', 0700, true);
    $client = new FakeCpanelApiClient;
    $client->responses['api2:Cron:add_line'] = $client->success([['linekey' => '1']]);
    $client->responses['uapi:Fileman:get_file_content'] = $client->success(['content' => "0\n"]);
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman', 'home_directory' => $home]);
    $client->responseQueues['uapi:Fileman:get_file_content'] = [$client->success()];

    expect($provider->apply(new CpanelTestProject(cpanelProviderFixture()), new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/app',
        'runtime' => ['type' => 'static'],
        'cpanel' => ['archive_extraction' => 'cron', 'unzip_path' => $unzip],
    ])))->toBeTrue();

    $archive = \array_values(\array_filter(
        \array_keys($client->uploadedFiles),
        static fn (string $name): bool => \str_ends_with($name, '.zip'),
    ))[0];
    \file_put_contents($home.'/app/'.$archive, 'source code');
    \exec(cpanelProviderCalls($client, 'api2', 'Cron', 'add_line')[0]['parameters']['command']);

    $markers = \glob($home.'/.shipper-task-*.status') ?: [];
    expect($markers)->toHaveCount(1)
        ->and(\trim((string) \file_get_contents($markers[0])))->toBe((string) $status)
        ->and(\file_exists($home.'/app/'.$archive))->toBeFalse();
})->with(['extraction succeeds' => ['/bin/true', 0], 'extraction fails' => ['/bin/false', 1]]);
