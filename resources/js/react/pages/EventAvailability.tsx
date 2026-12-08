import { useCallback, useMemo, useState } from "react";
import { DayPicker } from "react-day-picker";
import "react-day-picker/style.css";
import { Link } from "react-router-dom";
import Navbar from "../components/Navbar";
import {
  addMonthsNormalized,
  AvailabilityStatus,
  buildEventDisplayList,
  buildUpcomingDateMap,
  CAPACITY,
  clampMonth,
  EventDate,
  EventDefinition,
  getJakartaTodayYYYYMMDD,
  getStatus,
  ITEMS_PER_PAGE,
  parseYYYYMMDD,
  toYYYYMMDD,
  yearMonthIndex,
} from "../utils/eventAvailability";

export type { EventDate, AvailabilityStatus, EventDisplayItem } from "../utils/eventAvailability";
export { getStatus } from "../utils/eventAvailability";

/* ================= CONFIG ================= */

const FALLBACK_DUMMY_DEFINITIONS: EventDefinition[] = [
  {
    title: "Ruang Riang Festival",
    startDate: "2026-03-05",
    endDate: "2026-03-15",
    used: 1,
    capacity: CAPACITY,
  },
  {
    title: "Wedding",
    dates: ["2026-03-28", "2026-05-31"],
    used: 1,
    capacity: CAPACITY,
  },
];

const WA_NUMBER = "6287787405280";
const MONTHS_AHEAD = 24; // bisa cek jadwal sampai 24 bulan ke depan

const MONTH_NAMES_ID = [
  "Januari",
  "Februari",
  "Maret",
  "April",
  "Mei",
  "Juni",
  "Juli",
  "Agustus",
  "September",
  "Oktober",
  "November",
  "Desember",
];

/* ================= HELPERS ================= */

function resolveTodayYYYYMMDD(): string {
  const serverToday = (window as any).CMS_DATA?.today;
  if (typeof serverToday === "string" && /^\d{4}-\d{2}-\d{2}$/.test(serverToday)) {
    return serverToday;
  }
  return getJakartaTodayYYYYMMDD();
}

function resolveRawDefinitions(): EventDefinition[] {
  const cmsSchedules = (window as any).CMS_DATA?.schedules;
  if (Array.isArray(cmsSchedules)) {
    return cmsSchedules.map((s: any) => ({
      id: s.id,
      title: String(s.title ?? ""),
      startDate: String(s.startDate ?? ""),
      endDate: String(s.endDate ?? s.startDate ?? ""),
      used: Math.max(0, Number(s.used) || 0),
      capacity: CAPACITY,
    }));
  }

  return FALLBACK_DUMMY_DEFINITIONS;
}

function formatDateForWA(d: Date): string {
  return d.toLocaleDateString("id-ID", {
    day: "numeric",
    month: "long",
    year: "numeric",
  });
}

function startOfMonth(d: Date): Date {
  return new Date(d.getFullYear(), d.getMonth(), 1);
}

function getStatusLabel(status: AvailabilityStatus): string {
  if (status === "fullyBooked") return "Penuh";
  if (status === "limited") return "Terbatas";
  return "Tersedia";
}

function getStatusDotClass(status: AvailabilityStatus): string {
  if (status === "fullyBooked") return "bg-purple-600";
  if (status === "limited") return "bg-sky-400";
  return "bg-emerald-500";
}

/* ================= COMPONENT ================= */

