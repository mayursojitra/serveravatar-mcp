<?php

namespace App\Services\ServerAvatar;

use App\Support\Redactor;

/**
 * Cuts ServerAvatar records down to what is useful to a person or an AI model (FR-14). A record
 * from the API carries many internal fields and some that grant access (admin-tool links, slugs,
 * license keys, raw configuration, member emails). Only an allow-list of fields is kept, so a field
 * added by ServerAvatar later is dropped until someone chooses to include it.
 */
final class Trim
{
    /** @return array{id: int, name: string} */
    public static function organization(array $org): array
    {
        return [
            'id' => (int) ($org['id'] ?? 0),
            'name' => (string) ($org['name'] ?? ''),
        ];
    }

    /**
     * One organization in full. Never includes the owner's user id or the logo address.
     *
     * @return array<string, mixed>
     */
    public static function organizationDetail(array $org): array
    {
        $trimmed = self::mapped($org, ['id' => 'id', 'name' => 'name', 'description' => 'description', 'main' => 'main', 'admin' => 'admin', 'created_at' => 'created_at'], 500);

        return self::booleans($trimmed, ['main', 'admin']);
    }

    /**
     * One member of an organization: name, role and when they joined. Never the email address, and never the
     * avatar address (a Gravatar address is a hash of the email).
     *
     * @return array<string, mixed>
     */
    public static function member(array $member): array
    {
        $user = is_array($member['user'] ?? null) ? $member['user'] : [];
        $roles = [];

        foreach (is_array($member['roles'] ?? null) ? $member['roles'] : [] as $role) {
            $name = is_array($role) ? ($role['role'] ?? null) : $role;

            if (is_string($name) && $name !== '') {
                $roles[] = self::text($name, 60);
            }
        }

        return self::mapped($member, ['id' => 'id'], 100)
            + (isset($user['id']) && is_int($user['id']) ? ['user_id' => $user['id']] : [])
            + self::mapped($user, ['name' => 'name'], 100)
            + self::mapped($member, ['designation' => 'designation'], 100)
            + ['roles' => $roles]
            + self::mapped($member, ['created_at' => 'created_at'], 40);
    }

    /**
     * An application in the organization-wide list, which names the SSL type `ssl_type`.
     *
     * @return array<string, mixed>
     */
    public static function organizationApplication(array $app): array
    {
        return self::application($app) + self::mapped($app, ['ssl_type' => 'ssl_type'], 40);
    }

    /**
     * A database in the organization-wide list: the server it lives on is named too.
     *
     * @return array<string, mixed>
     */
    public static function organizationDatabase(array $db): array
    {
        return self::database($db) + self::mapped($db, ['server_name' => 'server_name'], 100);
    }

    /** @return array<string, mixed> */
    public static function server(array $server): array
    {
        // Some records send the PHP versions as a list, others as a JSON-encoded string.
        if (isset($server['php_versions']) && is_string($server['php_versions'])) {
            $decoded = json_decode($server['php_versions'], true);
            $server['php_versions'] = is_array($decoded) ? $decoded : [];
        }

        $trimmed = self::only($server, [
            'id', 'name', 'hostname', 'ip', 'provider_name', 'operating_system', 'version', 'arch', 'cores',
            'web_server', 'database_type', 'php_versions', 'timezone', 'agent_status', 'health_status',
            'health_message', 'restart_required', 'applications_count', 'created_at',
        ]);

        if (array_key_exists('restart_required', $trimmed)) {
            $trimmed['restart_required'] = self::yesNo($trimmed['restart_required']);
        }

        return $trimmed;
    }

    /** One application in a list. Carries server_id, which the other tools need. */
    public static function application(array $app): array
    {
        $trimmed = self::only($app, [
            'id', 'server_id', 'server_name', 'name', 'framework', 'primary_domain', 'php_version', 'web_server',
            'ssl', 'force_ssl', 'active', 'temp_domain_url', 'size', 'tags', 'created_at',
        ]);

        return self::booleans($trimmed, ['ssl', 'force_ssl', 'active']);
    }

