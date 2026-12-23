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
class ListGitBranchesTool extends ServerAvatarTool
{
    /** The fields that name a repository, for each provider (ServerAvatar asks for different ones). */
    private const REPOSITORY_FIELDS = [
        'github' => ['username', 'repository_name'],
        'bitbucket' => ['workspace_slug', 'repository_slug'],
        'gitlab' => ['project_id'],
    ];

    protected string $name = 'list_git_branches';

    protected string $title = 'List the branches of a repository';

    protected string $description = 'Lists the branches of one repository of a connected git account, at most 200 (the total is always given). Call list_git_providers for "git_provider_id" and "provider", then list_git_repositories for the repository fields: GitHub needs "username" and "repository_name"; Bitbucket needs "workspace_slug" and "repository_slug"; GitLab needs "project_id". Fields that belong to another provider are ignored. ServerAvatar asks for this with a POST, but it only reads: it never clones, checks out or deploys anything.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id']) + [
            'git_provider_id' => $schema->integer()->min(1)->required()->description('The git account id, from list_git_providers.'),
            'provider' => $schema->string()->enum(array_keys(self::REPOSITORY_FIELDS))->required()->description('The kind of that git account, from list_git_providers.'),
            'username' => $schema->string()->max(200)->description('GitHub only: the repository owner, from list_git_repositories.'),
            'repository_name' => $schema->string()->max(200)->description('GitHub only: the repository name.'),
            'workspace_slug' => $schema->string()->max(200)->description('Bitbucket only: the workspace slug.'),
            'repository_slug' => $schema->string()->max(200)->description('Bitbucket only: the repository slug.'),
            'project_id' => $schema->integer()->min(1)->description('GitLab only: the project id.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id']) + [
            'git_provider_id' => ['required', 'integer', 'min:1'],
            'provider' => ['required', 'string', 'in:github,gitlab,bitbucket'],
            'username' => ['required_if:provider,github', 'nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+$/'],
            'repository_name' => ['required_if:provider,github', 'nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+$/'],
            'workspace_slug' => ['required_if:provider,bitbucket', 'nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+$/'],
            'repository_slug' => ['required_if:provider,bitbucket', 'nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+$/'],
            'project_id' => ['required_if:provider,gitlab', 'nullable', 'integer', 'min:1'],
        ]);

        $repository = [];

        foreach (self::REPOSITORY_FIELDS[$v['provider']] as $field) {
            $repository[$field] = $v[$field];
        }

        return $this->call($connection, fn (Client $c): array => $c->gitBranches($v['organization_id'], $v['git_provider_id'], $v['provider'], $repository));
    }
}
