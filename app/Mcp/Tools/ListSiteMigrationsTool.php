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
class ListSiteMigrationsTool extends ServerAvatarTool
{
    protected string $name = 'list_site_migrations';

    protected string $title = 'List the site migrations of a server';

    protected string $description = 'Lists the site migrations of one server (an application, its files or its database moved to another server): when, how large, how it ended (its status), and the target server\'s IP with the application and database names. A page at a time. This only reads: it cannot start a migration.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id'], true);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id'], true));

        return $this->call($connection, fn (Client $c) => $this->listing($c->siteMigrations($v['organization_id'], $v['server_id'], $v['page'] ?? 1)));
    }
}
