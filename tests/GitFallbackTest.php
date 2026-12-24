<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;

function cpanelAutoDeploy(FakeCpanelApiClient $client): array
{
    $provider = cpanelProviderWithExistingDomain($client);
    $result = $provider->apply(
        new CpanelTestProject(cpanelProviderFixture(), ['url' => 'https://github.com/shippercli/feature-flags.git']),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
            'runtime' => ['type' => 'static'],
            'cpanel' => ['git_repository_timeout' => 1, 'git_repository_interval_ms' => 0],
        ]),
    );

    return [$result, $provider->getLastError()];
}

test('auto deployment does not replace a failed Git deployment with local files', function (string $line): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:VersionControl:retrieve'] = $client->success([]);
    $client->responses['uapi:VersionControl:create'] = $client->success([
        'tasks' => [['args' => ['log_file' => '/home/shipper/.cpanel/logs/vc_git_create.log']]],
    ]);
    $client->responseQueues['uapi:Fileman:get_file_content'] = [$client->success(), $client->success(['content' => $line])];

    [$deployed, $error] = cpanelAutoDeploy($client);
    expect($deployed)->toBeFalse()
        ->and($error)->toContain($line)
        ->and($client->uploadedPaths)->toBeEmpty();
})->with([
    "fatal: repository 'https://github.com/shippercli/sample.git/' not found",
    "fatal: unable to access 'https://github.com/shippercli/feature-flags.git/': Could not resolve host: github.com",
]);

test('auto deployment uses Fileman when the account has no Git feature', function (string $message): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:VersionControl:retrieve'] = ['success' => false, 'message' => $message, 'data' => null, 'raw' => []];

    expect(cpanelAutoDeploy($client))->toBe([true, ''])
        ->and($client->uploadedPaths)->toHaveKey('app/index.html');
})->with(['cPanel API feature unavailable', 'cPanel API resource not found']);