    /**
     * One application in full. Never includes `key`, `extra_conf` (raw web-server configuration), the
     * object-cache license key, `open_basedir`, `disabled_functions` or the DNS record ids.
     *
     * @return array<string, mixed>
     */
    public static function applicationDetail(array $app): array
    {
        $trimmed = self::application($app) + self::only($app, [
            'webroot', 'wildcard', 'automatic_backup', 'fail2ban_enabled', 'block_ai_bot',
            'memory_limit', 'max_execution_time', 'max_input_vars', 'upload_max_filesize', 'post_max_size',
            'pm_type', 'pm_max_children', 'php_timezone', 'dns_propagation', 'updated_at',
        ]);

        // The system user record carries its login password: keep who it is, never the password.
        if (is_array($app['system_user'] ?? null)) {
            $trimmed['system_user'] = self::only($app['system_user'], ['id', 'username', 'group']);
        }

        return self::booleans($trimmed, ['wildcard', 'automatic_backup', 'fail2ban_enabled', 'block_ai_bot']);
    }

    /** @return array<string, mixed> */
    public static function domain(array $domain): array
    {
        return self::booleans(self::only($domain, [
            'id', 'application_id', 'domain', 'dns_propagation', 'autossl', 'temp_domain', 'created_at',
        ]), ['dns_propagation', 'autossl', 'temp_domain']);
    }

    /** @return array<string, mixed> */
    public static function ssl(array $ssl): array
    {
        $certificate = is_array($ssl['certificateInfo'] ?? null)
            ? self::only($ssl['certificateInfo'], ['issuer', 'primary_domain', 'domains', 'issued_on', 'expires_on', 'is_expired', 'validity_left', 'type', 'temp_domain'])
            : null;

        return [
            'installed' => (bool) ($ssl['installed'] ?? false),
            'force_https' => (bool) ($ssl['forceHttps'] ?? false),
            'certificate' => $certificate,
        ];
    }

    /** @return array<string, mixed> */
    public static function database(array $db): array
    {
        $trimmed = self::only($db, ['id', 'server_id', 'name', 'size', 'database_type', 'automatic_backup', 'host', 'created_at']);

        if (array_key_exists('remoteAccess', $db)) {
            $trimmed['remote_access'] = (bool) $db['remoteAccess'];
        }

        return self::booleans($trimmed, ['automatic_backup']);
    }

    /**
     * A database user: who may connect to a database. The user's password is never kept.
     *
     * @return array<string, mixed>
     */
    public static function databaseUser(array $user): array
    {
        $trimmed = self::only($user, ['id', 'database_id', 'username', 'connection_preference', 'created_at']);

        if (isset($user['hostname']) && is_array($user['hostname'])) {
            $trimmed['hostname'] = array_values(array_filter($user['hostname'], 'is_string'));
        }

        if (array_key_exists('remoteAccess', $user)) {
            $trimmed['remote_access'] = (bool) $user['remoteAccess'];
        }

        return $trimmed;
    }

    /**
     * A system user (an "application user") of a server. ServerAvatar's record carries the user's login
     * password and public key, which are dropped; the applications that run as it are kept as id and name.
     *
     * @return array<string, mixed>
     */
    public static function systemUser(array $user): array
    {
        $trimmed = self::booleans(self::only($user, ['id', 'server_id', 'username', 'group', 'root_access', 'ssh_access', 'created_at']), ['root_access', 'ssh_access']);

        $apps = [];
        foreach (is_array($user['applications'] ?? null) ? $user['applications'] : [] as $app) {
            if (is_array($app) && isset($app['id'])) {
                $apps[] = self::only($app, ['id', 'name']);
            }
        }
        $trimmed['applications'] = $apps;

        return $trimmed;
    }

    /**
     * A cron job. The command is kept (it is what a person wants to see) but secret-looking values in it
     * (passwords, tokens, credentials in URLs) are removed.
     *
     * @return array<string, mixed>
     */
    public static function cronjob(array $job): array
    {
        $trimmed = self::only($job, ['id', 'server_id', 'name', 'schedule', 'command', 'enabled', 'system_user', 'custom_scheduling', 'created_at']);

        if (isset($trimmed['command']) && is_string($trimmed['command'])) {
            $trimmed['command'] = self::text($trimmed['command'], 500);
        }

        return self::booleans($trimmed, ['enabled', 'custom_scheduling']);
    }

