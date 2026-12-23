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
class GetBackupPresetsTool extends ServerAvatarTool
{
    protected string $name = 'get_backup_presets';

    protected string $title = 'Show the backup schedules and retention periods on offer';

    protected string $description = 'Shows the schedule choices (for example "Every Day") and retention periods (for example "3 Months") ServerAvatar offers for backups on one server. This is the list of allowed values, not the schedules that are set up. It only reads.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id']);
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id']));

        return $this->call($connection, fn (Client $c): array => $c->backupPresets($v['organization_id'], $v['server_id']));
    }
}
