<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;

/** @param array<string, mixed> $manifest */
function cpanelDestroy(FakeCpanelApiClient $client, array $manifest, string $path = '/app'): array
{
    $client->responses['uapi:Fileman:get_file_content'] = $client->success(['content' => \json_encode([
        'project' => 'sample',
        'profile' => 'production',
        'domain' => ['domain' => 'app.example.com', 'created' => false],
        'deploy_path' => $path,
        ...$manifest,
    ], JSON_THROW_ON_ERROR)]);
    $provider = cpanelProviderWithExistingDomain($client);
    $result = $provider->destroy(
        new CpanelTestProject('.'),
        new CpanelTestProfile(['domain' => 'app.example.com', 'deploy_path' => $path]),
    );

    return [$result, $provider->getLastError()];
}

dataset('managed resources', [
    'mysql user' => [
        ['databases' => [['type' => 'mysql', 'name' => 'shipper_app', 'user' => 'shipper_app', 'user_created' => true]]],
        'uapi:Mysql:delete_user', 'uapi:Mysql:list_users', [['user' => 'shipper_app']],
    ],
    'mysql database' => [
        ['databases' => [['type' => 'mysql', 'name' => 'shipper_app', 'user' => '', 'database_created' => true]]],
        'uapi:Mysql:delete_database', 'uapi:Mysql:list_databases', [['database' => 'shipper_app']],
    ],
    'postgresql user' => [
        ['databases' => [['type' => 'postgresql', 'name' => 'shipper_app', 'user' => 'shipper_app', 'user_created' => true]]],
        'uapi:Postgresql:delete_user', 'uapi:Postgresql:list_users', ['shipper_app'],
    ],
    'passenger application' => [
        ['passenger' => ['name' => 'shipper-sample-production', 'created' => true]],
        'uapi:PassengerApps:unregister_application', 'uapi:PassengerApps:list_applications',
        ['shipper-sample-production' => ['name' => 'shipper-sample-production']],
    ],
    'git repository' => [
        ['deployment' => ['method' => 'git', 'repository_created' => true, 'repository_root' => '/home/shipper/repo']],
        'uapi:VersionControl:delete', 'uapi:VersionControl:retrieve', [['repository_root' => '/home/shipper/repo']],
    ],
    'email account' => [
        ['email_accounts' => [['address' => 'a@example.com', 'created' => true]]],
        'uapi:Email:delete_pop', 'uapi:Email:list_pops', [['email' => 'a@example.com']],
    ],
    'email forwarder' => [
        ['email_forwarders' => [['address' => 'a@example.com', 'forward_to' => 'b@example.com', 'created' => true]]],
        'uapi:Email:delete_forwarder', 'uapi:Email:list_forwarders', [['dest' => 'a@example.com', 'forward' => 'b@example.com']],
    ],
    'ftp account' => [
        ['ftp_accounts' => [['user' => 'deploy', 'domain' => 'example.com', 'created' => true]]],
        'uapi:Ftp:delete_ftp', 'uapi:Ftp:list_ftp', [['user' => 'deploy@example.com']],
    ],
]);

test('destroy completes when an earlier attempt already removed the resource', function (
    array $manifest,
    string $deletion,
    string $inventory,
): void {
    $client = new FakeCpanelApiClient;
    $client->responses[$deletion] = ['success' => false, 'message' => 'cPanel API resource not found', 'data' => null, 'raw' => []];
    $client->responses[$inventory] = $client->success([]);

    expect(cpanelDestroy($client, $manifest))->toBe([true, '']);
})->with('managed resources');

test('destroy still fails when the resource remains or its inventory is unavailable', function (
    array $manifest,
    string $deletion,
    string $inventory,
    array $present,
): void {
    foreach ([['success' => true, 'data' => $present], ['success' => true, 'data' => null], ['success' => false, 'data' => null]] as $listing) {
        $client = new FakeCpanelApiClient;
        $client->responses[$deletion] = ['success' => false, 'message' => 'cPanel API reported failure', 'data' => null, 'raw' => []];
        $client->responses[$inventory] = $listing + ['message' => '', 'raw' => []];

        [$destroyed, $error] = cpanelDestroy($client, $manifest);
        expect($destroyed)->toBeFalse()
            ->and($error)->toContain('cPanel API reported failure')
            ->and(cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop'))->toBeEmpty();
    }
})->with('managed resources');

test('destroy deletes a user shared by several databases once', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responseQueues['uapi:Mysql:delete_user'] = [
        $client->success(),
        ['success' => false, 'message' => 'cPanel API resource not found', 'data' => null, 'raw' => []],
    ];
    $client->responses['uapi:Mysql:list_users'] = $client->success([]);
    $database = ['type' => 'mysql', 'user' => 'shipper_app', 'user_created' => true, 'database_created' => true];

    expect(cpanelDestroy($client, ['databases' => [
        ['name' => 'shipper_a', ...$database],
        ['name' => 'shipper_b', ...$database],
    ]]))->toBe([true, ''])
        ->and(cpanelProviderCalls($client, 'uapi', 'Mysql', 'delete_database'))->toHaveCount(2);
});
