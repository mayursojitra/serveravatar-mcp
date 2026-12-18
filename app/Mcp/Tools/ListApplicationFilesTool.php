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
class ListApplicationFilesTool extends ServerAvatarTool
{
    protected string $name = 'list_application_files';

    protected string $title = 'List the files and folders of an application';

    protected string $description = 'Lists the files and folders inside an application\'s home on the server: type, name, permissions (mode), size and time. Leave "path" empty for the top; pass a folder\'s "path" from an earlier answer to look inside it (for example "/public_html"). At most 300 entries are listed; the total is always given. This shows names only: it never reads, downloads, edits or deletes a file.';

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return $this->idSchema($schema, ['organization_id', 'server_id', 'application_id']) + [
            'path' => $schema->string()->max(500)->description('Optional: a folder path such as "/public_html", as given in an earlier answer. Empty means the top of the application.'),
        ];
    }

    public function handle(Request $request, McpConnection $connection): ResponseFactory|Response
    {
        $v = $request->validate($this->idRules(['organization_id', 'server_id', 'application_id']) + [
            'path' => ['nullable', 'string', 'max:500', 'not_regex:/(^|\/)\.\.(\/|$)/'],
        ]);

        return $this->call($connection, fn (Client $c): array => $c->applicationFiles($v['organization_id'], $v['server_id'], $v['application_id'], (string) ($v['path'] ?? '')));
    }
}