export default function EventAvailability() {
  const todayStr = useMemo(() => resolveTodayYYYYMMDD(), []);
  const today = useMemo(() => parseYYYYMMDD(todayStr), [todayStr]);
  const startMonth = useMemo(() => startOfMonth(today), [today]);
  const endMonth = useMemo(
    () => addMonthsNormalized(startMonth, MONTHS_AHEAD),
    [startMonth]
  );

  const [selectedDate, setSelectedDate] = useState<Date | undefined>();
  const [page, setPage] = useState(1);
  const [currentMonth, setCurrentMonth] = useState<Date>(() =>
    startOfMonth(parseYYYYMMDD(resolveTodayYYYYMMDD()))
  );
  const [showSelectDateModal, setShowSelectDateModal] = useState(false);

  const rawDefinitions = useMemo(() => resolveRawDefinitions(), []);

  /* ---------- maps & upcoming events (same single source) ---------- */

  const dateMap = useMemo(
    () => buildUpcomingDateMap(rawDefinitions, todayStr, CAPACITY),
    [rawDefinitions, todayStr]
  );

  const { fullyBookedDates, limitedDates } = useMemo(() => {
    const fullyBooked: Date[] = [];
    const limited: Date[] = [];

    dateMap.forEach((e) => {
      if (e.date < todayStr) return;

      const status = getStatus(e);
      const date = parseYYYYMMDD(e.date);

      if (status === "fullyBooked") fullyBooked.push(date);
      else if (status === "limited") limited.push(date);
    });

    return { fullyBookedDates: fullyBooked, limitedDates: limited };
  }, [dateMap, todayStr]);

  const canGoPrevMonth =
    yearMonthIndex(currentMonth) > yearMonthIndex(startMonth);
  const canGoNextMonth =
    yearMonthIndex(currentMonth) < yearMonthIndex(endMonth);

  const goPrevMonth = () => {
    setCurrentMonth((m) => clampMonth(addMonthsNormalized(m, -1), startMonth, endMonth));
  };
  const goNextMonth = () => {
    setCurrentMonth((m) => clampMonth(addMonthsNormalized(m, 1), startMonth, endMonth));
  };

  const handleMonthChange = (nextMonthIndex: number) => {
    setCurrentMonth((m) =>
      clampMonth(new Date(m.getFullYear(), nextMonthIndex, 1), startMonth, endMonth)
    );
  };

  const handleYearChange = (nextYear: number) => {
    setCurrentMonth((m) =>
      clampMonth(new Date(nextYear, m.getMonth(), 1), startMonth, endMonth)
    );
  };

  const availableYears = useMemo(() => {
    const years: number[] = [];
    for (let y = startMonth.getFullYear(); y <= endMonth.getFullYear(); y++) {
      years.push(y);
    }
    return years;
  }, [startMonth, endMonth]);

  const isMonthOptionDisabled = useCallback(
    (monthIdx: number): boolean => {
      const candidate = yearMonthIndex(
        new Date(currentMonth.getFullYear(), monthIdx, 1)
      );
      return (
        candidate < yearMonthIndex(startMonth) ||
        candidate > yearMonthIndex(endMonth)
      );
    },
    [currentMonth, startMonth, endMonth]
  );

  /* ---------- sidebar: satu baris per event (hanya mendatang & berlangsung) ---------- */

  const eventDisplayList = useMemo(
    () => buildEventDisplayList(rawDefinitions, dateMap, todayStr),
    [rawDefinitions, dateMap, todayStr]
  );

  const totalPages = Math.ceil(eventDisplayList.length / ITEMS_PER_PAGE);
  const safePage = totalPages > 0 ? Math.min(page, totalPages) : 1;

  const paginatedEvents = useMemo(() => {
    const start = (safePage - 1) * ITEMS_PER_PAGE;
    return eventDisplayList.slice(start, start + ITEMS_PER_PAGE);
  }, [safePage, eventDisplayList]);

  /* ---------- WA link ---------- */

  const waHref = useMemo(() => {
    const text = selectedDate
      ? `Hai Photomate 👋 saya ingin cek ketersediaan photobooth untuk tanggal ${formatDateForWA(selectedDate)}`
      : "Hai Photomate 👋 saya ingin cek ketersediaan photobooth dan booking jadwal.";

    return `https://wa.me/${WA_NUMBER}?text=${encodeURIComponent(text)}`;
  }, [selectedDate]);

  const selectedDateData = selectedDate
    ? dateMap.get(toYYYYMMDD(selectedDate)) ?? {
        date: toYYYYMMDD(selectedDate),
        used: 0,
        capacity: CAPACITY,
      }
    : null;

  const selectedStatus = selectedDateData ? getStatus(selectedDateData) : null;

  /* ---------- custom day button ---------- */

  const DayButtonWithInfo = useCallback(
    (props: any) => {
      const { day, modifiers, children, className, ...rest } = props;

      const isPastOrHidden = Boolean(modifiers.outside || modifiers.disabled) || day.isoDate < todayStr;
      const eventData = !isPastOrHidden ? dateMap.get(day.isoDate) : undefined;
      const status = eventData ? getStatus(eventData) : null;

      const label = isPastOrHidden
        ? null
        : status
        ? getStatusLabel(status)
        : "Tersedia";

      const labelColor =
        status === "fullyBooked"
          ? "text-purple-600"
          : status === "limited"
          ? "text-sky-600"
          : status === "available"
          ? "text-emerald-600"
          : "text-gray-400";

      return (
        <button type="button" className={`${className} group`} {...rest}>
          <span className="block text-sm font-semibold tabular-nums">
            {children}
          </span>

          {label && (
            <span
              className={`mt-1 block text-[11px] font-medium opacity-80 group-hover:opacity-100 ${labelColor}`}
            >
              {label}
            </span>
          )}
        </button>
      );
    },
    [dateMap, todayStr]
  );

  /* ================= RENDER ================= */

  return (
    <div className="min-h-screen bg-stone-50">
      <Navbar />

      <main className="pt-12 pb-16">
        <section className="w-full py-20">
          <div className="max-w-7xl mx-auto px-4 lg:px-8">
            <div className="grid grid-cols-12 gap-8 max-w-5xl mx-auto xl:max-w-full">
              
              {/* ================= LEFT ================= */}
              <div className="col-span-12 xl:col-span-5">
                <h2 className="text-3xl font-bold text-gray-900 mb-2">
                  Cek Ketersediaan Tanggal
                </h2>

                <p className="text-gray-600 mb-8">
                  Maksimal {CAPACITY} device per hari.
                </p>

                {/* Event list */}
                <div className="flex flex-col gap-4">
                  {paginatedEvents.length === 0 ? (
                    <div className="p-6 rounded-xl bg-white shadow-sm border border-gray-100 text-center">
                      <p className="text-base font-semibold text-gray-900">
                        Belum ada jadwal event mendatang
                      </p>
                      <p className="mt-1 text-sm text-gray-500">
                        Semua tanggal mendatang saat ini masih tersedia untuk booking (maksimal {CAPACITY} device per hari).
                      </p>
                    </div>
                  ) : (
                    paginatedEvents.map((item) => (
                      <div
                        key={item.id}
                        className="p-5 rounded-xl bg-white shadow-sm border border-gray-100 hover:shadow-md transition"
                      >
                        <div className="flex items-center gap-2 mb-2">
                          <span
                            className={`w-2.5 h-2.5 rounded-full ${getStatusDotClass(item.status)}`}
                          />
                          <p className="text-sm font-medium text-gray-900">
                            {item.dateLabel}
                          </p>
                        </div>

                        <h6 className="text-lg font-semibold text-gray-900">
                          {item.title}
                        </h6>

                        <p className="text-sm text-gray-600">
                          {item.used}/{item.capacity} device terpakai
                        </p>
                      </div>
                    ))
                  )}
                </div>

                {/* Pagination */}
                {totalPages > 1 && (
                  <div className="flex items-center justify-between mt-6">
                    <button
                      type="button"
                      onClick={() => setPage((p) => Math.max(1, p - 1))}
                      disabled={safePage === 1}
                      className="px-4 py-2 rounded-lg border border-gray-200 text-sm disabled:opacity-40 hover:bg-gray-50"
                    >
                      ← Prev
                    </button>

                    <span className="text-sm text-gray-500">
                      Halaman {safePage} / {totalPages}
                    </span>

                    <button
                      type="button"
                      onClick={() =>
                        setPage((p) => Math.min(totalPages, p + 1))
                      }
                      disabled={safePage === totalPages}
                      className="px-4 py-2 rounded-lg border border-gray-200 text-sm disabled:opacity-40 hover:bg-gray-50"
                    >
                      Next →
                    </button>
                  </div>
                )}

                {/* CTA: hanya bisa booking setelah pilih tanggal */}
                {selectedDate ? (
                  <a
                    href={waHref}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="mt-8 flex items-center justify-center gap-2 w-full py-4 rounded-2xl bg-primary text-white font-semibold shadow-lg hover:shadow-xl hover:bg-primary-dark transition"
                  >
                    <svg className="w-5 h-5 shrink-0" fill="currentColor" viewBox="0 0 24 24" aria-hidden>
                      <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z" />
                    </svg>
                    Booking tanggal ini via WhatsApp
                  </a>
                ) : (
                  <button
                    type="button"
                    onClick={() => setShowSelectDateModal(true)}
                    className="mt-8 flex items-center justify-center gap-2 w-full py-4 rounded-2xl bg-gray-300 text-gray-600 font-semibold cursor-pointer hover:bg-gray-400 transition"
                  >
                    <svg className="w-5 h-5 shrink-0" fill="currentColor" viewBox="0 0 24 24" aria-hidden>
                      <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z" />
                    </svg>
                    Booking via WhatsApp
                  </button>
                )}
              </div>

              {/* ================= RIGHT ================= */}
              <div className="col-span-12 xl:col-span-7 bg-white rounded-2xl border border-gray-200 shadow-sm p-6 sm:p-8">
                {selectedDate && selectedStatus && selectedDateData && (
                  <p className="text-sm text-gray-600 mb-5">
                    Tanggal {formatDateForWA(selectedDate)}:{" "}
                    <span className="font-semibold text-primary">
                      {getStatusLabel(selectedStatus)}
                    </span>{" "}
                    <span className="text-gray-500">
                      ({selectedDateData.used}/{selectedDateData.capacity} device terpakai)
                    </span>
                  </p>
                )}

                {/* Navigasi bulan & tahun */}
                <div className="flex flex-wrap items-center justify-between gap-2 mb-5 p-3 rounded-xl bg-gray-50 border border-gray-100">
                  <button
                    type="button"
                    onClick={goPrevMonth}
                    disabled={!canGoPrevMonth}
                    className="flex items-center gap-2 px-3 py-2 sm:px-4 sm:py-2.5 rounded-lg font-medium text-gray-700 bg-white border border-gray-200 shadow-sm hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed disabled:hover:bg-white transition-colors"
                    aria-label="Bulan sebelumnya"
                  >
                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden>
                      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                    </svg>
                    <span className="hidden sm:inline">Bulan sebelumnya</span>
                  </button>

                  <div className="flex items-center gap-2">
                    <select
                      aria-label="Pilih bulan"
                      value={currentMonth.getMonth()}
                      onChange={(e) => handleMonthChange(Number(e.target.value))}
                      className="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm focus:border-primary focus:outline-none"
                    >
                      {MONTH_NAMES_ID.map((monthName, idx) => (
                        <option
                          key={monthName}
                          value={idx}
                          disabled={isMonthOptionDisabled(idx)}
                        >
                          {monthName}
                        </option>
                      ))}
                    </select>

                    <select
                      aria-label="Pilih tahun"
                      value={currentMonth.getFullYear()}
                      onChange={(e) => handleYearChange(Number(e.target.value))}
                      className="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm focus:border-primary focus:outline-none"
                    >
                      {availableYears.map((y) => (
                        <option key={y} value={y}>
                          {y}
                        </option>
                      ))}
                    </select>
                  </div>

                  <button
                    type="button"
                    onClick={goNextMonth}
                    disabled={!canGoNextMonth}
                    className="flex items-center gap-2 px-3 py-2 sm:px-4 sm:py-2.5 rounded-lg font-medium text-gray-700 bg-white border border-gray-200 shadow-sm hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed disabled:hover:bg-white transition-colors"
                    aria-label="Bulan berikutnya"
                  >
                    <span className="hidden sm:inline">Bulan berikutnya</span>
                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden>
                      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
                    </svg>
                  </button>
                </div>

                <div className="event-availability-calendar w-full min-w-0">
                  <DayPicker
                    mode="single"
                    selected={selectedDate}
                    onSelect={setSelectedDate}
                    today={today}
                    disabled={{ before: today }}
                    month={currentMonth}
                    onMonthChange={(m) =>
                      setCurrentMonth(clampMonth(startOfMonth(m), startMonth, endMonth))
                    }
                    startMonth={startMonth}
                    endMonth={endMonth}
                    hideNavigation
                    modifiers={{
                      fullyBooked: fullyBookedDates,
                      limited: limitedDates,
                    }}
                    modifiersClassNames={{
                      fullyBooked: "rdp-fully-booked",
                      limited: "rdp-limited",
                    }}
                    components={{ DayButton: DayButtonWithInfo }}
                    className="p-2 w-full"
                    classNames={{
                      root: "w-full max-w-full",
                      months: "w-full max-w-full",
                      month: "w-full max-w-full",
                      month_grid: "w-full max-w-full table-fixed",
                      month_caption: "mb-4",
                      caption_label: "sr-only",
                      weekdays: "grid grid-cols-7 bg-gray-50 w-full",
                      weekday:
                        "py-3 text-center text-xs font-semibold text-gray-500",
                      week: "grid grid-cols-7 w-full",
                      day: "border border-gray-100 p-1",
                      day_button:
                        "w-full min-h-[4.5rem] flex flex-col items-center justify-center rounded-xl hover:bg-primary/10 transition",
                      selected: "!bg-primary !text-white",
                      today: "ring-2 ring-primary/40 ring-inset",
                    }}
                  />
                </div>
              </div>
            </div>
          </div>
        </section>

        <p className="text-center text-sm text-gray-500 pb-8">
          <Link to="/" className="text-primary hover:underline font-medium">
            ← Kembali ke beranda
          </Link>
        </p>

        {/* Modal: pilih tanggal dulu */}
        {showSelectDateModal && (
          <div
            className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50 backdrop-blur-sm"
            onClick={() => setShowSelectDateModal(false)}
            role="presentation"
          >
            <div
              className="relative w-full max-w-sm rounded-2xl bg-white shadow-xl p-6 text-center"
              onClick={(e) => e.stopPropagation()}
              role="dialog"
              aria-modal="true"
              aria-labelledby="select-date-modal-title"
              aria-describedby="select-date-modal-desc"
            >
              <div className="mx-auto mb-4 flex size-14 items-center justify-center rounded-full bg-amber-100">
                <svg
                  className="size-7 text-amber-600"
                  fill="none"
                  stroke="currentColor"
                  viewBox="0 0 24 24"
                  aria-hidden
                >
                  <path
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    strokeWidth={2}
                    d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"
                  />
                </svg>
              </div>
              <h3
                id="select-date-modal-title"
                className="text-xl font-bold text-gray-900 mb-2"
              >
                Pilih tanggal terlebih dahulu
              </h3>
              <p
                id="select-date-modal-desc"
                className="text-gray-600 text-sm mb-6"
              >
                Silakan pilih tanggal di kalender untuk melanjutkan booking via WhatsApp.
              </p>
              <button
                type="button"
                onClick={() => setShowSelectDateModal(false)}
                className="w-full py-3 px-4 rounded-xl bg-primary text-white font-semibold hover:bg-primary-dark transition-colors"
              >
                Mengerti
              </button>
            </div>
          </div>
        )}
      </main>
    </div>
  );
}
