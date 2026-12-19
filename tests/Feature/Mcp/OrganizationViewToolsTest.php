<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// The organization-wide read tools. Shape, trimming and refusals are also covered by the generic cases in
// ReadToolsTest (toolCases); this file checks what is specific to each tool.

// ---------------------------------------------------------------- get_organization

it('shows an organization without its owner id or logo address', function () {
    Http::fake(['*/organizations/7001' => Http::response(fixture('organization_show'))]);

    $data = toolData(callTool(connectedAccess(), 'get_organization', ['organization_id' => 7001]));

    expect($data['organization'])->toBe(['id' => 7001, 'name' => 'Example Org', 'description' => 'The example organization', 'main' => false, 'admin' => true, 'created_at' => '2026-12-01 10:00:00']);
    expect(json_encode($data))->not->toContain('fake-logo-address');
});

it('answers with an empty organization when ServerAvatar sends none', function () {
    Http::fake(['*/organizations/7001' => Http::response(['message' => 'odd'])]);

    expect(toolData(callTool(connectedAccess(), 'get_organization', ['organization_id' => 7001]))['organization'])->toBe([]);
});

// ---------------------------------------------------------------- list_organization_members

it('lists the members with their roles and never an email or picture address', function () {
    Http::fake(['*/members*' => Http::response(fixture('organization_members_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_organization_members', ['organization_id' => 7001, 'page' => 2]));

    expect($data['items'][0])->toBe(['id' => 7101, 'user_id' => 7201, 'name' => 'Ada Owner', 'designation' => 'Owner', 'roles' => ['owner'], 'created_at' => '2026-12-01 10:00:00'])
        ->and($data['items'][1]['roles'])->toBe(['developer', 'billing'])
        ->and($data['total'])->toBe(12)->and($data['next_page'])->toBe(2);
    expect(json_encode($data))->not->toContain('fake-member-email')->not->toContain('gravatar')->not->toContain('@example.test');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/organizations/7001/members') && str_contains($r->url(), 'page=2') && ! str_contains($r->url(), 'query='));
});

it('passes the search text on as the members query', function () {
    Http::fake(['*/members*' => Http::response(fixture('organization_members_paginated'))]);

    toolData(callTool(connectedAccess(), 'list_organization_members', ['organization_id' => 7001, 'search' => 'bo dev']));

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'query=bo+dev') || str_contains($r->url(), 'query=bo%20dev'));
});

it('copes with a member that has no user or roles', function () {
    Http::fake(['*/members*' => Http::response(['members' => ['data' => [['id' => 5, 'designation' => 'Guest']], 'current_page' => 1, 'last_page' => 1, 'total' => 1]])]);

    $data = toolData(callTool(connectedAccess(), 'list_organization_members', ['organization_id' => 7001]));

    expect($data['items'][0])->toBe(['id' => 5, 'designation' => 'Guest', 'roles' => []]);
});

// ---------------------------------------------------------------- list_all_applications

it('lists the applications of every server, each with its server id and SSL type', function () {
    Http::fake(['*/organizations/7001/applications*' => Http::response(fixture('organization_applications_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_all_applications', ['organization_id' => 7001]));

    expect($data['items'])->toHaveCount(2)
        ->and($data['items'][0])->toMatchArray(['id' => 7401, 'server_id' => 7002, 'name' => 'shop', 'framework' => 'wordpress', 'primary_domain' => 'shop.example.test', 'php_version' => 8.2, 'ssl_type' => 'custom', 'active' => true])
        ->and($data['items'][1])->toMatchArray(['server_id' => 7003, 'ssl_type' => 'automatic', 'active' => false])
        ->and($data['total'])->toBe(14)->and($data['next_page'])->toBe(2);
    expect(json_encode($data))->not->toContain('fake-org-app-key')->not->toContain('fake-org-extra-conf');
});

// ---------------------------------------------------------------- list_all_databases

it('lists the databases of every server with the server named, and no login link', function () {
    Http::fake(['*/organizations/7001/databases*' => Http::response(fixture('organization_databases_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_all_databases', ['organization_id' => 7001, 'page' => 1]));

    expect($data['items'][0])->toMatchArray(['id' => 7501, 'server_id' => 7002, 'name' => 'shop_db', 'database_type' => 'mysql', 'automatic_backup' => true, 'remote_access' => false, 'server_name' => 'server-one'])
        ->and($data['items'][1])->toMatchArray(['database_type' => 'mongodb', 'remote_access' => true, 'server_name' => 'server-two'])
        ->and($data['items'][0])->not->toHaveKey('pma_auto_login');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'pagination=1') && ! str_contains($r->url(), 'search='));
});

it('passes the database search text on', function () {
    Http::fake(['*/databases*' => Http::response(fixture('organization_databases_paginated'))]);

    toolData(callTool(connectedAccess(), 'list_all_databases', ['organization_id' => 7001, 'search' => 'shop']));

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'search=shop'));
});

it('refuses a search text that is too long and sends nothing', function () {
    Http::fake();
    $access = connectedAccess();

    foreach (['list_all_databases', 'list_organization_members'] as $tool) {
        toolError(callTool($access, $tool, ['organization_id' => 7001, 'search' => str_repeat('a', 101)]));
    }

    Http::assertNothingSent();
});

it('says plainly when the role may not see the organization-wide lists, and the description points to the per-server lists', function (string $tool, string $instead) {
    Http::fake(['*' => Http::response(fixture('error_forbidden'), 403)]);
    $access = connectedAccess();

    expect(toolError(callTool($access, $tool, ['organization_id' => 7001])))->not->toBeEmpty();
    expect(collect(flow()->rpc($access, 'tools/list')->json('result.tools'))->firstWhere('name', $tool)['description'])->toContain($instead);
})->with([['list_all_applications', 'list_applications'], ['list_all_databases', 'list_databases']]);
