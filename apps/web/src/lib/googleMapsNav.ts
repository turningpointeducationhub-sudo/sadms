/**
 * External Google Maps navigation — Vehicle Planning Phase 5C.
 *
 * Uses the documented, key-free Maps URLs scheme (Google's own public
 * contract, not an API call): https://developers.google.com/maps/documentation/urls/get-started
 * `https://www.google.com/maps/dir/?api=1&destination=<lat>,<lng>` opens
 * turn-by-turn directions to a single destination in the user's own Maps
 * app/browser tab — no API key, no billing account, no request quota tied
 * to this application. This is deliberately NOT the Maps JavaScript/
 * Directions API (both paid, both explicitly out of scope for Phase 5C).
 *
 * Only ever built from a Phase 5B stop's own validated snapshot coordinates
 * (VehiclePlanService::validCoordinates()'s server-side rule: both present,
 * in-range, not the (0,0) placeholder) — never from a live/unvalidated
 * source. isValidCoordinatePair() re-asserts the same range check
 * client-side so a caller can never accidentally build a URL from a stray
 * out-of-range number.
 */

export function isValidCoordinatePair(latitude: number | null, longitude: number | null): boolean {
  if (latitude === null || longitude === null) return false;
  if (Number.isNaN(latitude) || Number.isNaN(longitude)) return false;
  if (latitude < -90 || latitude > 90) return false;
  if (longitude < -180 || longitude > 180) return false;
  if (latitude === 0 && longitude === 0) return false;

  return true;
}

/** Returns null when the coordinates are missing/invalid — never a link to nowhere. */
export function buildGoogleMapsNavUrl(latitude: number | null, longitude: number | null): string | null {
  if (!isValidCoordinatePair(latitude, longitude)) return null;

  return `https://www.google.com/maps/dir/?api=1&destination=${latitude},${longitude}`;
}