    /**
     * For records whose shape has not been seen (supervisors, backups): keep plain values, drop anything
     * that looks like a secret, redact and shorten text, and leave out nested structures.
     *
     * @return array<string, mixed>
     */
    public static function loose(array $record): array
    {
        $out = [];

        foreach ($record as $key => $value) {
            if (! is_string($key) || preg_match('/(password|passwd|secret|token|key|license|credential|private|conf)/i', $key)) {
                continue;
            }

            if (is_string($value)) {
                $out[$key] = self::text($value, 300);
            } elseif (is_scalar($value) || $value === null) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function usage(array $usage): array
    {
        $info = is_array($usage['serverInfo'] ?? null) ? $usage['serverInfo'] : [];

        return array_filter([
            'disk' => $usage['disk'] ?? null,
            'memory' => $usage['memory'] ?? null,
            'swap' => $usage['swapMemory'] ?? null,
            'load' => $usage['serverLoad'] ?? null,
            'load_five_minute' => $usage['fiveMinServerLoad'] ?? null,
            'cores' => $usage['cores'] ?? null,
            'uptime' => $usage['serverUptime'] ?? null,
            'restart_required' => self::yesNo($info['restartRequired'] ?? null),
            'timezone' => $info['timezone'] ?? null,
        ], fn ($v) => $v !== null);
    }

    /**
     * The setup checklist ServerAvatar keeps for a server.
     *
     * @return array<string, mixed>
     */
    public static function status(array $status): array
    {
        $records = array_map(
            fn ($r) => is_array($r) ? self::only($r, ['key', 'status', 'label', 'percentage']) : [],
            is_array($status['record'] ?? null) ? $status['record'] : [],
        );

        return array_filter([
            'status' => $status['status'] ?? null,
            'configuration_percentage' => $status['configurationInPercentage'] ?? null,
            'items' => $records,
        ], fn ($v) => $v !== null);
    }

    /**
     * A service the server runs (nginx, mariadb, postfix...), with its state and resource use as ServerAvatar reports them.
     *
     * @return array<string, mixed>
     */
    public static function service(array $service): array
    {
        $usage = is_array($service['resourceUsage'] ?? null) ? $service['resourceUsage'] : [];

        return array_filter([
            'name' => isset($service['name']) ? (string) $service['name'] : null,
            'running' => array_key_exists('status', $service) ? (bool) $service['status'] : null,
            'ram' => $usage['ram'] ?? null,
            'cpu' => $usage['cpu'] ?? null,
        ], fn ($v) => $v !== null);
    }

    /**
     * The thresholds a server alerts at, and its 5 and 15 minute load.
     *
     * @return array<string, mixed>
     */
    public static function alerts(array $alerts): array
    {
        return self::only($alerts, ['server_load', 'memory_usage', 'disk_usage', 'server_load_five_minute', 'server_load_fifteen_minute']);
    }

    /** @return array<string, mixed> */
    public static function firewallRule(array $rule): array
    {
        $trimmed = self::only($rule, ['id', 'start_port', 'end_port', 'protocol', 'traffic', 'ip', 'description', 'created_at']);

        if (isset($trimmed['description']) && is_string($trimmed['description'])) {
            $trimmed['description'] = self::text($trimmed['description'], 200);
        }

        return $trimmed;
    }

    /**
     * The SSH fail2ban settings of a server.
     *
     * @return array<string, mixed>
     */
    public static function fail2ban(array $setting): array
    {
        return self::only($setting, ['id', 'ban_time', 'find_time', 'max_retry']);
    }

    /**
     * What the disk cleaner is set to clean.
     *
     * @return array<string, mixed>
     */
    public static function diskCleaner(array $cleaner): array
    {
        return self::booleans(self::only($cleaner, ['auto_clean', 'tmp', 'access_log', 'error_log', 'logs', 'journal_logs']), ['auto_clean', 'tmp', 'access_log', 'error_log', 'logs', 'journal_logs']);
    }

    /**
     * The sizes of an application's log files.
     *
     * @return array{size_type: mixed, files: list<array<string, mixed>>}
     */
    public static function logSizes(array $data): array
    {
        $files = [];

        foreach (is_array($data['output'] ?? null) ? $data['output'] : [] as $name => $info) {
            if (is_string($name) && is_array($info)) {
                $files[] = ['file' => $name, 'title' => self::text((string) ($info['title'] ?? $name), 120), 'size' => $info['size'] ?? null];
            }
        }

        return ['size_type' => $data['sizeType'] ?? null, 'files' => $files];
    }

    /**
     * A Node application's deployment settings. Environment variables are reported by NAME only: their
     * values are secrets. The build and start commands are redacted like any command.
     *
     * @return array<string, mixed>
     */
    public static function nodeDeployment(array $node): array
    {
        $trimmed = self::only($node, ['id', 'application_id', 'rendering', 'build_command', 'after_build_command', 'start_app_command', 'port', 'updated_at']);

        foreach (['build_command', 'after_build_command', 'start_app_command'] as $command) {
            if (isset($trimmed[$command]) && is_string($trimmed[$command])) {
                $trimmed[$command] = self::text($trimmed[$command], 500);
            }
        }

        $names = [];
        foreach (is_array($node['environment_variable'] ?? null) ? $node['environment_variable'] : [] as $variable) {
            if (is_array($variable) && isset($variable['variable_name']) && is_string($variable['variable_name'])) {
                $names[] = $variable['variable_name'];
            }
        }
        $trimmed['environment_variables'] = $names;

        return $trimmed;
    }

    /** @return array<string, mixed> */
    public static function pm2(array $detail): array
    {
        return self::only($detail, ['pid', 'name', 'status', 'memory', 'cpu', 'uptime']);
    }

    /**
     * One git deployment (webhook) record. The committer's name is kept, the email is not.
     *
     * @return array<string, mixed>
     */
    public static function gitCommit(array $commit): array
    {
        $trimmed = self::only($commit, ['id', 'branch', 'committer_name', 'pushed_at']);

        if (isset($commit['commit_message']) && is_string($commit['commit_message'])) {
            $trimmed['commit_message'] = self::text($commit['commit_message'], 200);
        }

        if (isset($commit['scriptId'])) {
            $trimmed['script_id'] = $commit['scriptId'];
        }

        if (isset($commit['scriptStatus'])) {
            $trimmed['script_status'] = $commit['scriptStatus'];
        }

        return $trimmed;
    }

    /**
     * What the WordPress Toolkit overview says about a site: the core version, whether updates wait, and the state of
     * two hardening switches. Only these keys are kept.
     *
     * @return array<string, mixed>
     */
    public static function wordpressSummary(array $summary): array
    {
        return [
            'core_version' => self::scalarText(data_get($summary, 'core.version')),
            'core_update_available' => (bool) data_get($summary, 'core.update_available'),
            'core_update_version' => self::scalarText(data_get($summary, 'core.update_version')),
            'maintenance_mode_active' => (bool) data_get($summary, 'maintenance.active'),
            'database_update_available' => (bool) data_get($summary, 'db.update_available'),
            'xmlrpc_enabled' => (bool) data_get($summary, 'xmlrpc.enabled'),
            // ServerAvatar calls the switch "enabled" when the hardening is on, that is, when PHP is blocked in uploads.
            'php_blocked_in_uploads' => (bool) data_get($summary, 'disable_php_execution_uploads.enabled'),
        ];
    }

    /**
     * An overview whose shape has not been seen (users, themes, plugins, cron): keep numbers and flags at any depth
     * and, only when asked, short text. Without text, names and addresses of people cannot get through.
     *
     * @return array<string, mixed>
     */
    public static function wordpressFigures(array $data, bool $allowText = false, int $depth = 3): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            if (! is_string($key) || in_array($key, ['status', 'message'], true) || preg_match('/(password|passwd|secret|token|key|license|credential|private|mail|login)/i', $key)) {
                continue;
            }

            if (is_bool($value) || is_int($value) || is_float($value)) {
                $out[$key] = $value;
            } elseif ($allowText && is_string($value) && $value !== '') {
                $out[$key] = self::text($value, 100);
            } elseif (is_array($value) && $depth > 1) {
                $nested = self::wordpressFigures($value, $allowText, $depth - 1);

                if ($nested !== []) {
                    $out[$key] = $nested;
                }
            }
        }

        return $out;
    }

