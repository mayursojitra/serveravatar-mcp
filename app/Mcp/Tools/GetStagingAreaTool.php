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
class GetStagingAreaTool extends ServerAvatarTool
{
    protected string $name = 'get_staging_area';

    protected string $title = 'Show the staging area of an application';

    protected string $description = 'Shows whether an application has a staging area (a copy of the site for testing changes) and, if so, where it is (the staging server\'s IP, the staging application, domain and database) and how far its set-up is (a message, a percentage and the state of its migration). This only reads: it cannot create, sync or remove a staging area.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id']);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id']));

        return $this->call($connection, fn (Client $c): array => $c->stagingArea($v['organization_id'], $v['server_id'], $v['application_id']));
    }
}
