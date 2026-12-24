<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;

/** @param array<string, mixed> $manifest */
function cpanelManifestResponse(FakeCpanelApiClient $client, array $manifest): void
{
    $client->responses['uapi:Fileman:get_file_content'] = $client->success(['content' => \json_encode([
        'project' => 'sample',
        'profile' => 'production',
        'domain' => ['domain' => 'app.example.com', 'type' => 'subdomain', 'created' => false],
        'deploy_path' => '/app',
        ...$manifest,
    ], JSON_THROW_ON_ERROR)]);
}

/** @return array<int, string> */
function cpanelRemovedLines(FakeCpanelApiClient $client): array
{
    return \array_map(
        static fn (array $call): string => $call['parameters']['linekey'],
        cpanelProviderCalls($client, 'api2', 'Cron', 'remove_line'),
    );
}

/** @param array<string, mixed> $config */
function cpanelScheduledProfile(array $config = []): CpanelTestProfile
{
    return new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/app',
        'runtime' => ['type' => 'static'],
        ...$config,
    ]);
}

test('cron reconciliation matches whole markers and removes jobs dropped from the configuration', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    $client->responses['api2:Cron:listcron'] = $client->success([
        ['command' => 'php queue # shipper:sample:production:queue', 'linekey' => 'queue'],
        ['command' => 'php queue-high # shipper:sample:production:queue-high', 'linekey' => 'queue-high'],
        ['command' => 'php old # shipper:sample:production:old', 'linekey' => 'old'],
        ['command' => 'php other # shipper:sample:staging:queue', 'linekey' => 'staging'],
        ['command' => 'php mine', 'linekey' => 'unowned'],
        ['count' => 5],
    ]);

    expect($provider->apply(new CpanelTestProject(cpanelProviderFixture()), cpanelScheduledProfile(['cron' => [
        'queue' => ['command' => 'php queue', 'frequency' => 'hourly'],
        'queue-high' => ['command' => 'php queue-high', 'frequency' => 'hourly'],
    ]])))->toBeTrue()
        ->and(cpanelRemovedLines($client))->toBe(['queue', 'queue-high', 'old'])
        ->and(cpanelProviderCalls($client, 'api2', 'Cron', 'add_line'))->toHaveCount(2);
});

test('removing the last configured cron job unschedules it', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    $marker = '# shipper:sample:production:scheduler';
    cpanelManifestResponse($client, ['cron' => [['name' => 'scheduler', 'marker' => $marker, 'linekey' => '7']]]);
    $client->responses['api2:Cron:listcron'] = $client->success([['command' => 'php run '.$marker, 'linekey' => '9']]);

    expect($provider->apply(new CpanelTestProject(cpanelProviderFixture()), cpanelScheduledProfile()))->toBeTrue()
        ->and(cpanelRemovedLines($client))->toBe(['9']);
});

test('an invalid cron frequency keeps the scheduled jobs', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    $client->responses['api2:Cron:listcron'] = $client->success([
        ['command' => 'php run # shipper:sample:production:scheduler', 'linekey' => '9'],
    ]);

    expect($provider->apply(new CpanelTestProject(cpanelProviderFixture()), cpanelScheduledProfile(['cron' => [
        'scheduler' => ['command' => 'php run', 'frequency' => 'sometimes'],
    ]])))->toBeFalse()
        ->and($provider->getLastError())->toContain('Invalid cPanel cron frequency')
        ->and(cpanelRemovedLines($client))->toBeEmpty();
});

test('destroy removes cron jobs by marker', function (array $listed, array $removed): void {
    $client = new FakeCpanelApiClient;
    $marker = '# shipper:sample:production:scheduler';
    cpanelManifestResponse($client, ['cron' => [['name' => 'scheduler', 'marker' => $marker, 'linekey' => null]]]);
    $client->responses['api2:Cron:listcron'] = $client->success($listed);

    expect(cpanelProviderWithExistingDomain($client)->destroy(new CpanelTestProject('.'), cpanelScheduledProfile()))->toBeTrue()
        ->and(cpanelRemovedLines($client))->toBe($removed);
})->with([
    'no line key was recorded' => [[['command' => 'php run # shipper:sample:production:scheduler', 'linekey' => '9']], ['9']],
    'an earlier destroy removed the job' => [[], []],
]);

test('redirects dropped from the configuration are removed', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    cpanelManifestResponse($client, ['redirects' => [
        ['domain' => 'app.example.com', 'source' => '/kept'],
        ['domain' => 'app.example.com', 'source' => '/disabled'],
        ['domain' => 'app.example.com', 'source' => '/dropped'],
    ]]);

    expect($provider->apply(new CpanelTestProject(cpanelProviderFixture()), cpanelScheduledProfile(['redirects' => [
        ['from' => '/kept', 'to' => 'https://example.com/'],
        ['from' => '/disabled', 'to' => 'https://example.com/', 'enabled' => false],
    ]])))->toBeTrue();

    $deleted = \array_map(
        static fn (array $call): string => $call['parameters']['src'],
        cpanelProviderCalls($client, 'uapi', 'Mime', 'delete_redirect'),
    );
    expect($deleted)->toBe(['/kept', '/disabled', '/dropped'])
        ->and(cpanelProviderCalls($client, 'uapi', 'Mime', 'add_redirect'))->toHaveCount(1);
});
