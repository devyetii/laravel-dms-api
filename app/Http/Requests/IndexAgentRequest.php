<?php

namespace App\Http\Requests;

use App\Enums\AgentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class IndexAgentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'phone' => ['sometimes', 'string', 'max:50'],
            'status' => ['sometimes', 'string', Rule::in(array_column(AgentStatus::cases(), 'name'))],
            'west' => ['sometimes', 'numeric', 'between:-180,180'],
            'east' => ['sometimes', 'numeric', 'between:-180,180'],
            'north' => ['sometimes', 'numeric', 'between:-90,90'],
            'south' => ['sometimes', 'numeric', 'between:-90,90'],
            'lat' => ['sometimes', 'numeric', 'between:-90,90'],
            'long' => ['sometimes', 'numeric', 'between:-180,180'],
            'radius' => ['sometimes', 'integer', 'gt:0'],
            'sort' => ['sometimes', 'string', Rule::in(['last_location_updated', 'name'])],
            'direction' => ['sometimes', 'string', Rule::in(['asc', 'desc'])],
            'offset' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * Get the after validation callbacks.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $bboxFields = ['west', 'north', 'east', 'south'];

                if ($this->hasAny($bboxFields) && ! $this->has($bboxFields)) {
                    foreach ($bboxFields as $field) {
                        if (! $this->has($field)) {
                            $validator->errors()->add($field, 'The west, north, east, and south fields must be provided together for bounding box filtering.');
                        }
                    }
                } elseif ($this->has($bboxFields) && ! $validator->errors()->hasAny($bboxFields)) {
                    if ((float) $this->input('west') >= (float) $this->input('east')) {
                        $validator->errors()->add('west', 'The west longitude must be less than the east longitude.');
                    }

                    if ((float) $this->input('south') >= (float) $this->input('north')) {
                        $validator->errors()->add('south', 'The south latitude must be less than the north latitude.');
                    }
                }

                $pointRadiusFields = ['lat', 'long', 'radius'];

                if ($this->hasAny($pointRadiusFields) && ! $this->has($pointRadiusFields)) {
                    foreach ($pointRadiusFields as $field) {
                        if (! $this->has($field)) {
                            $validator->errors()->add($field, 'The lat, long, and radius fields must be provided together for radius filtering.');
                        }
                    }
                }
            },
        ];
    }
}
