<?php

namespace App\Services;

use App\Models\AircraftSpeedReferencePhoto;
use App\Models\QuoteOffer;
use App\Models\Tail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Chooses the two pictures (slot 1 = exterior, slot 2 = cabin) shown for an
 * offer, and the offer's category. Shared by the quote PDF and the offer
 * card so they can never disagree.
 *
 * Each slot is filled independently from the first of these that has a photo
 * in that slot:
 *   1. the offer's assigned tail;
 *   2. another tail of the SAME aircraft type and SAME operator (the one
 *      with the most photos, then the lowest id — so it's the same tail
 *      every time);
 *   3. the aircraft type library (aircraft_speed_reference_photos).
 * Nothing in a slot means nothing is returned for it.
 *
 * A manual override on the offer (photo_source / photo_tail_id) replaces
 * 1–2: a chosen tail's photos first, then the library; or the library only.
 *
 * What's returned carries operator/registration for the in-app note only —
 * the PDF reads storage paths and must never render the labels.
 */
class OfferPhotoResolver
{
    public const SLOTS = [1 => 'exterior', 2 => 'cabin'];

    /** @var Collection<int, Tail>|null every tail with at least one photo */
    private ?Collection $tailsWithPhotos = null;

    /** @var array<int, Collection<int, AircraftSpeedReferencePhoto>> keyed by type id, then slot */
    private array $library = [];

    /** @var array<int, Collection> */
    private array $typeTails = [];

    public function __construct(private readonly AircraftTypeResolver $types) {}

    /**
     * @return array{
     *     mode: 'auto'|'tail'|'library',
     *     override_tail_id: int|null,
     *     slots: array<int, array{path: string, thumb: string, kind: 'tail'|'library', tail: string|null, reason: string}|null>,
     *     label: string,
     *     category: string|null,
     * }
     */
    public function resolve(QuoteOffer $offer): array
    {
        $typeId = $this->typeId($offer);

        [$mode, $overrideTail] = $this->override($offer);

        $sources = [];

        if ($mode === 'tail') {
            $sources[] = ['tail', $overrideTail, 'chosen manually'];
        } elseif ($mode === 'auto') {
            if ($offer->tail !== null) {
                $sources[] = ['tail', $offer->tail, 'assigned tail'];
            }

            $sameOperator = $this->sameOperatorTail($offer, $typeId);

            if ($sameOperator !== null) {
                $sources[] = ['tail', $sameOperator, 'same operator'];
            }
        }

        $sources[] = ['library', null, 'aircraft type library'];

        $slots = [];

        foreach (array_keys(self::SLOTS) as $slot) {
            $slots[$slot] = null;

            foreach ($sources as [$kind, $tail, $reason]) {
                $photo = $kind === 'tail'
                    ? $this->tailPhoto($tail, $slot, $reason)
                    : $this->libraryPhoto($typeId, $slot);

                if ($photo !== null) {
                    $slots[$slot] = $photo;
                    break;
                }
            }
        }

        return [
            'mode' => $mode,
            'override_tail_id' => $mode === 'tail' ? $overrideTail->id : null,
            'slots' => $slots,
            'label' => $this->label($slots, $mode),
            'category' => $this->category($offer, $typeId),
        ];
    }

    /**
     * Tails of the offer's aircraft type that have photos — what the
     * override picker offers (same aircraft type only), best first.
     *
     * @return Collection<int, Tail>
     */
    public function eligibleTails(QuoteOffer $offer): Collection
    {
        $typeId = $this->typeId($offer);

        if ($typeId === null) {
            return collect();
        }

        return $this->rank($this->tailsWithPhotos()->where('aircraft_speed_reference_id', $typeId));
    }

    public function typeId(QuoteOffer $offer): ?int
    {
        return $offer->tail?->aircraft_speed_reference_id
            ?? $this->types->match($this->types->correctBrand($offer->aircraft_type))?->id;
    }

    /**
     * @return array{0: 'auto'|'tail'|'library', 1: Tail|null}
     */
    private function override(QuoteOffer $offer): array
    {
        if ($offer->photo_source === 'library') {
            return ['library', null];
        }

        if ($offer->photo_source === 'tail' && $offer->photo_tail_id !== null) {
            $tail = Tail::find($offer->photo_tail_id);

            if ($tail !== null) {
                return ['tail', $tail];
            }
        }

        // No override, or the chosen tail no longer exists: automatic.
        return ['auto', null];
    }

