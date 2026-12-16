<?php

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// The server health and deployment read tools. Their shape, trimming and refusals are also covered by the
// generic cases in ReadToolsTest (toolCases); this file checks what is specific to each tool.

/** @return array<string, int> */
function healthIds(bool $application = false): array
{
    $ids = ['organization_id' => 7001, 'server_id' => 7002];

    return $application ? $ids + ['application_id' => 7005] : $ids;
}

/** The paths of the requests sent, in order. @return list<string> */
function healthPaths(): array
{
    return Http::recorded()->map(fn (array $pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
}

// ---------------------------------------------------------------- get_server_services

it('shows the services with whether each runs, plus the alert thresholds, and nothing else from the alert record', function () {
    Http::fake(['*/services' => Http::response(fixture('server_services')), '*/alert' => Http::response(fixture('server_alert'))]);

    $data = toolData(callTool(connectedAccess(), 'get_server_services', healthIds()));

    expect($data['services'])->toHaveCount(3)
        ->and($data['services'][0])->toBe(['name' => 'nginx', 'running' => true, 'ram' => 1.4, 'cpu' => 0])
        ->and($data['services'][2]['running'])->toBeFalse()
        ->and($data['alerts'])->toBe(['server_load' => 100, 'memory_usage' => 80, 'disk_usage' => 90, 'server_load_five_minute' => 1.3, 'server_load_fifteen_minute' => 1.1])
        ->and($data['notes'])->toBe([]);
    expect(json_encode($data))->not->toContain('fake-alert-recipient');
});

it('still shows the services when the alert settings are refused, and says so', function () {
    Http::fake(['*/services' => Http::response(fixture('server_services')), '*/alert' => Http::response(['message' => 'No'], 403)]);

    $data = toolData(callTool(connectedAccess(), 'get_server_services', healthIds()));

    expect($data['services'])->toHaveCount(3)->and($data)->not->toHaveKey('alerts')
        ->and($data['notes'][0])->toContain('alerts is not available')->toContain('permission');
});

it('does not hide a rejected token behind a note', function () {
    $user = User::factory()->create();
    Http::fake(['*/services' => Http::response(fixture('server_services')), '*/alert' => Http::response(fixture('error_unauthenticated'), 401)]);

    $text = toolError(callTool(connectedAccess($user), 'get_server_services', healthIds()));

    expect($text)->toContain('rejected the saved API token');
    expect($user->saToken->fresh()->last_error)->toContain('rejected the saved API token');
});

// ---------------------------------------------------------------- get_server_security

it('shows the firewall rules a page at a time with the next page, redacts secrets in their text, and shows fail2ban', function () {
    Http::fake(['*/firewall-rules*' => Http::response(fixture('firewall_rules_paginated')), '*/fail2ban' => Http::response(fixture('fail2ban_ssh'))]);

    $data = toolData(callTool(connectedAccess(), 'get_server_security', healthIds()));

    expect($data['firewall_rules']['items'])->toHaveCount(2)
        ->and($data['firewall_rules']['items'][0])->toHaveKeys(['id', 'start_port', 'protocol', 'traffic', 'description'])
        ->and($data['firewall_rules']['items'][1]['description'])->toContain('[redacted]')->not->toContain('fake-firewall-value')
        ->and($data['firewall_rules']['next_page'])->toBe(2)
        ->and($data['fail2ban'])->toBe(['id' => 22, 'ban_time' => '10m', 'find_time' => '10m', 'max_retry' => 5]);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'firewall-rules')
        && str_contains($r->url(), 'pagination=1') && str_contains($r->url(), 'page=1'));
});

it('asks for the page it was given', function () {
    Http::fake(['*/firewall-rules*' => Http::response(fixture('firewall_rules_paginated')), '*/fail2ban' => Http::response(fixture('fail2ban_ssh'))]);

    toolData(callTool(connectedAccess(), 'get_server_security', healthIds() + ['page' => 2]));

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'firewall-rules') && str_contains($r->url(), 'page=2'));
});

it('still shows the firewall rules when fail2ban was never set up', function () {
    Http::fake(['*/firewall-rules*' => Http::response(fixture('firewall_rules_paginated')), '*/fail2ban' => Http::response(['message' => 'Record not found!'], 404)]);

    $data = toolData(callTool(connectedAccess(), 'get_server_security', healthIds()));

    expect($data['firewall_rules']['items'])->toHaveCount(2)->and($data)->not->toHaveKey('fail2ban')
        ->and($data['notes'][0])->toContain('fail2ban is not available');
});

