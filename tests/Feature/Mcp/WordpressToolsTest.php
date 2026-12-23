<?php

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// The WordPress Toolkit read tools. Their shape, trimming and refusals are also covered by the generic cases in
// ReadToolsTest (toolCases); this file checks what is specific to each tool. The Toolkit is a paid ServerAvatar
// add-on and the fixtures follow its documentation, so none of this has been run against a real account.

/** @return array<string, int> */
function wpIds(): array
{
    return ['organization_id' => 7001, 'server_id' => 7002, 'application_id' => 7005];
}

/** @return array<string, string> url pattern => fixture */
function wpStatusStubs(): array
{
    return ['*/wordpress-toolkit/summary' => 'wp_summary', '*/user/summary' => 'wp_user_summary', '*/theme/summary' => 'wp_theme_summary', '*/plugin/summary' => 'wp_plugin_summary', '*/cron/summary' => 'wp_cron_summary', '*/debug/info' => 'wp_debug_info', '*/site-settings' => 'wp_site_settings'];
}

function wpFake(array $stubs): void
{
    Http::fake(array_map(fn (string $f) => Http::response(fixture($f)), $stubs));
}

// ---------------------------------------------------------------- get_wordpress_status

it('shows the site state, the figures, the debug switches and the settings', function () {
    wpFake(wpStatusStubs());

    $data = toolData(callTool(connectedAccess(), 'get_wordpress_status', wpIds()));

    expect($data['site'])->toBe(['core_version' => '6.9.4', 'core_update_available' => true, 'core_update_version' => '6.9.5', 'maintenance_mode_active' => false, 'database_update_available' => false, 'xmlrpc_enabled' => true, 'php_blocked_in_uploads' => false])
        ->and($data['debug'])->toBe(['debug' => true, 'debug_log' => true, 'debug_display' => false])
        ->and($data['settings'])->toMatchArray(['site_language' => 'en_US', 'timezone' => 'Etc/UTC', 'search_engine_visibility' => false, 'wp_memory_limit' => '256M'])
        ->and($data['plugins'])->toBe(['total' => 5, 'active' => 4, 'inactive' => 1, 'updates_available' => 2])
        ->and($data['themes'])->toMatchArray(['total' => 3, 'active_theme' => 'twentytwentyfive'])
        ->and($data['cron'])->toMatchArray(['total_events' => 12, 'overdue' => 0])
        ->and($data['notes'])->toBe([]);
});

it('keeps only numbers for users and never a name or an address', function () {
    wpFake(wpStatusStubs());

    $data = toolData(callTool(connectedAccess(), 'get_wordpress_status', wpIds()));

    expect($data['users'])->toBe(['total' => 3, 'roles' => ['administrator' => 1, 'editor' => 2]]);

    foreach (['fake-admin@example.test', 'fake-user@example.test', 'fake-login-value', 'fake-license-value'] as $value) {
        expect(json_encode($data))->not->toContain($value);
    }
});