    /**
     * WordPress debug settings. ServerAvatar sends them as "1" or "".
     *
     * @return array<string, bool>
     */
    public static function wordpressDebug(array $info): array
    {
        $flag = fn ($v): bool => filter_var($v, FILTER_VALIDATE_BOOLEAN);

        return [
            'debug' => $flag($info['debug_mode'] ?? false),
            'debug_log' => $flag($info['debug_log'] ?? false),
            'debug_display' => $flag($info['debug_display'] ?? false),
        ];
    }

    /**
     * WordPress general settings: language, time and date formats, permalinks, search visibility and memory limits.
     *
     * @return array<string, mixed>
     */
    public static function wordpressSettings(array $settings): array
    {
        $out = [];

        foreach (['site_language', 'timezone', 'date_format', 'time_format', 'permalink_structure', 'wp_memory_limit', 'wp_max_memory_limit'] as $key) {
            if (isset($settings[$key]) && is_scalar($settings[$key])) {
                $out[$key] = self::text((string) $settings[$key], 100);
            }
        }

        if (array_key_exists('search_engine_visibility', $settings)) {
            $out['search_engine_visibility'] = filter_var($settings['search_engine_visibility'], FILTER_VALIDATE_BOOLEAN);
        }

        return $out;
    }

    /**
     * An installed plugin or theme. "update" is passed as ServerAvatar sends it (a flag for plugins, "none" or a text
     * for themes), because the two do not mean the same.
     *
     * @return array<string, mixed>
     */
    public static function wordpressExtension(array $item): array
    {
        $out = [];

        foreach (['name', 'title', 'status', 'update_version', 'version'] as $key) {
            if (isset($item[$key]) && is_scalar($item[$key])) {
                $out[$key] = self::text((string) $item[$key], 120);
            }
        }

        if (array_key_exists('update', $item) && (is_scalar($item['update']) || $item['update'] === null)) {
            $out['update'] = is_string($item['update']) ? self::text($item['update'], 40) : $item['update'];
        }

        return $out;
    }

