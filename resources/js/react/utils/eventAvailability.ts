export const CAPACITY = 2;
export const ITEMS_PER_PAGE = 3;
export const JAKARTA_TIMEZONE = "Asia/Jakarta";

export interface EventDate {
  date: string; // YYYY-MM-DD
  used: number;
  capacity: number;
  title?: string;
}

export type AvailabilityStatus = "available" | "limited" | "fullyBooked";

export type EventRange = {
  id?: string | number;
  title: string;
  startDate: string;
  endDate: string;
  used: number;
  capacity: number;
};

export type EventDates = {
  id?: string | number;
  title: string;
  dates: string[];
  used: number;
  capacity: number;
};

export type EventDefinition = EventRange | EventDates;

export interface EventDisplayItem {
  id: string;
  title: string;
  dateLabel: string;
  startDate: string;
  endDate: string;
  used: number;
  capacity: number;
  status: AvailabilityStatus;
  sortDate: string;
}

export function isRange(e: EventDefinition): e is EventRange {
  return "startDate" in e && "endDate" in e;
}

export function getStatus(e: Pick<EventDate, "used" | "capacity">): AvailabilityStatus {
  if (e.used >= e.capacity) return "fullyBooked";
  if (e.used > 0) return "limited";
  return "available";
}

export function getJakartaTodayYYYYMMDD(now: Date = new Date()): string {
  const parts = new Intl.DateTimeFormat("en-CA", {
    timeZone: JAKARTA_TIMEZONE,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).formatToParts(now);

  const year = parts.find((p) => p.type === "year")?.value ?? "1970";
  const month = parts.find((p) => p.type === "month")?.value ?? "01";
  const day = parts.find((p) => p.type === "day")?.value ?? "01";

  return `${year}-${month}-${day}`;
}

export function parseYYYYMMDD(dateStr: string): Date {
  const [y, m, d] = dateStr.split("-").map(Number);
  return new Date(y, m - 1, d);
}

export function toYYYYMMDD(d: Date): string {
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, "0");
  const day = String(d.getDate()).padStart(2, "0");
  return `${y}-${m}-${day}`;
}

export function dateRange(start: string, end: string): string[] {
  if (!start || !end || end < start) {
    return start ? [start] : [];
  }

  const out: string[] = [];
  const d = new Date(start + "T12:00:00");
  const endD = new Date(end + "T12:00:00");
  while (d <= endD) {
    out.push(toYYYYMMDD(d));
    d.setDate(d.getDate() + 1);
  }
  return out;
}

export function formatEventDate(dateStr: string): string {
  const date = parseYYYYMMDD(dateStr);
  return date.toLocaleDateString("id-ID", {
    day: "numeric",
    month: "short",
    year: "numeric",
  });
}

/**
 * Saring hanya event mendatang & event yang sedang berlangsung (endDate >= todayStr),
 * dan urutkan berdasarkan Tanggal Mulai paling dekat.
 */
export function filterUpcomingDefinitions(
  definitions: EventDefinition[],
  todayStr: string
): EventDefinition[] {
  const upcoming: EventDefinition[] = [];

  for (const def of definitions) {
    if (isRange(def)) {
      if (!def.startDate) continue;
      const effectiveEnd = def.endDate && def.endDate >= def.startDate ? def.endDate : def.startDate;
      if (effectiveEnd >= todayStr) {
        upcoming.push({
          ...def,
          endDate: effectiveEnd,
        });
      }
    } else {
      const activeDates = [...def.dates].filter((d) => d >= todayStr).sort();
      if (activeDates.length > 0) {
        upcoming.push({
          ...def,
          dates: activeDates,
        });
      }
    }
  }

  return upcoming.sort((a, b) => {
    const aStart = isRange(a) ? a.startDate : a.dates[0];
    const bStart = isRange(b) ? b.startDate : b.dates[0];
    const cmpStart = aStart.localeCompare(bStart);
    if (cmpStart !== 0) return cmpStart;

    const aEnd = isRange(a) ? a.endDate : a.dates[a.dates.length - 1];
    const bEnd = isRange(b) ? b.endDate : b.dates[b.dates.length - 1];
    const cmpEnd = aEnd.localeCompare(bEnd);
    if (cmpEnd !== 0) return cmpEnd;

    return String(a.id ?? a.title).localeCompare(String(b.id ?? b.title));
  });
}

