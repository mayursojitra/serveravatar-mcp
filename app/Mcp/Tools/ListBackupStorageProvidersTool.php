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
class ListBackupStorageProvidersTool extends ServerAvatarTool
{
    protected string $name = 'list_backup_storage_providers';

    protected string $title = 'List the cloud storage accounts used for backups';

    protected string $description = 'Lists the cloud storage accounts connected to an organization for backups (Google Drive, Amazon S3, Dropbox, Wasabi and so on), a page at a time: id, name and kind. The account email and any credentials are never returned. The id is what a backup is configured with. Like list_backups, this can be refused for a ServerAvatar role without backup access; the answer then says so.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id'], true);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id'], true));

        return $this->call($connection, fn (Client $c) => $this->listing($c->backupStorageProviders($v['organization_id'], $v['page'] ?? 1)));
    }
}
