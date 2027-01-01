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
class GetServerSecurityTool extends ServerAvatarTool
{
    protected string $name = 'get_server_security';

    protected string $title = 'Show a server\'s firewall and fail2ban';

    protected string $description = 'Shows the firewall rules of one server (ports, protocol, address and what each rule is for; one page at a time) and its SSH fail2ban settings (ban time, find time, maximum retries). Fail2ban is reported as not available when it was never set up, and the firewall rules are still returned. For the addresses fail2ban has banned call list_fail2ban_ips. This only reads: it cannot change a rule.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id'], true);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id'], true));

        return $this->call($connection, function (Client $c) use ($v): array {
            $result = $c->serverSecurity($v['organization_id'], $v['server_id'], $v['page'] ?? 1);
            $result['firewall_rules'] = $this->listing($result['firewall_rules']);

            return $result;
        });
    }
}
