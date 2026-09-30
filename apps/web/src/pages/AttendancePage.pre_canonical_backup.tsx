import { useQuery, useMutation } from '@tanstack/react-query';
import { apiGet, apiPost } from '@/lib/api';
import { Card, CardContent, CardHeader, CardTitle, Button } from '@/components/ui';
import { getAttendanceGpsPosition } from '@/lib/attendanceGeolocation';
import { AttendanceLocationLink } from '@/components/attendance/AttendanceLocationLink';
import { toast } from 'sonner';

export function AttendancePage() {
  const { data: today } = useQuery({
    queryKey: ['attendance/today'],
    queryFn: () => apiGet<{ attendance: any; target: any }>('/attendance/today'),
  });

  const punchIn = useMutation({
    mutationFn: async (formData: FormData) => {
      const response = await apiPost('/attendance/punch-in', formData);
      return response;
    },
    onSuccess: () => {
      toast.success('Punch In recorded successfully');
    },
    onError: () => {
      toast.error('Failed to record Punch In');
    },
  });

  const punchOut = useMutation({
    mutationFn: async (formData: FormData) => {
      const response = await apiPost('/attendance/punch-out', formData);
      return response;
    },
    onSuccess: () => {
      toast.success('Punch Out recorded successfully');
    },
    onError: () => {
      toast.error('Failed to record Punch Out');
    },
  });

  const { isPending: isPunchInPending } = punchIn;
  const { isPending: isPunchOutPending } = punchOut;

  const handlePunchIn = async () => {
    const gpsResult = await getAttendanceGpsPosition();

    if (!gpsResult.ok) {
      toast.error('Could not determine location');
      return;
    }

    const gpsPosition = gpsResult.position;
    const formData = new FormData();
    formData.append('latitude', gpsPosition.latitude.toString());
    formData.append('longitude', gpsPosition.longitude.toString());
    formData.append('accuracy', gpsPosition.accuracy.toString());
    formData.append('location_timestamp', gpsPosition.locationTimestamp);
    formData.append('selfie', '');

    punchIn.mutate(formData);
  };

  const handlePunchOut = async () => {
    const gpsResult = await getAttendanceGpsPosition();

    if (!gpsResult.ok) {
      toast.error('Could not determine location');
      return;
    }

    const gpsPosition = gpsResult.position;
    const formData = new FormData();
    formData.append('latitude', gpsPosition.latitude.toString());
    formData.append('longitude', gpsPosition.longitude.toString());
    formData.append('accuracy', gpsPosition.accuracy.toString());
    formData.append('location_timestamp', gpsPosition.locationTimestamp);
    formData.append('selfie', '');

    punchOut.mutate(formData);
  };

  return (
    <Card>
      <CardHeader>
        <CardTitle>Attendance</CardTitle>
      </CardHeader>
      <CardContent>
        {today?.attendance && (
          <div>
            <p>Today's Attendance: {today.attendance.attendance_date}</p>
            <p>Employee: {today.attendance.employee_code}</p>
          </div>
        )}

        {today?.target && (
          <div>
            <p>Target: {today.target.targetValue}</p>
          </div>
        )}

        <div className="flex gap-2">
          <Button onClick={handlePunchIn} disabled={isPunchInPending}>
            {isPunchInPending ? 'Punching In...' : 'Punch In'}
          </Button>
          <Button onClick={handlePunchOut} disabled={isPunchOutPending}>
            {isPunchOutPending ? 'Punching Out...' : 'Punch Out'}
          </Button>
        </div>

        {/* Admin History Location Column */}
        {today?.attendance && (
          <div className="mt-4">
            <p className="font-medium text-sm mb-2">Locations</p>
            <div className="grid grid-cols-2 gap-2">
              <AttendanceLocationLink
                latitude={today.attendance.punchInLatitude}
                longitude={today.attendance.punchInLongitude}
                accuracy={today.attendance.punchInAccuracy}
              />
              <AttendanceLocationLink
                latitude={today.attendance.punchOutLatitude}
                longitude={today.attendance.punchOutLongitude}
                accuracy={today.attendance.punchOutAccuracy}
              />
            </div>
          </div>
        )}
      </CardContent>
    </Card>
  );
}