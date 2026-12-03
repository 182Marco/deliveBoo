<?php

namespace App\Plates;

use App\Ingredient;
use App\Plate;
use App\PlateExtra;
use Illuminate\Support\Str;

/**
 * The single rule of dish customisation (.claude/plans/PIANO_PERSONALIZZAZIONE.md), used by the cart, the
 * order, the reorder and the menu API. Options = { remove: [ingredient ids], add: { extra id: portions } }:
 *  - removing an ingredient is free, and only ingredients marked removable on the plate can go;
 *  - every extra adds its price × portions (1..max_quantity, at most 3) to the unit price.
 * The key is the canonical text of the options ('' = the plate as on the menu), e.g. "r3.7|a12x2.15x1":
 * resources/js/utils/plateOptions.js builds the very same string (tests/fixtures/plate-options.json).
 */
final class PlateOptions
{
    /** most different extras and removed ingredients in one line */
    public const MAX_EXTRAS = 10;

    public const MAX_REMOVED = 20;

    /**
     * @param  array<int, int>  $remove  ingredient ids, sorted
     * @param  array<int, int>  $add  extra id => portions, sorted by id
     */
    private function __construct(public readonly Plate $plate, public readonly array $remove, public readonly array $add)
    {
    }

    /**
     * The shape of what a client sends, without looking at the plate: ids as integers, sorted and
     * unique, extras with 0 portions left out. Anything that is not an array is "no options".
     *
     * @return array{remove: array<int, int>, add: array<int, int>}
     */
    public static function normalize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $remove = collect(is_array($raw['remove'] ?? null) ? $raw['remove'] : [])
            ->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        $add = [];
        $extras = is_array($raw['add'] ?? null) ? $raw['add'] : [];
        foreach ($extras as $id => $quantity) {
            // also accepted as a list: [{ id, quantity }]
            if (is_array($quantity)) {
                [$id, $quantity] = [$quantity['id'] ?? null, $quantity['quantity'] ?? 0];
            }
            if (is_numeric($id) && is_numeric($quantity) && (int) $quantity > 0) {
                $add[(int) $id] = ($add[(int) $id] ?? 0) + (int) $quantity;
            }
        }
        ksort($add);

