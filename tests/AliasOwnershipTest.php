<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;

test('an alias that existed before the first apply is never claimed or removed', function (string $message): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    $client->responses['api2:Park:park'] = ['success' => false, 'message' => $message, 'data' => null, 'raw' => []];
    $client->responses['api2:Park:listparkeddomains'] = $client->success([['domain' => 'brand.example.net']]);
    $project = new CpanelTestProject(cpanelProviderFixture());
    $profile = new CpanelTestProfile([
        'domain' => 'app.example.com',
        'aliases' => ['brand.example.net'],
        'deploy_path' => '/app',
        'runtime' => ['type' => 'static'],
    ]);

    expect($provider->apply($project, $profile))->toBeTrue();
    $manifest = $client->uploadedFiles['.shipper-manifest.json'];
    expect(\json_decode($manifest, true)['aliases'])->toBe([['domain' => 'brand.example.net', 'created' => false]]);

    $client->responses['uapi:Fileman:get_file_content'] = $client->success(['content' => $manifest]);
    expect($provider->destroy($project, $profile))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'api2', 'Park', 'unpark'))->toBeEmpty();
})->with(['cPanel API resource already exists', 'cPanel API reported failure']);
