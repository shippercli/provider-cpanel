<?php

declare(strict_types=1);

use ShipperCli\ProviderCpanel\CpanelPlugin;
use ShipperCli\ProviderCpanel\CpanelProvider;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProfile;
use ShipperCli\ProviderCpanel\Tests\Fixtures\CpanelTestProject;
use ShipperCli\ProviderCpanel\Tests\Fixtures\FakeCpanelApiClient;
use ShipperCli\Contracts\CapabilityManifest;

/** @return array<int, array<string, mixed>> */
function cpanelProviderCalls(
    FakeCpanelApiClient $client,
    string $surface,
    string $module,
    string $function,
): array {
    return \array_values(\array_filter(
        $client->calls,
        static fn (array $call): bool => ($call['surface'] ?? null) === $surface
            && ($call['module'] ?? null) === $module
            && ($call['function'] ?? null) === $function,
    ));
}

/** @param array<string, string> $files */
function cpanelProviderFixture(array $files = ['index.html' => '<h1>Shipper</h1>']): string
{
    $directory = \sys_get_temp_dir().'/shipper-provider-cpanel-'.\bin2hex(\random_bytes(8));
    \mkdir($directory, 0700, true);

    foreach ($files as $relativePath => $contents) {
        $path = $directory.'/'.$relativePath;
        $parent = \dirname($path);
        if (! \is_dir($parent)) {
            \mkdir($parent, 0700, true);
        }
        \file_put_contents($path, $contents);
    }

    return $directory;
}

function cpanelProviderWithExistingDomain(
    FakeCpanelApiClient $client,
    array $config = [],
    string $domain = 'app.example.com',
): CpanelProvider {
    $client->responses['uapi:DomainInfo:domains_data'] = $client->success([
        'main_domain' => 'example.com',
        'sub_domains' => [$domain],
    ]);

    return new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
        ...$config,
    ], $client);
}

test('plugin exposes cpanel provider mapping', function (): void {
    expect((new CpanelPlugin)->providers())->toBe([
        'cpanel' => CpanelProvider::class,
    ]);
});

test('provider declares capability states explicitly', function (): void {
    $capabilities = (new CpanelProvider)->capabilities();

    expect($capabilities['app_deploy']['state'])->toBe('supported')
        ->and($capabilities['server_lifecycle']['state'])->toBe('unsupported')
        ->and($capabilities['ssl']['state'])->toBe('partial');
});

test('provider capability manifest conforms to the shared contract', function (): void {
    expect(CapabilityManifest::from((new CpanelProvider)->capabilities())->toArray())
        ->toBe((new CpanelProvider)->capabilities());
});

test('plan describes first-class cpanel lifecycle operations', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
        'deployment_method' => 'fileman',
    ], $client);
    $project = new CpanelTestProject('.');
    $profile = new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/app',
        'runtime' => ['type' => 'php', 'version' => '8.4'],
        'databases' => [
            'main' => [
                'name' => 'app',
                'user' => 'app',
                'password' => 'database-secret',
            ],
        ],
        'cron' => [
            'scheduler' => [
                'command' => 'php artisan schedule:run',
                'frequency' => '* * * * *',
            ],
        ],
        'ssl' => [
            'enabled' => true,
            'force_https' => true,
        ],
    ]);

    $plan = $provider->plan($project, $profile);

    expect($plan['provider'])->toBe('cpanel')
        ->and($plan['runtime']['version'])->toBe('8.4')
        ->and($plan['database_count'])->toBe(1)
        ->and($plan['cron_count'])->toBe(1)
        ->and($plan['actions'])->toContain('Upload archive through authenticated Fileman UAPI')
        ->and($plan['actions'])->toContain('Configure SSL and HTTPS redirect');
});

test('validation rejects missing database password', function (): void {
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
    ], new FakeCpanelApiClient);

    $errors = $provider->validate(
        new CpanelTestProject('.'),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'databases' => [
                'main' => [
                    'name' => 'app',
                    'user' => 'app',
                ],
            ],
        ]),
    );

    expect($errors)->toContain('Database password is required for cPanel database user: app');
});

test('fileman apply creates directories and uploads mapped files', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);
    $project = new CpanelTestProject(cpanelProviderFixture());
    $profile = new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/app',
        'runtime' => ['type' => 'static'],
    ]);

    expect($provider->apply($project, $profile))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'upload', 'Fileman', 'upload_files'))->toHaveCount(2)
        ->and(cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop'))->toHaveCount(0)
        ->and($client->uploadedPaths)->toHaveKey('app/index.html')
        ->and($client->uploadedFiles)->toHaveKey('.shipper-manifest.json');
});

test('fileman apply keeps the last successful manifest when deployment fails after cleanup', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);
    $client->responses['uapi:Fileman:list_files'] = $client->success([
        ['file' => '.shipper-manifest.json'],
        ['file' => 'old.html'],
    ]);
    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => '{"project":"sample","profile":"production"}',
    ]);
    $client->responses['api2:Cron:add_line'] = [
        'success' => false, 'message' => 'Extraction failed', 'data' => null, 'raw' => [],
    ];
    $profile = new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/app',
        'runtime' => ['type' => 'static'],
        'cpanel' => ['archive_extraction' => 'cron'],
    ]);

    $project = new CpanelTestProject(cpanelProviderFixture([
        'index.html' => 'new release',
        '.shipper-manifest.json' => '{}',
    ]));

    expect($provider->apply($project, $profile))->toBeFalse()
        ->and($client->uploadedArchiveEntries)->not->toContain('.shipper-manifest.json')
        ->and($client->uploadedFiles)->not->toHaveKey('.shipper-manifest.json')
        ->and($provider->getLastError())->toContain('Extraction failed');

    $operations = cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop');
    expect($operations[0]['parameters']['sourcefiles'])->toBe('app/old.html');
});

test('fileman can extract one archive through a monitored cpanel task', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);
    $client->responses['api2:Cron:add_line'] = $client->success([['linekey' => '83']]);
    $client->responses['uapi:Fileman:get_file_content'] = $client->success(['content' => "0\n"]);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/archive-app',
            'runtime' => ['type' => 'static'],
            'cpanel' => ['archive_extraction' => 'cron'],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'api2', 'Cron', 'add_line'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Cron', 'remove_line'))->toHaveCount(1)
        ->and($client->uploadedArchiveEntries)->toContain('index.html');

    $extraction = cpanelProviderCalls($client, 'api2', 'Cron', 'add_line')[0];
    expect($extraction['parameters']['command'])
        ->toContain('/usr/bin/unzip')
        ->toContain('/home/shipper/archive-app')
        ->not->toContain('%');
});

