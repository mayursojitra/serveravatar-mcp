<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

/**
 * The companion skill as an MCP resource, so a client can read it without the user installing the skill. The file in
 * skills/ is the only copy; its front matter is for skill loaders and is left out here.
 */
class GuideResource extends Resource
{
    protected string $name = 'guide';

    protected string $title = 'How to use the ServerAvatar tools';

    protected string $description = 'How to use these tools well: where to start, what to ask the user before changing anything, what each tool that changes something does, what is not possible here, and what the errors mean. It holds no account data.';

    protected string $uri = 'serveravatar://guide';

    protected string $mimeType = 'text/markdown';

    public function handle(): Response
    {
        $text = (string) file_get_contents(base_path('skills/serveravatar-mcp/SKILL.md'));

        return Response::text(ltrim((string) preg_replace('/\A---\R.*?\R---\R/s', '', $text)));
    }
}