    private function sameOperatorTail(QuoteOffer $offer, ?int $typeId): ?Tail
    {
        if ($typeId === null || OperatorName::keys($offer->operator_name) === []) {
            return null;
        }

        return $this->rank(
            $this->tailsWithPhotos()
                ->where('aircraft_speed_reference_id', $typeId)
                ->where('id', '!=', $offer->tail_id)
                ->filter(fn (Tail $tail) => OperatorName::sameOperator($offer->operator_name, $tail->operator))
        )->first();
    }

    /** Most photos first, then lowest id — deterministic. */
    private function rank(Collection $tails): Collection
    {
        return $tails
            ->sortBy([
                fn (Tail $a, Tail $b) => $this->photoCount($b) <=> $this->photoCount($a),
                fn (Tail $a, Tail $b) => $a->id <=> $b->id,
            ])
            ->values();
    }

    private function photoCount(Tail $tail): int
    {
        return (int) ($tail->photo_1 !== null) + (int) ($tail->photo_2 !== null);
    }

    /** @return Collection<int, Tail> */
    private function tailsWithPhotos(): Collection
    {
        return $this->tailsWithPhotos ??= Tail::query()
            ->where(fn ($q) => $q->whereNotNull('photo_1')->orWhereNotNull('photo_2'))
            ->get();
    }

    private function tailPhoto(Tail $tail, int $slot, string $reason): ?array
    {
        $path = $tail->{"photo_{$slot}"};

        if ($path === null || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        // Tail photos are single uploads — there's no separate thumbnail.
        return ['path' => $path, 'thumb' => $path, 'kind' => 'tail', 'tail' => $tail->tail, 'reason' => $reason];
    }

    private function libraryPhoto(?int $typeId, int $slot): ?array
    {
        if ($typeId === null) {
            return null;
        }

        $photo = ($this->library[$typeId] ??= AircraftSpeedReferencePhoto::query()
            ->where('aircraft_speed_reference_id', $typeId)
            ->get()
            ->keyBy('slot'))->get($slot);

        if ($photo === null || ! Storage::disk('public')->exists($photo->path)) {
            return null;
        }

        return [
            'path' => $photo->path,
            'thumb' => $photo->thumbnail_path,
            'kind' => 'library',
            'tail' => null,
            'reason' => 'aircraft type library',
        ];
    }

    /**
     * The aircraft category. An assigned tail's own wins; for a floating
     * offer (or an assigned tail without one) it comes from tails of the
     * same aircraft type — the same operator's first, otherwise any — taking
     * the most common category among them. Null if none has one.
     */
    private function category(QuoteOffer $offer, ?int $typeId): ?string
    {
        if ($offer->tail?->category !== null) {
            return $offer->tail->category;
        }

        if ($typeId === null) {
            return null;
        }

        $tails = $this->typeTails[$typeId] ??= Tail::query()
            ->where('aircraft_speed_reference_id', $typeId)
            ->whereNotNull('category')
            ->get(['id', 'operator', 'category']);

        $sameOperator = $tails->filter(fn (Tail $tail) => OperatorName::sameOperator($offer->operator_name, $tail->operator));

        return $this->mostCommonCategory($sameOperator) ?? $this->mostCommonCategory($tails);
    }

    private function mostCommonCategory(Collection $tails): ?string
    {
        $counts = $tails->countBy('category')->all();

        if ($counts === []) {
            return null;
        }

        // Most common first; ties broken alphabetically so it never flips.
        uksort($counts, fn ($a, $b) => [$counts[$b], $a] <=> [$counts[$a], $b]);

        return array_key_first($counts);
    }

    /**
     * Internal note for the offer card, e.g. "Photos: OK-PRF (same
     * operator)". Never shown on the PDF.
     *
     * @param  array<int, array|null>  $slots
     */
    private function label(array $slots, string $mode): string
    {
        $filled = array_filter($slots);

        if ($filled === []) {
            return $mode === 'library' ? 'Photos: none in the aircraft type library' : 'Photos: none available';
        }

        $describe = fn (array $photo) => $photo['kind'] === 'tail'
            ? "{$photo['tail']} ({$photo['reason']})"
            : 'aircraft type library';

        $distinct = array_values(array_unique(array_map($describe, $filled)));

        if (count($distinct) === 1) {
            $text = 'Photos: '.$distinct[0];

            if (count($filled) === 1) {
                $text .= ' — '.self::SLOTS[array_key_first($filled)].' only';
            }
        } else {
            $text = 'Photos: '.implode(', ', array_map(
                fn (int $slot) => self::SLOTS[$slot].' from '.$describe($filled[$slot]),
                array_keys($filled)
            ));
        }

        // A manually chosen tail already says so in its own reason.
        return $mode === 'library' ? $text.' · set manually' : $text;
    }
}