    /**
     * What ServerAvatar says about the staging area of an application. Its flag is spelled "is_availabel_staging_area".
     *
     * @return array<string, mixed>
     */
    public static function stagingArea(array $detail): array
    {
        $flag = $detail['is_availabel_staging_area'] ?? $detail['is_available_staging_area'] ?? null;
        $out = $flag === null ? [] : ['available' => filter_var($flag, FILTER_VALIDATE_BOOLEAN)];

        return $out + self::mapped($detail, ['migrationServer' => 'staging_server_ip', 'application_name' => 'application_name', 'application_domain' => 'application_domain', 'database_name' => 'database_name'], 120);
    }

    /**
     * How far the staging area is: a text, a percentage and the state of its migration. The migration "key" is dropped.
     *
     * @return array<string, mixed>
     */
    public static function stagingStatus(array $data): array
    {
        $migration = is_array($data['siteMigration'] ?? null) ? $data['siteMigration'] : [];

        return self::mapped($data, ['displayText' => 'message', 'configurationInPercentage' => 'percentage'], 200)
            + self::mapped($migration, ['status' => 'state', 'site_type' => 'site_type', 'type' => 'type', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], 60);
    }

    /**
     * A site clone: what it copied, where it went and how it ended. The transfer "key" is dropped.
     *
     * @return array<string, mixed>
     */
    public static function siteClone(array $clone): array
    {
        $out = self::mapped($clone, ['id' => 'id', 'site_type' => 'site_type', 'type' => 'type', 'size' => 'size', 'status' => 'status', 'created_at' => 'created_at', 'updated_at' => 'updated_at'], 60);

        foreach (['migration_application', 'migration_server', 'migration_database'] as $part) {
            if (is_array($clone[$part] ?? null)) {
                $out[$part] = self::mapped($clone[$part], ['id' => 'id', 'name' => 'name', 'ip' => 'ip'], 120);
            }
        }

        return $out;
    }