it('asks only for the endpoints of the WordPress Toolkit under the application', function () {
    wpFake(wpStatusStubs());

    toolData(callTool(connectedAccess(), 'get_wordpress_status', wpIds()));

    $base = '/organizations/7001/servers/7002/applications/7005/wordpress-toolkit';
    expect(Http::recorded()->map(fn (array $pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->sort()->values()->all())
        ->toBe(collect(['summary', 'user/summary', 'theme/summary', 'plugin/summary', 'cron/summary', 'debug/info', 'site-settings'])->map(fn ($p) => "{$base}/{$p}")->sort()->values()->all());
    Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
});

it('still shows the overview when the extras are refused, and says which', function () {
    Http::fake([
        '*/wordpress-toolkit/summary' => Http::response(fixture('wp_summary')),
        '*/debug/info' => Http::response(['message' => 'Debug info is not available.'], 404),
        '*/site-settings' => Http::response(fixture('wp_site_settings')),
        '*' => Http::response(fixture('wp_not_wordpress')),
    ]);

    $data = toolData(callTool(connectedAccess(), 'get_wordpress_status', wpIds()));

    expect($data['site']['core_version'])->toBe('6.9.4')
        ->and($data)->not->toHaveKey('debug')->not->toHaveKey('users')
        ->and($data['settings']['timezone'])->toBe('Etc/UTC')
        ->and(implode(' ', $data['notes']))->toContain('debug settings is not available')->toContain('users overview is not available');
});

it('returns ServerAvatar\'s own words when the application is not a WordPress one, even with a success status', function () {
    wpFake(['*/wordpress-toolkit/summary' => 'wp_not_wordpress']);

    $error = toolError(callTool(connectedAccess(), 'get_wordpress_status', wpIds()));

    expect($error)->toContain('This action is only valid for WordPress applications.');
});

it('returns the add-on message whatever status ServerAvatar answers it with', function (int $status) {
    $access = connectedAccess();
    Http::fake(['*' => Http::response(fixture('wp_addon_missing'), $status)]);

    foreach (['get_wordpress_status', 'list_wordpress_extensions', 'check_wordpress_integrity'] as $tool) {
        expect(toolError(callTool($access, $tool, wpIds())))->toContain('Please purchase the WordPress toolkit add-on');
    }
})->with([402, 403, 422, 200, 500]);

it('does not tell the user to try again when a missing add-on is answered with HTTP 500', function () {
    $access = connectedAccess();
    Sleep::fake();
    Http::fake(['*' => Http::response(fixture('wp_addon_missing'), 500)]);

    $error = toolError(callTool($access, 'get_wordpress_status', wpIds()));

    expect($error)->toContain('Please purchase the WordPress toolkit add-on')->toContain('plan or add-on limit')->not->toContain('Try again shortly');
});

it('does not hide a rejected token behind a note', function () {
    $user = User::factory()->create();
    Http::fake([
        '*/wordpress-toolkit/summary' => Http::response(fixture('wp_summary')),
        '*' => Http::response(fixture('error_unauthenticated'), 401),
    ]);

    expect(toolError(callTool(connectedAccess($user), 'get_wordpress_status', wpIds())))->toContain('rejected the saved API token');
    expect($user->saToken->fresh()->last_error)->toContain('rejected the saved API token');
});

// ---------------------------------------------------------------- list_wordpress_extensions

it('lists the plugins by default, with the update flag as ServerAvatar sends it', function () {
    wpFake(['*/plugins/list' => 'wp_plugins_list']);

    $data = toolData(callTool(connectedAccess(), 'list_wordpress_extensions', wpIds()));

    expect($data['kind'])->toBe('plugins')->and($data['total'])->toBe(2)->and($data['truncated'])->toBeFalse()
        ->and($data['items'][0])->toBe(['name' => 'redis-cache', 'title' => 'Redis Object Cache', 'status' => 'active', 'update_version' => '', 'version' => '2.8.0', 'update' => false])
        ->and($data['items'][1]['update'])->toBeTrue()->and($data['items'][1]['update_version'])->toBe('8.0.2');
    expect(Http::recorded()->first()[0]->url())->toContain('/organizations/7001/servers/7002/applications/7005/wordpress-toolkit/plugins/list');
});

it('lists the themes when asked, where update is "none" or a text and is not turned into a flag', function () {
    wpFake(['*/themes/list' => 'wp_themes_list']);

    $data = toolData(callTool(connectedAccess(), 'list_wordpress_extensions', wpIds() + ['kind' => 'themes']));

    expect($data['kind'])->toBe('themes')->and($data['items'][0]['update'])->toBe('none')->and($data['items'][1]['update'])->toBe('available')
        ->and($data['items'][1]['status'])->toBe('active');
});

it('counts the extensions it does not list when there are very many', function () {
    $plugins = array_map(fn ($i) => ['name' => "plugin-{$i}", 'title' => "Plugin {$i}", 'status' => 'inactive', 'update' => false, 'version' => '1.0', 'update_version' => ''], range(1, 230));
    Http::fake(['*/plugins/list' => Http::response(['plugins' => $plugins, 'status' => 'success'])]);

    $data = toolData(callTool(connectedAccess(), 'list_wordpress_extensions', wpIds()));

    expect($data['total'])->toBe(230)->and($data['items'])->toHaveCount(200)->and($data['truncated'])->toBeTrue();
});

it('refuses a kind other than plugins or themes before asking ServerAvatar', function () {
    Http::fake();

    expect(toolError(callTool(connectedAccess(), 'list_wordpress_extensions', wpIds() + ['kind' => 'users'])))->not->toBeEmpty();
    Http::assertNothingSent();
});

// ---------------------------------------------------------------- check_wordpress_integrity

it('returns what the check printed, redacted, and reads only', function () {
    wpFake(['*/checksums/verify' => 'wp_checksums']);

    $data = toolData(callTool(connectedAccess(), 'check_wordpress_integrity', wpIds()));

    expect($data['output'])->toContain("File doesn't verify against checksum: wp-includes/version.php")->toContain('DB_PASSWORD=[redacted]')->not->toContain('fake-integrity-value')
        ->and($data['total_lines'])->toBe(4)->and($data['returned_lines'])->toBe(4)->and($data['truncated'])->toBeFalse()->and($data['status'])->toBe('success');
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/wordpress-toolkit/checksums/verify'));
});

it('shows an empty output as empty', function () {
    wpFake(['*/checksums/verify' => 'wp_checksums_clean']);

    $data = toolData(callTool(connectedAccess(), 'check_wordpress_integrity', wpIds()));

    expect($data['output'])->toBe('')->and($data['total_lines'])->toBe(0)->and($data['truncated'])->toBeFalse();
});

it('returns only the end of a very long output', function () {
    $lines = implode("\n", array_map(fn ($i) => "Warning: File should not exist: wp-content/uploads/file-{$i}.php", range(1, 600)));
    Http::fake(['*/checksums/verify' => Http::response(['response' => ['output' => $lines, 'status' => 'success']])]);

    $data = toolData(callTool(connectedAccess(), 'check_wordpress_integrity', wpIds()));

    expect($data['total_lines'])->toBe(600)->and($data['returned_lines'])->toBeLessThanOrEqual(200)->and($data['truncated'])->toBeTrue()
        ->and($data['output'])->toContain('file-600.php')->not->toContain('file-1.php')
        ->and(strlen($data['output']))->toBeLessThanOrEqual(10_000);
});

// ---------------------------------------------------------------- all three

it('are all read-only tools, available at the read level and above, with required ids', function (string $level) {
    $tools = collect(flow()->rpc(connectedAccess(level: $level), 'tools/list')->json('result.tools'))->keyBy('name');

    foreach (['get_wordpress_status', 'list_wordpress_extensions', 'check_wordpress_integrity'] as $name) {
        expect($tools)->toHaveKey($name)
            ->and($tools[$name]['annotations'])->toMatchArray(['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => true])
            ->and($tools[$name]['inputSchema']['required'])->toContain('organization_id', 'server_id', 'application_id');
    }

    expect($tools['list_wordpress_extensions']['inputSchema']['properties']['kind']['enum'])->toBe(['plugins', 'themes']);
})->with(['read', 'action', 'full']);

it('refuses an application id that is not a whole positive number, before asking ServerAvatar', function (mixed $bad) {
    $access = connectedAccess();
    Http::fake();

    foreach (['get_wordpress_status', 'list_wordpress_extensions', 'check_wordpress_integrity'] as $tool) {
        expect(toolError(callTool($access, $tool, ['application_id' => $bad] + wpIds())))->not->toBeEmpty();
    }

    Http::assertNothingSent();
})->with([0, -3, 'x', 1.5]);

it('says the add-on may be missing when ServerAvatar sends nothing recognisable', function () {
    Http::fake(['*' => Http::response(['unexpected' => true])]);

    expect(toolError(callTool(connectedAccess(), 'check_wordpress_integrity', wpIds())))->toContain('WordPress Toolkit add-on');
});
