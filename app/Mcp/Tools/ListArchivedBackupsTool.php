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
class ListArchivedBackupsTool extends ServerAvatarTool
{
    protected string $name = 'list_archived_backups';

    protected string $title = 'List deleted servers and archived backups';

    protected string $description = 'Helps to find out what may still be recoverable after something was deleted, in two steps. Call it without "type" to list the deleted servers of an organization (id, name, IP address, when it was deleted). Then call it with "type" (application, database or filesystem) to list the archived backups of that kind, a page at a time: application and database names, domain, status, storage provider, sizes, whether the files are still in the cloud storage, and when the backup expires. ServerAvatar does not say which deleted server an archived backup came from: match it by name or domain, and say that it is a guess. It only reads: it cannot restore or download a backup. Like list_backups, this can be refused for a ServerAvatar role without backup access; the answer then says so.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id'], true) + [
            'type' => $schema->string()->enum(['application', 'database', 'filesystem'])->description('Which archived backups to list. Leave it out to list the deleted servers instead.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id'], true) + [
            'type' => ['nullable', 'string', 'in:application,database,filesystem'],
        ]);

        return $this->call($connection, function (Client $c) use ($v): array {
            if (empty($v['type'])) {
                return $c->deletedServers($v['organization_id'])
                    + ['next' => 'Call again with "type" set to application, database or filesystem to list the archived backups.'];
            }

            return ['type' => $v['type']] + $this->listing($c->archivedBackups($v['organization_id'], $v['type'], $v['page'] ?? 1));
        });
    }
}
