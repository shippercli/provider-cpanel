<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;

test('destroy protects every spelling of the account web root', function (string $path): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:Fileman:get_file_content'] = $client->success(['content' => \json_encode([
        'project' => 'sample',
        'profile' => 'production',
        'domain' => ['domain' => 'example.com', 'created' => false],
        'deploy_path' => $path,
    ], JSON_THROW_ON_ERROR)]);

    cpanelProviderWithExistingDomain($client)->destroy(
        new CpanelTestProject('.'),
        new CpanelTestProfile(['domain' => 'example.com', 'deploy_path' => $path]),
    );

    $sources = \array_map(
        static fn (array $call): string => $call['parameters']['sourcefiles'],
        cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop'),
    );
    $unexpected = \array_filter(
        $sources,
        static fn (string $source): bool => \basename($source) !== '.shipper-manifest.json',
    );
    expect($unexpected)->toBeEmpty();
})->with([
    '/home/shipper/public_html', '/./public_html', '//public_html/.', '/home/shipper//public_html', '/www', '/home/shipper',
]);

test('apply refuses account directories before any change', function (array $config): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:Fileman:list_files'] = $client->success([['file' => 'example.com']]);
    $domain = $config['domain'] ?? 'app.example.com';
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman'], $domain);
    $project = new CpanelTestProject(cpanelProviderFixture());
    $profile = new CpanelTestProfile(['domain' => $domain, ...$config]);

    expect($provider->validate($project, $profile))->not->toBeEmpty()
        ->and($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain('cPanel deploy_path must not be')
        ->and(\array_filter($client->calls, static fn (array $call): bool => $call['surface'] !== 'uapi'))->toBeEmpty();
})->with([
    'account root' => [['deploy_path' => '/']],
    'dot root' => [['deploy_path' => '/.']],
    'mail store' => [['deploy_path' => '/mail/']],
    'mail store derived from the domain' => [['domain' => 'mail.example.com']],
    'release archives' => [['deploy_path' => '/.shipper']],
]);

test('apply refuses the absolute account home', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile(['domain' => 'app.example.com', 'deploy_path' => '/home/shipper']),
    ))->toBeFalse()->and($provider->getLastError())->toContain('account home directory');
});