test('public web directory archives keep the application and publish its web root', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);
    $client->responses['api2:Cron:add_line'] = $client->success([['linekey' => '84']]);
    $client->responses['uapi:Fileman:get_file_content'] = $client->success(['content' => "0\n"]);
    $project = new CpanelTestProject(
        cpanelProviderFixture([
            'composer.json' => '{}',
            'bootstrap/app.php' => '<?php',
            'public/index.php' => "<?php require __DIR__.'/../vendor/autoload.php';",
            'public/app.css' => 'body {}',
            'public/.shipper-manifest.json/extra' => '{}',
        ]),
        webDirectory: '/public',
    );

    expect($provider->apply($project, new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/laravel',
        'runtime' => ['type' => 'php', 'version' => '8.4'],
    ])))->toBeTrue()
        ->and($client->uploadedPaths)->not->toHaveKey('laravel/.shipper-manifest.json/extra')
        ->and($client->uploadedPaths)->toHaveKeys([
            'laravel/app/composer.json',
            'laravel/app/bootstrap/app.php',
            'laravel/app/public/index.php',
            'laravel/index.php',
            'laravel/app.css',
        ])
        ->and(cpanelProviderCalls($client, 'api2', 'Cron', 'add_line'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Cron', 'remove_line'))->toHaveCount(1);

    $composerTask = cpanelProviderCalls($client, 'api2', 'Cron', 'add_line')[0];
    expect($composerTask['parameters']['command'])
        ->toContain('/opt/cpanel/ea-php84/root/usr/bin/php')
        ->toContain('/usr/local/bin/composer')
        ->toContain('/home/shipper/laravel/app');
});

test('php mysql cron redirect ssl and alias lifecycle is applied through cpanel APIs', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);
    $client->responses['uapi:Mysql:list_databases'] = $client->success([]);
    $client->responses['uapi:Mysql:list_users'] = $client->success([]);
    $client->responses['api2:Cron:listcron'] = $client->success([]);

    $result = $provider->apply(
        new CpanelTestProject(cpanelProviderFixture(['index.php' => '<?php echo "ok";'])),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/php-app',
            'aliases' => ['www-app.example.com'],
            'runtime' => [
                'type' => 'php',
                'version' => '8.4',
                'php_ini' => ['memory_limit' => '256M'],
            ],
            'databases' => [
                'main' => [
                    'name' => 'app',
                    'user' => 'app',
                    'password' => 'database-secret',
                ],
            ],
            'environment' => [
                'variables' => ['APP_ENV' => 'production'],
            ],
            'cron' => [
                'scheduler' => [
                    'command' => 'php artisan schedule:run',
                    'frequency' => '* * * * *',
                ],
            ],
            'redirects' => [
                [
                    'from' => '/legacy',
                    'to' => 'https://app.example.com/',
                    'type' => 301,
                ],
            ],
            'ssl' => [
                'enabled' => true,
                'type' => 'autossl',
                'force_https' => true,
            ],
        ]),
    );

    expect($result)->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'LangPHP', 'php_set_vhost_versions'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'LangPHP', 'php_ini_set_user_basic_directives'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Mysql', 'create_database'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Mysql', 'create_user'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Mysql', 'set_privileges_on_database'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Cron', 'add_line'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Mime', 'add_redirect'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'SSL', 'start_autossl_check'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'SSL', 'toggle_ssl_redirect_for_domains'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Park', 'park'))->toHaveCount(1);

    $databaseCall = cpanelProviderCalls($client, 'uapi', 'Mysql', 'create_database')[0];
    expect($databaseCall['parameters']['name'])->toBe('shipper_app')
        ->and($client->uploadedFiles['.env'])->toContain(
            'APP_ENV="production"',
            'DB_CONNECTION="mysql"',
            'DB_DATABASE="shipper_app"',
        );
});

test('custom SSL sends the certificate and chain in the cPanel POST body', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, ['deployment_method' => 'fileman']);

    $result = $provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/php-app',
            'ssl' => [
                'enabled' => true,
                'type' => 'custom',
                'certificate' => 'test-certificate',
                'private_key' => 'test-key',
                'ca_bundle' => 'test-chain',
            ],
        ]),
    );

    expect($result)->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'SSL', 'install_ssl'))->toBe([[
            'module' => 'SSL',
            'function' => 'install_ssl',
            'parameters' => [
                'domain' => 'app.example.com',
                'cert' => 'test-certificate',
                'key' => 'test-key',
                'cabundle' => 'test-chain',
            ],
            'method' => 'POST',
            'surface' => 'uapi',
        ]]);
});