    /**
     * A site migration of a server. The transfer "key" is dropped.
     *
     * @return array<string, mixed>
     */
    public static function siteMigration(array $migration): array
    {
        return self::mapped($migration, [
            'id' => 'id', 'site_type' => 'site_type', 'type' => 'type', 'size' => 'size', 'status' => 'status', 'created_at' => 'created_at',
            'updated_at' => 'updated_at', 'migrate_server_ip' => 'migration_server_ip', 'application_name' => 'application_name', 'database_name' => 'database_name',
        ], 120);
    }

    /**
     * A file or folder in an application's home. Only what a file listing shows: no owner, no group, no contents.
     *
     * @return array<string, mixed>
     */
    public static function fileEntry(array $file): array
    {
        return self::mapped($file, ['type' => 'type', 'name' => 'name', 'mode' => 'mode', 'size' => 'size', 'time' => 'time', 'path' => 'path'], 255);
    }

    /**
     * The custom fail2ban jail of an application: its name, and the jail and filter settings as text with secret-looking values removed.
     *
     * @return array<string, mixed>
     */
    public static function fail2banJail(array $data): array
    {
        $jail = is_array($data['fail2ban'] ?? null) ? $data['fail2ban'] : [];
        $out = self::mapped($jail, ['id' => 'id', 'jail_name' => 'jail_name'], 120);
        // A live application without a saved jail answered `fail2ban: null` with the default templates, so say which it is.
        $out['custom_jail'] = isset($jail['id']);

        foreach (['jail_template' => 'jail_settings', 'filter_template' => 'filter_settings'] as $from => $to) {
            if (isset($data[$from]) && is_string($data[$from])) {
                $out[$to] = self::text($data[$from], 2000);
            }
        }

        return $out;
    }

    // ------------------------------------------------------------ Cloudflare DNS, backup and git setup (reads)

    /**
     * One DNS record. The zone id is left out; the content (an address, a name or a text such as an SPF or DKIM value)
     * is redacted and capped at 600 characters.
     *
     * @return array<string, mixed>
     */
    public static function dnsRecord(array $record): array
    {
        return self::mapped($record, ['id' => 'id', 'type' => 'type', 'name' => 'name', 'content' => 'content', 'ttl' => 'ttl', 'proxied' => 'proxied', 'priority' => 'priority'], 600);
    }

    /**
     * One Cloudflare setting (TLS 1.3, minimum TLS version, HTTPS redirect or rewrites): its value, when it was last
     * changed and whether it can be changed.
     *
     * @return array<string, mixed>
     */
    public static function cloudflareSetting(array $setting): array
    {
        return self::mapped($setting, ['value' => 'value', 'modified_on' => 'modified_on', 'editable' => 'editable'], 60);
    }

    /** @return array<string, mixed> */
    public static function edgeCertificate(array $certificate): array
    {
        $out = self::mapped($certificate, ['id' => 'id', 'type' => 'type', 'status' => 'status', 'expires_on' => 'expires_on'], 80);

        if (is_array($certificate['hosts'] ?? null)) {
            $out['hosts'] = array_values(array_map(fn ($h) => self::text((string) $h, 120), array_slice(array_filter($certificate['hosts'], 'is_scalar'), 0, 20)));
        }

        return $out;
    }

