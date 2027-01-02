<?php

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// The limits on ServerAvatar requests (per connection and per user) and on changes (per user), App\Mcp\UsageLimits.

/** @param  array<string, int>  $limits */
function usageLimits(array $limits): void
{
    config(['serveravatar.usage_limits' => $limits + ['connection_requests' => 0, 'user_requests' => 0, 'changes' => 0]]);
}

/** @return array<string, mixed> */
function restartIds(): array
{
    return ['organization_id' => 7001, 'server_id' => 7002];
}

beforeEach(function () {
    Sleep::fake();
});

it('has the approved limits by default', function () {
    expect(config('serveravatar.usage_limits'))->toBe(['connection_requests' => 60, 'user_requests' => 100, 'changes' => 20]);
});

it('refuses the next call once a connection used its requests, says how long to wait, and lets it go on after the minute', function () {
    usageLimits(['connection_requests' => 2]);
    Http::fake(['*' => Http::response(fixture('organizations'))]);
    $access = connectedAccess();
    $this->freezeTime();

    toolData(callTool($access, 'list_organizations'));
    toolData(callTool($access, 'list_organizations'));
    $this->travel(20)->seconds();

    expect(toolError(callTool($access, 'list_organizations')))
        ->toContain('limit of 2 ServerAvatar requests per minute for this connection')->toContain('Nothing was sent')->toContain('Wait 40 seconds');
    Http::assertSentCount(2);

    $this->travel(41)->seconds();
    toolData(callTool($access, 'list_organizations'));
    Http::assertSentCount(3);
});

it('counts every request a tool sends, and lets a tool that has started finish', function () {
    usageLimits(['connection_requests' => 2]);
    Http::fake(['*/status' => Http::response(fixture('server_status')), '*/summary' => Http::response(fixture('server_summary')), '*' => Http::response(fixture('server_show'))]);
    $access = connectedAccess();

    // Three requests against a limit of two: the call is complete, without a note about a missing part.
    expect(toolData(callTool($access, 'get_server', restartIds())))->toHaveKey('server');
    Http::assertSentCount(3);

    toolError(callTool($access, 'get_server', restartIds()));
    Http::assertSentCount(3);
});

it('counts a retry as a request', function () {
    usageLimits(['connection_requests' => 2]);
    Http::fake(['*' => Http::sequence()->push([], 429, ['Retry-After' => '1'])->push(fixture('organizations'))]);
    $access = connectedAccess();

    toolData(callTool($access, 'list_organizations'));

    expect(toolError(callTool($access, 'list_organizations')))->toContain('for this connection');
});

it('gives each connection its own limit, and all connections of a user one together', function () {
    Http::fake(['*' => Http::response(fixture('organizations'))]);
    $sam = User::factory()->create();
    $first = flow()->connect($sam, 'read', 'First client')['access_token'];
    $second = flow()->connect($sam, 'read', 'Second client')['access_token'];
    $other = connectedAccess(User::factory()->create());
    usageLimits(['connection_requests' => 1, 'user_requests' => 2]);

    toolData(callTool($first, 'list_organizations'));
    expect(toolError(callTool($first, 'list_organizations')))->toContain('for this connection');

    toolData(callTool($second, 'list_organizations'));
    usageLimits(['connection_requests' => 50, 'user_requests' => 2]);
    expect(toolError(callTool($second, 'list_organizations')))->toContain('limit of 2 ')->toContain('all connections of this user together');

    toolData(callTool($other, 'list_organizations'));
});

it('limits changes per user over all connections, failed ones included, and still lets the user read', function () {
    Http::fake(['*/restart' => Http::sequence()->push(['message' => 'ok'])->push(['message' => 'No'], 403)->push(['message' => 'ok']), '*' => Http::response(fixture('organizations'))]);
    $sam = User::factory()->create();
    $first = flow()->connect($sam, 'full', 'First client')['access_token'];
    $second = flow()->connect($sam, 'full', 'Second client')['access_token'];
    usageLimits(['changes' => 2]);

    toolData(callTool($first, 'restart_server', restartIds()));
    expect(toolError(callTool($second, 'restart_server', restartIds())))->toContain('does not have permission');

    expect(toolError(callTool($first, 'restart_server', restartIds())))
        ->toContain('limit of 2 changes per hour')->toContain('Nothing was sent')->toContain('ask how to go on')->toContain('60 minutes');
    Http::assertSentCount(2);

    toolData(callTool($first, 'list_organizations'));

    // A new connection does not get around it; an hour later it is free again (the access tokens have expired by then).
    expect(toolError(callTool(flow()->connect($sam, 'full', 'Third client')['access_token'], 'restart_server', restartIds())))->toContain('changes per hour');
    $this->travel(61)->minutes();
    toolData(callTool(flow()->connect($sam, 'full', 'Fourth client')['access_token'], 'restart_server', restartIds()));
});

it('does not count a change that was refused for its input', function () {
    Http::fake(['*' => Http::response(['message' => 'ok'])]);
    $access = connectedAccess(level: 'full');
    usageLimits(['changes' => 1]);

    toolError(callTool($access, 'restart_server', ['organization_id' => 7001]));
    Http::assertNothingSent();

    toolData(callTool($access, 'restart_server', restartIds()));
});

it('does not limit ping, the tool list or the local list of application types', function () {
    usageLimits(['connection_requests' => 1, 'user_requests' => 1, 'changes' => 1]);
    Http::fake(['*' => Http::response(fixture('organizations'))]);
    $access = connectedAccess();
    toolData(callTool($access, 'list_organizations'));
    toolError(callTool($access, 'list_organizations'));

    toolData(callTool($access, 'ping'));
    toolData(callTool($access, 'list_application_types'));
    flow()->rpc($access, 'tools/list')->assertOk();
});

it('logs a refusal as denied with the limit that was reached', function () {
    usageLimits(['connection_requests' => 1]);
    Http::fake(['*' => Http::response(fixture('organizations'))]);
    $access = connectedAccess();

    toolData(callTool($access, 'list_organizations'));
    toolError(callTool($access, 'list_organizations'));

    [$ok, $refused] = ActivityLog::where('kind', 'mcp.tool_call')->orderBy('id')->get()->all();
    expect($ok->status)->toBe('ok')->and($ok->meta)->toBeNull()
        ->and($refused->status)->toBe('denied')->and($refused->tool)->toBe('list_organizations')
        ->and($refused->meta)->toEqual(['reason' => 'usage_limit', 'limit' => 'connection_requests'])
        ->and($refused->error)->toContain('requests per minute');
});

it('has no limit at 0', function () {
    usageLimits([]);
    Http::fake(['*/restart' => Http::response(['message' => 'ok'])]);
    $access = connectedAccess(level: 'full');

    foreach (range(1, 25) as $i) {
        toolData(callTool($access, 'restart_server', restartIds()));
    }

    Http::assertSentCount(25);
});
