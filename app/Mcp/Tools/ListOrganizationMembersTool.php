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
class ListOrganizationMembersTool extends ServerAvatarTool
{
    protected string $name = 'list_organization_members';

    protected string $title = 'List the members of an organization';

    protected string $description = 'Lists the members of an organization, a page at a time: name, role (such as owner) and when they joined. Email addresses and pictures are never returned. Pass "search" to filter the list; ServerAvatar decides what it matches.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id'], true) + [
            'search' => $schema->string()->max(100)->description('Optional: text to filter the members by.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id'], true) + [
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->call($connection, fn (Client $c) => $this->listing($c->organizationMembers($v['organization_id'], $v['page'] ?? 1, (string) ($v['search'] ?? ''))));
    }
}
