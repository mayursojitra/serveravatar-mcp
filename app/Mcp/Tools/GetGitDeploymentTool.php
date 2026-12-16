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
class GetGitDeploymentTool extends ServerAvatarTool
{
    private const MAX_OUTPUT_BYTES = 20_000;

    protected string $name = 'get_git_deployment';

    protected string $title = 'Show an application\'s git deployments';

    protected string $description = 'Shows an application\'s git deployment history (branch, commit message, who pushed, when, and the result of the deployment script; one page at a time) and its deployment script. With "script_id" (the script_id of a history entry) it instead returns what that run of the script printed, to see why a deployment failed. Committer email addresses are not returned. Secret-looking values in the script and its output are replaced with [redacted], but the output can still contain sensitive details. This only reads: it cannot deploy.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id'], true) + [
            'script_id' => $schema->integer()->min(1)->description('Optional: a script_id from the history, to read what that deployment run printed.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id'], true) + [
            'script_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->call($connection, function (Client $c) use ($v): array {
            if (! empty($v['script_id'])) {
                return $c->gitScriptOutput($v['organization_id'], $v['server_id'], $v['application_id'], $v['script_id'], self::MAX_OUTPUT_BYTES);
            }

            $result = $c->gitDeployment($v['organization_id'], $v['server_id'], $v['application_id'], $v['page'] ?? 1);
            $result['commits'] = $this->listing($result['commits']);

            return $result;
        });
    }
}
