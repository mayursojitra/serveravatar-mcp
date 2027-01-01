<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// The Cloudflare DNS, backup setup and git account read tools. Shape, trimming and refusals are also covered by the
// generic cases in ReadToolsTest (toolCases); this file checks what is specific to each tool.

/** @return array<string, int> */
function cfIds(): array
{
    return ['organization_id' => 7001, 'server_id' => 7002, 'application_id' => 7005];
}

/** Every part of the Cloudflare SSL answer, each with an exact pattern (a trailing `*` would swallow the sub-paths). */
function cfSslFakes(array $overrides = []): array
{
    $base = '*/applications/7005/dns-manager/ssl';

    return $overrides + [
        "{$base}/tls-13" => Http::response(fixture('cloudflare_tls_13')),
        "{$base}/tls-version" => Http::response(fixture('cloudflare_tls_version')),
        "{$base}/https-redirect" => Http::response(fixture('cloudflare_https_redirect')),
        "{$base}/https-rewrite" => Http::response(fixture('cloudflare_https_rewrite')),
        "{$base}/edge-certificate" => Http::response(fixture('cloudflare_edge_certificates')),
        $base => Http::response(fixture('cloudflare_ssl_mode')),
    ];
}

// ---------------------------------------------------------------- list_dns_records

it('lists the DNS records with the paging Cloudflare gives, and without the zone id', function () {
    Http::fake(['*/dns-manager/dns-records*' => Http::response(fixture('dns_records'))]);

    $data = toolData(callTool(connectedAccess(), 'list_dns_records', cfIds()));

    expect($data['items'])->toHaveCount(5)
        ->and($data['items'][0])->toBe(['id' => 'rec-1', 'type' => 'A', 'name' => 'shop.example.test', 'content' => '203.0.113.10', 'ttl' => 1, 'proxied' => true])
        ->and($data['items'][1])->toMatchArray(['type' => 'MX', 'priority' => 10])
        ->and($data['page'])->toBe(1)->and($data['last_page'])->toBe(2)->and($data['total'])->toBe(15)->and($data['next_page'])->toBe(2);
    expect(json_encode($data))->not->toContain('fake-zone-id-aaa');
});

it('keeps SPF and DKIM values whole and removes a secret-looking value', function () {
    Http::fake(['*/dns-manager/dns-records*' => Http::response(fixture('dns_records'))]);

    $items = toolData(callTool(connectedAccess(), 'list_dns_records', cfIds()))['items'];

    expect($items[2]['content'])->toBe('v=spf1 include:_spf.example.test ~all')
        ->and($items[3]['content'])->toStartWith('v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC')->not->toEndWith('…')
        ->and($items[4]['content'])->toBe('api_key=[redacted]');
});

it('asks for the page it was given, and offers a next page only while Cloudflare reports one', function () {
    $page = fixture('dns_records');
    $page['result_info'] = ['page' => 2, 'per_page' => 10, 'count' => 5, 'total_count' => 15, 'total_pages' => 2];
    Http::fake(['*/dns-manager/dns-records*' => Http::response($page)]);

    $data = toolData(callTool(connectedAccess(), 'list_dns_records', cfIds() + ['page' => 2]));

    expect($data['page'])->toBe(2)->and($data['next_page'])->toBeNull()->and($data)->not->toHaveKey('notes');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/dns-manager/dns-records') && str_contains($r->url(), 'page=2'));
});

it('says so and offers no next page when ServerAvatar ignores the page number', function () {
    Http::fake(['*/dns-manager/dns-records*' => Http::response(fixture('dns_records'))]);

    $data = toolData(callTool(connectedAccess(), 'list_dns_records', cfIds() + ['page' => 2]));

    expect($data['page'])->toBe(1)->and($data['next_page'])->toBeNull()->and($data['notes'][0])->toContain('did not give page 2');
});

