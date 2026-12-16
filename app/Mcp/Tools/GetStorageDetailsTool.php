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
class GetStorageDetailsTool extends ServerAvatarTool
{
    protected string $name = 'get_storage_details';

    protected string $title = 'Show disk cleaner settings and log sizes';

    protected string $description = 'Shows what one server\'s disk cleaner is set to clean (temporary files, access and error logs, system logs, journal logs, and whether it runs automatically). With "application_id" it also shows the size of each of that application\'s log files, which helps to see what is filling a disk. For the disk\'s total use, call get_server_usage. This only reads: it cannot clean anything.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id']) + [
            'application_id' => $schema->integer()->min(1)->description('Optional: an application id from list_applications, to include the sizes of its log files.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id']) + [
            'application_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->call($connection, fn (Client $c) => $c->storageDetails($v['organization_id'], $v['server_id'], $v['application_id'] ?? null));
    }
}
