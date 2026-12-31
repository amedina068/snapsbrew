<?php

namespace App\Support;

/**
 * The `items` of a batch request, for the REST route and the MCP tool.
 */
class BatchItems
{
    /**
     * @return array<string, mixed>
     */
    public static function rules(int $max): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.$max],
            'items.*' => ['array'],
            'items.*.identifier' => ['sometimes', 'nullable', 'string', 'max:191'],
            'items.*.variants.*' => ['array'],
        ] + VariantRules::rules('items.*.variants');
    }

    /**
     * One entry for each item of the request, in the order of the request.
     *
     * An item with no `identifier` and no `variants` is valid. The validator
     * leaves it out of its result, so the count comes from the request and only
     * the values come from the validator.
     *
     * @param  array<int|string, mixed>  $sent
     * @param  array<string, mixed>  $validated
     * @return list<array<string, mixed>>
     */
    public static function from(array $sent, array $validated): array
    {
        return array_map(
            fn (int|string $index): array => $validated['items'][$index] ?? [],
            array_keys($sent),
        );
    }
}
