<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Server\Prompts\Argument;

class CheckSitePrompt extends ReadOnlyPrompt
{
    protected string $name = 'check_site';

    protected string $title = 'Check one site';

    protected string $description = 'Checks one site: its application, domains, SSL certificate, server and, where it applies, WordPress or its Git deployment. Reads only.';

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument('site', 'The domain or application name.', true),
        ];
    }

    protected function text(array $input): string
    {
        return <<<TEXT
            Check my site "{$input['site']}" on ServerAvatar.

            1. Find its application: try `list_all_applications`; if that is refused, go through the servers with `list_servers` and `list_applications`. If nothing matches, or several do, ask me.
            2. Read `get_application`, `list_domains` and `get_ssl`.
            3. If it is a WordPress application use `get_wordpress_status`; if it is deployed from Git use `get_git_deployment`; if it is a Node application use `get_node_deployment`.
            4. Check that its server is well with `get_server_usage` and `get_server_services`.
            5. Answer with a short list: what is fine, what is not, and what you could not check. You see ServerAvatar's side only, so do not claim that the site loads.
            TEXT;
    }
}
