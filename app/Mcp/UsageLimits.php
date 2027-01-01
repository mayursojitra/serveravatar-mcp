<?php

namespace App\Mcp;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Keeps one AI client, or one user's clients together, from using up the ServerAvatar request allowance or
 * from changing things in a loop. What is counted is each request sent to ServerAvatar (a tool call can send
 * several, and a retry is one more) and each call of a tool that changes something.
 *
 * The limits are checked before a tool starts and never while it runs, so a change is not cut off halfway. That,
 * and calls made at the same moment, can take a count a little above its limit. The limit on /mcp messages (`throttle:mcp`) is separate
 * and stays in front of this one. A limit of 0 is off.
 */
final class UsageLimits
{
    public const CONNECTION_REQUESTS = 'connection_requests';

    public const USER_REQUESTS = 'user_requests';

    public const CHANGES = 'changes';

    private const MINUTE = 60;

    private const HOUR = 3600;

    /**
     * Which limit stops this call, with the message for the AI; null when the call may go ahead.
     *
     * @return array{limit: string, message: string}|null
     */
    public function refusal(McpConnection $connection, bool $changes): ?array
    {
        // The limit on changes first: waiting a minute does not help there, so that is the answer to give.
        if ($changes && ($wait = $this->reached(self::CHANGES, $connection)) !== null) {
            $minutes = (int) ceil($wait / 60);

            return ['limit' => self::CHANGES, 'message' => "This app's limit of {$this->max(self::CHANGES)} changes per hour for this user was reached (calls of tools that change something, also failed ones). Nothing was sent to ServerAvatar. Do not wait and try again on your own: stop, tell the user what was done and what is left, and ask how to go on. The limit frees up in about {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').'. Tools that only read still work.'];
        }

        foreach ([self::CONNECTION_REQUESTS => 'this connection', self::USER_REQUESTS => 'all connections of this user together'] as $limit => $whose) {
            if (($wait = $this->reached($limit, $connection)) !== null) {
                return ['limit' => $limit, 'message' => "This app's limit of {$this->max($limit)} ServerAvatar requests per minute for {$whose} was reached. Nothing was sent to ServerAvatar. Wait {$wait} ".($wait === 1 ? 'second' : 'seconds').' before the next call, do not repeat it sooner, and tell the user if the task needs many more calls.'];
            }
        }

        return null;
    }

    /** One request is about to be sent to ServerAvatar. */
    public function countRequest(McpConnection $connection): void
    {
        $this->hit(self::CONNECTION_REQUESTS, $connection, self::MINUTE);
        $this->hit(self::USER_REQUESTS, $connection, self::MINUTE);
    }

    /** A tool that changes something is about to run. It counts whether or not it succeeds: a loop often repeats a failure. */
    public function countChange(McpConnection $connection): void
    {
        $this->hit(self::CHANGES, $connection, self::HOUR);
    }

    /** The seconds until the limit frees up, or null when it is off or not reached. */
    private function reached(string $limit, McpConnection $connection): ?int
    {
        $max = $this->max($limit);
        $key = $this->key($limit, $connection);

        return $max > 0 && RateLimiter::tooManyAttempts($key, $max) ? max(1, RateLimiter::availableIn($key)) : null;
    }

    private function hit(string $limit, McpConnection $connection, int $seconds): void
    {
        if ($this->max($limit) > 0) {
            RateLimiter::hit($this->key($limit, $connection), $seconds);
        }
    }

    private function max(string $limit): int
    {
        return (int) config("serveravatar.usage_limits.{$limit}");
    }

    private function key(string $limit, McpConnection $connection): string
    {
        return "mcp-usage:{$limit}:".($limit === self::CONNECTION_REQUESTS ? "grant-{$connection->grant->id}" : "user-{$connection->user->id}");
    }
}
