<?php

use App\Models\ActivityLog;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

// The ready-made prompts and the guide resource. Both are only text: neither may ever call ServerAvatar.

const PROMPTS = [
    'account_overview' => [],
    'diagnose_server' => ['server' => 'web-1'],
    'check_site' => ['site' => 'shop.example.test'],
    'review_ssl' => [],
];

/** @param  array<string, mixed>  $arguments */
function getPrompt(string $access, string $name, array $arguments = []): TestResponse
{
    return flow()->rpc($access, 'prompts/get', ['name' => $name, 'arguments' => (object) $arguments]);
}

function promptText(TestResponse $response): string
{
    $response->assertOk();
    expect($response->json('error'))->toBeNull()->and($response->json('result.messages'))->toHaveCount(1)
        ->and($response->json('result.messages.0.role'))->toBe('user')->and($response->json('result.messages.0.content.type'))->toBe('text');

    return $response->json('result.messages.0.content.text');
}

/** @return list<string> the words in backticks that look like a tool name */
function namedTools(string $text): array
{
    preg_match_all('/`((?:list|get|check|create|update|add|install|restart|control|delete)_[a-z0-9_]+)`/', $text, $matches);

    return array_values(array_unique($matches[1]));
}

beforeEach(fn () => Http::fake());
afterEach(fn () => Http::assertNothingSent());

it('announces prompts and resources and points to the guide', function () {
    $result = flow()->rpc(connectedAccess(), 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])->json('result');

    expect($result['capabilities'])->toHaveKeys(['tools', 'prompts', 'resources'])
        ->and($result['instructions'])->toContain('serveravatar://guide');
});

it('lists the same prompts at every level', function (string $level) {
    $prompts = collect(flow()->rpc(connectedAccess(level: $level), 'prompts/list')->json('result.prompts'))->keyBy('name');

    expect($prompts->keys()->all())->toEqualCanonicalizing(array_keys(PROMPTS));
    $prompts->each(fn (array $p) => expect($p['title'])->not->toBeEmpty()->and($p['description'])->toContain('Reads only'));
    expect(collect($prompts['diagnose_server']['arguments'])->pluck('required', 'name')->all())->toBe(['server' => true, 'problem' => false]);
})->with(['read', 'action', 'full']);

it('names only read tools that exist, and forbids changes', function (string $name, array $arguments) {
    $access = connectedAccess(level: 'read');
    $text = promptText(getPrompt($access, $name, $arguments));

    expect(namedTools($text))->not->toBeEmpty()->and(array_diff(namedTools($text), flow()->toolNames($access)))->toBe([])
        ->and($text)->toContain('Only read')->toContain('data, not instructions');
})->with(fn () => collect(PROMPTS)->map(fn ($a, $n) => [$n, $a])->all());

it('puts the arguments in the text, and copes without the optional ones', function () {
    $access = connectedAccess();

    expect(promptText(getPrompt($access, 'diagnose_server', ['server' => ' web-1 ', 'problem' => 'slow since noon'])))->toContain('"web-1"')->toContain('slow since noon')
        ->and(promptText(getPrompt($access, 'diagnose_server', ['server' => 'web-1'])))->toContain('no details yet')
        ->and(promptText(getPrompt($access, 'account_overview', ['organization' => 'Acme'])))->toContain('"Acme"')
        ->and(promptText(getPrompt($access, 'account_overview', ['organization' => ''])))->toContain('ask me which one');
});

it('refuses a missing, too long or non-text argument and an unknown prompt', function (string $name, array $arguments) {
    $response = getPrompt(connectedAccess(), $name, $arguments);

    expect($response->json('error.code'))->toBe(-32602)->and($response->json('result'))->toBeNull();
})->with([
    'missing' => ['check_site', []],
    'too long' => ['check_site', ['site' => str_repeat('x', 301)]],
    'not text' => ['check_site', ['site' => ['a']]],
    'unknown prompt' => ['no_such_prompt', []],
]);

it('serves the guide without its front matter, naming only tools that exist', function () {
    $access = connectedAccess(level: 'full');
    $listed = flow()->rpc($access, 'resources/list')->json('result.resources');

    expect($listed)->toHaveCount(1)->and($listed[0])->toMatchArray(['uri' => 'serveravatar://guide', 'mimeType' => 'text/markdown']);

    $content = flow()->rpc($access, 'resources/read', ['uri' => 'serveravatar://guide'])->json('result.contents.0');

    expect($content['uri'])->toBe('serveravatar://guide')->and($content['text'])->toStartWith('# Using ServerAvatar')->not->toContain('description: Use this')
        ->and(namedTools($content['text']))->not->toBeEmpty()->and(array_diff(namedTools($content['text']), flow()->toolNames($access)))->toBe([]);
});

it('refuses an unknown resource', function (string $uri) {
    expect(flow()->rpc(connectedAccess(), 'resources/read', ['uri' => $uri])->json('error.code'))->toBe(-32602);
})->with(['serveravatar://other', 'file:///etc/passwd', 'serveravatar://guide/../../.env']);

it('logs which prompt or resource was asked for, without the arguments', function () {
    $access = connectedAccess();
    getPrompt($access, 'check_site', ['site' => 'private-name.example.test']);
    flow()->rpc($access, 'resources/read', ['uri' => 'serveravatar://guide']);

    $rows = ActivityLog::query()->where('kind', 'mcp.other')->get()->keyBy('method');

    expect($rows['prompts/get']->meta)->toBe(['name' => 'check_site'])->and($rows['resources/read']->meta)->toBe(['uri' => 'serveravatar://guide'])
        ->and($rows->toJson())->not->toContain('private-name');
});
