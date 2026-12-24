<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Server\Prompts\Argument;

class AccountOverviewPrompt extends ReadOnlyPrompt
{
    protected string $name = 'account_overview';

    protected string $title = 'Overview of my servers';

    protected string $description = 'Lists the servers of an organization with their health and what needs attention. Reads only.';

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument('organization', 'Optional: the organization name. Without it the AI asks when there is more than one.', false),
        ];
    }

    protected function text(array $input): string
    {
        $where = $input['organization'] !== null ? "the organization \"{$input['organization']}\"" : 'my organization (ask me which one if there are several)';

        return <<<TEXT
            Give me an overview of the servers in {$where} on ServerAvatar.

            1. Find it with `list_organizations`, then list its servers with `list_servers`.
            2. For each server use `get_server` and `get_server_usage`, and count its applications with `list_applications`.
            3. Answer with one table: server, status, CPU, memory, disk, number of applications.
            4. Under the table, list only what needs attention (a server that is not connected, a disk or memory that is nearly full, a restart that is waiting), worst first. If nothing does, say so.
            TEXT;
    }
}
