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
class ListGitProvidersTool extends ServerAvatarTool
{
    protected string $name = 'list_git_providers';

    protected string $title = 'List the connected git accounts';

    protected string $description = 'Lists the git accounts (GitHub, GitLab, Bitbucket) connected to an organization, a page at a time: id and kind. The account email is never returned. Optional "type" keeps only one kind. The id is what list_git_repositories needs. It only reads.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id'], true) + [
            'type' => $schema->string()->enum(['github', 'gitlab', 'bitbucket'])->description('Optional: only this kind of git account.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id'], true) + [
            'type' => ['nullable', 'string', 'in:github,gitlab,bitbucket'],
        ]);

        return $this->call($connection, fn (Client $c) => $this->listing($c->gitProviders($v['organization_id'], $v['page'] ?? 1, (string) ($v['type'] ?? ''))));
    }
}
