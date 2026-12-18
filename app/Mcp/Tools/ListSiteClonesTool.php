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
class ListSiteClonesTool extends ServerAvatarTool
{
    protected string $name = 'list_site_clones';

    protected string $title = 'List the site clones of an application';

    protected string $description = 'Lists the clones made from one application: when, how large, how it ended (its status), and the application, server and database the clone went to. A page at a time. This only reads: it cannot start a clone.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id'], true);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id'], true));

        return $this->call($connection, fn (Client $c) => $this->listing($c->siteClones($v['organization_id'], $v['server_id'], $v['application_id'], $v['page'] ?? 1)));
    }
}
