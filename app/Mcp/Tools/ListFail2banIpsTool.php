<?php

namespace App\Mcp\Tools;

use App\Mcp\McpConnection;
use App\Services\ServerAvatar\Client;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld]
class ListFail2banIpsTool extends ServerAvatarTool
{
    protected string $name = 'list_fail2ban_ips';

    protected string $title = 'List the addresses fail2ban has banned or ignores';

    protected string $description = 'Lists the IP addresses in a fail2ban jail of one server. Without "application_id" it reads the SSH jail (who was blocked for guessing SSH passwords); with "application_id" it reads the jail saved for that application. "list" chooses "banned" (the default: addresses blocked right now) or "ignored" (addresses fail2ban never bans). A ban ends after the jail\'s ban time, so an empty banned list does not mean that nobody tried: for past attempts read the server\'s logs with get_server_logs. If no jail is set up, the answer says so. This only reads: it cannot ban, unban or ignore an address.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id']) + [
            'application_id' => $schema->integer()->min(1)->description('The application id, from list_applications, to read that application\'s own jail. Leave it out for the SSH jail of the server.'),
            'list' => $schema->string()->enum(['banned', 'ignored'])->description('Which addresses to list (default banned).'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id']) + [
            'application_id' => ['nullable', 'integer', 'min:1'],
            'list' => ['nullable', 'string', 'in:banned,ignored'],
        ]);

        return $this->call($connection, fn (Client $c): array => $c->fail2banIps($v['organization_id'], $v['server_id'], $v['application_id'] ?? null, $v['list'] ?? 'banned'));
    }
}
