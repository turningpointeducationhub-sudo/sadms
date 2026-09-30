import { useState } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { apiGet, apiPost } from '@/lib/api';
import { useAuth } from '@/store/auth';
import { useOptions } from '@/hooks/useOptions';
import { Card, CardContent, CardHeader, CardTitle, Button } from '@/components/ui';
import { toast } from 'sonner';
import { getAttendanceGpsPosition } from '@/lib/attendanceGeolocation';
import { AttendanceLocationLink } from '@/components/attendance/AttendanceLocationLink';
import { SelfieCamera } from '@/components/attendance/SelfieCamera';

export function AttendancePage() {
  const queryClient = useQueryClient();
  const hasRole = useAuth((state) => state.hasRole);

  const isAdmin = hasRole('SUPER_ADMIN');

  // An administrator inspects one executive at a time; their own session has
  // no executive profile, so an unscoped /today would be refused by the API.
  const [employeeId, setEmployeeId] = useState('');
  const executives = useOptions('/sales-executives', { enabled: isAdmin });
  const executiveScope = isAdmin ? employeeId : '';

  const { data: today } = useQuery({
    queryKey: ['attendance', 'today', executiveScope],
    queryFn: () =>
      apiGet<{ attendance: any; target: any }>(
        '/attendance/today' + (executiveScope ? '?employeeId=' + employeeId : ''),
      ),
    onError: () => {
      toast.error('Failed to load today\'s attendance');
    },
  });

  const punchIn = useMutation({
    mutationFn: async (formData: FormData) => {
      const response = await apiPost('/attendance/punch-in', formData);
      return response;
    },
    onSuccess: () => {
      toast.success('Punch In recorded successfully');
      queryClient.invalidateQueries({ queryKey: ['attendance', 'today'] });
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
      queryClient.invalidateQueries({ queryKey: ['attendance', 'today'] });
    },
    onError: () => {
      toast.error('Failed to record Punch Out');
    },
  });

  const { isPending: isPunchInPending } = punchIn;
  const { isPending: isPunchOutPending } = punchOut;

  // --- Punch In: GPS + Selfie Blob ---
  const [cameraOpenIn, setCameraOpenIn] = useState<'in' | 'out' | null>(null);

  const handlePunchIn = async () => {
    const gpsPosition = await getAttendanceGpsPosition();

    if (!gpsPosition) {
      toast.error('Could not determine location');
      return;
    }

    setCameraOpenIn('in');
    // SelfieCamera will handle capture and submit via onCapture with captured blob
  };

  // --- Punch Out: GPS + Selfie Blob + target_completed + remarks ---
  const [cameraOpenOut, setCameraOpenOut] = useState<'in' | 'out' | null>(null);

  const handlePunchOut = async () => {
    const gpsPosition = await getAttendanceGpsPosition();

    if (!gpsPosition) {
      toast.error('Could not determine location');
      return;
    }

    setCameraOpenOut('out');
    // SelfieCamera will handle capture and submit via onCapture with captured blob,
    // and target_completed + remarks will be collected from SelfieConfirm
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