// ---------------------------------------------------------------- get_storage_details

it('shows what the disk cleaner cleans as true or false and does not ask for log sizes without an application', function () {
    Http::fake(['*/disk-cleaner' => Http::response(fixture('disk_cleaner'))]);

    $data = toolData(callTool(connectedAccess(), 'get_storage_details', healthIds()));

    expect($data['disk_cleaner'])->toBe(['auto_clean' => true, 'tmp' => true, 'access_log' => false, 'error_log' => false, 'logs' => true, 'journal_logs' => false])
        ->and($data)->not->toHaveKey('application_logs');
    expect(healthPaths())->toBe(['/organizations/7001/servers/7002/disk-cleaner']);
});

it('adds the sizes of an application\'s log files when it is given', function () {
    Http::fake(['*/disk-cleaner' => Http::response(fixture('disk_cleaner')), '*/log-sizes' => Http::response(fixture('log_sizes'))]);

    $data = toolData(callTool(connectedAccess(), 'get_storage_details', healthIds() + ['application_id' => 7005]));

    expect($data['application_logs'])->toBe(['size_type' => 'MB', 'files' => [
        ['file' => 'access.log', 'title' => 'access.log (Access logs)', 'size' => '0.004'],
        ['file' => 'error.log', 'title' => 'error.log (Error logs)', 'size' => '12.500'],
    ]]);
    expect(healthPaths())->toContain('/organizations/7001/servers/7002/applications/7005/log-sizes');
});

it('refuses an application id that is not a whole positive number, before calling ServerAvatar', function (mixed $bad) {
    Http::fake();

    toolError(callTool(connectedAccess(), 'get_storage_details', healthIds() + ['application_id' => $bad]));

    Http::assertNothingSent();
})->with(['text' => 'abc', 'path traversal' => '1/../x', 'zero' => 0, 'negative' => -2]);

// ---------------------------------------------------------------- get_node_deployment

it('shows the deployment settings with the NAMES of the environment variables and never their values', function () {
    Http::fake(['*/pm2-detail' => Http::response(fixture('pm2_detail')), '*/node-deployment' => Http::response(fixture('node_deployment'))]);

    $data = toolData(callTool(connectedAccess(), 'get_node_deployment', healthIds(true)));

    expect($data['deployment']['environment_variables'])->toBe(['EXAMPLE_PORT', 'EXAMPLE_FLAG'])
        ->and($data['deployment']['start_app_command'])->toBe('node server/server.js')
        ->and($data['deployment']['build_command'])->toContain('[redacted]')->not->toContain('fake-build-value')
        ->and($data['deployment']['port'])->toBe(8000)
        ->and($data['pm2'])->toBe(['pid' => 181275, 'name' => 'example-app', 'status' => 'online', 'memory' => 131.4, 'cpu' => 0, 'uptime' => '0 days, 1 hours, 2 minutes']);
    expect(json_encode($data))->not->toContain('fake-env-value')->not->toContain('fake-nginx-conf-value');
});

it('still shows the deployment when the pm2 process cannot be read, as for an application that is not server-rendered', function () {
    Http::fake(['*/pm2-detail' => Http::response(['message' => 'Node deployment not found for the application.'], 404), '*/node-deployment' => Http::response(fixture('node_deployment'))]);

    $data = toolData(callTool(connectedAccess(), 'get_node_deployment', healthIds(true)));

    expect($data['deployment']['port'])->toBe(8000)->and($data)->not->toHaveKey('pm2')
        ->and($data['notes'][0])->toContain('pm2 status is not available');
});

it('reads the end of a pm2 log from the path that has no organization, and redacts secrets', function () {
    Http::fake(['*/pm2-log' => Http::response(fixture('pm2_log'))]);

    $data = toolData(callTool(connectedAccess(), 'get_node_deployment', healthIds(true) + ['log_file' => 'error', 'lines' => 50]));

    expect($data)->toHaveKeys(['file', 'total_lines', 'returned_lines', 'truncated', 'output'])
        ->and($data['file'])->toBe('error')->and($data['total_lines'])->toBe(4)->and($data['truncated'])->toBeFalse()
        ->and($data['output'])->toContain('listening on 8000')->toContain('Authorization: Bearer [redacted]')->not->toContain('fake-pm2-bearer-value');

    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && parse_url($r->url(), PHP_URL_PATH) === '/servers/7002/applications/7005/node-deployment/pm2-log'
        && $r->data() === ['file' => 'error', 'selectTailLines' => true, 'numberOfTailLines' => 50]);
});

