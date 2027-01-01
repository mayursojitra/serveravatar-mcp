<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// The application and site detail read tools. Shape, trimming and refusals are also covered by the generic
// cases in ReadToolsTest (toolCases); this file checks what is specific to each tool.

/** @return array<string, int> */
function siteIds(bool $application = true): array
{
    $ids = ['organization_id' => 7001, 'server_id' => 7002];

    return $application ? $ids + ['application_id' => 7005] : $ids;
}

// ---------------------------------------------------------------- get_staging_area

it('shows the staging area and its progress, without the transfer key', function () {
    Http::fake(['*/staging-area-detail' => Http::response(fixture('staging_detail')), '*/applications/7005/status' => Http::response(fixture('staging_status'))]);

    $data = toolData(callTool(connectedAccess(), 'get_staging_area', siteIds()));

    expect($data['staging_area'])->toBe(['available' => true, 'staging_server_ip' => '203.0.113.20', 'application_name' => 'stagingareatest', 'application_domain' => 'staging.example.test', 'database_name' => 'site_staging'])
        ->and($data['progress'])->toBe(['message' => 'Staging area is being configured', 'percentage' => 60, 'state' => 'staging_area_in_progress', 'site_type' => 'staging_area', 'type' => 'application', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:02:00'])
        ->and($data['notes'])->toBe([]);
    expect(json_encode($data))->not->toContain('fake-transfer-key-1');
});

it('still shows the staging area when the progress is refused, and says so', function () {
    Http::fake(['*/staging-area-detail' => Http::response(fixture('staging_detail')), '*/applications/7005/status' => Http::response(['message' => 'You can not perform this action!'], 404)]);

    $data = toolData(callTool(connectedAccess(), 'get_staging_area', siteIds()));

    expect($data['staging_area']['available'])->toBeTrue()->and($data)->not->toHaveKey('progress')
        ->and($data['notes'][0])->toContain('staging progress is not available');
});

it('reports that there is no staging area when ServerAvatar says so', function () {
    Http::fake(['*/staging-area-detail' => Http::response(['is_availabel_staging_area' => false]), '*/applications/7005/status' => Http::response(['message' => 'No staging area'], 404)]);

    $data = toolData(callTool(connectedAccess(), 'get_staging_area', siteIds()));

    expect($data['staging_area'])->toBe(['available' => false]);
});

// ---------------------------------------------------------------- list_site_clones and list_site_migrations

it('lists the clones of an application a page at a time, with where each went, and no transfer key', function () {
    Http::fake(['*/site-clone*' => Http::response(fixture('site_clones_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_site_clones', siteIds() + ['page' => 2]));

    expect($data['items'])->toHaveCount(2)
        ->and($data['items'][0])->toBe([
            'id' => 45, 'site_type' => 'clone', 'type' => 'application', 'size' => 70.3, 'status' => 'Completed', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:01:00',
            'migration_application' => ['id' => 93, 'name' => 'TestClone'], 'migration_server' => ['id' => 7003, 'name' => 'clone-target', 'ip' => '203.0.113.30'], 'migration_database' => ['id' => 52, 'name' => 'CloneDb1'],
        ])
        ->and($data['items'][1])->not->toHaveKey('migration_database')
        ->and($data['total'])->toBe(12)->and($data['next_page'])->toBe(2);
    expect(json_encode($data))->not->toContain('fake-clone-key');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/applications/7005/site-clone') && str_contains($r->url(), 'page=2'));
});

it('lists the site migrations of a server and drops the transfer key', function () {
    Http::fake(['*/site-migrations*' => Http::response(fixture('site_migrations_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_site_migrations', siteIds(false)));

    expect($data['items'][0])->toBe([
        'id' => 298, 'site_type' => 'migration', 'type' => 'database', 'size' => 0.7, 'status' => 'Completed', 'created_at' => '2026-12-03 10:00:00', 'updated_at' => '2026-12-03 10:00:08',
        'migration_server_ip' => '203.0.113.40', 'application_name' => 'site_clone', 'database_name' => 'site_db',
    ]);
    expect(json_encode($data))->not->toContain('fake-migration-key');
});

it('answers with an empty page when ServerAvatar sends no list and no message', function () {
    Http::fake(['*/site-migrations*' => Http::response([])]);

    expect(toolData(callTool(connectedAccess(), 'list_site_migrations', siteIds(false))))->toMatchArray(['items' => [], 'total' => 0, 'next_page' => null]);
});

it('shows a message-only answer as an error instead of an empty page', function () {
    Http::fake(['*/site-migrations*' => Http::response(['message' => 'You cannot perform this action.'])]);

    expect(toolError(callTool(connectedAccess(), 'list_site_migrations', siteIds(false))))->toContain('You cannot perform this action.');
});

// ---------------------------------------------------------------- list_application_files

it('lists names, sizes and permissions only: no owner, group or contents', function () {
    Http::fake(['*/file-managers*' => Http::response(fixture('file_list'))]);

    $data = toolData(callTool(connectedAccess(), 'list_application_files', siteIds()));

    expect($data['path'])->toBe('')->and($data['total'])->toBe(3)->and($data['truncated'])->toBeFalse()
        ->and($data['items'][0])->toBe(['type' => 'directory', 'name' => 'public_html', 'mode' => '0755', 'size' => '4.0K', 'time' => 'Dec 1 10:20', 'path' => '/public_html'])
        ->and($data['items'][2]['name'])->toBe('.env');
    expect(json_encode($data))->not->toContain('fakeowner')->not->toContain('fake-inner-name');
});

it('asks for the folder it was given', function () {
    Http::fake(['*/file-managers*' => Http::response(fixture('file_list'))]);

    toolData(callTool(connectedAccess(), 'list_application_files', siteIds() + ['path' => '/public_html']));

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/applications/7005/file-managers') && str_contains($r->url(), 'path=%2Fpublic_html'));
});

it('lists at most 300 entries and still gives the total', function () {
    $entries = array_map(fn (int $i) => ['type' => 'file', 'name' => "file-{$i}", 'mode' => '0644', 'size' => '1K', 'time' => 'Dec 1 10:20', 'path' => "/file-{$i}"], range(1, 340));
    Http::fake(['*/file-managers*' => Http::response(['list' => $entries])]);

    $data = toolData(callTool(connectedAccess(), 'list_application_files', siteIds()));

    expect($data['items'])->toHaveCount(300)->and($data['total'])->toBe(340)->and($data['truncated'])->toBeTrue();
});

it('refuses a path that climbs out of the application and sends nothing', function () {
    Http::fake();
    $access = connectedAccess();

    foreach (['../etc', '/public_html/../../etc', '..', '/a/..'] as $path) {
        expect(toolError(callTool($access, 'list_application_files', siteIds() + ['path' => $path])))->not->toBeEmpty();
    }

    Http::assertNothingSent();
});

it('allows folder names that merely contain two dots', function () {
    Http::fake(['*/file-managers*' => Http::response(['list' => []])]);

    $data = toolData(callTool(connectedAccess(), 'list_application_files', siteIds() + ['path' => '/uploads/v1..2/archive..old']));

    expect($data['total'])->toBe(0);
});

// ---------------------------------------------------------------- get_fail2ban_jail

it('shows the jail settings and filter patterns, with secret-looking values removed', function () {
    Http::fake(['*/applications/7005/fail2ban' => Http::response(fixture('fail2ban_jail'))]);

    $data = toolData(callTool(connectedAccess(), 'get_fail2ban_jail', siteIds()));

    expect($data['jail_name'])->toBe('testfail')->and($data['id'])->toBe(20)
        ->and($data['jail_settings'])->toContain('maxretry = 3')->toContain('bantime = 3600')
        ->and($data['filter_settings'])->toContain('wp-login.php')->toContain('xmlrpc.php');
    expect($data['custom_jail'])->toBeTrue();
    expect(json_encode($data))->not->toContain('fake-jail-value');
});

it('says there is no saved jail when ServerAvatar answers the default templates with fail2ban null (seen live)', function () {
    Http::fake(['*/applications/7005/fail2ban' => Http::response(fixture('fail2ban_jail_none'))]);

    $data = toolData(callTool(connectedAccess(), 'get_fail2ban_jail', siteIds()));

    expect($data['custom_jail'])->toBeFalse()->and($data)->not->toHaveKey('jail_name')->not->toHaveKey('id')
        ->and($data['jail_settings'])->toContain('maxretry = 3')->and($data['filter_settings'])->toContain('wp-login.php');
});

it('answers "not found" when the application has no jail, which its description warns about', function () {
    Http::fake(['*/applications/7005/fail2ban' => Http::response(['message' => 'Record not found!'], 404)]);
    $access = connectedAccess();

    expect(toolError(callTool($access, 'get_fail2ban_jail', siteIds())))->toContain('could not find');
    expect(collect(flow()->rpc($access, 'tools/list')->json('result.tools'))->firstWhere('name', 'get_fail2ban_jail')['description'])->toContain('has no jail')->toContain('custom_jail');
});

// ---------------------------------------------------------------- list_fail2ban_ips

it('looks up the SSH jail itself and lists the addresses it has banned', function () {
    Http::fake(['*/fail2ban/22/ban/ips' => Http::response(fixture('fail2ban_ips')), '*/servers/7002/fail2ban' => Http::response(fixture('fail2ban_ssh'))]);

    $data = toolData(callTool(connectedAccess(), 'list_fail2ban_ips', ['organization_id' => 7001, 'server_id' => 7002]));

    expect($data)->toBe([
        'jail' => ['for' => 'ssh', 'id' => 22],
        'list' => 'banned',
        'total' => 4,
        'ips' => ['192.0.2.16', '198.51.100.87', '2001:db8::7', '203.0.113.0/24'],
        'truncated' => false,
    ]);
    expect(Http::recorded()->map(fn (array $pair) => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))->all())
        ->toBe(['GET /organizations/7001/servers/7002/fail2ban', 'GET /organizations/7001/servers/7002/fail2ban/22/ban/ips']);
});

it('reads the jail of an application and its ignored addresses when asked', function () {
    Http::fake(['*/fail2ban/20/ignore/ips' => Http::response(['ips' => ['192.0.2.1']]), '*/applications/7005/fail2ban' => Http::response(fixture('fail2ban_jail'))]);

    $data = toolData(callTool(connectedAccess(), 'list_fail2ban_ips', siteIds() + ['list' => 'ignored']));

    expect($data['jail'])->toBe(['for' => 'application', 'id' => 20, 'name' => 'testfail'])
        ->and($data['list'])->toBe('ignored')->and($data['ips'])->toBe(['192.0.2.1']);
});

it('answers an empty list when nothing is banned', function () {
    Http::fake(['*/ban/ips' => Http::response(['ips' => []]), '*/servers/7002/fail2ban' => Http::response(fixture('fail2ban_ssh'))]);

    $data = toolData(callTool(connectedAccess(), 'list_fail2ban_ips', ['organization_id' => 7001, 'server_id' => 7002]));

    expect($data['total'])->toBe(0)->and($data['ips'])->toBe([])->and($data['truncated'])->toBeFalse();
});

it('says fail2ban is not set up for SSH and does not ask for a list', function (array $body, int $status) {
    Http::fake(['*/servers/7002/fail2ban' => Http::response($body, $status)]);

    expect(toolError(callTool(connectedAccess(), 'list_fail2ban_ips', ['organization_id' => 7001, 'server_id' => 7002])))->toContain('not set up for SSH');
    Http::assertSentCount(1);
})->with([
    'not found' => [['message' => 'Record not found!'], 404],
    'null setting' => [['setting' => null], 200],
    'empty setting' => [['setting' => []], 200],
    'an id that is not a number' => [['setting' => ['id' => '1/../x']], 200],
]);

it('says an application has no jail of its own instead of reading another one', function () {
    Http::fake(['*/applications/7005/fail2ban' => Http::response(fixture('fail2ban_jail_none'))]);

    expect(toolError(callTool(connectedAccess(), 'list_fail2ban_ips', siteIds())))->toContain('no fail2ban jail of its own');
    Http::assertSentCount(1);
});

it('does not pass off a missing or unreadable address list as an empty one', function (array $body, int $status, string $expected) {
    Http::fake(['*/ban/ips' => Http::response($body, $status), '*/servers/7002/fail2ban' => Http::response(fixture('fail2ban_ssh'))]);

    expect(toolError(callTool(connectedAccess(), 'list_fail2ban_ips', ['organization_id' => 7001, 'server_id' => 7002])))->toContain($expected);
})->with([
    'not found' => [['message' => 'Record not found!'], 404, 'does not mean that the list is empty'],
    'a message only' => [['message' => 'Invalid request!'], 200, 'Invalid request!'],
    'refused by role' => [['message' => 'No'], 403, 'does not have permission'],
]);

it('reports a rejected token from either fail2ban request', function (array $stubs) {
    Http::fake(array_map(fn (array $r) => Http::response(...$r), $stubs));

    expect(toolError(callTool(connectedAccess(), 'list_fail2ban_ips', ['organization_id' => 7001, 'server_id' => 7002])))->toContain('rejected the saved API token');
})->with([
    'the jail' => [['*/servers/7002/fail2ban' => [['message' => 'Unauthenticated.'], 401]]],
    'the list' => [['*/ban/ips' => [['message' => 'Unauthenticated.'], 401], '*/servers/7002/fail2ban' => [['setting' => ['id' => 22]], 200]]],
]);

it('counts a very long list, returns the first 500 and leaves out entries that are not text', function () {
    $ips = array_map(fn (int $i) => '10.0.'.intdiv($i, 250).'.'.($i % 250), range(0, 599));
    Http::fake(['*/ban/ips' => Http::response(['ips' => [...$ips, null, ['x' => 1], '']]), '*/servers/7002/fail2ban' => Http::response(fixture('fail2ban_ssh'))]);

    $data = toolData(callTool(connectedAccess(), 'list_fail2ban_ips', ['organization_id' => 7001, 'server_id' => 7002]));

    expect($data['total'])->toBe(600)->and($data['ips'])->toHaveCount(500)->and($data['truncated'])->toBeTrue();
});

it('refuses an unknown list or a bad application id before calling ServerAvatar', function (array $bad) {
    Http::fake();

    toolError(callTool(connectedAccess(), 'list_fail2ban_ips', $bad + ['organization_id' => 7001, 'server_id' => 7002]));

    Http::assertNothingSent();
})->with(['unknown list' => [['list' => 'ban/../x']], 'text id' => [['application_id' => 'abc']], 'zero id' => [['application_id' => 0]]]);
