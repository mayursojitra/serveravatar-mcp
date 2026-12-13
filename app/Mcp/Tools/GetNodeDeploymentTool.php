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
class GetNodeDeploymentTool extends ServerAvatarTool
{
    private const DEFAULT_LINES = 100;

    private const MAX_LINES = 500;

    private const MAX_LOG_BYTES = 20_000;

    protected string $name = 'get_node_deployment';

    protected string $title = 'Show a Node application\'s deployment';

    protected string $description = 'For a Node.js application: shows its deployment settings (rendering mode, build and start commands, port and the NAMES of its environment variables, never their values) and, for a server-rendered one, the state of its pm2 process (status, memory, CPU, uptime). With "log_file" set to "error" or "out" it instead returns the last lines of that pm2 log (100 by default, at most 500). Secret-looking values in commands and logs are replaced with [redacted], but logs can still contain sensitive details. A pm2 log is only available for server-rendered applications.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id']) + [
            'log_file' => $schema->string()->enum(['error', 'out'])->description('Leave out for the deployment settings and process state. "error" or "out" returns the end of that pm2 log instead.'),
            'lines' => $schema->integer()->min(1)->max(self::MAX_LINES)->description('With log_file: how many of the last lines to return (default '.self::DEFAULT_LINES.', at most '.self::MAX_LINES.').'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id']) + [
            'log_file' => ['nullable', 'string', 'in:error,out'],
            'lines' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LINES],
        ]);

        return $this->call($connection, function (Client $c) use ($v): array {
            if (empty($v['log_file'])) {
                return $c->nodeDeployment($v['organization_id'], $v['server_id'], $v['application_id']);
            }

            return $c->pm2Log($v['server_id'], $v['application_id'], $v['log_file'], $v['lines'] ?? self::DEFAULT_LINES, self::MAX_LOG_BYTES);
        });
    }
}
