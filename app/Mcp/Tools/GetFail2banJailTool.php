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
class GetFail2banJailTool extends ServerAvatarTool
{
    protected string $name = 'get_fail2ban_jail';

    protected string $title = 'Show the fail2ban jail of an application';

    protected string $description = 'Shows the fail2ban jail of one application: the jail name, the jail settings (for example max retries, ban time and find time) and the filter patterns it matches in the access log (for example repeated wp-login.php attempts). "custom_jail" is true when a jail was saved for the application; when it is false the application has none yet and the settings shown are ServerAvatar\'s default template, not something in force. For the server\'s SSH fail2ban settings call get_server_security, and for the addresses a jail has banned call list_fail2ban_ips. A "not found" answer can also mean that the application has no jail. This only reads: it cannot ban, unban or change a jail.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id']);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id']));

        return $this->call($connection, fn (Client $c): array => $c->fail2banJail($v['organization_id'], $v['server_id'], $v['application_id']));
    }
}
