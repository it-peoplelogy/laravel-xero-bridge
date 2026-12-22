<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Resources;

use InvalidArgumentException;
use Peoplelogy\XeroBridge\Exceptions\XeroValidationException;

/**
 * Items: the products and services an invoice line can name by ItemCode, so
 * the line takes its description, account and tax rate from the item rather
 * than from every app that sells it.
 *
 * Xero keeps an item's Code unique in the organisation and takes either the
 * ItemID or the Code in the path, so an app can address its items by its own
 * product codes and never store Xero's ids.
 */
class Items extends Resource
{
    /** Xero's limit on an item Code, in characters. */
    public const CODE_LIMIT = 30;

    protected function endpoint(): string
    {
        return 'Items';
    }

    /**
     * Every item. Takes Xero's own query parameters: where, order.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    public function all(array $query = []): array
    {
        return $this->unwrap($this->client->get($this->endpoint(), $query));
    }

    /**
     * One item by its Code, or null when there is none.
     *
     * Asked as a filter rather than by path, so "no such item" is an empty
     * answer instead of a 404 to catch.
     *
     * Impure: a live lookup, which firstOrCreate() asks twice
     * across a race and must not have answered from memory.
     *
     * @phpstan-impure
     *
     * @return array<string, mixed>|null
     */
    public function findByCode(string $code): ?array
    {
        $code = $this->validCode($code);

        return $this->unwrapFirst($this->client->get($this->endpoint(), [
            'where' => sprintf('Code=="%s"', $code),
        ]));
    }

    /**
     * Create an item. Xero refuses a Code it already holds, so this never
     * overwrites one.
     *
     * @param  array<string, mixed>  $item  needs Code; Name defaults to the Code
     * @return array<string, mixed>
     */
    public function create(array $item): array
    {
        $item['Code'] = $this->validCode((string) ($item['Code'] ?? ''));
        $item['Name'] ??= $item['Code'];

        return $this->unwrapFirst($this->client->put($this->endpoint(), ['Items' => [$item]])) ?? [];
    }

    /**
     * Change an item, by ItemID or Code. Omitted fields are kept.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public function update(string $idOrCode, array $item): array
    {
        if ($idOrCode === '' || str_contains($idOrCode, '/')) {
            throw new InvalidArgumentException("[{$idOrCode}] is not a usable item identifier.");
        }

        return $this->unwrapFirst($this->client->post(
            $this->endpoint().'/'.$this->pathSegment($idOrCode),
            ['Items' => [$item]],
        )) ?? [];
    }

    /**
     * The item with this Code, created from $item when there is none.
     *
     * A race between two creates ends with Xero refusing the second; the
     * loser then finds the winner's item.
     *
     * @param  array<string, mixed>  $item  used only when creating
     * @return array<string, mixed>
     */
    public function firstOrCreate(string $code, array $item = []): array
    {
        if (($found = $this->findByCode($code)) !== null) {
            return $found;
        }

        try {
            return $this->create(['Code' => $code] + $item);
        } catch (XeroValidationException $e) {
            if (($winner = $this->findByCode($code)) !== null) {
                return $winner;
            }

            throw $e;
        }
    }

    private function validCode(string $code): string
    {
        $code = trim($code);

        if ($code === '') {
            throw new InvalidArgumentException('An item needs a Code.');
        }

        if (mb_strlen($code) > self::CODE_LIMIT) {
            throw new InvalidArgumentException('An item Code cannot exceed '.self::CODE_LIMIT.' characters.');
        }

        // The code goes into a Xero filter, where a quote would end the string.
        if (str_contains($code, '"')) {
            throw new InvalidArgumentException('An item Code used in a Xero filter cannot contain a double quote.');
        }

        return $code;
    }
}
