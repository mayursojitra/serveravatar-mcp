<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Server\Prompts\Argument;

class ReviewSslPrompt extends ReadOnlyPrompt
{
    protected string $name = 'review_ssl';

    protected string $title = 'Review SSL certificates';

    protected string $description = 'Lists the applications of a server with their SSL state and the certificates that are missing or expire soon. Reads only.';

    /** @return array<int, Argument> */
    public function arguments(): array
    {
        return [
            new Argument('server', 'Optional: the server name. Without it the AI asks which server.', false),
        ];
    }

    protected function text(array $input): string
    {
        $where = $input['server'] !== null ? "the server \"{$input['server']}\"" : 'one server (show me the list and ask which)';

        return <<<TEXT
            Review the SSL certificates of the applications on {$where} on ServerAvatar.

            1. Find the server with `list_organizations` and `list_servers`, and its applications with `list_applications`.
            2. Read `get_ssl` for each application. If there are more than 20, tell me how many first and ask whether to check them all.
            3. Answer with one table, the most urgent first: application, domain, certificate installed, expires on, days left, HTTPS forced.
            4. Point out the applications without a certificate and the certificates with fewer than 30 days left.
            TEXT;
    }
}