it('returns only the last lines of a long pm2 log even if ServerAvatar sends more', function () {
    $log = collect(range(1, 2000))->map(fn ($i) => "line {$i}")->implode("\n");
    Http::fake(['*/pm2-log' => Http::response(['output' => $log])]);

    $data = toolData(callTool(connectedAccess(), 'get_node_deployment', healthIds(true) + ['log_file' => 'out']));

    expect($data['total_lines'])->toBe(2000)->and($data['returned_lines'])->toBe(100)->and($data['truncated'])->toBeTrue()
        ->and($data['output'])->toEndWith('line 2000')->toStartWith('line 1901');
});

it('refuses a log file other than error or out, and line counts outside 1 to 500, before calling ServerAvatar', function (array $extra) {
    Http::fake();

    toolError(callTool(connectedAccess(), 'get_node_deployment', healthIds(true) + $extra));

    Http::assertNothingSent();
})->with([
    'a path' => [['log_file' => '../../etc/passwd']],
    'another name' => [['log_file' => 'access']],
    'zero lines' => [['log_file' => 'out', 'lines' => 0]],
    'too many lines' => [['log_file' => 'out', 'lines' => 501]],
]);

// ---------------------------------------------------------------- get_git_deployment

it('shows the deployment history without the committer\'s email, and the script with secrets redacted', function () {
    Http::fake(['*/commit-record*' => Http::response(fixture('git_commits_paginated')), '*/git/script' => Http::response(fixture('git_script'))]);

    $data = toolData(callTool(connectedAccess(), 'get_git_deployment', healthIds(true)));

    expect($data['commits']['items'])->toBe([[
        'id' => 17, 'branch' => 'main', 'committer_name' => 'Example Person', 'pushed_at' => '2026-01-03 05:28:10',
        'commit_message' => 'Update the example page', 'script_id' => 10, 'script_status' => 'error',
    ]])->and($data['commits']['next_page'])->toBeNull()
        ->and($data['deployment_script']['text'])->toContain('php artisan migrate --force')->toContain('API_TOKEN=[redacted]')->not->toContain('fake-script-value')
        ->and($data['deployment_script']['truncated'])->toBeFalse();
    expect(json_encode($data))->not->toContain('committer@example.test');
});

it('still shows the history when the application has no deployment script', function () {
    Http::fake(['*/commit-record*' => Http::response(fixture('git_commits_paginated')), '*/git/script' => Http::response(['message' => 'Git deployment not found!'], 404)]);

    $data = toolData(callTool(connectedAccess(), 'get_git_deployment', healthIds(true)));

    expect($data['commits']['items'])->toHaveCount(1)->and($data)->not->toHaveKey('deployment_script')
        ->and($data['notes'][0])->toContain('deployment script is not available');
});

it('shows what one deployment run printed, redacted, when given its script id', function () {
    Http::fake(['*/output' => Http::response(fixture('git_script_output'))]);

    $data = toolData(callTool(connectedAccess(), 'get_git_deployment', healthIds(true) + ['script_id' => 10]));

    expect($data['script_id'])->toBe(10)->and($data['runs'])->toHaveCount(1)
        ->and($data['runs'][0]['status'])->toBe('error')
        ->and($data['runs'][0]['output'])->toContain('composer.json')->toContain('DB_PASSWORD=[redacted]')->not->toContain('fake-output-value');
    expect(healthPaths())->toBe(['/organizations/7001/servers/7002/applications/7005/git/deployment-script/10/output']);
});

it('refuses a script id that is not a whole positive number, before calling ServerAvatar', function (mixed $bad) {
    Http::fake();

    toolError(callTool(connectedAccess(), 'get_git_deployment', healthIds(true) + ['script_id' => $bad]));

    Http::assertNothingSent();
})->with(['text' => 'abc', 'path traversal' => '1/../x', 'zero' => 0, 'negative' => -1]);

// ---------------------------------------------------------------- all five

it('are all read-only tools, available at the read level and above', function (string $level) {
    $tools = collect(flow()->rpc(connectedAccess(level: $level), 'tools/list')->json('result.tools'))->keyBy('name');

    foreach (['get_server_services', 'get_server_security', 'get_storage_details', 'get_node_deployment', 'get_git_deployment'] as $name) {
        expect($tools)->toHaveKey($name)
            ->and($tools[$name]['annotations'])->toMatchArray(['readOnlyHint' => true, 'idempotentHint' => true]);
    }
})->with(['read', 'action', 'full']);
