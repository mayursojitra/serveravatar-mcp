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
class ListWordpressExtensionsTool extends ServerAvatarTool
{
    protected string $name = 'list_wordpress_extensions';

    protected string $title = 'List the plugins or themes of a WordPress application';

    protected string $description = 'Lists the plugins or the themes installed in a WordPress application, each with its slug, version, status (active or inactive) and whether an update is waiting. For plugins "update" is true or false; for themes it is "none" or a text, as ServerAvatar sends it. Choose "plugins" (the default) or "themes" with "kind". At most 200 are listed; the total is always given. Needs the WordPress Toolkit add-on on the ServerAvatar account (a paid add-on) and the "wordpress-toolkit" permission on the API token; without them ServerAvatar\'s own message is returned.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id']) + [
            'kind' => $schema->string()->enum(['plugins', 'themes'])->description('"plugins" (the default) or "themes".'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id']) + [
            'kind' => ['nullable', 'string', 'in:plugins,themes'],
        ]);

        return $this->call($connection, fn (Client $c): array => $c->wordpressExtensions($v['organization_id'], $v['server_id'], $v['application_id'], $v['kind'] ?? 'plugins'));
    }
}
