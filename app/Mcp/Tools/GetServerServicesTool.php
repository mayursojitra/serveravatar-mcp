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
class GetServerServicesTool extends ServerAvatarTool
{
    protected string $name = 'get_server_services';

    protected string $title = 'Show the services a server runs';

    protected string $description = 'Shows the services one server runs (web server, database, mail and so on) with whether each is running and the RAM and CPU it uses, as ServerAvatar reports them, plus the server\'s alert thresholds and its 5 and 15 minute load. If the alert settings cannot be read, the services are still returned and the gap is noted.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id']);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id']));

        return $this->call($connection, fn (Client $c) => $c->serverServices($v['organization_id'], $v['server_id']));
    }
}