test('dns email and ftp resources are reconciled without leaking credentials and safely destroyed', function (bool $dnsRemoved): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);
    $soa = [
        'type' => 'record',
        'line_index' => 0,
        'record_type' => 'SOA',
        'dname_b64' => \base64_encode('example.com.'),
        'data_b64' => \array_map('\base64_encode', [
            'ns.example.com.',
            'hostmaster.example.com.',
            '2026072801',
            '3600',
            '1800',
            '1209600',
            '86400',
        ]),
        'ttl' => 86400,
    ];
    $txt = [
        'type' => 'record',
        'line_index' => 9,
        'record_type' => 'TXT',
        'dname_b64' => \base64_encode('_shipper.app.example.com.'),
        'data_b64' => [\base64_encode('verification-token')],
        'ttl' => 300,
    ];
    $client->responseQueues['uapi:DNS:parse_zone'] = [
        $client->success([$soa]),
        $client->success([$soa, $txt]),
        $client->success($dnsRemoved ? [$soa] : [$soa, $txt]),
    ];
    $client->responses['uapi:Email:list_pops'] = $client->success([]);
    $client->responses['uapi:Email:list_forwarders'] = $client->success([]);
    $client->responses['uapi:Ftp:list_ftp'] = $client->success([]);
    $profile = new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/account-resources',
        'runtime' => ['type' => 'static'],
        'cpanel' => [
            'archive_extraction' => 'direct',
            'dns_zone' => 'example.com',
            'dns_records' => [
                'verification' => [
                    'name' => '_shipper.app.example.com',
                    'type' => 'TXT',
                    'data' => ['verification-token'],
                    'ttl' => 300,
                ],
            ],
            'email_accounts' => [
                'deploy' => [
                    'address' => 'deploy@app.example.com',
                    'password' => 'mail-secret',
                    'quota' => 25,
                    'delete_data' => true,
                ],
            ],
            'email_forwarders' => [
                'alerts' => [
                    'address' => 'alerts@app.example.com',
                    'forward_to' => 'deploy@app.example.com',
                ],
            ],
            'ftp_accounts' => [
                'shipperdeploy' => [
                    'domain' => 'app.example.com',
                    'password' => 'ftp-secret',
                    'quota' => 50,
                    'home_directory' => 'account-resources',
                ],
            ],
        ],
    ]);

    expect($provider->apply(new CpanelTestProject(cpanelProviderFixture()), $profile))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'DNS', 'mass_edit_zone'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Email', 'add_pop'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Email', 'add_forwarder'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Ftp', 'add_ftp'))->toHaveCount(1);

    $manifest = \json_decode($client->uploadedFiles['.shipper-manifest.json'], true);
    expect($manifest['dns_records'][0]['created'])->toBeTrue()
        ->and($manifest['email_accounts'][0]['created'])->toBeTrue()
        ->and($manifest['email_forwarders'][0]['created'])->toBeTrue()
        ->and($manifest['ftp_accounts'][0]['created'])->toBeTrue()
        ->and(\json_encode($manifest))->not->toContain(
            'verification-token',
            'mail-secret',
            'ftp-secret',
        );

    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => \json_encode($manifest, JSON_THROW_ON_ERROR),
    ]);

    expect($provider->destroy(new CpanelTestProject('.'), $profile))->toBe($dnsRemoved)
        ->and(cpanelProviderCalls($client, 'uapi', 'DNS', 'mass_edit_zone'))->toHaveCount(2);

    if (! $dnsRemoved) {
        expect($provider->getLastError())->toContain('still lists Shipper-managed DNS record')
            ->not->toContain('verification-token');
        expect(cpanelProviderCalls($client, 'uapi', 'Email', 'delete_pop'))->toBeEmpty()
            ->and(cpanelProviderCalls($client, 'uapi', 'Email', 'delete_forwarder'))->toBeEmpty()
            ->and(cpanelProviderCalls($client, 'uapi', 'Ftp', 'delete_ftp'))->toBeEmpty();
        $deploymentTrashCalls = \array_filter(
            cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop'),
            static fn (array $call): bool => ($call['parameters']['op'] ?? null) === 'trash'
                && ($call['parameters']['sourcefiles'] ?? null) === 'account-resources',
        );
        expect($deploymentTrashCalls)->toBeEmpty();

        $client->responseQueues['uapi:DNS:parse_zone'] = [
            $client->success([$soa, $txt]),
            $client->success([$soa]),
        ];
        expect($provider->destroy(new CpanelTestProject('.'), $profile))->toBeTrue()
            ->and(cpanelProviderCalls($client, 'uapi', 'DNS', 'mass_edit_zone'))->toHaveCount(3);
    }

    expect(cpanelProviderCalls($client, 'uapi', 'Email', 'delete_pop'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Email', 'delete_forwarder'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Ftp', 'delete_ftp'))->toHaveCount(1);

    $dnsDelete = cpanelProviderCalls($client, 'uapi', 'DNS', 'mass_edit_zone')[1];
    $mailDelete = cpanelProviderCalls($client, 'uapi', 'Email', 'delete_pop')[0];
    $ftpDelete = cpanelProviderCalls($client, 'uapi', 'Ftp', 'delete_ftp')[0];
    expect($dnsDelete['parameters']['remove'])->toBe([9])
        ->and($mailDelete['parameters'])->not->toHaveKey('flags')
        ->and($ftpDelete['parameters']['destroy'])->toBe(0);
})->with([
    'confirmed DNS removal' => true,
    'cPanel acknowledges removal but retains the DNS record' => false,
]);

test('node applications are registered with passenger', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);
    $client->responses['uapi:PassengerApps:list_applications'] = $client->success([]);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture([
            'app.js' => 'console.log("ready");',
            'package.json' => '{"scripts":{"start":"node app.js"}}',
        ])),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/node-app',
            'runtime' => [
                'type' => 'nodejs',
                'application_root' => 'node-app',
                'install_dependencies' => true,
            ],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'PassengerApps', 'register_application'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'PassengerApps', 'ensure_deps'))->toHaveCount(1);

    $registration = cpanelProviderCalls($client, 'uapi', 'PassengerApps', 'register_application')[0];
    $dependencies = cpanelProviderCalls($client, 'uapi', 'PassengerApps', 'ensure_deps')[0];
    expect($registration['parameters']['path'])->toBe('/node-app')
        ->and($registration['parameters']['domain'])->toBe('app.example.com')
        ->and($dependencies['parameters']['app_path'])->toBe('/node-app')
        ->and($dependencies['parameters']['type'])->toBe('npm')
        ->and($client->uploadedPaths)->toHaveKey('node-app/tmp/restart.txt');
});

test('git deployment creates updates and deploys a cpanel repository', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'git',
    ]);
    $repositoryRoot = '/home/shipper/.shipper/repositories/sample/production';
    $client->responseQueues['uapi:VersionControl:retrieve'] = [
        $client->success([]),
        $client->success([]),
        $client->success([['repository_root' => $repositoryRoot]]),
    ];

    expect($provider->apply(
        new CpanelTestProject('.', [
            'url' => 'https://github.com/shippercli/sample.git',
        ]),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/git-app',
            'runtime' => ['type' => 'static'],
            'cpanel' => [
                'git_repository_timeout' => 1,
                'git_repository_interval_ms' => 0,
            ],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'VersionControl', 'retrieve'))->toHaveCount(3)
        ->and(cpanelProviderCalls($client, 'uapi', 'VersionControl', 'create'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'VersionControl', 'update'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'VersionControlDeployment', 'create'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Fileman', 'mkdir'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'upload', 'Fileman', 'upload_files'))->toHaveCount(1)
        ->and($client->uploadedArchiveEntries)->toBe([])
        ->and($client->uploadedFiles)->toHaveKey('.shipper-manifest.json');

    $create = cpanelProviderCalls($client, 'uapi', 'VersionControl', 'create')[0];
    $update = cpanelProviderCalls($client, 'uapi', 'VersionControl', 'update')[0];
    $deploy = cpanelProviderCalls($client, 'uapi', 'VersionControlDeployment', 'create')[0];
    expect($create['parameters']['repository_root'])->toBe($repositoryRoot)
        ->and($update['parameters']['repository_root'])->toBe($repositoryRoot)
        ->and($deploy['parameters']['repository_root'])->toBe($repositoryRoot);
});

