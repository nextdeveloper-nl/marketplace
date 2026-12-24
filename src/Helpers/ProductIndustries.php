<?php

namespace NextDeveloper\Marketplace\Helpers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NextDeveloper\Commons\Exceptions\NotAllowedException;

/**
 * Industries of a product (leo4#1586). Stored as `marketplace_products.industries`, an array of `crm_industries` ids,
 * and exchanged with the API as industry uuids (in) and uuid + name pairs (out).
 *
 * An array has no foreign key, so ids are checked when they are saved, and an industry deleted afterwards is skipped
 * when the product is read instead of breaking it. The list is shared by every account (it has no owner column), so it
 * is read with the query builder: no role scope, and no LimitScope row cap.
 */
final class ProductIndustries
{
    public const TABLE = 'crm_industries';

    /** More than this many industries on one product is a mistake, not a choice. */
    public const MAX = 50;

    /**
     * Request rules: a list of industry uuids; an empty list or null clears them.
     *
     * @return array<string, string>
     */
    public static function rules(): array
    {
        return [
            'industries' => 'nullable|array|max:'.self::MAX,
            'industries.*' => 'bail|uuid|distinct|exists:'.self::TABLE.',uuid,deleted_at,NULL',
        ];
    }

    /**
     * Industry uuids from a list or a comma separated string, trimmed, without blanks and duplicates. Null stays null.
     *
     * @return list<string>|null
     */
    public static function parseRefs(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $refs = is_array($value) ? $value : explode(',', (string) $value);

        $refs = array_map(fn ($ref) => is_scalar($ref) ? trim((string) $ref) : '', $refs);

        return array_values(array_unique(array_filter($refs, fn (string $ref) => $ref !== '')));
    }

    /**
     * The stored ids for the given industry uuids, in the given order. Null or an empty list clears the field (null).
     *
     * @return list<int>|null
     *
     * @throws NotAllowedException when a value is not the uuid of an existing industry
     */
    public static function toIds(mixed $value): ?array
    {
        $refs = self::parseRefs($value);

        if (! $refs) {
            return null;
        }

        if (count($refs) > self::MAX) {
            throw new NotAllowedException('A product can have at most '.self::MAX.' industries.');
        }

        $unknown = array_values(array_filter($refs, fn (string $ref) => ! Str::isUuid($ref)));

        $ids = $unknown ? collect() : DB::table(self::TABLE)
            ->whereIn('uuid', $refs)
            ->whereNull('deleted_at')
            ->pluck('id', 'uuid');

        $unknown = $unknown ?: array_values(array_filter($refs, fn (string $ref) => ! isset($ids[$ref])));

        if ($unknown) {
            throw new NotAllowedException('Unknown industry: '.implode(', ', $unknown).'.');
        }

        return array_map(fn (string $ref) => (int) $ids[$ref], $refs);
    }

    /**
     * The ids of the given industry uuids that exist (deleted ones included), for filtering. Unknown ones are dropped.
     *
     * @return list<int>
     */
    public static function idsForFilter(mixed $value): array
    {
        $refs = array_values(array_filter(self::parseRefs($value) ?? [], fn (string $ref) => Str::isUuid($ref)));

        if (! $refs) {
            return [];
        }

        return DB::table(self::TABLE)->whereIn('uuid', $refs)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * A Postgres array literal of ids, to bind in a query (`industries && ?::bigint[]`).
     *
     * @param  list<int>  $ids
     */
    public static function arrayLiteral(array $ids): string
    {
        return '{'.implode(',', array_map('intval', $ids)).'}';
    }

    /**
     * The industries of one product for the API: uuid and name, by name. Deleted or unknown ids are skipped.
     *
     * @param  array<int, int>|null  $ids
     * @return list<array{id: string, name: string}>
     */
    public static function present(?array $ids): array
    {
        return self::presentMany([0 => $ids])[0];
    }

    /**
     * The industries of several products in one query, keyed like the input (product id => stored ids).
     *
     * @param  array<int|string, array<int, int>|null>  $idsByProduct
     * @return array<int|string, list<array{id: string, name: string}>>
     */
    public static function presentMany(array $idsByProduct): array
    {
        $allIds = array_values(array_unique(array_merge(...array_map(fn ($ids) => array_map('intval', $ids ?? []), array_values($idsByProduct ?: [[]])))));

        $rows = $allIds
            ? DB::table(self::TABLE)->whereIn('id', $allIds)->whereNull('deleted_at')->get(['id', 'uuid', 'name'])->keyBy('id')
            : collect();

        $result = [];

        foreach ($idsByProduct as $key => $ids) {
            $result[$key] = self::shape($ids ?? [], $rows->all());
        }

        return $result;
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<int, object{id: int, uuid: string, name: string}>  $rows
     * @return list<array{id: string, name: string}>
     */
    public static function shape(array $ids, array $rows): array
    {
        $industries = [];

        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if (isset($rows[$id])) {
                $industries[] = ['id' => (string) $rows[$id]->uuid, 'name' => (string) $rows[$id]->name];
            }
        }

        usort($industries, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $industries;
    }
}
