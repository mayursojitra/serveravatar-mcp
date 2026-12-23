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
class GetCloudflareSslTool extends ServerAvatarTool
{
    protected string $name = 'get_cloudflare_ssl';

    protected string $title = 'Show the Cloudflare SSL/TLS settings of an application';

    protected string $description = 'Shows the SSL/TLS settings of the Cloudflare zone connected to one application: the encryption mode (for example off, flexible, full or strict), TLS 1.3, the minimum TLS version, whether HTTP is redirected to HTTPS, whether HTTPS rewrites are on, and the edge certificates Cloudflare serves (type, status, hosts, expiry). Each setting says when it was last changed and whether it can be changed. This is the Cloudflare side; for the certificate installed on the server itself call get_ssl. A setting or the certificates that ServerAvatar does not give are noted and the rest is still returned. A "not found" answer can also mean Cloudflare is not connected to the application. It only reads and cannot change a setting.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id']);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id']));

        return $this->call($connection, fn (Client $c): array => $c->cloudflareSsl($v['organization_id'], $v['server_id'], $v['application_id']));
    }
}
