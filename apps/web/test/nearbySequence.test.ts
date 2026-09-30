import { describe, expect, it } from 'vitest';
import { haversineKm, suggestNearbySequence, type SequenceStop } from '@/lib/nearbySequence';

/**
 * Suggest Nearby Sequence — Vehicle Planning Phase 5F — pure algorithm.
 *
 * (0,0) is deliberately never used as a fixture Godown/stop coordinate
 * below — isValidCoordinatePair() rejects it as the GPS-unavailable
 * placeholder (Phase 5C rule, reused here), so a real test needs a real
 * point. GODOWN is an arbitrary valid point used for tests where the exact
 * numbers don't matter; the numeric walk/tie/duplicate tests below use
 * their own fixtures chosen so the expected distances are hand-verifiable.
 */

const GODOWN = { latitude: 12.5, longitude: 45.5 };

function stop(id: string, latitude: number | null, longitude: number | null): SequenceStop {
  return { id, latitude, longitude };
}

describe('haversineKm', () => {
  it('1. known-distance sanity: 1 degree of longitude at the equator is ~111.19 km', () => {
    expect(haversineKm(0, 0, 0, 1)).toBeCloseTo(111.19, 1);
  });

  it('2. known-distance sanity: 1 degree of latitude anywhere is ~111.19 km', () => {
    expect(haversineKm(0, 0, 1, 0)).toBeCloseTo(111.19, 1);
  });

  it('3. distance from a point to itself is 0', () => {
    expect(haversineKm(18.52, 73.85, 18.52, 73.85)).toBe(0);
  });

  it('4. is symmetric', () => {
    const ab = haversineKm(18.52, 73.85, 19.07, 72.87);
    const ba = haversineKm(19.07, 72.87, 18.52, 73.85);
    expect(ab).toBeCloseTo(ba, 9);
  });

  it('5. a pure latitude delta produces the same distance regardless of which latitude it starts from', () => {
    // dLng = 0 collapses the Haversine formula to 2R*asin(|sin(dLat/2)|),
    // independent of cos(lat) entirely — the algebraic fact the exact-tie
    // fixture in test 19 below relies on.
    expect(haversineKm(10, 20, 11, 20)).toBeCloseTo(haversineKm(50, 20, 51, 20), 9);
  });
});

