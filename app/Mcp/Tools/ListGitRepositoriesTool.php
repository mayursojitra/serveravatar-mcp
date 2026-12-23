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
class ListGitRepositoriesTool extends ServerAvatarTool
{
    protected string $name = 'list_git_repositories';

    protected string $title = 'List the repositories of a connected git account';

    protected string $description = 'Lists the repositories of one connected git account, from list_git_providers: full name and the fields each provider uses to name a repository (GitHub: username and repository name; Bitbucket: workspace and repository slug; GitLab: project id). ServerAvatar does not page this list, so at most 200 are returned and the total is always given. It only reads and never clones or deploys anything.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id']) + [
            'git_provider_id' => $schema->integer()->min(1)->required()->description('The git account id, from list_git_providers.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id']) + [
            'git_provider_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->call($connection, fn (Client $c): array => $c->gitRepositories($v['organization_id'], $v['git_provider_id']));
    }
}
