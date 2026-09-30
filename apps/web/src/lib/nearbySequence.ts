import { isValidCoordinatePair } from '@/lib/googleMapsNav';

/**
 * "Suggest Nearby Sequence" — Vehicle Planning Phase 5F.
 *
 * A free, client-side-only convenience: straight-line (Haversine)
 * great-circle distance from the plan's saved Godown snapshot, walked via a
 * deterministic nearest-neighbor heuristic. This is explicitly NOT a road
 * route, NOT traffic/ETA-aware, and NOT a claim of global optimality — it
 * is the same "which unvisited point is closest as the crow flies" greedy
 * heuristic an admin could compute by eye on a map, just automated. No
 * paid routing API, no backend change: every coordinate this module reads
 * already ships in the existing GET /vehicle-plans/{id} response
 * (dispatchLatitude/dispatchLongitude on the plan, latitude/longitude on
 * each stop), and the caller applies the result via the existing,
 * unmodified PATCH /vehicle-plans/{id}/stops/sequence endpoint.
 *
 * Reuses isValidCoordinatePair() (Phase 5C) rather than re-deriving the
 * same range/(0,0)-placeholder rule a second time — both the Godown and
 * each stop are validated through the identical, already-proven check.
 */

/** Earth's mean radius, in kilometres (standard Haversine constant). */
const EARTH_RADIUS_KM = 6371;

/** Distances within this many km of each other are treated as an exact tie — guards against floating-point noise from repeated trig, not a real proximity threshold. */
const TIE_EPSILON_KM = 1e-9;

export interface GodownCoordinates {
  latitude: number | null;
  longitude: number | null;
}

export interface SequenceStop {
  id: string;
  latitude: number | null;
  longitude: number | null;
}

/** One leg of the suggested walk, straight-line only. `fromStopId` is `'godown'` for the first leg. */
export interface SequenceLeg {
  fromStopId: string | 'godown';
  toStopId: string;
  distanceKm: number;
}

export interface NearbySequenceResult {
  /** A complete permutation of every input stop id — located stops first (nearest-neighbor order), then unlocated stops in their original relative order. Never adds or drops an id. */
  orderedStopIds: string[];
  /** The subset of orderedStopIds that had missing/invalid GPS and could not be placed by proximity. */
  unlocatedStopIds: string[];
  /** Straight-line legs covering only the located portion of the walk (godown -> stop -> stop -> ...) — never present for an unlocated stop. Preview-only metadata; never a road distance. */
  legs: SequenceLeg[];
}

function toRadians(degrees: number): number {
  return (degrees * Math.PI) / 180;
}

/** Great-circle distance between two points, in kilometres. Assumes both pairs are already valid (finite, in-range) coordinates — callers in this module always check via isValidCoordinatePair() first. */
export function haversineKm(aLat: number, aLng: number, bLat: number, bLng: number): number {
  const dLat = toRadians(bLat - aLat);
  const dLng = toRadians(bLng - aLng);
  const lat1 = toRadians(aLat);
  const lat2 = toRadians(bLat);

  const h = Math.sin(dLat / 2) ** 2 + Math.cos(lat1) * Math.cos(lat2) * Math.sin(dLng / 2) ** 2;

  return 2 * EARTH_RADIUS_KM * Math.asin(Math.min(1, Math.sqrt(h)));
}

/**
 * Suggests a delivery-stop visiting order by straight-line proximity to the
 * Godown, using a deterministic greedy nearest-neighbor walk.
 *
 * `stops` must be passed in the CURRENT display order (i.e. the working
 * manual sequence, including any not-yet-saved reorder) — that order is
 * the deterministic tie-break basis: when two remaining stops are equally
 * close (including true duplicate coordinates), whichever appears earlier
 * in `stops` is always chosen first, on every call, for the same input.
 *
 * Returns null when the suggestion cannot be computed at all:
 *  - the Godown has no valid GPS (both required — this is the ONLY reason
 *    to refuse entirely; a caller with no Godown assigned should not call
 *    this in the first place, but a defensive null is returned either way)
 *  - `stops` contains a duplicate id — a data-integrity condition that
 *    should never happen from the real API, handled by failing safely
 *    (no result) rather than producing a corrupt/partial permutation.
 *
 * Never mutates the input `stops` array or its elements. Never invents a
 * coordinate for a stop that doesn't have one, and never drops a stop from
 * the returned permutation.
 */
export function suggestNearbySequence(
  godown: GodownCoordinates | null,
  stops: readonly SequenceStop[],
): NearbySequenceResult | null {
  if (godown === null || !isValidCoordinatePair(godown.latitude, godown.longitude)) return null;

  const seenIds = new Set<string>();
  for (const stop of stops) {
    if (seenIds.has(stop.id)) return null;
    seenIds.add(stop.id);
  }

  const located: SequenceStop[] = [];
  const unlocated: SequenceStop[] = [];
  for (const stop of stops) {
    if (isValidCoordinatePair(stop.latitude, stop.longitude)) {
      located.push(stop);
    } else {
      unlocated.push(stop);
    }
  }

  // godown.latitude/longitude are narrowed to `number` by the
  // isValidCoordinatePair() check above (it rejects null explicitly).
  let currentLat = godown.latitude as number;
  let currentLng = godown.longitude as number;
  let previousId: string | 'godown' = 'godown';

  const remaining = [...located]; // never mutate the caller's array
  const orderedStopIds: string[] = [];
  const legs: SequenceLeg[] = [];

  while (remaining.length > 0) {
    let bestIndex = 0;
    let bestDistanceKm = haversineKm(
      currentLat, currentLng,
      remaining[0].latitude as number, remaining[0].longitude as number,
    );

    // Scanning left-to-right and only replacing on a STRICTLY smaller
    // distance means an earlier-in-`remaining` (i.e. earlier in the
    // caller's current display order) candidate always wins any tie —
    // the single deterministic tie-break rule this module uses, and it
    // also correctly resolves true duplicate coordinates the same way.
    for (let i = 1; i < remaining.length; i++) {
      const candidate = remaining[i];
      const distanceKm = haversineKm(
        currentLat, currentLng,
        candidate.latitude as number, candidate.longitude as number,
      );
      if (distanceKm < bestDistanceKm - TIE_EPSILON_KM) {
        bestDistanceKm = distanceKm;
        bestIndex = i;
      }
    }

    const chosen = remaining[bestIndex];
    orderedStopIds.push(chosen.id);
    legs.push({ fromStopId: previousId, toStopId: chosen.id, distanceKm: bestDistanceKm });

    currentLat = chosen.latitude as number;
    currentLng = chosen.longitude as number;
    previousId = chosen.id;
    remaining.splice(bestIndex, 1);
  }

  for (const stop of unlocated) {
    orderedStopIds.push(stop.id);
  }

  return {
    orderedStopIds,
    unlocatedStopIds: unlocated.map((s) => s.id),
    legs,
  };
}
