import { describe, expect, it } from 'vitest';
import { buildTelHref } from '@/lib/callLink';

describe('callLink', () => {
  it('1. a valid 10-digit phone builds a tel: link', () => {
    expect(buildTelHref('9876543210')).toBe('tel:9876543210');
  });

  it('2. formatting characters (spaces, hyphens) are stripped', () => {
    expect(buildTelHref('98765 43210')).toBe('tel:9876543210');
    expect(buildTelHref('98765-43210')).toBe('tel:9876543210');
  });

  it('3. a leading + (country code) is preserved', () => {
    expect(buildTelHref('+91 98765 43210')).toBe('tel:+919876543210');
  });

  it('4. null/undefined/empty phone returns null', () => {
    expect(buildTelHref(null)).toBeNull();
    expect(buildTelHref(undefined)).toBeNull();
    expect(buildTelHref('')).toBeNull();
    expect(buildTelHref('   ')).toBeNull();
  });

  it('5. a too-short value is rejected, not turned into a dead link', () => {
    expect(buildTelHref('12345')).toBeNull();
  });
});
