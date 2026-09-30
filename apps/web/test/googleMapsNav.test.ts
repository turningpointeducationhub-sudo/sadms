import { describe, expect, it } from 'vitest';
import { buildGoogleMapsNavUrl, isValidCoordinatePair } from '@/lib/googleMapsNav';

describe('googleMapsNav', () => {
  it('1. valid coordinates build a key-free Maps URL using the exact snapshot values', () => {
    const url = buildGoogleMapsNavUrl(18.5204303, 73.8567437);
    expect(url).toBe('https://www.google.com/maps/dir/?api=1&destination=18.5204303,73.8567437');
  });

  it('2. the URL never contains an API key parameter', () => {
    const url = buildGoogleMapsNavUrl(18.52, 73.85);
    expect(url).not.toContain('key=');
    expect(url).not.toContain('api_key');
  });

  it('3. null latitude/longitude returns null, not a broken URL', () => {
    expect(buildGoogleMapsNavUrl(null, 73.85)).toBeNull();
    expect(buildGoogleMapsNavUrl(18.52, null)).toBeNull();
    expect(buildGoogleMapsNavUrl(null, null)).toBeNull();
  });

  it('4. out-of-range latitude is rejected', () => {
    expect(isValidCoordinatePair(200, 73.85)).toBe(false);
    expect(buildGoogleMapsNavUrl(200, 73.85)).toBeNull();
  });

  it('5. out-of-range longitude is rejected', () => {
    expect(isValidCoordinatePair(18.52, 400)).toBe(false);
    expect(buildGoogleMapsNavUrl(18.52, 400)).toBeNull();
  });

  it('6. (0,0) placeholder is treated as unavailable, matching the backend rule', () => {
    expect(isValidCoordinatePair(0, 0)).toBe(false);
    expect(buildGoogleMapsNavUrl(0, 0)).toBeNull();
  });

  it('7. NaN is rejected', () => {
    expect(isValidCoordinatePair(Number.NaN, 73.85)).toBe(false);
  });

  it('8. boundary values -90/-180 and 90/180 are accepted', () => {
    expect(isValidCoordinatePair(-90, -180)).toBe(true);
    expect(isValidCoordinatePair(90, 180)).toBe(true);
  });
});
