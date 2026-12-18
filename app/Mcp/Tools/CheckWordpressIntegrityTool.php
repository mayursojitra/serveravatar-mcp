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
class CheckWordpressIntegrityTool extends ServerAvatarTool
{
    private const MAX_LINES = 200;

    private const MAX_BYTES = 10_000;

    protected string $name = 'check_wordpress_integrity';

    protected string $title = 'Check the WordPress core files of an application';

    protected string $description = 'Asks ServerAvatar to compare the WordPress core files of an application with the official checksums, and returns what the check printed (the end of it, redacted and capped). ServerAvatar\'s documentation shows an empty output for a clean site and does not say what a failure looks like, so read the text rather than assuming. It only reads and changes nothing. It can take a while on a large site. Needs the WordPress Toolkit add-on on the ServerAvatar account (a paid add-on) and the "wordpress-toolkit" permission on the API token; without them ServerAvatar\'s own message is returned.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id']);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id']));

        return $this->call($connection, fn (Client $c): array => $c->wordpressIntegrity($v['organization_id'], $v['server_id'], $v['application_id'], self::MAX_LINES, self::MAX_BYTES));
    }
}
