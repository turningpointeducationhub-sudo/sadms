import { CheckCircle2, Loader2, MapPin } from 'lucide-react';
import * as React from 'react';
import { Button } from '@/components/ui';
import { AttendanceLocationLink } from '@/components/attendance/AttendanceLocationLink';
import { getAttendanceGpsPosition } from '@/lib/attendanceGeolocation';
import { type MessageKey, useT } from '@/i18n';

/**
 * A single explicit-action GPS capture, reusable anywhere a fixed point
 * location needs to be recorded once (retailer shop location today; the
 * planned Delivery panel is expected to want the identical control later).
 *
 * Deliberately generic: it knows nothing about retailers, addresses, or any
 * particular save flow. It captures one reading via the same proven helper
 * Attendance already uses, and hands the result to the caller — what happens
 * to that reading (held for a form submit, or sent immediately) is entirely
 * the caller's decision.
 */

export interface CapturedLocation {
  latitude: number;
  longitude: number;
  accuracy: number;
  locationCapturedAt: string;
}

type Status = 'idle' | 'capturing' | 'success' | 'error';

export function LocationCapture({
  label,
  value,
  onCapture,
  disabled,
}: {
  label?: string;
  /** The currently-held reading, if any — controlled by the caller so it can
      be cleared/restored when the surrounding form resets. */
  value?: CapturedLocation | null;
  onCapture: (location: CapturedLocation | null) => void;
  disabled?: boolean;
}) {
  const t = useT();
  const [status, setStatus] = React.useState<Status>(value ? 'success' : 'idle');
  const [error, setError] = React.useState<string | null>(null);

  const capture = async () => {
    setStatus('capturing');
    setError(null);

    const result = await getAttendanceGpsPosition();

    if (!result.ok) {
      setStatus('error');
      setError(t(`gps.${result.reason}` as MessageKey));
      onCapture(null);

      return;
    }

    setStatus('success');
    onCapture({
      latitude: result.position.latitude,
      longitude: result.position.longitude,
      accuracy: result.position.accuracy,
      locationCapturedAt: result.position.locationTimestamp,
    });
  };

  return (
    <div className="flex flex-col items-start gap-1.5">
      <Button
        type="button"
        variant="default"
        onClick={() => void capture()}
        disabled={disabled || status === 'capturing'}
        className="w-full sm:w-auto"
      >
        {status === 'capturing' ? <Loader2 className="animate-spin" /> : <MapPin />}
        {status === 'capturing' ? t('loc.capturing') : value ? t('loc.recapture') : (label ?? t('loc.capture'))}
      </Button>

      {status === 'success' && value && (
        // A <div>, not a <p>: AttendanceLocationLink's success state renders
        // its own <div> (the map link + accuracy badge), and a <div> can
        // never legally nest inside a <p> — a real browser's HTML parser
        // auto-closes the <p> the moment it sees the <div>, which desyncs
        // the actual DOM from what React believes it rendered. The very next
        // reconciliation touching this subtree then throws (insertBefore/
        // removeChild on a node that is no longer where React expects it),
        // which is exactly the crash the ErrorBoundary was catching here.
        <div className="flex items-center gap-2 text-xs text-muted-foreground">
          <span className="flex items-center gap-1 text-success">
            <CheckCircle2 className="size-3.5" aria-hidden />
            {t('loc.captured', { m: Math.round(value.accuracy) })}
          </span>
          <AttendanceLocationLink latitude={value.latitude} longitude={value.longitude} accuracy={value.accuracy} />
        </div>
      )}

      {status === 'error' && error && (
        <p className="text-xs text-destructive">{error}</p>
      )}
    </div>
  );
}
