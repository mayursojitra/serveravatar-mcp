<?php

namespace App\Services\ServerAvatar;

use App\Services\ServerAvatar\Exceptions\AuthenticationFailed;
use App\Services\ServerAvatar\Exceptions\ConnectionFailed;
use App\Services\ServerAvatar\Exceptions\NotFound;
use App\Services\ServerAvatar\Exceptions\RequestTimedOut;
use App\Services\ServerAvatar\Exceptions\ServerAvatarException;
use App\Services\ServerAvatar\Exceptions\ServerError;
use App\Support\Redactor;
use App\Support\Tail;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * A client for the ServerAvatar API, built for one user's token and used for one piece of work.
 * It is created when a call is made and never kept, so the decrypted token lives only as long as
 * the call (FR-5). It sends the token as `Authorization: Bearer <token>` (a bare token is refused).
 *
 * Retries (FR-15), kept short because they happen inside an MCP request:
 *  - 429: wait as long as `Retry-After` says (at most a few seconds) and try again. The request was
 *    not processed, so this is safe for any request.
 *  - 5xx and network errors: retried only for requests that only read.
 */
final class Client
{
    private const MAX_RETRY_AFTER_SECONDS = 5;

    /** More plugins or themes than this on one site is unusual; the rest is counted, not listed. */
    private const WORDPRESS_LIST_LIMIT = 200;

    private const REPOSITORY_LIST_LIMIT = 200;

    private const BRANCH_LIST_LIMIT = 200;

    private const DELETED_SERVER_LIST_LIMIT = 200;

    /** A fail2ban list with more addresses than this is counted, not listed in full. */
    private const FAIL2BAN_IP_LIST_LIMIT = 500;

    /** A folder with more entries than this is counted, not listed in full. */
    private const FILE_LIST_LIMIT = 300;

    /** @param  (\Closure(): mixed)|null  $onRequest  called before every request that is sent, retries included */
    public function __construct(
        private readonly string $token,
        private readonly ?string $baseUrl = null,
        private readonly ?\Closure $onRequest = null,
    ) {}

    /** @return array<string, mixed> */
    public function get(string $path, array $query = [], ?int $timeout = null): array
    {
        return $this->send('GET', $path, ['query' => $query], reads: true, timeout: $timeout);
    }

    /**
     * A GET that changes something (ServerAvatar restarts a server with a GET). It is never repeated after
     * a server error or a dropped connection, because the first request may already have been carried out.
     * Only a 429, which means the request was not processed, is retried.
     *
     * @return array<string, mixed>
     */
    public function act(string $path): array
    {
        return $this->send('GET', $path, ['query' => []], reads: false);
    }

    /**
     * A POST that only reads (for example fetching a log file), so it is safe to repeat.
     *
     * @return array<string, mixed>
     */
    public function postRead(string $path, array $body = []): array
    {
        return $this->send('POST', $path, ['json' => $body], reads: true);
    }

    /**
     * A request that changes something. It is not repeated after an error that may have been processed.
     *
     * @return array<string, mixed>
     */
    public function post(string $path, array $body = [], ?int $timeout = null): array
    {
        return $this->send('POST', $path, ['json' => $body], reads: false, timeout: $timeout);
    }

    /**
     * A PATCH that changes something. Not repeated after an error that may have been processed.
     *
     * @return array<string, mixed>
     */
    public function patch(string $path, array $body = []): array
    {
        return $this->send('PATCH', $path, ['json' => $body], reads: false);
    }

    /**
     * One page of a list. ServerAvatar paginates only when asked (`pagination=1`), and wraps the page
     * under a key named after the resource. Both shapes are handled.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function page(string $path, string $key, int $page = 1, array $query = []): array
    {
        $data = $this->get($path, ['pagination' => 1, 'page' => max(1, $page)] + $query);
        $block = $data[$key] ?? null;

        if (is_array($block) && array_key_exists('data', $block)) {
            $items = array_values(is_array($block['data']) ? $block['data'] : []);

            return [
                'items' => $items,
                'page' => (int) ($block['current_page'] ?? $page),
                'last_page' => max(1, (int) ($block['last_page'] ?? 1)),
                'total' => (int) ($block['total'] ?? count($items)),
            ];
        }

        $items = is_array($block) ? array_values($block) : [];

        return ['items' => $items, 'page' => 1, 'last_page' => 1, 'total' => count($items)];
    }

    /**
     * The organizations the token can see: id and name only. Members (names, emails) are never kept.
     *
     * @return list<array{id: int, name: string}>
     */
    public function organizations(): array
    {
        $data = $this->get('/organizations');

        return array_values(array_map(Trim::organization(...), is_array($data['organizations'] ?? null) ? $data['organizations'] : []));
    }