test('git deployment reports a redacted cpanel clone failure', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'git',
    ]);
    $repositoryRoot = '/home/shipper/.shipper/repositories/sample/production';
    $logPath = '/home/shipper/.cpanel/logs/vc_git_create.log';
    $client->responseQueues['uapi:VersionControl:retrieve'] = [
        $client->success([]),
        $client->success([]),
    ];
    $client->responses['uapi:VersionControl:create'] = $client->success([
        'repository_root' => $repositoryRoot,
        'tasks' => [
            ['args' => ['log_file' => $logPath]],
        ],
    ]);
    $client->responseQueues['uapi:Fileman:get_file_content'] = [
        $client->success(),
        $client->success([
            'content' => "Cloning...\nfatal: unable to access 'https://token@github.com/shippercli/sample.git': Could not resolve host: github.com\n",
        ]),
    ];

    expect($provider->apply(
        new CpanelTestProject('.', [
            'url' => 'https://github.com/shippercli/sample.git',
        ]),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/git-app',
            'runtime' => ['type' => 'static'],
            'cpanel' => [
                'git_repository_timeout' => 1,
                'git_repository_interval_ms' => 0,
            ],
        ]),
    ))->toBeFalse()
        ->and($provider->getLastError())
        ->toBe("cPanel Git repository creation failed: fatal: unable to access 'https://***@github.com/shippercli/sample.git': Could not resolve host: github.com");
    $reads = cpanelProviderCalls($client, 'uapi', 'Fileman', 'get_file_content');
    expect(\array_column(\array_column($reads, 'parameters'), 'file'))->toContain(\basename($logPath));
});

test('git deployment waits for the current task instead of a historical success', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'git',
    ]);
    $repositoryRoot = '/home/shipper/.shipper/repositories/sample/production';
    $oldTask = [
        'task_id' => 'old-task',
        'deploy_id' => 1,
        'repository_root' => $repositoryRoot,
        'timestamps' => ['queued' => 1, 'succeeded' => 2],
    ];
    $currentTask = [
        'task_id' => 'current-task',
        'deploy_id' => 2,
        'repository_root' => $repositoryRoot,
        'timestamps' => ['queued' => 3],
    ];
    $client->responseQueues['uapi:VersionControl:retrieve'] = [
        $client->success([]),
        $client->success([['repository_root' => $repositoryRoot]]),
    ];
    $client->responses['uapi:VersionControlDeployment:create'] = $client->success($currentTask);
    $client->responseQueues['uapi:VersionControlDeployment:retrieve'] = [
        $client->success([$oldTask]),
        $client->success([$oldTask, $currentTask]),
        $client->success([
            $oldTask,
            [...$currentTask, 'timestamps' => ['queued' => 3, 'active' => 4, 'succeeded' => 5]],
        ]),
    ];

    expect($provider->apply(
        new CpanelTestProject('.', [
            'url' => 'https://github.com/shippercli/sample.git',
        ]),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/git-app',
            'runtime' => ['type' => 'static'],
            'cpanel' => [
                'git_repository_timeout' => 1,
                'git_repository_interval_ms' => 0,
                'git_deployment_timeout' => 1,
                'git_deployment_interval_ms' => 0,
            ],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls(
            $client,
            'uapi',
            'VersionControlDeployment',
            'retrieve',
        ))->toHaveCount(3);

    $manifest = \json_decode($client->uploadedFiles['.shipper-manifest.json'], true, flags: JSON_THROW_ON_ERROR);
    expect($manifest['deployment']['task']['task_id'])->toBe('current-task')
        ->and($manifest['deployment']['task']['timestamps'])->toHaveKey('succeeded');
});

test('missing subdomains are created with the current uapi surface', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:DomainInfo:domains_data'] = $client->success([
        'main_domain' => 'example.com',
        'sub_domains' => [],
    ]);
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
        'deployment_method' => 'fileman',
    ], $client);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'preview.example.com',
            'deploy_path' => '/preview',
            'runtime' => ['type' => 'static'],
            'cpanel' => ['domain_type' => 'subdomain'],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'SubDomain', 'addsubdomain'))->toHaveCount(1);
});

test('domain creation reconciles cpanel state after a timeout response', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responseQueues['uapi:DomainInfo:domains_data'] = [
        $client->success([
            'main_domain' => 'example.com',
            'addon_domains' => [],
        ]),
        $client->success([
            'main_domain' => 'example.com',
            'addon_domains' => [],
        ]),
        $client->success([
            'main_domain' => 'example.com',
            'addon_domains' => ['app.shippercli.com'],
        ]),
    ];
    $client->responses['api2:AddonDomain:addaddondomain'] = [
        'success' => false,
        'message' => 'Operation timed out after 60002 milliseconds',
        'data' => null,
        'raw' => [],
    ];
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
        'deployment_method' => 'fileman',
    ], $client);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.shippercli.com',
            'deploy_path' => '/app',
            'runtime' => ['type' => 'static'],
            'cpanel' => [
                'domain_type' => 'addon',
                'archive_extraction' => 'direct',
                'domain_reconciliation_timeout' => 1,
                'domain_reconciliation_interval_ms' => 0,
            ],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'api2', 'AddonDomain', 'addaddondomain'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'DomainInfo', 'domains_data'))->toHaveCount(3);

    $manifest = \json_decode($client->uploadedFiles['.shipper-manifest.json'], true);
    expect($manifest['domain']['created'])->toBeTrue();
});

test('alias creation reconciles cpanel state after a timeout response', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responses['api2:Park:park'] = [
        'success' => false,
        'message' => 'cURL error 28: Operation timed out after 60002 milliseconds',
        'data' => null,
        'raw' => [],
    ];
    $client->responseQueues['api2:Park:listparkeddomains'] = [
        $client->success([]),
        $client->success([]),
    ];
    $client->responseQueues['api2:AddonDomain:listaddondomains'] = [
        $client->success([]),
        $client->success([
            ['domain' => 'alias.app.example.com'],
        ]),
    ];
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'aliases' => ['alias.app.example.com'],
            'deploy_path' => '/app',
            'runtime' => ['type' => 'static'],
            'cpanel' => [
                'archive_extraction' => 'direct',
                'alias_reconciliation_timeout' => 1,
                'alias_reconciliation_interval_ms' => 0,
            ],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'api2', 'Park', 'park'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Park', 'listparkeddomains'))->toHaveCount(2)
        ->and(cpanelProviderCalls($client, 'api2', 'AddonDomain', 'listaddondomains'))->toHaveCount(2);

    $manifest = \json_decode($client->uploadedFiles['.shipper-manifest.json'], true);
    expect($manifest['aliases'][0]['created'])->toBeTrue();
});

