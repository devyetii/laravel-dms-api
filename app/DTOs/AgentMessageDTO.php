<?php

namespace App\DTOs;

use App\Enums\AgentMessageType;
use InvalidArgumentException;

class AgentMessageDTO
{
    public AgentMessageType $type;

    public string $agentId;

    public array $payload;

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $agentId): self
    {
        $type = $data['type'] ?? null;

        if (! is_string($type)) {
            throw new InvalidArgumentException('Agent message type is required.');
        }

        $payload = $data['payload'] ?? [];

        if (! is_array($payload)) {
            throw new InvalidArgumentException('Agent message payload must be an array.');
        }

        $dto = new self;
        $dto->type = AgentMessageType::from($type);
        $dto->agentId = $agentId;
        $dto->payload = $payload;

        return $dto;
    }
}
