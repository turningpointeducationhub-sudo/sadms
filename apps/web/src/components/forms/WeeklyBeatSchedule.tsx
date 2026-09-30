/**
 * Which beat(s) an executive covers on each day of the week, and which ONE
 * of them is that day's default — the beat that automatically becomes
 * active at punch-in.
 *
 * A day is a property of the *assignment*, not of the beat — the same beat
 * can sit on Monday for one executive and Wednesday for another, so the day
 * has to live on `sales_executive_routes`, not on `routes.visit_day` (a
 * separate, legacy, per-beat field this deliberately never reads). Days with
 * nothing selected simply have no entry, matching how an empty day is
 * represented server-side: no rows, not a row with an empty list.
 *
 * A day with exactly one beat has an unambiguous default — no picker needed,
 * it's set automatically. A day with two or more requires an explicit pick;
 * this control never guesses one, matching the server, which does the same.
 */

export const WEEKDAYS: Array<{ value: number; label: string }> = [
  { value: 1, label: 'Monday' },
  { value: 2, label: 'Tuesday' },
  { value: 3, label: 'Wednesday' },
  { value: 4, label: 'Thursday' },
  { value: 5, label: 'Friday' },
  { value: 6, label: 'Saturday' },
  { value: 7, label: 'Sunday' },
];

export interface DaySchedule {
  routeIds: string[];
  /** null when the day has 0 or 2+ beats and no explicit choice has been made. */
  defaultRouteId: string | null;
}

export type WeeklySchedule = Record<number, DaySchedule>;

/** One beat's current owner(s), from `GET /sales-executives/beat-ownership`. */
export interface BeatOwner {
  executiveId: string;
  executiveName: string;
}

export function WeeklyBeatSchedule({
  value,
  onChange,
  beatOptions,
  disabled,
  ownership = {},
  currentExecutiveId = null,
}: {
  value: WeeklySchedule;
  onChange: (next: WeeklySchedule) => void;
  beatOptions: Array<{ value: string; label: string }>;
  disabled?: boolean;
  /** routeId -> current owner(s); a beat with no entry here is unassigned. */
  ownership?: Record<string, BeatOwner[]>;
  /** The executive being edited — an owner among `owners` matching this id keeps the beat selectable. `null` for a brand-new executive, who owns nothing yet. */
  currentExecutiveId?: string | null;
}) {
  const toggle = (weekday: number, beatId: string, checked: boolean) => {
    const current = value[weekday] ?? { routeIds: [], defaultRouteId: null };
    const routeIds = checked ? [...current.routeIds, beatId] : current.routeIds.filter((id) => id !== beatId);

    // Unambiguous cases are resolved here too, so the admin sees the same
    // default the save will actually apply rather than a blank picker that
    // then silently fills itself in.
    let defaultRouteId = current.defaultRouteId;
    if (defaultRouteId !== null && !routeIds.includes(defaultRouteId)) {
      defaultRouteId = null;
    }
    if (routeIds.length === 1) {
      defaultRouteId = routeIds[0];
    } else if (routeIds.length === 0) {
      defaultRouteId = null;
    }

    onChange({ ...value, [weekday]: { routeIds, defaultRouteId } });
  };

  const setDefault = (weekday: number, beatId: string) => {
    const current = value[weekday] ?? { routeIds: [], defaultRouteId: null };
    onChange({ ...value, [weekday]: { ...current, defaultRouteId: beatId } });
  };

  return (
    <div className="space-y-3">
      {WEEKDAYS.map((day) => {
        const daySchedule = value[day.value] ?? { routeIds: [], defaultRouteId: null };
        const selected = daySchedule.routeIds;
        const needsExplicitDefault = selected.length > 1;

        return (
          <div key={day.value} className="rounded-md border border-border p-2.5">
            <div className="mb-1.5 flex items-center justify-between">
              <span className="text-sm font-medium">{day.label}</span>
              {selected.length > 0 && (
                <span className="text-xs text-muted-foreground">
                  {selected.length} beat{selected.length > 1 ? 's' : ''}
                </span>
              )}
            </div>

            {beatOptions.length === 0 ? (
              <p className="text-xs text-muted-foreground">No beats have been created yet.</p>
            ) : (
              <div className="scrollbar-thin flex max-h-32 flex-col gap-y-1 overflow-y-auto">
                {beatOptions.map((beat) => {
                  const owners = ownership[beat.value] ?? [];
                  const iAmOwner = owners.some((o) => o.executiveId === currentExecutiveId);
                  const locked = owners.length > 0 && !iAmOwner;
                  const ownerLabel =
                    owners.length === 0
                      ? ''
                      : owners.length <= 3
                        ? `Assigned to ${owners.map((o) => o.executiveName).join(', ')}`
                        : 'Assigned to multiple executives';
                  const isSelected = selected.includes(beat.value);
                  const isDefault = daySchedule.defaultRouteId === beat.value;

                  return (
                    <div key={beat.value} className="flex items-center gap-2 py-0.5 text-sm">
                      <label
                        className={`flex flex-1 items-center gap-2 ${locked ? 'cursor-not-allowed opacity-50' : 'cursor-pointer'}`}
                        title={locked ? ownerLabel : undefined}
                      >
                        <input
                          type="checkbox"
                          className="size-4 accent-primary"
                          checked={isSelected}
                          disabled={disabled || locked}
                          onChange={(event) => toggle(day.value, beat.value, event.target.checked)}
                        />
                        <span className="truncate">{beat.label}</span>
                        {locked && <span className="shrink-0 text-xs text-muted-foreground">({ownerLabel})</span>}
                      </label>

                      {isSelected && needsExplicitDefault && (
                        <label className="flex shrink-0 cursor-pointer items-center gap-1 text-xs text-muted-foreground">
                          <input
                            type="radio"
                            name={`default-${day.value}`}
                            className="size-3.5 accent-primary"
                            checked={isDefault}
                            disabled={disabled}
                            onChange={() => setDefault(day.value, beat.value)}
                          />
                          Default
                        </label>
                      )}
                      {isSelected && !needsExplicitDefault && (
                        <span className="shrink-0 text-xs text-muted-foreground">Default</span>
                      )}
                    </div>
                  );
                })}
              </div>
            )}

            {needsExplicitDefault && daySchedule.defaultRouteId === null && (
              <p className="mt-1.5 text-xs text-warning">Pick which beat is the default for this day.</p>
            )}
          </div>
        );
      })}
    </div>
  );
}

/** `sales_executive_routes` grouped by weekday, into the shape this control edits. */
export function scheduleFromRoutes(
  routes: Array<{ route: { id: string; weekday: number | null; isDefault?: boolean } }>,
): WeeklySchedule {
  const schedule: WeeklySchedule = {};

  for (const entry of routes) {
    const day = entry.route.weekday;
    if (day == null) continue;

    const bucket = (schedule[day] ??= { routeIds: [], defaultRouteId: null });
    bucket.routeIds.push(entry.route.id);
    if (entry.route.isDefault) {
      bucket.defaultRouteId = entry.route.id;
    }
  }

  return schedule;
}

/** The control's shape -> the API's `beatSchedule` payload. */
export function scheduleToPayload(
  schedule: WeeklySchedule,
): Array<{ weekday: number; routeIds: string[]; defaultRouteId: string | null }> {
  return Object.entries(schedule).map(([weekday, day]) => ({
    weekday: Number(weekday),
    routeIds: day.routeIds,
    defaultRouteId: day.defaultRouteId,
  }));
}