test('custom operations expose uapi api2 and whm surfaces', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/custom',
            'runtime' => ['type' => 'static'],
            'cpanel' => [
                'operations' => [
                    'before_apply' => [
                        [
                            'api' => 'uapi',
                            'module' => 'Email',
                            'function' => 'list_pops',
                            'parameters' => ['domain' => '${DOMAIN}'],
                        ],
                        [
                            'api' => 'api2',
                            'module' => 'Cron',
                            'function' => 'listcron',
                        ],
                        [
                            'api' => 'whm',
                            'function' => 'version',
                        ],
                    ],
                ],
            ],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'Email', 'list_pops'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Cron', 'listcron'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'whm', '', 'version'))->toHaveCount(1);

    $emailCall = cpanelProviderCalls($client, 'uapi', 'Email', 'list_pops')[0];
    expect($emailCall['parameters']['domain'])->toBe('app.example.com');
});

test('destroy removes only resources recorded as created in the shipper manifest', function (): void {
    $client = new FakeCpanelApiClient;
    $manifest = [
        'project' => 'sample',
        'profile' => 'production',
        'domain' => [
            'domain' => 'preview.example.com',
            'type' => 'subdomain',
            'created' => true,
        ],
        'aliases' => [
            ['domain' => 'alias.example.com', 'created' => true],
        ],
        'deploy_path' => '/preview',
        'deployment' => [
            'method' => 'git',
            'repository_created' => true,
            'repository_root' => '/home/shipper/preview',
        ],
        'passenger' => [
            'name' => 'shipper-sample-production',
            'created' => true,
        ],
        'databases' => [
            [
                'type' => 'mysql',
                'name' => 'shipper_preview',
                'user' => 'shipper_preview',
                'database_created' => true,
                'user_created' => true,
            ],
        ],
        'cron' => [
            ['linekey' => '42'],
        ],
    ];
    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => \json_encode($manifest, JSON_THROW_ON_ERROR),
    ]);
    $client->responses['uapi:Fileman:list_files'] = $client->success([
        ['file' => '20260727010101-deadbeef.tar.gz'],
    ]);
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
    ], $client);

    expect($provider->destroy(
        new CpanelTestProject('.'),
        new CpanelTestProfile([
            'domain' => 'preview.example.com',
            'deploy_path' => '/preview',
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'api2', 'Cron', 'remove_line'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'PassengerApps', 'unregister_application'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Mysql', 'delete_user'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Mysql', 'delete_database'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'VersionControl', 'delete'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Park', 'unpark'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'SubDomain', 'delsubdomain'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop'))->toHaveCount(2);

    $manifestRead = cpanelProviderCalls($client, 'uapi', 'Fileman', 'get_file_content')[0];
    expect($manifestRead['parameters']['dir'])->toBe('/home/shipper/preview');

    $fileDeletes = cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop');
    expect($fileDeletes[0]['parameters']['sourcefiles'])->toBe('.shipper/releases/sample/production')
        ->and($fileDeletes[1]['parameters']['sourcefiles'])->toBe('preview');

    $domainDelete = cpanelProviderCalls($client, 'api2', 'SubDomain', 'delsubdomain')[0];
    expect($domainDelete['parameters']['domain'])->toBe('preview.example.com');
});

test('destroy sends the internal subdomain when deleting an addon domain', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => \json_encode([
            'project' => 'sample',
            'profile' => 'production',
            'domain' => [
                'domain' => 'app.shippercli.com',
                'type' => 'addon',
                'created' => true,
                'primary_domain' => 'example.com',
            ],
            'deploy_path' => '/app',
        ], JSON_THROW_ON_ERROR),
    ]);
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
    ], $client);

    expect($provider->destroy(
        new CpanelTestProject('.'),
        new CpanelTestProfile([
            'domain' => 'app.shippercli.com',
            'deploy_path' => '/app',
        ]),
    ))->toBeTrue();

    $domainDelete = cpanelProviderCalls($client, 'api2', 'AddonDomain', 'deladdondomain')[0];
    expect($domainDelete['parameters'])->toMatchArray([
        'domain' => 'app.shippercli.com',
        'subdomain' => 'app-shippercli-com_example.com',
    ]);
});

test('destroy reconciles an ambiguous addon deletion against the domain inventory', function (array $inventories, bool $removed): void {
    $client = new FakeCpanelApiClient;
    $domain = 'app.shippercli.com';
    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => \json_encode([
            'project' => 'sample',
            'profile' => 'production',
            'domain' => ['domain' => $domain, 'type' => 'addon', 'created' => true, 'primary_domain' => 'example.com'],
            'deploy_path' => '/app',
        ], JSON_THROW_ON_ERROR),
    ]);
    $client->responses['api2:AddonDomain:deladdondomain'] = [
        'success' => false, 'message' => 'cPanel API request timed out', 'data' => null, 'raw' => [],
    ];
    $client->responseQueues['uapi:DomainInfo:list_domains'] = \array_map($client->success(...), $inventories);
    $provider = cpanelProviderWithExistingDomain($client);

    expect($provider->destroy(
        new CpanelTestProject('.'),
        new CpanelTestProfile([
            'domain' => $domain,
            'deploy_path' => '/app',
            'cpanel' => [
                'domain_reconciliation_timeout' => \count($inventories) > 1 ? 1 : 0,
                'domain_reconciliation_interval_ms' => 0,
            ],
        ]),
    ))->toBe($removed)
        ->and(cpanelProviderCalls($client, 'api2', 'AddonDomain', 'deladdondomain'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'DomainInfo', 'list_domains'))->toHaveCount(\count($inventories))
        ->and(cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop'))->toHaveCount($removed ? 1 : 0);

    if (! $removed) {
        expect($provider->getLastError())->toContain('cPanel API request timed out');
    }
})->with([
    'domain is absent' => [
        [
            ['main_domain' => 'example.com', 'addon_domains' => ['app.shippercli.com'], 'sub_domains' => [], 'parked_domains' => []],
            ['main_domain' => 'example.com', 'addon_domains' => [], 'sub_domains' => [], 'parked_domains' => []],
        ],
        true,
    ],
    'domain is still present' => [
        [['main_domain' => 'example.com', 'addon_domains' => ['APP.SHIPPERCLI.COM'], 'sub_domains' => [], 'parked_domains' => []]],
        false,
    ],
    'inventory is incomplete' => [
        [['main_domain' => 'example.com', 'addon_domains' => [], 'sub_domains' => []]],
        false,
    ],
]);