    /**
     * One page of an organization's servers, trimmed to what is useful (no admin-tool links or slugs).
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function servers(int $organizationId, int $page = 1): array
    {
        $result = $this->page("/organizations/{$organizationId}/servers", 'servers', $page);
        $result['items'] = array_map(Trim::server(...), $result['items']);

        return $result;
    }

    /**
     * One server in full: the record, plus its setup status and its counts. The status and the counts
     * are extras: if either is refused (a role may not allow it), the server is still returned and the
     * gap is noted.
     *
     * @return array<string, mixed>
     */
    public function serverDetail(int $organizationId, int $serverId): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}";
        $detail = ['server' => Trim::server($this->get($base)['server'] ?? []), 'notes' => []];

        foreach (['status' => 'setup_status', 'summary' => 'counts'] as $path => $label) {
            try {
                $data = $this->get("{$base}/{$path}");
                $detail[$label] = $path === 'status' ? Trim::status($data) : Trim::only($data['summary'] ?? [], ['system_users', 'applications', 'databases', 'cronjobs']);
            } catch (ServerAvatarException $e) {
                $detail['notes'][] = "{$label} is not available: ".$e->getMessage();
            }
        }

        return $detail;
    }

    /** @return array<string, mixed> */
    public function serverUsage(int $organizationId, int $serverId): array
    {
        return Trim::usage($this->get("/organizations/{$organizationId}/servers/{$serverId}/usage"));
    }

    /**
     * The log files a server has: file name => description.
     *
     * @return array<string, string>
     */
    public function logFiles(int $organizationId, int $serverId): array
    {
        $files = $this->get("/organizations/{$organizationId}/servers/{$serverId}/logs")['logFiles'] ?? [];

        return array_map('strval', array_filter(is_array($files) ? $files : [], fn ($label, $file) => is_string($file) && is_scalar($label), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * The whole text of one log file. A log can be megabytes: callers take the tail.
     *
     * @return array{output: string, path: string}
     */
    public function logOutput(int $organizationId, int $serverId, string $file): array
    {
        $data = $this->postRead("/organizations/{$organizationId}/servers/{$serverId}/logs", ['log' => $file]);

        return ['output' => (string) ($data['output'] ?? ''), 'path' => (string) ($data['path'] ?? $file)];
    }

    /** @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int} */
    public function applications(int $organizationId, int $serverId, int $page = 1): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/servers/{$serverId}/applications", 'applications', $page, Trim::application(...));
    }

    /** @return array<string, mixed> */
    public function application(int $organizationId, int $serverId, int $applicationId): array
    {
        $data = $this->get("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}");

        return [
            'application' => Trim::applicationDetail($data['application'] ?? []),
            // The deployment record may hold credentials, and its shape has not been seen: report only that it exists.
            'has_git_deployment' => ! empty($data['gitDeployment']),
        ];
    }

    /** @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int} */
    public function domains(int $organizationId, int $serverId, int $applicationId, int $page = 1): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/application-domains", 'applicationDomains', $page, Trim::domain(...));
    }

    /** @return array<string, mixed> */
    public function ssl(int $organizationId, int $serverId, int $applicationId): array
    {
        return Trim::ssl($this->get("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/ssl"));
    }

    /** @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int} */
    public function databases(int $organizationId, int $serverId, int $page = 1): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/servers/{$serverId}/databases", 'databases', $page, Trim::database(...));
    }

    /**
     * The system users ("application users") of a server, so a new application can run as an existing one.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function systemUsers(int $organizationId, int $serverId, int $page = 1): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/servers/{$serverId}/system-users", 'systemUsers', $page, Trim::systemUser(...));
    }

    /** @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int} */
    public function cronjobs(int $organizationId, int $serverId, int $page = 1): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/servers/{$serverId}/cronjobs", 'cronjobs', $page, Trim::cronjob(...));
    }

    /** @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int} */
    public function supervisors(int $organizationId, int $serverId, int $applicationId, int $page = 1): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/supervisors", 'supervisors', $page, Trim::loose(...));
    }

    /**
     * Backups of an organization. The documentation shows the page at the top level. That has not been seen live (the
     * role used for testing is refused), so a page under another key is still found.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function backups(int $organizationId, int $page = 1): array
    {
        $data = $this->get("/organizations/{$organizationId}/backups", ['pagination' => 1, 'page' => max(1, $page)]);

        if (is_array($data['data'] ?? null)) {
            return $this->paged($data, $page, Trim::backup(...));
        }

        foreach ($data as $block) {
            if (is_array($block) && array_key_exists('data', $block) && is_array($block['data'])) {
                return $this->paged($block, $page, Trim::loose(...));
            }
        }

        $list = array_values(array_filter($data, 'is_array'));
        $items = isset($list[0]) && array_is_list($list[0]) ? $list[0] : [];

        return ['items' => array_map(fn ($i) => is_array($i) ? Trim::loose($i) : [], $items), 'page' => 1, 'last_page' => 1, 'total' => count($items)];
    }

    /**
     * The servers that were deleted from an organization. ServerAvatar does not page this list, so it is capped and the total is given.
     *
     * @return array{total: int, deleted_servers: list<array<string, mixed>>, truncated: bool}
     */
    public function deletedServers(int $organizationId): array
    {
        $servers = array_values($this->requirePart($this->get("/organizations/{$organizationId}/backups/deleted-server"), 'servers', 'the deleted servers'));
        $total = count($servers);

        return [
            'total' => $total,
            'deleted_servers' => array_map(fn ($s) => is_array($s) ? Trim::deletedServer($s) : [], array_slice($servers, 0, self::DELETED_SERVER_LIST_LIMIT)),
            'truncated' => $total > self::DELETED_SERVER_LIST_LIMIT,
        ];
    }

    /**
     * The archived backups of one kind. ServerAvatar does not say which server they came from.
     *
     * @param  string  $type  application, database or filesystem
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function archivedBackups(int $organizationId, string $type, int $page = 1): array
    {
        return $this->topLevelPage("/organizations/{$organizationId}/backups/archive/{$type}", $page, Trim::backup(...));
    }

    // ------------------------------------------------------------ organization views (reads)

    /** @return array{organization: array<string, mixed>} */
    public function organization(int $organizationId): array
    {
        $data = $this->get("/organizations/{$organizationId}");

        return ['organization' => Trim::organizationDetail(is_array($data['organization'] ?? null) ? $data['organization'] : [])];
    }

    /**
     * The members of an organization: name, role and join date. Email and avatar addresses are never kept.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function organizationMembers(int $organizationId, int $page = 1, string $search = ''): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/members", 'members', $page, Trim::member(...), $search !== '' ? ['query' => $search] : []);
    }

    /**
     * Every application of an organization, across its servers.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function organizationApplications(int $organizationId, int $page = 1): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/applications", 'applications', $page, Trim::organizationApplication(...));
    }

    /**
     * Every database of an organization, across its servers.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function organizationDatabases(int $organizationId, int $page = 1, string $search = ''): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/databases", 'databases', $page, Trim::organizationDatabase(...), $search !== '' ? ['search' => $search] : []);
    }

    // ------------------------------------------------------------ server health and deployments (reads)

    /**
     * The services a server runs, plus its alert thresholds. The alerts are an extra: if they are refused,
     * the services are still returned and the gap is noted.
     *
     * @return array<string, mixed>
     */
    public function serverServices(int $organizationId, int $serverId): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}";
        $services = $this->get("{$base}/services")['services'] ?? [];
        $result = ['services' => array_values(array_map(fn ($s) => is_array($s) ? Trim::service($s) : [], is_array($services) ? $services : [])), 'notes' => []];

        $alerts = $this->optional($result['notes'], 'alerts', fn () => Trim::alerts($this->get("{$base}/alert")));

        if ($alerts !== null) {
            $result['alerts'] = $alerts;
        }

        return $result;
    }

    /**
     * The firewall rules of a server (one page) and its SSH fail2ban settings. Fail2ban is an extra: it is
     * answered with "not found" when it was never set up, which is noted and does not fail the call.
     *
     * @return array<string, mixed>
     */
    public function serverSecurity(int $organizationId, int $serverId, int $page = 1): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}";
        $result = ['firewall_rules' => $this->trimmedPage("{$base}/firewall-rules", 'firewallRules', $page, Trim::firewallRule(...)), 'notes' => []];

        $fail2ban = $this->optional($result['notes'], 'fail2ban', fn () => Trim::fail2ban($this->get("{$base}/fail2ban")['setting'] ?? []));

        if ($fail2ban !== null) {
            $result['fail2ban'] = $fail2ban;
        }

        return $result;
    }

    /**
     * What the server's disk cleaner is set to clean and, when an application is given, the sizes of its logs.
     *
     * @return array<string, mixed>
     */
    public function storageDetails(int $organizationId, int $serverId, ?int $applicationId = null): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}";
        $result = ['disk_cleaner' => Trim::diskCleaner($this->get("{$base}/disk-cleaner")['disk_cleaner'] ?? []), 'notes' => []];

        if ($applicationId !== null) {
            $logs = $this->optional($result['notes'], 'application log sizes', fn () => Trim::logSizes($this->get("{$base}/applications/{$applicationId}/log-sizes")));

            if ($logs !== null) {
                $result['application_logs'] = $logs;
            }
        }

        return $result;
    }

    /**
     * A Node application's deployment settings and, for a server-rendered one, its pm2 process.
     *
     * @return array<string, mixed>
     */
    public function nodeDeployment(int $organizationId, int $serverId, int $applicationId): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/node-deployment";
        $result = ['deployment' => Trim::nodeDeployment($this->get($base)['nodeDeployment'] ?? []), 'notes' => []];

        $process = $this->optional($result['notes'], 'pm2 status', fn () => Trim::pm2($this->get("{$base}/pm2-detail")['pm2Detail'] ?? []));

        if ($process !== null) {
            $result['pm2'] = $process;
        }

        return $result;
    }

    /**
     * The end of one pm2 log of a Node application. ServerAvatar's path for this one has no organization in it.
     *
     * @return array<string, mixed>
     */
    public function pm2Log(int $serverId, int $applicationId, string $file, int $lines, int $maxBytes): array
    {
        $data = $this->postRead("/servers/{$serverId}/applications/{$applicationId}/node-deployment/pm2-log", [
            'file' => $file,
            'selectTailLines' => true,
            'numberOfTailLines' => $lines,
        ]);

        $tail = Tail::lines((string) ($data['output'] ?? ''), $lines, $maxBytes);

        return [
            'file' => $file,
            'total_lines' => $tail['total_lines'],
            'returned_lines' => $tail['returned_lines'],
            'truncated' => $tail['truncated'],
            'output' => Redactor::redactText($tail['text']),
        ];
    }

    /**
     * An application's git deployment history (one page) and its deployment script. The script is an extra.
     *
     * @return array<string, mixed>
     */
    public function gitDeployment(int $organizationId, int $serverId, int $applicationId, int $page = 1): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/git";
        $result = ['commits' => $this->trimmedPage("{$base}/commit-record", 'gitCommits', $page, Trim::gitCommit(...)), 'notes' => []];

        $script = $this->optional($result['notes'], 'deployment script', function () use ($base): array {
            $text = (string) ($this->get("{$base}/script")['deploymentScript'] ?? '');
            $tail = Tail::lines($text, 300, 10_000);

            return ['text' => Redactor::redactText($tail['text']), 'truncated' => $tail['truncated']];
        });

        if ($script !== null) {
            $result['deployment_script'] = $script;
        }

        return $result;
    }

    /**
     * What one run of a deployment script printed (its id is the script_id of a deployment record). Output is
     * redacted like a log and capped.
     *
     * @return array<string, mixed>
     */
    public function gitScriptOutput(int $organizationId, int $serverId, int $applicationId, int $scriptId, int $maxBytes): array
    {
        $data = $this->get("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/git/deployment-script/{$scriptId}/output");
        $runs = [];

        foreach (array_slice(array_values(is_array($data['data'] ?? null) ? $data['data'] : []), 0, 5) as $run) {
            if (! is_array($run)) {
                continue;
            }

            $tail = Tail::lines((string) ($run['output'] ?? ''), 200, intdiv($maxBytes, 2));
            $runs[] = ['status' => $run['status'] ?? null, 'truncated' => $tail['truncated'], 'output' => Redactor::redactText($tail['text'])];
        }

        return ['script_id' => $scriptId, 'runs' => $runs];
    }

    /**
     * Runs one extra section of a combined answer. A refusal or a missing record is noted and the rest is
     * still returned, but a rejected token is not hidden: it must reach the token page.
     *
     * @param  list<string>  $notes
     */
    private function optional(array &$notes, string $label, callable $load): mixed
    {
        try {
            return $load();
        } catch (AuthenticationFailed $e) {
            throw $e;
        } catch (ServerAvatarException $e) {
            $notes[] = "{$label} is not available: ".$e->getMessage();

            return null;
        }
    }

    // ------------------------------------------------------------ WordPress Toolkit (reads)

    /**
     * What the WordPress Toolkit says about a WordPress application. The overview is the main answer; the counts of
     * users, themes, plugins and cron events, the debug switches and the general settings are extras, each noted
     * when ServerAvatar does not give it. The Toolkit is a paid add-on: without it ServerAvatar's own message is the error.
     *
     * @return array<string, mixed>
     */
    public function wordpressStatus(int $organizationId, int $serverId, int $applicationId): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/wordpress-toolkit";
        $summary = $this->wordpressPart($this->get("{$base}/summary"), 'response.summary');
        $result = ['site' => Trim::wordpressSummary($summary), 'notes' => []];

        foreach (['users' => ['user/summary', false], 'themes' => ['theme/summary', true], 'plugins' => ['plugin/summary', true], 'cron' => ['cron/summary', true]] as $label => [$path, $allowText]) {
            $figures = $this->optional($result['notes'], "{$label} overview", function () use ($base, $path, $allowText): array {
                $data = $this->get("{$base}/{$path}");
                $part = data_get($data, 'response.summary');
                $part = is_array($part) ? $part : data_get($data, 'summary');

                return Trim::wordpressFigures(is_array($part) ? $part : $this->wordpressPart($data, 'response'), $allowText);
            });

            if ($figures !== null && $figures !== []) {
                $result[$label] = $figures;
            }
        }

        $debug = $this->optional($result['notes'], 'debug settings', fn () => Trim::wordpressDebug($this->wordpressPart($this->get("{$base}/debug/info"), 'debug_info')));

        if ($debug !== null) {
            $result['debug'] = $debug;
        }

        $settings = $this->optional($result['notes'], 'site settings', fn () => Trim::wordpressSettings($this->wordpressPart($this->get("{$base}/site-settings"), 'response')));

        if ($settings !== null) {
            $result['settings'] = $settings;
        }

        return $result;
    }

    /**
     * The plugins or themes installed in a WordPress application.
     *
     * @param  'plugins'|'themes'  $kind
     * @return array<string, mixed>
     */
    public function wordpressExtensions(int $organizationId, int $serverId, int $applicationId, string $kind): array
    {
        $data = $this->get("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/wordpress-toolkit/{$kind}/list");
        $items = $this->wordpressPart($data, $kind);
        $total = count($items);

        return [
            'kind' => $kind,
            'total' => $total,
            'items' => array_map(fn ($i) => is_array($i) ? Trim::wordpressExtension($i) : [], array_slice(array_values($items), 0, self::WORDPRESS_LIST_LIMIT)),
            'truncated' => $total > self::WORDPRESS_LIST_LIMIT,
        ];
    }

    /**
     * ServerAvatar compares the installed WordPress core files with the official checksums and answers what the check
     * printed. It can take a while on a large site, so it gets the longer timeout.
     *
     * @return array<string, mixed>
     */
    public function wordpressIntegrity(int $organizationId, int $serverId, int $applicationId, int $lines, int $maxBytes): array
    {
        $data = $this->get("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/wordpress-toolkit/checksums/verify", [], (int) config('serveravatar.api.slow_timeout'));
        $response = data_get($data, 'response');

        if (! is_array($response) || ! array_key_exists('output', $response)) {
            $this->wordpressPart($data, 'response.output');
        }

        $tail = Tail::lines((string) ($response['output'] ?? ''), $lines, $maxBytes);

        return [
            'status' => is_string($response['status'] ?? null) ? $response['status'] : null,
            'output' => Redactor::redactText($tail['text']),
            'total_lines' => $tail['total_lines'],
            'returned_lines' => $tail['returned_lines'],
            'truncated' => $tail['truncated'],
        ];
    }

    /**
     * The part of a WordPress Toolkit answer found at a dotted path. ServerAvatar answers some refusals with a
     * success status and only a message (for instance when the application is not a WordPress one), so a missing
     * part is reported with that message instead of being treated as empty.
     *
     * @param  array<string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private function wordpressPart(array $data, string $path): array
    {
        $part = data_get($data, $path);

        if (is_array($part)) {
            return $part;
        }

        $message = is_string($data['message'] ?? null) ? trim(mb_substr($data['message'], 0, 300)) : '';

        throw new ServerAvatarException($message !== ''
            ? "ServerAvatar said: {$message}"
            : 'ServerAvatar did not return WordPress data. Check that this is a WordPress application and that the WordPress Toolkit add-on is active.');
    }

    // ------------------------------------------------------------ Cloudflare DNS, backup and git setup (reads)

    /**
     * The DNS records of an application's Cloudflare zone, ten to a page. The Cloudflare connection itself is never
     * read: ServerAvatar answers it with the saved Cloudflare API token in clear text.
     *
     * @return array<string, mixed>
     */
    public function dnsRecords(int $organizationId, int $serverId, int $applicationId, int $page = 1): array
    {
        $page = max(1, $page);
        $data = $this->get("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/dns-manager/dns-records", ['page' => $page]);
        $records = $this->requirePart($data, 'records', 'DNS records');
        $info = is_array($data['result_info'] ?? null) ? $data['result_info'] : [];
        $answered = (int) ($info['page'] ?? $page);
        $notes = [];

        // The documentation shows `page` only on the POST line, so a page ServerAvatar ignores must not make the caller loop.
        if ($answered !== $page) {
            $notes[] = "ServerAvatar did not give page {$page}; this is page {$answered}, so no next page is offered.";
        }

        $lastPage = $answered !== $page ? $answered : max(1, (int) ($info['total_pages'] ?? 1));

        return [
            'items' => array_map(fn ($r) => is_array($r) ? Trim::dnsRecord($r) : [], array_values($records)),
            'page' => $answered,
            'last_page' => $lastPage,
            'total' => (int) ($info['total_count'] ?? count($records)),
        ] + ($notes !== [] ? ['notes' => $notes] : []);
    }

    /**
     * The Cloudflare SSL/TLS settings of an application's zone. The encryption mode is the main answer; the other
     * settings and the edge certificates are extras, each noted when ServerAvatar does not give it.
     *
     * @return array<string, mixed>
     */
    public function cloudflareSsl(int $organizationId, int $serverId, int $applicationId): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/dns-manager/ssl";
        $data = $this->get($base);
        $mode = $data['response'] ?? null;

        if (! is_string($mode)) {
            $message = is_string($data['message'] ?? null) ? trim(mb_substr($data['message'], 0, 300)) : '';

            throw new ServerAvatarException($message !== '' ? "ServerAvatar said: {$message}" : 'ServerAvatar did not return the SSL/TLS mode.');
        }

        $result = ['ssl_mode' => $mode, 'notes' => []];

        foreach (['tls_1_3' => 'tls-13', 'min_tls_version' => 'tls-version', 'https_redirect' => 'https-redirect', 'https_rewrites' => 'https-rewrite'] as $label => $path) {
            $setting = $this->optional($result['notes'], str_replace('_', ' ', $label), fn (): array => Trim::cloudflareSetting($this->requirePart($this->get("{$base}/{$path}"), 'response', $label)));

            if ($setting !== null) {
                $result[$label] = $setting;
            }
        }

        $certificates = $this->optional($result['notes'], 'edge certificates', fn (): array => array_map(
            fn ($c) => is_array($c) ? Trim::edgeCertificate($c) : [],
            array_values($this->requirePart($this->get("{$base}/edge-certificate"), 'certificate', 'edge certificates')),
        ));

        if ($certificates !== null) {
            $result['edge_certificates'] = $certificates;
        }

        return $result;
    }

    /**
     * The cloud storage accounts (Google Drive, S3 and so on) connected for backups. Never the account's email.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function backupStorageProviders(int $organizationId, int $page = 1): array
    {
        return $this->topLevelPage("/organizations/{$organizationId}/cloud-storage-providers", $page, Trim::backupProvider(...));
    }

    /**
     * The schedule and retention choices ServerAvatar offers for a server's backups. The database fields that come with
     * them are not passed on: their shape is not documented.
     *
     * @return array{schedules: list<string>, retention_periods: list<string>}
     */
    public function backupPresets(int $organizationId, int $serverId): array
    {
        $data = $this->get("/organizations/{$organizationId}/servers/{$serverId}/backups/presets");
        $schedules = $this->requirePart($data, 'schedules', 'the backup presets');
        $periods = is_array($data['retentionPeriod'] ?? null) ? $data['retentionPeriod'] : [];

        return [
            'schedules' => array_values(array_map(fn ($v) => Trim::text((string) $v, 60), array_filter($schedules, 'is_scalar'))),
            'retention_periods' => array_values(array_map(fn ($v) => Trim::text((string) $v, 60), array_filter($periods, 'is_scalar'))),
        ];
    }

    /**
     * The git accounts (GitHub, GitLab, Bitbucket) connected to an organization. Never the account's email.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function gitProviders(int $organizationId, int $page = 1, string $type = ''): array
    {
        return $this->topLevelPage("/organizations/{$organizationId}/git-providers", $page, Trim::gitProvider(...), $type !== '' ? ['type' => $type] : []);
    }

    /**
     * The repositories of one connected git account. ServerAvatar does not page this list, so it is capped and the total is given.
     *
     * @return array<string, mixed>
     */
    public function gitRepositories(int $organizationId, int $gitProviderId): array
    {
        $repositories = array_values($this->requirePart($this->get("/organizations/{$organizationId}/git-providers/{$gitProviderId}/repositories"), 'gitRepositories', 'the repositories'));
        $total = count($repositories);

        return [
            'total' => $total,
            'items' => array_map(fn ($r) => is_array($r) ? Trim::gitRepository($r) : [], array_slice($repositories, 0, self::REPOSITORY_LIST_LIMIT)),
            'truncated' => $total > self::REPOSITORY_LIST_LIMIT,
        ];
    }

    /**
     * The branches of one repository of a connected git account. ServerAvatar asks for this with a POST that only reads,
     * and each provider names the repository differently, so the caller passes only the fields of that provider.
     *
     * @param  array<string, int|string>  $repository  for example ['username' => ..., 'repository_name' => ...] (GitHub)
     * @return array<string, mixed>
     */
    public function gitBranches(int $organizationId, int $gitProviderId, string $provider, array $repository): array
    {
        $data = $this->postRead("/organizations/{$organizationId}/git-providers/{$gitProviderId}/branches", ['provider' => $provider] + $repository);
        $branches = array_values(array_filter($this->requirePart($data, 'gitBranches', 'the branches'), 'is_scalar'));
        $total = count($branches);

        return [
            'total' => $total,
            'branches' => array_map(fn ($b) => Trim::text((string) $b, 200), array_slice($branches, 0, self::BRANCH_LIST_LIMIT)),
            'truncated' => $total > self::BRANCH_LIST_LIMIT,
        ];
    }

    /**
     * The part of an answer found under a key. ServerAvatar answers some refusals with a success status and only a
     * message, so a missing part is reported with that message instead of being treated as empty.
     *
     * @param  array<string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private function requirePart(array $data, string $key, string $what): array
    {
        if (is_array($data[$key] ?? null)) {
            return $data[$key];
        }

        $message = is_string($data['message'] ?? null) ? trim(mb_substr($data['message'], 0, 300)) : '';

        throw new ServerAvatarException($message !== '' ? "ServerAvatar said: {$message}" : "ServerAvatar did not return {$what}.");
    }

    // ------------------------------------------------------------ application and site details (reads)

    /**
     * The staging area of an application and how far it is. The progress is an extra: if it is refused, the
     * staging details are still returned and the gap is noted.
     *
     * @return array<string, mixed>
     */
    public function stagingArea(int $organizationId, int $serverId, int $applicationId): array
    {
        $base = "/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}";
        $result = ['staging_area' => Trim::stagingArea($this->get("{$base}/staging-area-detail")), 'notes' => []];

        $status = $this->optional($result['notes'], 'staging progress', fn () => Trim::stagingStatus($this->get("{$base}/status")));

        if ($status !== null) {
            $result['progress'] = $status;
        }

        return $result;
    }

    /** @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int} */
    public function siteClones(int $organizationId, int $serverId, int $applicationId, int $page = 1): array
    {
        return $this->topLevelPage("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/site-clone", $page, Trim::siteClone(...));
    }

    /** @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int} */
    public function siteMigrations(int $organizationId, int $serverId, int $page = 1): array
    {
        return $this->topLevelPage("/organizations/{$organizationId}/servers/{$serverId}/site-migrations", $page, Trim::siteMigration(...));
    }

    /**
     * The files and folders at one path of an application's home (empty path = its top). Names and sizes only.
     *
     * @return array<string, mixed>
     */
    public function applicationFiles(int $organizationId, int $serverId, int $applicationId, string $path = ''): array
    {
        $data = $this->get("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/file-managers", ['path' => $path]);
        $list = is_array($data['list'] ?? null) ? array_values($data['list']) : [];
        $total = count($list);

        return [
            'path' => $path,
            'total' => $total,
            'items' => array_map(fn ($f) => is_array($f) ? Trim::fileEntry($f) : [], array_slice($list, 0, self::FILE_LIST_LIMIT)),
            'truncated' => $total > self::FILE_LIST_LIMIT,
        ];
    }

    /** @return array<string, mixed> */
    public function fail2banJail(int $organizationId, int $serverId, int $applicationId): array
    {
        return Trim::fail2banJail($this->get("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/fail2ban"));
    }

    /**
     * The addresses a fail2ban jail has banned or ignores. The path needs the id of the jail, so it is looked up
     * first: the SSH jail of the server, or the jail saved for an application. That these ids are the ones the path
     * wants follows from the documentation and has not been seen live, so a "not found" for the list itself gets its
     * own message and can never pass for "nothing is banned".
     *
     * @param  'banned'|'ignored'  $list
     * @return array<string, mixed>
     */
    public function fail2banIps(int $organizationId, int $serverId, ?int $applicationId = null, string $list = 'banned'): array
    {
        // The list becomes part of the URL path, so only the two known words may ever get there.
        $type = ['banned' => 'ban', 'ignored' => 'ignore'][$list] ?? throw new \InvalidArgumentException('Unknown fail2ban list.');
        $base = "/organizations/{$organizationId}/servers/{$serverId}";
        $jail = $this->fail2banJailRecord($base, $applicationId);

        try {
            $data = $this->get("{$base}/fail2ban/{$jail['id']}/{$type}/ips");
        } catch (NotFound) {
            throw new ServerAvatarException("The jail exists (id {$jail['id']}), but ServerAvatar could not find its list of {$list} addresses. This does not mean that the list is empty.");
        }

        $ips = array_values(array_filter($this->requirePart($data, 'ips', "the {$list} addresses"), fn ($ip) => is_string($ip) && trim($ip) !== ''));
        $total = count($ips);

        return [
            'jail' => $jail,
            'list' => $list,
            'total' => $total,
            // Not only plain addresses: an ignored entry may also be a range or a host name.
            'ips' => array_map(fn (string $ip) => Trim::text(trim($ip), 100), array_slice($ips, 0, self::FAIL2BAN_IP_LIST_LIMIT)),
            'truncated' => $total > self::FAIL2BAN_IP_LIST_LIMIT,
        ];
    }

    /**
     * Which jail to read: its id, and whether it guards SSH or one application.
     *
     * @return array<string, mixed>
     */
    private function fail2banJailRecord(string $base, ?int $applicationId): array
    {
        $missing = $applicationId === null
            ? 'Fail2ban is not set up for SSH on this server, so there is no list of addresses.'
            : 'This application has no fail2ban jail of its own, so there is no list of addresses. Leave out application_id to read the SSH jail of the server.';

        try {
            $data = $applicationId === null
                ? $this->get("{$base}/fail2ban")['setting'] ?? null
                : $this->get("{$base}/applications/{$applicationId}/fail2ban")['fail2ban'] ?? null;
        } catch (NotFound) {
            throw new NotFound("{$missing} (ServerAvatar answered \"not found\", which can also mean a wrong id.)", 404);
        }

        $id = is_array($data) ? filter_var($data['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        if ($id === false) {
            throw new ServerAvatarException($missing);
        }

        $jail = ['for' => $applicationId === null ? 'ssh' : 'application', 'id' => $id];

        if (is_string($data['jail_name'] ?? null)) {
            $jail['name'] = Trim::text($data['jail_name'], 120);
        }

        return $jail;
    }

    // ------------------------------------------------------------ changes (nothing here is repeated after an error)

    /**
     * Restart the server. ServerAvatar answers a message; its shape has not been seen, so it is trimmed loosely.
     *
     * @return array<string, mixed>
     */
    public function restartServer(int $organizationId, int $serverId): array
    {
        return Trim::loose($this->act("/organizations/{$organizationId}/servers/{$serverId}/restart"));
    }

    /**
     * Start, stop or restart a supervisor process of an application.
     *
     * @param  'start'|'stop'|'restart'  $action
     * @return array<string, mixed>
     */
    public function controlSupervisor(int $organizationId, int $serverId, int $applicationId, int $supervisorId, string $action): array
    {
        // The action becomes part of the URL path, so only the three known words may ever get there.
        if (! in_array($action, ['start', 'stop', 'restart'], true)) {
            throw new \InvalidArgumentException('Unknown supervisor action.');
        }

        return Trim::loose($this->act("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/supervisors/{$supervisorId}/{$action}"));
    }

    /** @return array<string, mixed> */
    public function addDomain(int $organizationId, int $serverId, int $applicationId, string $domain): array
    {
        return Trim::loose($this->post("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/application-domains", ['domain' => $domain]));
    }

    /**
     * Install a Let's Encrypt certificate. Custom certificates are not offered: they would send a private
     * key through the model.
     *
     * @return array<string, mixed>
     */
    public function installAutomaticSsl(int $organizationId, int $serverId, int $applicationId, bool $forceHttps): array
    {
        return Trim::loose($this->post("/organizations/{$organizationId}/servers/{$serverId}/applications/{$applicationId}/ssl", [
            'ssl_type' => 'automatic',
            'force_https' => $forceHttps,
        ]));
    }

    /**
     * Create a database. `connection_preference` (localhost, everywhere or specific_ip_addresses) is documented as
     * optional, but leaving it out made the live API answer HTTP 500 (checked on a test server), so it is
     * always sent. `hostname` (a list of IPv4 addresses) is sent only for specific_ip_addresses; ServerAvatar
     * documents it as an array, and that form has not been run live.
     *
     * @param  list<string>  $hostnames
     * @return array<string, mixed>
     */
    public function createDatabase(int $organizationId, int $serverId, string $name, string $username, string $password, string $connectionPreference = 'localhost', array $hostnames = []): array
    {
        return Trim::loose($this->post("/organizations/{$organizationId}/servers/{$serverId}/databases", [
            'name' => $name,
            'username' => $username,
            'password' => $password,
            'connection_preference' => $connectionPreference,
        ] + ($connectionPreference === 'specific_ip_addresses' ? ['hostname' => $hostnames] : [])));
    }

    /**
     * The users of one database: who may connect to it. The password is never kept. ServerAvatar lists 10 per page.
     *
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    public function databaseUsers(int $organizationId, int $serverId, int $databaseId, int $page = 1): array
    {
        return $this->trimmedPage("/organizations/{$organizationId}/servers/{$serverId}/databases/{$databaseId}/database-users", 'databaseUsers', $page, Trim::databaseUser(...));
    }

    /**
     * One database user, found by name on any page (ServerAvatar lists 10 per page), or null.
     *
     * @return array<string, mixed>|null
     */
    public function findDatabaseUser(int $organizationId, int $serverId, int $databaseId, string $username): ?array
    {
        $page = 1;

        do {
            $result = $this->databaseUsers($organizationId, $serverId, $databaseId, $page);

            foreach ($result['items'] as $user) {
                if (($user['username'] ?? null) === $username) {
                    return $user;
                }
            }
        } while (++$page <= min($result['last_page'], 50));

        return null;
    }

    /**
     * Change who may connect as a database user. ServerAvatar documents username and password as required
     * on update (leaving it out answers 422, checked live), so a new password is always sent. `hostname`
     * (IPv4 addresses) only for specific_ip_addresses.
     *
     * @param  list<string>  $hostnames
     * @return array<string, mixed>
     */
    public function updateDatabaseUser(int $organizationId, int $serverId, int $databaseId, int $userId, string $username, string $password, string $connectionPreference, array $hostnames = []): array
    {
        return Trim::loose($this->patch("/organizations/{$organizationId}/servers/{$serverId}/databases/{$databaseId}/database-users/{$userId}", [
            'username' => $username,
            'password' => $password,
            'connection_preference' => $connectionPreference,
        ] + ($connectionPreference === 'specific_ip_addresses' ? ['hostname' => $hostnames] : [])));
    }

    /**
     * Create an application. Not repeated after an error that may have been processed.
     *
     * @param  array<string, mixed>  $body  from ApplicationTypes::body()
     * @return array<string, mixed>
     */
    public function createApplication(int $organizationId, int $serverId, array $body): array
    {
        // Installing an application (Statamic, for one) can take longer than the usual timeout, and the answer carries nothing we can recover.
        return Trim::loose($this->post("/organizations/{$organizationId}/servers/{$serverId}/applications", $body, (int) config('serveravatar.api.slow_timeout')));
    }

    /** @return array<string, mixed> */
    public function createCronjob(int $organizationId, int $serverId, string $name, string $command, string $schedule, string $systemUser): array
    {
        return Trim::loose($this->post("/organizations/{$organizationId}/servers/{$serverId}/cronjobs", [
            'name' => $name,
            'command' => $command,
            'schedule' => $schedule,
            'system_user' => $systemUser,
        ]));
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $trim
     * @param  array<string, mixed>  $query  extra query parameters
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    private function trimmedPage(string $path, string $key, int $page, callable $trim, array $query = []): array
    {
        $result = $this->page($path, $key, $page, $query);
        $result['items'] = array_map(fn ($item) => is_array($item) ? $trim($item) : [], $result['items']);

        return $result;
    }

    /**
     * A list whose answer IS the page (`current_page`, `data`, `last_page` at the top level), not a page under a key.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $trim
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    private function topLevelPage(string $path, int $page, callable $trim, array $query = []): array
    {
        $data = $this->get($path, ['pagination' => 1, 'page' => max(1, $page)] + $query);

        if (is_array($data['data'] ?? null)) {
            return $this->paged($data, $page, $trim);
        }

        // A success status with only a message is a refusal in disguise, not an empty list.
        if (is_string($data['message'] ?? null) && trim($data['message']) !== '') {
            throw new ServerAvatarException('ServerAvatar said: '.trim(mb_substr($data['message'], 0, 300)));
        }

        return ['items' => [], 'page' => 1, 'last_page' => 1, 'total' => 0];
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  callable(array<string, mixed>): array<string, mixed>  $trim
     * @return array{items: list<array<string, mixed>>, page: int, last_page: int, total: int}
     */
    private function paged(array $block, int $page, callable $trim): array
    {
        $items = array_values($block['data']);

        return [
            'items' => array_map(fn ($i) => is_array($i) ? $trim($i) : [], $items),
            'page' => (int) ($block['current_page'] ?? $page),
            'last_page' => max(1, (int) ($block['last_page'] ?? 1)),
            'total' => (int) ($block['total'] ?? count($items)),
        ];
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $path, array $options, bool $reads, ?int $timeout = null): array
    {
        $maxRetries = max(0, (int) config('serveravatar.api.max_retries'));

        for ($attempt = 0; ; $attempt++) {
            $canRetry = $attempt < $maxRetries;

            if ($this->onRequest !== null) {
                ($this->onRequest)();
            }

            try {
                $response = $this->request($timeout)->send($method, $path, $options);
            } catch (ConnectionException $e) {
                if ($reads && $canRetry) {
                    Sleep::for(200 * ($attempt + 1))->milliseconds();

                    continue;
                }

                // A change that timed out may have been made anyway (an application install can outlast the timeout).
                if (! $reads && str_contains($e->getMessage(), 'timed out')) {
                    throw new RequestTimedOut('ServerAvatar did not answer in time. The change may still have been made: check with the list tools before trying again.');
                }

                throw new ConnectionFailed('Could not reach ServerAvatar. Try again shortly.');
            }

            $status = $response->status();

            if ($status === 429 && $canRetry) {
                Sleep::for(min(max(1, $this->retryAfter($response)), self::MAX_RETRY_AFTER_SECONDS))->seconds();

                continue;
            }

            if ($status >= 500 && $reads && $canRetry) {
                Sleep::for(200 * ($attempt + 1))->milliseconds();

                continue;
            }

            if ($response->successful()) {
                $json = $response->json();

                if (! is_array($json)) {
                    throw new ServerError('ServerAvatar sent a response that could not be read.', $status);
                }

                return $json;
            }

            throw ServerAvatarException::fromResponse($response);
        }
    }

    private function retryAfter(Response $response): int
    {
        $header = $response->header('Retry-After');

        return is_numeric($header) ? (int) $header : 1;
    }

    private function request(?int $timeout = null): PendingRequest
    {
        return Http::baseUrl($this->baseUrl ?? (string) config('serveravatar.api.base_url'))
            ->withToken($this->token)
            ->acceptJson()
            ->connectTimeout((int) config('serveravatar.api.connect_timeout'))
            ->timeout($timeout ?? (int) config('serveravatar.api.timeout'));
    }
}