/**
 * Hitung agregasi pemakaian kapasitas perangkat per tanggal dari seluruh event aktif
 * (mendatang dan sedang berlangsung). Event yang sudah selesai tidak mengurangi kapasitas.
 */
export function buildUpcomingDateMap(
  definitions: EventDefinition[],
  todayStr: string,
  maxDailyCapacity: number = CAPACITY
): Map<string, EventDate> {
  const map = new Map<string, EventDate>();
  const upcoming = filterUpcomingDefinitions(definitions, todayStr);

  for (const def of upcoming) {
    const dates = isRange(def) ? dateRange(def.startDate, def.endDate) : def.dates;
    const usedUnits = Math.max(0, Number(def.used) || 0);

    for (const date of dates) {
      if (date < todayStr) {
        continue;
      }

      const existing = map.get(date);
      if (existing) {
        existing.used += usedUnits;
      } else {
        map.set(date, {
          date,
          used: usedUnits,
          capacity: maxDailyCapacity,
          title: def.title,
        });
      }
    }
  }

  return map;
}

/**
 * Bangun daftar event tampilan sidebar (1 item per event, termasuk multi-hari).
 */
export function buildEventDisplayList(
  definitions: EventDefinition[],
  dateMap: Map<string, EventDate>,
  todayStr: string
): EventDisplayItem[] {
  const upcoming = filterUpcomingDefinitions(definitions, todayStr);
  const list: EventDisplayItem[] = [];

  for (let idx = 0; idx < upcoming.length; idx++) {
    const def = upcoming[idx];
    const usedUnits = Math.max(0, Number(def.used) || 0);
    const displayCapacity = CAPACITY;

    if (isRange(def)) {
      const dates = dateRange(def.startDate, def.endDate);
      const activeDates = dates.filter((d) => d >= todayStr);
      const datesForStatus = activeDates.length > 0 ? activeDates : dates;

      const statuses = datesForStatus.map((d) =>
        getStatus(
          dateMap.get(d) ?? {
            date: d,
            used: usedUnits,
            capacity: displayCapacity,
          }
        )
      );

      const worst: AvailabilityStatus = statuses.some((s) => s === "fullyBooked")
        ? "fullyBooked"
        : statuses.some((s) => s === "limited")
        ? "limited"
        : "available";

      const first = formatEventDate(dates[0]);
      const last = formatEventDate(dates[dates.length - 1]);
      const dateLabel = dates.length > 1 ? `${first} – ${last}` : first;

      list.push({
        id: def.id !== undefined ? `evt-${def.id}` : `${def.title}-${def.startDate}-${idx}`,
        title: def.title,
        dateLabel,
        startDate: def.startDate,
        endDate: def.endDate,
        used: usedUnits,
        capacity: displayCapacity,
        status: worst,
        sortDate: def.startDate,
      });
    } else {
      for (const date of def.dates) {
        const e = dateMap.get(date) ?? {
          date,
          used: usedUnits,
          capacity: displayCapacity,
        };
        list.push({
          id: def.id !== undefined ? `evt-${def.id}-${date}` : `${def.title}-${date}-${idx}`,
          title: def.title,
          dateLabel: formatEventDate(date),
          startDate: date,
          endDate: date,
          used: usedUnits,
          capacity: displayCapacity,
          status: getStatus(e),
          sortDate: date,
        });
      }
    }
  }

  return list.sort((a, b) => a.sortDate.localeCompare(b.sortDate));
}

export function yearMonthIndex(d: Date): number {
  return d.getFullYear() * 12 + d.getMonth();
}

export function addMonthsNormalized(d: Date, n: number): Date {
  return new Date(d.getFullYear(), d.getMonth() + n, 1);
}

export function clampMonth(d: Date, startMonth: Date, endMonth: Date): Date {
  const idx = yearMonthIndex(d);
  const startIdx = yearMonthIndex(startMonth);
  const endIdx = yearMonthIndex(endMonth);

  if (idx < startIdx) {
    return new Date(startMonth.getFullYear(), startMonth.getMonth(), 1);
  }
  if (idx > endIdx) {
    return new Date(endMonth.getFullYear(), endMonth.getMonth(), 1);
  }
  return new Date(d.getFullYear(), d.getMonth(), 1);
}