test('destroy protects the account web root', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => \json_encode([
            'project' => 'sample',
            'profile' => 'production',
            'domain' => ['created' => false],
            'deploy_path' => '/public_html',
        ], JSON_THROW_ON_ERROR),
    ]);
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
    ], $client);

    expect($provider->destroy(
        new CpanelTestProject('.'),
        new CpanelTestProfile([
            'domain' => 'example.com',
            'deploy_path' => '/public_html',
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'api2', 'Fileman', 'fileop'))->toHaveCount(0);
});

test('provider reports cpanel API failures without throwing from apply', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:Features:list_features'] = [
        'success' => false,
        'message' => 'Authentication failed',
        'data' => null,
        'raw' => [],
    ];
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'invalid',
    ], $client);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
        ]),
    ))->toBeFalse()
        ->and($provider->getLastError())->toContain('Authentication failed');
});

test('initial apply succeeds when the domain retry checkpoint cannot be uploaded', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:DomainInfo:domains_data'] = $client->success([
        'main_domain' => 'example.com',
        'sub_domains' => [],
    ]);
    $client->responseQueues['upload:Fileman:upload_files'] = [
        ['success' => false, 'message' => 'Upload unavailable', 'data' => null, 'raw' => []],
    ];
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
        'deployment_method' => 'fileman',
    ], $client);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'preview.example.com',
            'deploy_path' => '/preview',
            'runtime' => ['type' => 'static'],
            'cpanel' => ['domain_type' => 'subdomain', 'archive_extraction' => 'direct'],
        ]),
    ))->toBeTrue();

    $manifest = \json_decode($client->uploadedFiles['.shipper-manifest.json'], true);
    expect($manifest['domain']['created'])->toBeTrue();
});

test('retry after a failed first apply checks the current document root', function (
    ?string $documentRoot,
    bool $cleanupFails = false,
): void {
    $client = new FakeCpanelApiClient;
    $client->responseQueues['uapi:DomainInfo:domains_data'] = [
        $client->success(['main_domain' => 'example.com', 'sub_domains' => []]),
        $client->success([
            'main_domain' => 'example.com',
            'sub_domains' => [['servername' => 'preview.example.com']],
        ]),
    ];
    $client->responseQueues['api2:Fileman:mkdir'] = [
        ['success' => false, 'message' => 'Directory operation failed', 'data' => null, 'raw' => []],
    ];
    $config = [
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
        'deployment_method' => 'fileman',
    ];
    $provider = new CpanelProvider($config, $client);
    $project = new CpanelTestProject(cpanelProviderFixture());
    $profile = new CpanelTestProfile([
        'domain' => 'preview.example.com',
        'deploy_path' => '/preview',
        'runtime' => ['type' => 'static'],
        'cpanel' => ['domain_type' => 'subdomain', 'archive_extraction' => 'direct'],
    ]);

    expect($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain('Directory operation failed');

    expect($client->uploadedFiles)->not->toHaveKey('.shipper-manifest.json');
    $checkpoint = \array_key_first($client->uploadedFiles);
    expect($checkpoint)->toStartWith('.shipper-domain-');
    $client->responseQueues['uapi:DomainInfo:single_domain_data'] = [
        $client->success(['documentroot' => $documentRoot]),
    ];
    if ($cleanupFails) {
        $client->responses['api2:Fileman:fileop'] = [
            'success' => false,
            'message' => 'Trash unavailable',
            'data' => null,
            'raw' => [],
        ];
    }
    $provider = new CpanelProvider($config, $client);

    if ($documentRoot !== '/home/shipper/preview') {
        expect($provider->apply($project, $profile))->toBeFalse()
            ->and($provider->getLastError())->toContain('Unable to verify the cPanel domain document root')
            ->and($client->uploadedFiles)->not->toHaveKey('.shipper-manifest.json')
            ->and(cpanelProviderCalls($client, 'uapi', 'SubDomain', 'addsubdomain'))->toHaveCount(1);

        return;
    }

    expect($provider->apply($project, $profile))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'SubDomain', 'addsubdomain'))->toHaveCount(1);

    $manifest = \json_decode($client->uploadedFiles['.shipper-manifest.json'], true);
    expect($manifest['domain']['type'])->toBe('subdomain')
        ->and($manifest['domain']['created'])->toBeFalse()
        ->and(\array_key_exists($checkpoint, $client->uploadedFiles))->toBe($cleanupFails);

    if ($cleanupFails) {
        $client->responses['uapi:Fileman:get_file_content'] = $client->success([
            'content' => $client->uploadedFiles['.shipper-manifest.json'],
        ]);
        $client->responses['uapi:DomainInfo:domains_data'] =
            $client->success(['main_domain' => 'example.com', 'sub_domains' => ['preview.example.com']]);
        expect($provider->apply($project, $profile))->toBeTrue()
            ->and(cpanelProviderCalls($client, 'uapi', 'DomainInfo', 'single_domain_data'))->toHaveCount(1);
    }
})->with([
    'matching root' => ['/home/shipper/preview'],
    'checkpoint cleanup fails' => ['/home/shipper/preview', true],
    'repointed domain' => ['/home/shipper/replacement'],
    'missing root' => [null],
]);

