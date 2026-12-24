<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;

test('rollback restores files but keeps the current ownership manifest', function (): void {
    $home = \sys_get_temp_dir().'/shipper-rollback-'.\bin2hex(\random_bytes(6));
    $releases = $home.'/.shipper/releases/sample/production';
    \mkdir($releases, 0700, true);
    \mkdir($home.'/app/nested', 0700, true);
    $id = '20260727010101-deadbeef';

    // The archived release predates the database recorded by the current deployment.
    $manifest = ['project' => 'sample', 'profile' => 'production', 'deploy_path' => '/app'];
    \file_put_contents($home.'/app/.shipper-manifest.json', \json_encode($manifest, JSON_THROW_ON_ERROR));
    \file_put_contents($home.'/app/nested/.shipper-manifest.json', 'application fixture');
    \file_put_contents($home.'/app/index.html', 'old release');
    \exec('tar -czf '.\escapeshellarg("{$releases}/{$id}.tar.gz").' -C '.\escapeshellarg($home.'/app').' .');
    $current = \json_encode($manifest + ['databases' => [['name' => 'shipper_new', 'database_created' => true]]], JSON_THROW_ON_ERROR);

    $client = new FakeCpanelApiClient;
    $client->responseQueues['uapi:Fileman:get_file_content'] = [
        $client->success(['content' => $current]),
        $client->success(['content' => "0\n"]),
    ];
    $client->responseQueues['uapi:Fileman:list_files'] = [
        $client->success([['file' => $id.'.tar.gz']]),
        $client->success([['file' => '.shipper-manifest.json'], ['file' => 'index.html']]),
    ];
    $client->responses['api2:Cron:add_line'] = $client->success([['linekey' => '92']]);

    $provider = cpanelProviderWithExistingDomain($client, ['home_directory' => $home]);
    expect($provider->rollback(
        new CpanelTestProject('.'),
        new CpanelTestProfile(['domain' => 'app.example.com', 'deploy_path' => '/app']),
    ))->toBeTrue();

    // A failed extraction must leave the manifest that authorizes another rollback.
    $trash = cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop')[0]['parameters'];
    expect($trash['op'])->toBe('trash')->and($trash['sourcefiles'])->toBe('app/index.html');

    \file_put_contents($home.'/app/.shipper-manifest.json', $current);
    \unlink($home.'/app/index.html');
    \unlink($home.'/app/nested/.shipper-manifest.json');
    \exec(cpanelProviderCalls($client, 'api2', 'Cron', 'add_line')[0]['parameters']['command']);

    expect(\file_get_contents($home.'/app/index.html'))->toBe('old release')
        ->and(\file_get_contents($home.'/app/nested/.shipper-manifest.json'))->toBe('application fixture')
        ->and(\file_get_contents($home.'/app/.shipper-manifest.json'))->toBe($current);
});