it('never asks for the Cloudflare connection itself, which holds the saved API token', function () {
    $access = connectedAccess();
    Http::fake(['*' => Http::response(fixture('dns_records'))]);
    callTool($access, 'list_dns_records', cfIds());
    Http::fake(cfSslFakes());
    callTool($access, 'get_cloudflare_ssl', cfIds());

    Http::assertNotSent(fn (Request $r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/dns-manager'));
    expect(Http::recorded())->not->toBeEmpty();
});

it('turns a success answer with only a message into an error, not an empty list', function () {
    Http::fake(['*/dns-manager/dns-records*' => Http::response(['message' => 'Cloudflare is not connected for this application.'])]);

    expect(toolError(callTool(connectedAccess(), 'list_dns_records', cfIds())))->toContain('Cloudflare is not connected for this application.');
});

it('warns that "not found" can mean Cloudflare is not connected', function () {
    $access = connectedAccess();
    Http::fake(['*' => Http::response(['message' => 'Record not found!'], 404)]);
    $tools = collect(flow()->rpc($access, 'tools/list')->json('result.tools'))->keyBy('name');

    expect(toolError(callTool($access, 'list_dns_records', cfIds())))->toContain('could not find')
        ->and($tools['list_dns_records']['description'])->toContain('not connected')
        ->and($tools['get_cloudflare_ssl']['description'])->toContain('not connected');
});

// ---------------------------------------------------------------- get_cloudflare_ssl

it('shows the encryption mode, the settings and the edge certificates', function () {
    Http::fake(cfSslFakes());

    $data = toolData(callTool(connectedAccess(), 'get_cloudflare_ssl', cfIds()));

    expect($data['ssl_mode'])->toBe('flexible')
        ->and($data['tls_1_3'])->toBe(['value' => 'on', 'modified_on' => null, 'editable' => true])
        ->and($data['min_tls_version']['value'])->toBe('1.1')
        ->and($data['https_redirect'])->toBe(['value' => 'on', 'modified_on' => '2026-12-01T06:08:00.692315Z', 'editable' => true])
        ->and($data['https_rewrites'])->toMatchArray(['value' => 'off', 'editable' => false])
        ->and($data['edge_certificates'])->toBe([['id' => 'cert-1', 'type' => 'universal', 'status' => 'active', 'expires_on' => '2027-03-19T23:59:59.000000Z', 'hosts' => ['*.example.test', 'example.test']]])
        ->and($data['notes'])->toBe([]);
});

it('still shows the rest when one part is refused, and says which', function () {
    Http::fake(cfSslFakes(['*/applications/7005/dns-manager/ssl/tls-13' => Http::response(['message' => 'No'], 403)]));

    $data = toolData(callTool(connectedAccess(), 'get_cloudflare_ssl', cfIds()));

    expect($data['ssl_mode'])->toBe('flexible')->and($data)->not->toHaveKey('tls_1_3')
        ->and($data['https_redirect']['value'])->toBe('on')->and($data['notes'][0])->toContain('tls 1 3 is not available');
});

it('turns a message-only mode answer into an error', function () {
    Http::fake(['*' => Http::response(['message' => 'Invalid request!'])]);

    expect(toolError(callTool(connectedAccess(), 'get_cloudflare_ssl', cfIds())))->toContain('Invalid request!');
});

// ---------------------------------------------------------------- list_backup_storage_providers

it('lists the cloud storage accounts without their email addresses', function () {
    Http::fake(['*/cloud-storage-providers*' => Http::response(fixture('backup_storage_providers_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_backup_storage_providers', ['organization_id' => 7001]));

    expect($data['items'])->toBe([['id' => 71, 'name' => 'Team Drive', 'provider' => 'gdrive'], ['id' => 72, 'name' => '', 'provider' => 'amazon_s3']])
        ->and($data['total'])->toBe(2)->and($data['next_page'])->toBeNull();
    expect(json_encode($data))->not->toContain('fake-drive-owner')->not->toContain('@example.test');
});

it('refuses a message-only answer from the provider list as an error', function () {
    Http::fake(['*/cloud-storage-providers*' => Http::response(['message' => 'You cannot perform this action.'])]);

    expect(toolError(callTool(connectedAccess(), 'list_backup_storage_providers', ['organization_id' => 7001])))->toContain('You cannot perform this action.');
});

// ---------------------------------------------------------------- list_archived_backups and list_backups

it('lists the deleted servers and says how to go on', function () {
    Http::fake(['*/backups/deleted-server' => Http::response(fixture('deleted_servers'))]);

    $data = toolData(callTool(connectedAccess(), 'list_archived_backups', ['organization_id' => 7001]));

    expect($data['deleted_servers'])->toBe([['id' => 7901, 'name' => 'old-web-1', 'ip' => '203.0.113.50', 'deleted_at' => '2026-11-19T00:00:00.000000Z']])
        ->and($data['total'])->toBe(1)->and($data['truncated'])->toBeFalse()->and($data['next'])->toContain('"type"');
    Http::assertSentCount(1);
});

it('lists the archived backups of one kind, a page at a time, without the hash, the file ids or the price', function (string $type) {
    Http::fake(['*/backups/archive/*' => Http::response(fixture('archived_backups_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_archived_backups', ['organization_id' => 7001, 'type' => $type]));

    expect($data['type'])->toBe($type)->and($data['next_page'])->toBe(2)->and($data['total'])->toBe(10)
        ->and($data['items'])->toBe([[
            'id' => 7911, 'status' => 'Completed', 'application_id' => 7913, 'application_name' => 'oldshop', 'primary_domain' => 'oldshop.example.test',
            'database_id' => 7914, 'database_name' => 'oldshop_db', 'provider' => 'Google Drive', 'application_size' => 0, 'database_size' => 0,
            'total_application_size' => 505.28, 'total_database_size' => 0, 'application_file_in_cloud_storage' => true, 'database_file_in_cloud_storage' => false,
            'created_at' => '2026-11-15 20:48:39', 'expires_at' => null,
        ]]);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), "/organizations/7001/backups/archive/{$type}?") && str_contains($r->url(), 'page=1'));
})->with(['application', 'database', 'filesystem']);

it('asks for the page it was given', function () {
    Http::fake(['*' => Http::response(['current_page' => 2] + fixture('archived_backups_paginated'))]);

    expect(toolData(callTool(connectedAccess(), 'list_archived_backups', ['organization_id' => 7001, 'type' => 'database', 'page' => 2]))['next_page'])->toBeNull();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'page=2'));
});

it('refuses an unknown archive type before anything is sent', function (string $type) {
    Http::fake();

    expect(toolError(callTool(connectedAccess(), 'list_archived_backups', ['organization_id' => 7001, 'type' => $type])))->not->toBe('');
    Http::assertNothingSent();
})->with(['everything', '../restore', 'application/1']);

it('shows a refusal of the archive instead of an empty list', function (array $arguments) {
    Http::fake(['*' => Http::response(['message' => 'You cannot perform this action.'])]);

    expect(toolError(callTool(connectedAccess(), 'list_archived_backups', ['organization_id' => 7001] + $arguments)))->toContain('You cannot perform this action.');
})->with(['deleted servers' => [[]], 'archived backups' => [['type' => 'application']]]);

it('says when the role may not see archived backups', function () {
    Http::fake(['*' => Http::response(fixture('error_forbidden'), 403)]);

    expect(toolError(callTool(connectedAccess(), 'list_archived_backups', ['organization_id' => 7001])))->toContain('does not have permission');
});

it('caps a long list of deleted servers and gives the total', function () {
    Http::fake(['*' => Http::response(['servers' => array_map(fn (int $i) => ['id' => $i, 'name' => "old-{$i}"], range(1, 250))])]);

    $data = toolData(callTool(connectedAccess(), 'list_archived_backups', ['organization_id' => 7001]));

    expect($data['deleted_servers'])->toHaveCount(200)->and($data['total'])->toBe(250)->and($data['truncated'])->toBeTrue();
});

it('reads the documented page of current backups, with the names and the next page', function () {
    Http::fake(['*/backups*' => Http::response(fixture('backups_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_backups', ['organization_id' => 7001]));

    expect($data['next_page'])->toBe(2)->and($data['total'])->toBe(21)
        ->and($data['items'][0])->toMatchArray(['id' => 7921, 'status' => 'Completed', 'application_name' => 'shop', 'database_name' => 'shop_db', 'configuration_name' => 'nightly', 'expires_at' => '2027-01-18 11:12:22']);
    expect(json_encode($data))->not->toContain('fake-backup-hash')->not->toContain('fake-cloud-file-id');
});

// ---------------------------------------------------------------- get_backup_presets

it('shows only the schedule and retention choices', function () {
    Http::fake(['*/backups/presets' => Http::response(fixture('backup_presets'))]);

    $data = toolData(callTool(connectedAccess(), 'get_backup_presets', ['organization_id' => 7001, 'server_id' => 7002]));

    expect($data)->toBe(['schedules' => ['Every Hour', 'Every Day', 'Every Week', 'Every Month'], 'retention_periods' => ['1 Month', '3 Months', '12 Months']]);
});

// ---------------------------------------------------------------- list_git_providers

it('lists the connected git accounts without email, and never searches by email', function () {
    Http::fake(['*/git-providers*' => Http::response(fixture('git_providers_paginated'))]);

    $data = toolData(callTool(connectedAccess(), 'list_git_providers', ['organization_id' => 7001, 'type' => 'github']));

    expect($data['items'])->toBe([['id' => 3, 'provider' => 'bitbucket'], ['id' => 5, 'provider' => 'github']]);
    expect(json_encode($data))->not->toContain('fake-git-owner');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'type=github') && ! str_contains($r->url(), 'search='));
});

it('refuses an unknown git account type', function () {
    Http::fake(['*' => Http::response(fixture('git_providers_paginated'))]);

    expect(toolError(callTool(connectedAccess(), 'list_git_providers', ['organization_id' => 7001, 'type' => 'svn'])))->not->toBe('');
    Http::assertNothingSent();
});

// ---------------------------------------------------------------- list_git_repositories

it('keeps the fields each provider uses to name a repository', function (string $fixture, array $first) {
    Http::fake(['*/git-providers/5/repositories' => Http::response(fixture($fixture))]);

    $data = toolData(callTool(connectedAccess(), 'list_git_repositories', ['organization_id' => 7001, 'git_provider_id' => 5]));

    expect($data['items'][0])->toBe($first)->and($data['truncated'])->toBeFalse();
})->with([
    'github' => ['git_repositories_github', ['full_name' => 'octo/laravel-test', 'repository_name' => 'laravel-test', 'username' => 'octo', 'repository_id' => 459111152]],
    'gitlab' => ['git_repositories_gitlab', ['full_name' => 'octo/demoproject', 'project_id' => 1111111]],
    'bitbucket' => ['git_repositories_bitbucket', ['full_name' => 'octo/serveravatar-project', 'workspace_slug' => 'serveravatar', 'repository_slug' => 'serveravatar-test', 'repository_id' => '{438abff1-782e}']],
]);

it('caps a long repository list and gives the total', function () {
    $repositories = array_map(fn (int $i) => ['project_id' => $i, 'repository_fullname' => "octo/repo-{$i}"], range(1, 250));
    Http::fake(['*/git-providers/5/repositories' => Http::response(['gitRepositories' => $repositories])]);

    $data = toolData(callTool(connectedAccess(), 'list_git_repositories', ['organization_id' => 7001, 'git_provider_id' => 5]));

    expect($data['items'])->toHaveCount(200)->and($data['total'])->toBe(250)->and($data['truncated'])->toBeTrue();
});

it('turns a message-only repository answer into an error', function () {
    Http::fake(['*/git-providers/5/repositories' => Http::response(['message' => 'Git provider not connected.'])]);

    expect(toolError(callTool(connectedAccess(), 'list_git_repositories', ['organization_id' => 7001, 'git_provider_id' => 5])))->toContain('Git provider not connected.');
});

// ---------------------------------------------------------------- list_git_branches

it('sends only the fields of the chosen provider and lists the branches', function (array $arguments, array $body) {
    Http::fake(['*/git-providers/5/branches' => Http::response(fixture('git_branches'))]);

    $data = toolData(callTool(connectedAccess(), 'list_git_branches', ['organization_id' => 7001, 'git_provider_id' => 5] + $arguments));

    expect($data)->toBe(['total' => 3, 'branches' => ['main', 'develop', 'feature/login'], 'truncated' => false]);
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/organizations/7001/git-providers/5/branches') && $r->data() === $body);
})->with([
    'github' => [['provider' => 'github', 'username' => 'octo', 'repository_name' => 'laravel-test', 'project_id' => 9], ['provider' => 'github', 'username' => 'octo', 'repository_name' => 'laravel-test']],
    'gitlab' => [['provider' => 'gitlab', 'project_id' => 1111111, 'username' => 'ignored'], ['provider' => 'gitlab', 'project_id' => 1111111]],
    'bitbucket' => [['provider' => 'bitbucket', 'workspace_slug' => 'serveravatar', 'repository_slug' => 'serveravatar-test'], ['provider' => 'bitbucket', 'workspace_slug' => 'serveravatar', 'repository_slug' => 'serveravatar-test']],
]);

it('refuses a call without the fields its provider needs, before anything is sent', function (array $arguments) {
    Http::fake(['*' => Http::response(fixture('git_branches'))]);

    expect(toolError(callTool(connectedAccess(), 'list_git_branches', ['organization_id' => 7001, 'git_provider_id' => 5] + $arguments)))->not->toBe('');
    Http::assertNothingSent();
})->with([
    'github without a repository' => [['provider' => 'github', 'username' => 'octo']],
    'gitlab without a project' => [['provider' => 'gitlab', 'username' => 'octo', 'repository_name' => 'x']],
    'bitbucket without a slug' => [['provider' => 'bitbucket', 'workspace_slug' => 'serveravatar']],
    'an unknown provider' => [['provider' => 'svn']],
    'a name with a slash' => [['provider' => 'github', 'username' => 'octo/../x', 'repository_name' => 'y']],
]);

it('caps a long branch list and gives the total', function () {
    Http::fake(['*/git-providers/5/branches' => Http::response(['gitBranches' => array_map(fn (int $i) => "branch-{$i}", range(1, 250))])]);

    $data = toolData(callTool(connectedAccess(), 'list_git_branches', ['organization_id' => 7001, 'git_provider_id' => 5, 'provider' => 'gitlab', 'project_id' => 1]));

    expect($data['branches'])->toHaveCount(200)->and($data['total'])->toBe(250)->and($data['truncated'])->toBeTrue();
});

it('turns a message-only branch answer into an error', function () {
    Http::fake(['*/git-providers/5/branches' => Http::response(['message' => 'Repository not found.'])]);

    expect(toolError(callTool(connectedAccess(), 'list_git_branches', ['organization_id' => 7001, 'git_provider_id' => 5, 'provider' => 'gitlab', 'project_id' => 1])))->toContain('Repository not found.');
});

it('lists list_git_branches as read-only, idempotent and open-world, with the provider and ids required', function () {
    $tool = collect(flow()->rpc(connectedAccess(), 'tools/list')->json('result.tools'))->firstWhere('name', 'list_git_branches');

    expect($tool['annotations'])->toMatchArray(['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => true])
        ->and($tool['inputSchema']['required'])->toContain('organization_id', 'git_provider_id', 'provider')
        ->and($tool['inputSchema']['properties']['provider']['enum'])->toBe(['github', 'bitbucket', 'gitlab']);
});