        return ['remove' => $remove, 'add' => $add];
    }

    /** canonical key of normalized options ('' = none) */
    public static function keyOf(array $normalized): string
    {
        $parts = [];
        if ($normalized['remove'] !== []) {
            $parts[] = 'r' . implode('.', $normalized['remove']);
        }
        if ($normalized['add'] !== []) {
            $parts[] = 'a' . collect($normalized['add'])->map(fn ($qty, $id) => "{$id}x{$qty}")->implode('.');
        }

        return implode('|', $parts);
    }

    /** the key of what a client sends, without checking it against the plate (used to find a line) */
    public static function keyOfRaw(mixed $raw): string
    {
        return self::keyOf(self::normalize($raw));
    }

    /**
     * Options checked against what the plate offers today.
     *
     * @throws InvalidPlateOptions
     */
    public static function for(Plate $plate, mixed $raw): self
    {
        $options = self::normalize($raw);
        self::load($plate);
        $removable = self::removableIds($plate);
        $extras = $plate->extras->keyBy('id');

        if (count($options['remove']) > self::MAX_REMOVED || count($options['add']) > self::MAX_EXTRAS) {
            throw new InvalidPlateOptions(__('api.cart.badOptions', ['plate' => $plate->name]));
        }
        foreach ($options['remove'] as $id) {
            if (! in_array($id, $removable, true)) {
                throw new InvalidPlateOptions(__('api.cart.badOptions', ['plate' => $plate->name]));
            }
        }
        foreach ($options['add'] as $id => $quantity) {
            $extra = $extras->get($id);
            if ($extra === null || $quantity > $extra->max_quantity) {
                throw new InvalidPlateOptions(__('api.cart.badOptions', ['plate' => $plate->name]));
            }
        }

        return new self($plate, $options['remove'], $options['add']);
    }

    /**
     * Options of an old line (cart of yesterday, past order) brought to what the plate offers today:
     * removals and extras no longer offered are dropped, portions above the limit are lowered.
     *
     * @return array{0: self, 1: bool} the options and whether something had to change
     */
    public static function sanitize(Plate $plate, mixed $raw): array
    {
        $options = self::normalize($raw);
        self::load($plate);
        $removable = self::removableIds($plate);
        $extras = $plate->extras->keyBy('id');

        $remove = array_values(array_slice(array_filter($options['remove'], fn ($id) => in_array($id, $removable, true)), 0, self::MAX_REMOVED));
        $add = [];
        foreach ($options['add'] as $id => $quantity) {
            if ($extras->has($id) && count($add) < self::MAX_EXTRAS) {
                $add[$id] = min($quantity, $extras[$id]->max_quantity);
            }
        }

        return [new self($plate, $remove, $add), $remove !== $options['remove'] || $add !== $options['add']];
    }

    /** the snapshot saved on an order line (order_plate.options, JSON text in the pivot), null = none */
    public static function ofPivot(object $pivot): ?array
    {
        $options = $pivot->options ?? null;
        $options = is_string($options) ? json_decode($options, true) : $options;

        return is_array($options) && (! empty($options['removed']) || ! empty($options['added'])) ? $options : null;
    }

    /** the options of an order line (snapshot of order_plate.options) as ids, ready for sanitize() */
    public static function fromSnapshot(?array $snapshot): array
    {
        return [
            'remove' => collect($snapshot['removed'] ?? [])->pluck('id')->all(),
            'add' => collect($snapshot['added'] ?? [])->mapWithKeys(fn ($extra) => [$extra['id'] => $extra['quantity']])->all(),
        ];
    }

    public function key(): string
    {
        return self::keyOf(['remove' => $this->remove, 'add' => $this->add]);
    }

    public function isEmpty(): bool
    {
        return $this->remove === [] && $this->add === [];
    }

    /** what a cart line stores: ids only (prices are read from the db), null = none */
    public function toArray(): ?array
    {
        return $this->isEmpty() ? null : ['remove' => $this->remove, 'add' => (object) $this->add];
    }

    /** the same as plain arrays, for JSON answers ({ remove: [], add: {} }) */
    public function toPayload(): array
    {
        return ['remove' => $this->remove, 'add' => (object) $this->add];
    }

    /** surcharge of one portion of the plate: the extras only, removals are free */
    public function surcharge(): float
    {
        $extras = $this->plate->extras->keyBy('id');

        return round(collect($this->add)->sum(fn ($qty, $id) => $qty * $extras[$id]->price), 2);
    }

    /** price of one portion of the plate with these options */
    public function unitPrice(): float
    {
        return round($this->plate->price + $this->surcharge(), 2);
    }

    /**
     * Names and prices of today: shown in the bag and saved as order_plate.options, so the history
     * keeps what was paid even if the restaurateur changes the extras later. null = no options.
     */
    public function describe(): ?array
    {
        if ($this->isEmpty()) {
            return null;
        }
        $ingredients = $this->plate->ingredientList->keyBy('id');
        $extras = $this->plate->extras->keyBy('id');

        return [
            'removed' => collect($this->remove)->map(fn ($id) => ['id' => $id, 'name' => self::label($ingredients[$id]->name)])->values()->all(),
            'added' => collect($this->add)->map(fn ($qty, $id) => [
                'id' => $id,
                'name' => self::label($extras[$id]->ingredient->name),
                'quantity' => $qty,
                'unit_price' => $extras[$id]->price,
            ])->values()->all(),
        ];
    }

    /**
     * What the menu API says about the customisation of a plate: what can be left out and what can be
     * added, with the allergens DERIVED from each extra (reference data, shown before adding it).
     */
    public static function menu(Plate $plate): array
    {
        self::load($plate, withAllergens: true);
        $removable = $plate->ingredientList->filter(fn (Ingredient $i) => (bool) $i->pivot->removable)
            ->map(fn (Ingredient $i) => ['id' => $i->id, 'name' => self::label($i->name)])->values();
        $extras = $plate->extras->map(fn (PlateExtra $e) => [
            'id' => $e->id,
            'name' => self::label($e->ingredient->name),
            'price' => $e->price,
            'max' => $e->max_quantity,
            'allergens' => $e->ingredient->allergens->pluck('name')->values()->all(),
        ])->values();

        return [
            'customizable' => $removable->isNotEmpty() || $extras->isNotEmpty(),
            'removable' => $removable->all(),
            'extras' => $extras->all(),
        ];
    }

    /** relations needed by the rule (already loaded ones are reused) */
    public static function load(Plate $plate, bool $withAllergens = false): void
    {
        $plate->loadMissing(['ingredientList', $withAllergens ? 'extras.ingredient.allergens' : 'extras.ingredient']);
    }

    /** relations to eager load on a query of plates, for menu() */
    public const MENU_RELATIONS = ['ingredientList', 'extras.ingredient.allergens'];

    private static function removableIds(Plate $plate): array
    {
        return $plate->ingredientList->filter(fn (Ingredient $i) => (bool) $i->pivot->removable)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    // registry names are lower case ("buffalo mozzarella"): shown as "Buffalo mozzarella"
    private static function label(string $name): string
    {
        return Str::ucfirst($name);
    }
}