describe('suggestNearbySequence', () => {
  it('6. null Godown returns null', () => {
    expect(suggestNearbySequence(null, [stop('s1', 1, 1)])).toBeNull();
  });

  it('7. Godown with a null coordinate returns null', () => {
    expect(suggestNearbySequence({ latitude: null, longitude: 72.8 }, [stop('s1', 1, 1)])).toBeNull();
  });

  it('8. Godown with an out-of-range coordinate returns null', () => {
    expect(suggestNearbySequence({ latitude: 999, longitude: 72.8 }, [stop('s1', 1, 1)])).toBeNull();
  });

  it('9. Godown at the (0,0) placeholder returns null', () => {
    expect(suggestNearbySequence({ latitude: 0, longitude: 0 }, [stop('s1', 1, 1)])).toBeNull();
  });

  it('10. Godown with a NaN coordinate returns null', () => {
    expect(suggestNearbySequence({ latitude: Number.NaN, longitude: 72.8 }, [stop('s1', 1, 1)])).toBeNull();
  });

  it('11. duplicate stop ids fail safely (null), not a corrupt partial result', () => {
    const result = suggestNearbySequence(GODOWN, [stop('dup', 10, 40), stop('dup', 10, 41)]);
    expect(result).toBeNull();
  });

  it('12. zero stops returns an empty, valid result', () => {
    const result = suggestNearbySequence(GODOWN, []);
    expect(result).toEqual({ orderedStopIds: [], unlocatedStopIds: [], legs: [] });
  });

  it('13. exactly one located stop is trivially first', () => {
    const result = suggestNearbySequence(GODOWN, [stop('s1', 12, 45)]);
    expect(result?.orderedStopIds).toEqual(['s1']);
    expect(result?.unlocatedStopIds).toEqual([]);
    expect(result?.legs).toHaveLength(1);
    expect(result?.legs[0]).toMatchObject({ fromStopId: 'godown', toStopId: 's1' });
  });

  it('14. exactly one unlocated stop is appended with no legs', () => {
    const result = suggestNearbySequence(GODOWN, [stop('s1', null, null)]);
    expect(result?.orderedStopIds).toEqual(['s1']);
    expect(result?.unlocatedStopIds).toEqual(['s1']);
    expect(result?.legs).toEqual([]);
  });

  it('15. zero located stops (all missing GPS) preserves original relative order, no legs', () => {
    const result = suggestNearbySequence(GODOWN, [stop('a', null, null), stop('b', null, null), stop('c', null, null)]);
    expect(result?.orderedStopIds).toEqual(['a', 'b', 'c']);
    expect(result?.unlocatedStopIds).toEqual(['a', 'b', 'c']);
    expect(result?.legs).toEqual([]);
  });

  it('16. 3-stop nearest-neighbor walk matches the hand-computed order', () => {
    // Godown at (0,50); A=(0,53) ~333km, B=(0,51) ~111km, C=(0,52) ~222km
    // (lat 0 throughout keeps each leg exactly R*toRadians(deltaLng)).
    // Nearest-neighbor walk: godown -> B (111km) -> C (111km) -> A (111km).
    const godown = { latitude: 0, longitude: 50 };
    const stops = [stop('A', 0, 53), stop('B', 0, 51), stop('C', 0, 52)];
    const result = suggestNearbySequence(godown, stops);
    expect(result?.orderedStopIds).toEqual(['B', 'C', 'A']);
    expect(result?.legs.map((l) => l.toStopId)).toEqual(['B', 'C', 'A']);
    for (const leg of result?.legs ?? []) {
      expect(leg.distanceKm).toBeCloseTo(111.19, 1);
    }
  });

  it('17. repeated calls with identical input are deterministic', () => {
    const godown = { latitude: 0, longitude: 50 };
    const stops = [stop('A', 0, 53), stop('B', 0, 51), stop('C', 0, 52), stop('D', null, null)];
    const first = suggestNearbySequence(godown, stops);
    const second = suggestNearbySequence(godown, stops);
    expect(second).toEqual(first);
  });

  it('18. never mutates the caller\'s Godown/stops input, even across repeated calls', () => {
    const godown = Object.freeze({ latitude: 0, longitude: 50 });
    const stops = Object.freeze([
      Object.freeze(stop('A', 0, 53)), Object.freeze(stop('B', 0, 51)), Object.freeze(stop('C', 0, 52)),
    ]);
    expect(() => suggestNearbySequence(godown, stops)).not.toThrow();
    expect(stops.map((s) => s.id)).toEqual(['A', 'B', 'C']);
  });

  it('19. exact-distance ties resolve to whichever stop appears earlier in the input order', () => {
    // X = godown.lat + 1, Y = godown.lat - 1, same longitude as the Godown —
    // an exact tie for ANY godown latitude (see haversineKm test 5).
    const godown = { latitude: 10, longitude: 20 };
    const resultXFirst = suggestNearbySequence(godown, [stop('X', 11, 20), stop('Y', 9, 20)]);
    expect(resultXFirst?.orderedStopIds[0]).toBe('X');

    const resultYFirst = suggestNearbySequence(godown, [stop('Y', 9, 20), stop('X', 11, 20)]);
    expect(resultYFirst?.orderedStopIds[0]).toBe('Y');
  });

  it('20. duplicate coordinates are handled deterministically without a crash or infinite loop', () => {
    const godown = { latitude: 0, longitude: 50 };
    const stops = [stop('far', 0, 60), stop('dup1', 0, 55), stop('dup2', 0, 55)];
    const result = suggestNearbySequence(godown, stops);
    expect(result?.orderedStopIds).toEqual(['dup1', 'dup2', 'far']);
  });

  it('21. non-finite stop coordinates (Infinity/-Infinity/NaN) are treated as missing GPS, not thrown', () => {
    const stops = [
      stop('inf', Number.POSITIVE_INFINITY, 45),
      stop('neginf', Number.NEGATIVE_INFINITY, 45),
      stop('nan', Number.NaN, 45),
      stop('ok', 12, 45),
    ];
    const result = suggestNearbySequence(GODOWN, stops);
    expect([...(result?.unlocatedStopIds ?? [])].sort()).toEqual(['inf', 'nan', 'neginf']);
    expect(result?.orderedStopIds[0]).toBe('ok');
  });

  it('22. missing-GPS stops mixed in among located ones are appended at the end, in original relative order', () => {
    const godown = { latitude: 0, longitude: 50 };
    const stops = [
      stop('missing1', null, null),
      stop('near', 0, 51),
      stop('missing2', null, null),
      stop('far', 0, 53),
    ];
    const result = suggestNearbySequence(godown, stops);
    expect(result?.orderedStopIds).toEqual(['near', 'far', 'missing1', 'missing2']);
    expect(result?.unlocatedStopIds).toEqual(['missing1', 'missing2']);
  });

  it('23. complete permutation invariant: same id set, same length, for a mixed input', () => {
    const stops = [
      stop('a', 12, 48), stop('b', null, null), stop('c', 12, 45),
      stop('d', 12, 46), stop('e', Number.NaN, 5),
    ];
    const result = suggestNearbySequence(GODOWN, stops);
    expect(result).not.toBeNull();
    expect(result!.orderedStopIds).toHaveLength(stops.length);
    expect(new Set(result!.orderedStopIds)).toEqual(new Set(stops.map((s) => s.id)));
  });

  it('24. legs never cover an unlocated stop', () => {
    const stops = [stop('a', 12, 46), stop('b', null, null), stop('c', 12, 47)];
    const result = suggestNearbySequence(GODOWN, stops);
    const legTargets = result!.legs.map((l) => l.toStopId);
    expect(legTargets).not.toContain('b');
  });
});
