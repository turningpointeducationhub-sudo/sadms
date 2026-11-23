import { ReactNode } from 'react';
import { translate } from '@/i18n';

/**
 * Small standalone component that displays GPS location as a map link.
 *
 * Props:
 *   latitude:  number | string | null | undefined   (valid range: -90..90)
 *   longitude: number | string | null | undefined  (valid range: -180..180)
 *   accuracy:  number | string | null | undefined  (meters, >= 0, or undefined)
 *
 * Renders:
 *   - "Location unavailable" when coordinates are missing, NaN, or out of valid range
 *   - A "View Map" link with ±accuracy meter badge when valid
 *   - Uses target="_blank" + rel="noopener noreferrer"
 *   - NO Google Maps SDK, NO API key, NO iframe
 */
/** True for "nothing was sent" — never for the number 0, which is a real coordinate. */
function isMissing(value: number | string | null | undefined): boolean {
  return value === null || value === undefined || value === '';
}

export function AttendanceLocationLink({
  latitude,
  longitude,
  accuracy,
}: {
  latitude: number | string | null | undefined;
  longitude: number | string | null | undefined;
  accuracy: number | string | null | undefined;
}): ReactNode {
  // Reject missing/null/empty BEFORE any Number() coercion: Number(null) is
  // 0, and 0 is a legitimate latitude (equator) or longitude (prime
  // meridian) — coercing first would silently turn "no GPS on this punch"
  // into a confident-looking (0, 0) map link.
  if (isMissing(latitude) || isMissing(longitude)) {
    return <span className="text-xs text-muted-foreground">{translate('loc.unavailable')}</span>;
  }

  const latNum = Number(latitude);
  const lngNum = Number(longitude);

  // Validate: must be finite and within valid ranges
  // 0 latitude is valid (equator), 0 longitude is valid (Prime Meridian)
  const isValidLat = Number.isFinite(latNum) && latNum >= -90 && latNum <= 90;
  const isValidLng = Number.isFinite(lngNum) && lngNum >= -180 && lngNum <= 180;

  if (!isValidLat || !isValidLng) {
    return <span className="text-xs text-muted-foreground">{translate('loc.unavailable')}</span>;
  }

  // Build Google Maps URL
  const mapUrl = `https://www.google.com/maps?q=${latNum},${lngNum}`;

  // Build accuracy badge
  let accuracyBadge: ReactNode = null;
  if (Number.isFinite(accuracy as number) && (accuracy as number) >= 0) {
    accuracyBadge = (
      <span className="text-xs text-muted-foreground">
        ±{(accuracy as number)} m
      </span>
    );
  }

  return (
    <div className="gap-2">
      <a
        href={mapUrl}
        target="_blank"
        rel="noopener noreferrer"
        className="text-primary underline"
      >
        {translate('loc.viewMap')}
      </a>
      {accuracyBadge}
    </div>
  );
}