    /**
     * A backup, current or archived. Never the backup hash, the file ids in the cloud storage or the price. Sizes are
     * as ServerAvatar reports them: the documentation gives no unit.
     *
     * @return array<string, mixed>
     */
    public static function backup(array $backup): array
    {
        $out = self::mapped($backup, [
            'id' => 'id', 'status' => 'status', 'server_id' => 'server_id', 'application_id' => 'application_id', 'application_name' => 'application_name',
            'primary_domain' => 'primary_domain', 'database_id' => 'database_id', 'database_name' => 'database_name', 'provider' => 'provider',
            'application_size' => 'application_size', 'database_size' => 'database_size', 'total_application_size' => 'total_application_size',
            'total_database_size' => 'total_database_size', 'application_available_in_cloudstorage' => 'application_file_in_cloud_storage',
            'database_available_in_cloudstorage' => 'database_file_in_cloud_storage', 'created_at' => 'created_at', 'expires_at' => 'expires_at',
        ], 200);

        // The list of current backups puts the names in nested records.
        foreach (['application' => 'application_name', 'database' => 'database_name', 'backup_configuration' => 'configuration_name'] as $from => $to) {
            if (! isset($out[$to]) && is_string($backup[$from]['name'] ?? null)) {
                $out[$to] = self::text($backup[$from]['name'], 200);
            }
        }

        return self::booleans($out, ['application_file_in_cloud_storage', 'database_file_in_cloud_storage']);
    }

    /** @return array<string, mixed> */
    public static function deletedServer(array $server): array
    {
        return self::mapped($server, ['id' => 'id', 'name' => 'name', 'ip' => 'ip', 'deleted_at' => 'deleted_at'], 200);
    }

    /**
     * A connected cloud storage account (Google Drive, S3 and so on): its id, name and kind. The account's email
     * address is left out.
     *
     * @return array<string, mixed>
     */
    public static function backupProvider(array $provider): array
    {
        return self::mapped($provider, ['id' => 'id', 'name' => 'name', 'provider' => 'provider'], 120);
    }

    /**
     * A connected git account: its id and kind (github, gitlab or bitbucket). The account's email address is left out.
     *
     * @return array<string, mixed>
     */
    public static function gitProvider(array $provider): array
    {
        return self::mapped($provider, ['id' => 'id', 'provider' => 'provider'], 60);
    }

    /**
     * A repository of a connected git account. ServerAvatar sends a different set of keys for each provider (GitHub: username
     * and repository name; Bitbucket: workspace and repository slug; GitLab: project id), so all of them are kept when present.
     *
     * @return array<string, mixed>
     */
    public static function gitRepository(array $repository): array
    {
        return self::mapped($repository, [
            'repository_fullname' => 'full_name', 'repository_name' => 'repository_name', 'username' => 'username',
            'workspace_slug' => 'workspace_slug', 'repository_slug' => 'repository_slug', 'project_id' => 'project_id', 'repository_id' => 'repository_id',
        ], 200);
    }

    /**
     * Picks the named keys, renames them, and keeps numbers and booleans as they are; text is redacted and shortened.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, string>  $map  ServerAvatar's key => the key we use
     * @return array<string, mixed>
     */
    private static function mapped(array $record, array $map, int $max): array
    {
        $out = [];

        foreach ($map as $from => $to) {
            if (! array_key_exists($from, $record)) {
                continue;
            }

            $value = $record[$from];

            if (is_string($value)) {
                $out[$to] = self::text($value, $max);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $out[$to] = $value;
            }
        }

        return $out;
    }

    private static function scalarText(mixed $value): ?string
    {
        return is_scalar($value) && $value !== '' ? self::text((string) $value, 60) : null;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public static function only(array $record, array $keys): array
    {
        return array_intersect_key($record, array_flip($keys));
    }

    /** Redacted and shortened free text. */
    public static function text(string $text, int $max): string
    {
        $text = Redactor::redactText($text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max).'…' : $text;
    }

    /**
     * A flag that ServerAvatar sends as 0/1 in one answer and as a word ("yes", "no", "true") in another.
     * A plain cast would turn "no" into true. A value it does not know is returned as it came, not guessed.
     */
    private static function yesNo(mixed $value): mixed
    {
        return match (is_string($value) ? strtolower(trim($value)) : $value) {
            true, 1, '1', 'true', 'yes' => true,
            false, 0, '0', 'false', 'no' => false,
            default => $value,
        };
    }

    /**
     * ServerAvatar sends many flags as 0/1. Make them real booleans.
     *
     * @param  array<string, mixed>  $record
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function booleans(array $record, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $record) && $record[$key] !== null) {
                $record[$key] = (bool) $record[$key];
            }
        }

        return $record;
    }
}
