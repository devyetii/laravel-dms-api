<?php

namespace App\Listeners;

use App\DTOs\AgentMessageDTO;
use App\Jobs\ProcessAgentMessageJob;
use Laravel\Reverb\Events\MessageReceived;
use Throwable;

class HandleAgentMessage
{
    public const CLIENT_EVENT = 'client-agent-message';

    private const CHANNEL_PREFIX = 'private-agents.';

    /**
     * Parse an incoming Reverb frame and queue the corresponding agent message.
     */
    public function handle(MessageReceived $event): void
    {
        $frame = json_decode($event->message, true);

        if (! is_array($frame) || ($frame['event'] ?? null) !== self::CLIENT_EVENT) {
            return;
        }

        $channel = $frame['channel'] ?? null;

        if (! is_string($channel) || ! str_starts_with($channel, self::CHANNEL_PREFIX)) {
            return;
        }

        if (! in_array($channel, $event->connection->channels(), true)) {
            return;
        }

        $agentId = substr($channel, strlen(self::CHANNEL_PREFIX));

        if ($agentId === '') {
            return;
        }

        $data = $frame['data'] ?? null;

        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        if (! is_array($data)) {
            return;
        }

        try {
            $message = AgentMessageDTO::fromArray($data, $agentId);
        } catch (Throwable) {
            return;
        }

        ProcessAgentMessageJob::dispatch($message->agentId, $message->type, $message->payload);
    }
}
