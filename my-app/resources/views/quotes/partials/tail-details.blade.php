{{-- Amenity badges + seats/cabin line for a matched Tail. Shared between
     the two-column layout (tail has photos) and the plain fallback (tail
     matched but has no photos on file) so the two don't drift apart. --}}
@if (count($tail['amenities']) > 0)
    <div class="amenities">
        <div class="detail-label">Amenities</div>
        @foreach ($tail['amenities'] as $amenity)
            <span class="detail-value amenity-badge">{{ $amenity }}</span>
        @endforeach
    </div>
@endif

@if ($tail['seats'] !== null || $tail['cabin_dimensions'])
    <div class="cabin-block">
        @if ($tail['seats'] !== null)
            <table class="detail-row">
                <tr>
                    <td class="detail-label-inline">Seats –</td>
                    <td class="detail-value cabin-seats">{{ $tail['seats'] }}</td>
                </tr>
            </table>
        @endif
        @if ($tail['cabin_dimensions'])
            {{-- Cabin dimensions as a compact stat row — a small gray label
                 above each value, four across (Width / Height / Length /
                 Baggage), matching the "Seats" figure's label style rather
                 than the old dense "1.55m W × 1.50m H × …" run-on line.
                 Inline-block cells so they sit one row wide in the full-width
                 fallback and wrap to two rows in the narrower photo layout. --}}
            <div class="cabin-size-row">
                <div class="detail-label">Cabin size</div>
                <div class="cabin-stats">
                    @foreach ($tail['cabin_dimensions'] as $label => $value)
                        <div class="cabin-stat">
                            <div class="cabin-stat-label">{{ $label }}</div>
                            <div class="detail-value cabin-stat-value">{{ $value }}</div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
@endif
