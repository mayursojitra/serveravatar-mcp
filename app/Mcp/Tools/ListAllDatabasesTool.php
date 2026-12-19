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
class ListAllDatabasesTool extends ServerAvatarTool
{
    protected string $name = 'list_all_databases';

    protected string $title = 'List all databases of an organization';

    protected string $description = 'Lists the databases on every server of an organization in one list, a page at a time: name, type, size, the server it is on (id and name), automatic backup and remote access. Pass "search" to look for a database by name. Passwords and login links are never returned. This can be refused for a ServerAvatar role without organization-wide access (the answer then says so); use list_databases on one server instead.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id'], true) + [
            'search' => $schema->string()->max(100)->description('Optional: part of a database name.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id'], true) + [
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->call($connection, fn (Client $c) => $this->listing($c->organizationDatabases($v['organization_id'], $v['page'] ?? 1, (string) ($v['search'] ?? ''))));
    }
}
