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
class ListAllApplicationsTool extends ServerAvatarTool
{
    protected string $name = 'list_all_applications';

    protected string $title = 'List all applications of an organization';

    protected string $description = 'Lists the applications on every server of an organization in one list, a page at a time: id, server id, name, framework, primary domain, PHP version and SSL. Use the server id with get_application and the other application tools. This can be refused for a ServerAvatar role without organization-wide access (the answer then says so); use list_applications on one server instead.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id'], true);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id'], true));

        return $this->call($connection, fn (Client $c) => $this->listing($c->organizationApplications($v['organization_id'], $v['page'] ?? 1)));
    }
}
