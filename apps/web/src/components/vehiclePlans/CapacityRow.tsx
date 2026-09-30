import { formatNumber } from '@sfa/shared';
import { AlertTriangle } from 'lucide-react';

/**
 * One capacity line (Weight or Volume) — shared by VehiclePlanCreatePage's
 * client-side preview and VehiclePlanDetailPage's backend-authoritative
 * capacity card, so the "N/A when unconfigured, warning-only when over" rule
 * is expressed once.
 */
export function CapacityRow({
  label, planned, max, utilization, overCapacity, unit,
}: {
  label: string;
  planned: number;
  max: number;
  utilization: number | null;
  overCapacity: boolean;
  unit: string;
}) {
  return (
    <div>
      <div className="flex items-center justify-between text-sm">
        <span className="text-muted-foreground">{label}</span>
        <span className="font-medium">
          {formatNumber(planned, 3)} {unit} / {max > 0 ? `${formatNumber(max, 3)} ${unit}` : 'N/A'}
        </span>
      </div>
      <div className="mt-1 text-xs text-muted-foreground">
        {utilization === null ? 'N/A — capacity not configured' : `${utilization.toFixed(1)}% utilised`}
      </div>
      {overCapacity && (
        <div className="mt-1.5 flex items-center gap-1.5 text-xs font-medium text-destructive">
          <AlertTriangle className="size-3.5" /> {label} capacity exceeded
        </div>
      )}
    </div>
  );
}
