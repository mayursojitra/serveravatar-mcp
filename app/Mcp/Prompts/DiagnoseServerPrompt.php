<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Server\Prompts\Argument;

class DiagnoseServerPrompt extends ReadOnlyPrompt
{
    protected string $name = 'diagnose_server';

    protected string $title = 'Find out why a server is slow or failing';

    protected string $description = 'Looks at the load, services, disk and logs of one server and says what is most likely wrong. Reads only, never restarts.';

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument('server', 'The server name.', true),
            new Argument('problem', 'Optional: what you noticed, for example "slow since this morning".', false),
        ];
    }

    protected function text(array $input): string
    {
        $problem = $input['problem'] !== null ? "What I noticed: {$input['problem']}" : 'I have no details yet, so check it in general.';

        return <<<TEXT
            Find out what is wrong with my ServerAvatar server "{$input['server']}".
            {$problem}

            1. Find the server with `list_organizations` and `list_servers`. If no name matches, or several do, ask me.
            2. Check `get_server`, `get_server_usage` and `get_server_services` (stopped services, load against the alert thresholds). If the first two disagree on whether a restart is required, tell me both values.
            3. Check the logs with `get_server_logs`: first without a file name to list the files, then the last lines of the ones that fit the problem.
            4. If the disk is nearly full, use `get_storage_details`.
            5. Tell me the most likely cause, the evidence for it (figures and log lines), how sure you are, and what you would do next. Keep what you saw apart from what you suspect.
            TEXT;
    }
}
