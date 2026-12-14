/**
 * Business dates for report filters — always India time (IST, UTC+05:30), whatever the device's own time zone.
 *
 * 2026-12-14 (doc review point 8): the report pages used `new Date(y, m, 1).toISOString().slice(0, 10)` for the
 * default From date. On a phone or laptop set to India time that local midnight is 18:30 the previous day in UTC,
 * so the From box showed the previous month's last day (e.g. 2026-11-30 instead of 2026-12-01). The default To date
 * (`new Date().toISOString()`) likewise showed yesterday between 00:00 and 05:30 IST. The server reads these as IST
 * business dates (apps/api-php/src/Support/Clock.php), so they are built here in IST too.
 */
const IST_OFFSET_MS = 5.5 * 3600e3;

/** Today's date in India, yyyy-mm-dd. */
export function businessToday(now: number = Date.now()): string {
  return new Date(now + IST_OFFSET_MS).toISOString().slice(0, 10);
}

/** The first day of the current month in India, yyyy-mm-dd. */
export function businessMonthStart(now: number = Date.now()): string {
  return `${businessToday(now).slice(0, 7)}-01`;
}
