export type AttendanceGpsPosition = {
  latitude: number;
  longitude: number;
  accuracy: number;
  locationTimestamp: string;
};

/** Why a GPS read failed — distinct enough for the caller to say something useful. */
export type AttendanceGpsFailureReason =
  | 'permission_denied'
  | 'position_unavailable'
  | 'timeout'
  | 'unsupported';

export type AttendanceGpsResult =
  | { ok: true; position: AttendanceGpsPosition }
  | { ok: false; reason: AttendanceGpsFailureReason };

/** One message per failure reason, short enough for a mobile toast. */
export const ATTENDANCE_GPS_ERROR_MESSAGES: Record<AttendanceGpsFailureReason, string> = {
  permission_denied:
    'Location permission is blocked. Please allow precise location for SADMS in your browser settings and try again.',
  position_unavailable:
    'Your phone could not determine your location. Turn on Location/GPS and Google Location Accuracy, then try again.',
  timeout: 'Location detection took too long. Move to an open area or near a window and try again.',
  unsupported: 'Location services are not supported by this browser. Please use an updated Chrome browser.',
};

export async function getAttendanceGpsPosition(): Promise<AttendanceGpsResult> {
  // Check if geolocation is supported
  if (!navigator.geolocation) {
    console.error('Location services are not supported by this browser.');
    return { ok: false, reason: 'unsupported' };
  }

  return new Promise<AttendanceGpsResult>((resolve) => {
    navigator.geolocation.getCurrentPosition(
      (position) => {
        resolve({
          ok: true,
          position: {
            latitude: position.coords.latitude,
            longitude: position.coords.longitude,
            accuracy: position.coords.accuracy,
            locationTimestamp: new Date(position.timestamp).toISOString(),
          },
        });
      },
      (error) => {
        switch (error.code) {
          case error.PERMISSION_DENIED:
            console.error('Location permission is required to mark attendance. Please allow location access and try again.');
            resolve({ ok: false, reason: 'permission_denied' });
            break;
          case error.POSITION_UNAVAILABLE:
            console.error('Your location could not be determined. Please check location services and try again.');
            resolve({ ok: false, reason: 'position_unavailable' });
            break;
          case error.TIMEOUT:
            console.error('Unable to get your location in time. Please move to an open area and try again.');
            resolve({ ok: false, reason: 'timeout' });
            break;
          default:
            console.error('Your current location could not be determined. Please check location services and try again.');
            resolve({ ok: false, reason: 'position_unavailable' });
        }
      },
      {
        enableHighAccuracy: true,
        timeout: 15000,
        maximumAge: 0,
      }
    );
  });
}
