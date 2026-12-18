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
class GetWordpressStatusTool extends ServerAvatarTool
{
    protected string $name = 'get_wordpress_status';

    protected string $title = 'Show the status of a WordPress application';

    protected string $description = 'For a WordPress application: shows the WordPress version and whether a core or database update is waiting, whether maintenance mode is on, whether XML-RPC is open and PHP is blocked in the uploads folder, plus counts of users, themes, plugins and scheduled events, the debug switches and the general settings (language, timezone, formats, permalinks, memory limits). It never returns user names, email addresses or passwords. Needs the WordPress Toolkit add-on on the ServerAvatar account (a paid add-on) and the "wordpress-toolkit" permission on the API token; without them ServerAvatar\'s own message is returned. Use list_applications first to find a WordPress application.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id']);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id']));

        return $this->call($connection, fn (Client $c): array => $c->wordpressStatus($v['organization_id'], $v['server_id'], $v['application_id']));
    }
}
