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
class ListDnsRecordsTool extends ServerAvatarTool
{
    protected string $name = 'list_dns_records';

    protected string $title = 'List the Cloudflare DNS records of an application';

    protected string $description = 'Lists the DNS records of the Cloudflare zone connected to one application, ten to a page: type (A, CNAME, TXT, MX), name, content, TTL (1 means automatic), whether Cloudflare proxies it and, for MX, the priority. The zone id is not returned. Text values such as SPF or DKIM are shown, with anything that looks like a secret removed and at most 600 characters. This only works when the application has Cloudflare connected in ServerAvatar: a "not found" answer can also mean it is not connected. It cannot add, change or delete a record, and the saved Cloudflare API token is never read or returned. If ServerAvatar ignores the page number, the result says so and gives no next page.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id'], true);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id'], true));

        return $this->call($connection, fn (Client $c): array => $this->listing($c->dnsRecords($v['organization_id'], $v['server_id'], $v['application_id'], $v['page'] ?? 1)));
    }
}