test('repeated apply preserves ownership needed for safe destroy', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responseQueues['uapi:DomainInfo:domains_data'] = [
        $client->success([
            'main_domain' => 'example.com',
            'addon_domains' => [],
        ]),
        $client->success([
            'main_domain' => 'example.com',
            'addon_domains' => ['app.shippercli.com'],
        ]),
    ];
    $client->responseQueues['uapi:Mysql:list_databases'] = [
        $client->success([]),
        $client->success([['database' => 'shipper_app']]),
    ];
    $client->responseQueues['uapi:Mysql:list_users'] = [
        $client->success([]),
        $client->success([['user' => 'shipper_app']]),
    ];
    $client->responseQueues['uapi:VersionControl:retrieve'] = [
        $client->success([]),
        $client->success([['repository_root' => '/home/shipper/.shipper/repositories/sample/production']]),
        $client->success([['repository_root' => '/home/shipper/.shipper/repositories/sample/production']]),
    ];
    $client->responseQueues['uapi:PassengerApps:list_applications'] = [
        $client->success([]),
        $client->success([['name' => 'shipper-sample-production']]),
    ];
    $client->responseQueues['api2:Park:park'] = [
        $client->success(),
        [
            'success' => false,
            'message' => 'The domain already exists',
            'data' => null,
            'raw' => [],
        ],
    ];
    $provider = new CpanelProvider([
        'host' => 'cpanel.example.com',
        'username' => 'shipper',
        'password' => 'secret',
        'deployment_method' => 'git',
    ], $client);
    $project = new CpanelTestProject('.', [
        'url' => 'https://github.com/shippercli/sample.git',
    ]);
    $profile = new CpanelTestProfile([
        'domain' => 'app.shippercli.com',
        'deploy_path' => '/app',
        'aliases' => ['www.app.shippercli.com'],
        'runtime' => [
            'type' => 'nodejs',
            'application_root' => 'app',
        ],
        'databases' => [
            'main' => [
                'type' => 'mysql',
                'name' => 'app',
                'user' => 'app',
                'password' => 'database-secret',
            ],
        ],
        'cpanel' => [
            'domain_type' => 'addon',
            'git_repository_timeout' => 1,
            'git_repository_interval_ms' => 0,
        ],
    ]);

    expect($provider->apply($project, $profile))->toBeTrue();
    $firstManifest = $client->uploadedFiles['.shipper-manifest.json'];
    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => $firstManifest,
    ]);

    expect($provider->apply($project, $profile))->toBeTrue();
    $secondManifestJson = $client->uploadedFiles['.shipper-manifest.json'];
    $secondManifest = \json_decode($secondManifestJson, true);

    expect($secondManifest['domain']['created'])->toBeTrue()
        ->and($secondManifest['aliases'][0]['created'])->toBeTrue()
        ->and($secondManifest['databases'][0]['database_created'])->toBeTrue()
        ->and($secondManifest['databases'][0]['user_created'])->toBeTrue()
        ->and($secondManifest['passenger']['created'])->toBeTrue()
        ->and($secondManifest['deployment']['repository_created'])->toBeTrue();

    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => $secondManifestJson,
    ]);

    expect($provider->destroy($project, $profile))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'PassengerApps', 'unregister_application'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Mysql', 'delete_user'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Mysql', 'delete_database'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'VersionControl', 'delete'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'Park', 'unpark'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'api2', 'AddonDomain', 'deladdondomain'))->toHaveCount(1);
});

test('apply refuses to overwrite another deployment manifest', function (): void {
    $client = new FakeCpanelApiClient;
    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => \json_encode([
            'project' => 'another-project',
            'profile' => 'production',
            'deploy_path' => '/app',
        ], JSON_THROW_ON_ERROR),
    ]);
    $provider = cpanelProviderWithExistingDomain($client);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
        ]),
    ))->toBeFalse()
        ->and($provider->getLastError())
        ->toBe('Refusing cPanel apply because the Shipper manifest belongs to another deployment')
        ->and(cpanelProviderCalls($client, 'uapi', 'Features', 'list_features'))->toHaveCount(0);
});

test('apply archives the previous managed release before deployment', function (bool $directoryAlreadyExists): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);
    $manifest = [
        'project' => 'sample',
        'profile' => 'production',
        'deploy_path' => '/app',
    ];
    $client->responseQueues['uapi:Fileman:get_file_content'] = [
        $client->success(['content' => \json_encode($manifest, JSON_THROW_ON_ERROR)]),
        $client->success(['content' => "0\n"]),
    ];
    $client->responses['api2:Cron:add_line'] = $client->success([['linekey' => '91']]);
    if ($directoryAlreadyExists) {
        $client->responseQueues['api2:Fileman:mkdir'] = [
            ['success' => false, 'message' => 'cPanel API reported failure', 'data' => null, 'raw' => []],
        ];
        $client->responses['api2:Fileman:statfiles'] = $client->success([
            ['fullpath' => '/home/shipper/.shipper', 'type' => 'dir', 'exists' => 1],
        ]);
    }

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
            'runtime' => ['type' => 'static'],
            'cpanel' => [
                'archive_extraction' => 'direct',
                'backup_before_deploy' => true,
            ],
        ]),
    ))->toBeTrue();

    $backupTask = cpanelProviderCalls($client, 'api2', 'Cron', 'add_line')[0];
    $writtenManifest = \json_decode($client->uploadedFiles['.shipper-manifest.json'], true);
    expect($backupTask['parameters']['command'])
        ->toContain('/usr/bin/tar')
        ->toContain(' -czf ')
        ->toContain('/.shipper/releases/sample/production/')
        ->not->toContain('%')
        ->and($writtenManifest['previous_release']['id'])->toMatch('/^\d{14}-[a-f0-9]{8}$/');
    if ($directoryAlreadyExists) {
        expect(cpanelProviderCalls($client, 'api2', 'Fileman', 'statfiles')[0]['parameters'])
            ->toBe(['dir' => '.', 'files' => '.shipper']);
    }
})->with(['creates directories' => [false], 'reuses existing hidden directory' => [true]]);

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

test('rollback restores a selected managed release archive', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client);
    $manifest = [
        'project' => 'sample',
        'profile' => 'production',
        'deploy_path' => '/app',
    ];
    $release = '20260727010101-deadbeef.tar.gz';
    $client->responseQueues['uapi:Fileman:get_file_content'] = [
        $client->success(['content' => \json_encode($manifest, JSON_THROW_ON_ERROR)]),
        $client->success(['content' => "0\n"]),
    ];
    $client->responses['uapi:Fileman:list_files'] = $client->success([
        ['file' => $release],
    ]);
    $client->responses['api2:Cron:add_line'] = $client->success([['linekey' => '92']]);

    expect($provider->rollback(
        new CpanelTestProject('.'),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
        ]),
        '20260727010101-deadbeef',
    ))->toBeTrue();

    $restoreTask = cpanelProviderCalls($client, 'api2', 'Cron', 'add_line')[0];
    expect($restoreTask['parameters']['command'])
        ->toContain(' -xzf ')
        ->toContain('/.shipper/releases/sample/production/'.$release);
});

