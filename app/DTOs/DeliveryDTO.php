<?php

namespace App\DTOs;

class DeliveryDTO
{
    public ?string $id = null;

    public ?string $branch_id = null;

    public ?string $customer_id = null;

    public ?string $customer_address_id = null;

    public ?string $agent_id = null;

    /**
     * @var array<string, true>
     */
    private array $providedFields = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $dto = new self;

        foreach (['id', 'branch_id', 'customer_id', 'customer_address_id', 'agent_id'] as $field) {
            if (array_key_exists($field, $data)) {
                $dto->{$field} = $data[$field];
                $dto->providedFields[$field] = true;
            }
        }

        return $dto;
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        $attributes = [
            'id' => $this->id,
            'branch_id' => $this->branch_id,
            'customer_id' => $this->customer_id,
            'customer_address_id' => $this->customer_address_id,
            'agent_id' => $this->agent_id,
        ];

        return array_filter(
            $attributes,
            fn (?string $value, string $key): bool => $value !== null || isset($this->providedFields[$key]),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