test('status reports manifest deployment resource usage and releases', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client);
    $client->responses['uapi:Fileman:get_file_content'] = $client->success([
        'content' => \json_encode([
            'project' => 'sample',
            'profile' => 'production',
            'deploy_path' => '/app',
            'applied_at' => '2026-07-27T01:02:03+00:00',
            'runtime' => ['type' => 'php', 'php_ini' => ['sendmail_path' => 'private-status-token']],
            'deployment' => [
                'method' => 'git',
                'repository_root' => '/home/shipper/app',
                'task' => [
                    'task_id' => 'current-task',
                    'deploy_id' => 2,
                    'command' => 'echo private-status-token',
                ],
            ],
            'previous_release' => [
                'id' => '20260727010101-deadbeef',
                'filename' => '20260727010101-deadbeef.tar.gz',
            ],
        ], JSON_THROW_ON_ERROR),
    ]);
    $client->responses['uapi:ResourceUsage:get_usages'] = $client->success([
        ['id' => 'diskusage', 'usage' => 42],
    ]);
    $client->responses['uapi:VersionControlDeployment:retrieve'] = $client->success([
        ['task_id' => 'old-task', 'deploy_id' => 1, 'state' => 'succeeded'],
        ['task_id' => 'current-task', 'deploy_id' => 2, 'state' => 'succeeded', 'output' => 'private-status-token'],
    ]);
    $client->responses['uapi:Fileman:list_files'] = $client->success([
        ['file' => '20260727010101-deadbeef.tar.gz'],
    ]);

    $status = $provider->status(
        new CpanelTestProject('.'),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
        ]),
    );

    expect(json_encode($status, JSON_THROW_ON_ERROR))->not->toContain('private-status-token');

    expect($status['state'])->toBe('deployed')
        ->and($status['manifest_matches'])->toBeTrue()
        ->and($status['deployment']['method'])->toBe('git')
        ->and($status['previous_release']['id'])->toBe('20260727010101-deadbeef')
        ->and($status['deployment_status']['available'])->toBeTrue()
        ->and($status['deployment_status']['data'])->toHaveCount(1)
        ->and($status['deployment_status']['data'][0]['task_id'])->toBe('current-task')
        ->and($status['resource_usage']['data'][0]['usage'])->toBe(42)
        ->and($status['releases'][0]['id'])->toBe('20260727010101-deadbeef');
});

test('logs normalize cpanel site error entries and enforce the requested limit', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client);
    $client->responses['uapi:Stats:get_site_errors'] = $client->success([
        "first line\nsecond line",
        ['message' => 'third line'],
    ]);

    $logs = $provider->logs(
        new CpanelTestProject('.'),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
        ]),
        2,
    );

    expect($logs)->toBe(['second line', 'third line']);
    $call = cpanelProviderCalls($client, 'uapi', 'Stats', 'get_site_errors')[0];
    expect($call['parameters']['maxlines'])->toBe(2)
        ->and($call['parameters']['domain'])->toBe('app.example.com');
});

test('python and ruby applications install passenger dependencies', function (
    string $runtime,
    string $manager,
): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);
    $client->responses['uapi:PassengerApps:list_applications'] = $client->success([]);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
            'runtime' => [
                'type' => $runtime,
                'application_root' => 'app',
                'install_dependencies' => true,
            ],
            'cpanel' => ['archive_extraction' => 'direct'],
        ]),
    ))->toBeTrue();

    $dependencies = cpanelProviderCalls($client, 'uapi', 'PassengerApps', 'ensure_deps')[0];
    expect($dependencies['parameters']['type'])->toBe($manager);
})->with([
    'Python and pip' => ['python', 'pip'],
    'Ruby and gem' => ['ruby', 'gem'],
]);

test('postgresql databases users and privileges use the cpanel postgresql API', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'fileman',
    ]);

    expect($provider->apply(
        new CpanelTestProject(cpanelProviderFixture()),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
            'runtime' => ['type' => 'static'],
            'databases' => [
                'main' => [
                    'type' => 'postgresql',
                    'name' => 'app',
                    'user' => 'app',
                    'password' => 'database-secret',
                ],
            ],
            'cpanel' => ['archive_extraction' => 'direct'],
        ]),
    ))->toBeTrue()
        ->and(cpanelProviderCalls($client, 'uapi', 'Postgresql', 'create_database'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Postgresql', 'create_user'))->toHaveCount(1)
        ->and(cpanelProviderCalls($client, 'uapi', 'Postgresql', 'grant_all_privileges'))->toHaveCount(1)
        ->and($client->uploadedFiles['.env'])->toContain(
            'DB_CONNECTION="pgsql"',
            'DB_DATABASE="shipper_app"',
        );
});

test('explicit git deployment reports unavailable account features precisely', function (): void {
    $client = new FakeCpanelApiClient;
    $provider = cpanelProviderWithExistingDomain($client, [
        'deployment_method' => 'git',
    ]);
    $client->responses['uapi:VersionControl:retrieve'] = [
        'success' => false,
        'message' => 'Git Version Control is not enabled for this account',
        'data' => null,
        'raw' => [],
    ];

    expect($provider->apply(
        new CpanelTestProject('.', ['url' => 'https://github.com/shippercli/sample.git']),
        new CpanelTestProfile([
            'domain' => 'app.example.com',
            'deploy_path' => '/app',
        ]),
    ))->toBeFalse()
        ->and($provider->getLastError())
        ->toBe('List cPanel Git repositories failed: Git Version Control is not enabled for this account');
});

test('git status summaries reject malformed responses and hide remote errors', function (array $input, string $message): void {
    $provider = cpanelProviderWithExistingDomain(new FakeCpanelApiClient);
    $method = new ReflectionMethod($provider, 'scopeGitDeploymentStatus');
    expect($method->invoke($provider, $input, null))->toBe([
        'available' => false,
        'error' => $message,
    ]);
})->with([
    [['available' => false, 'error' => 'private-status-token'], 'cPanel Git deployment status is unavailable.'],
    [['available' => true, 'data' => 'private-status-token'], 'cPanel Git deployment status is unreadable.'],
    [['available' => true, 'data' => ['command' => 'private-status-token']], 'cPanel Git deployment status is unreadable.'],
    [['available' => true, 'data' => ['private-status-token']], 'cPanel Git deployment status is unreadable.'],
]);

test('git status without a saved task still filters raw output', function (): void {
    $provider = cpanelProviderWithExistingDomain(new FakeCpanelApiClient);
    $method = new ReflectionMethod($provider, 'scopeGitDeploymentStatus');
    expect($method->invoke($provider, [
        'available' => true,
        'data' => [[
            'task_id' => 12,
            'state' => 'succeeded',
            'output' => 'private-status-token',
            'timestamps' => ['succeeded' => 123, 'command' => 'private-status-token'],
        ]],
    ], null))->toBe([
        'available' => true,
        'data' => [['task_id' => 12, 'state' => 'succeeded', 'timestamps' => ['succeeded' => 123]]],
    ]);
});


test('plan summarizes runtime without exposing php ini configuration', function (): void {
    $provider = cpanelProviderWithExistingDomain(new FakeCpanelApiClient);
    $plan = $provider->plan(new CpanelTestProject('.'), new CpanelTestProfile([
        'domain' => 'app.example.com',
        'deploy_path' => '/app',
        'runtime' => ['type' => 'php', 'version' => '8.4', 'php_ini' => ['sendmail_path' => 'private-plan-token']],
    ]));
    expect(json_encode($plan, JSON_THROW_ON_ERROR))->not->toContain('private-plan-token');
    expect($plan['runtime']['version'])->toBe('8.4');
});
