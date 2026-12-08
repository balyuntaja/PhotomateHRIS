import assert from "node:assert/strict";
import test from "node:test";
import {
  addMonthsNormalized,
  buildEventDisplayList,
  buildUpcomingDateMap,
  CAPACITY,
  clampMonth,
  filterUpcomingDefinitions,
  getJakartaTodayYYYYMMDD,
  getStatus,
  ITEMS_PER_PAGE,
  parseYYYYMMDD,
  yearMonthIndex,
} from "../../resources/js/react/utils/eventAvailability.ts";

test("1 & 2 & 3 & 6: menyaring event sudah selesai, mempertahankan event berlangsung & berakhir hari ini, dan mengurutkan dari tanggal mulai terdekat", () => {
  const todayStr = "2026-12-08";

  const definitions = [
    {
      id: 1,
      title: "Event Agustus Lampau",
      startDate: "2026-08-01",
      endDate: "2026-08-03",
      used: 2,
      capacity: 2,
    },
    {
      id: 2,
      title: "Event Selesai Kemarin",
      startDate: "2026-12-06",
      endDate: "2026-12-07",
      used: 2,
      capacity: 2,
    },
    {
      id: 3,
      title: "Event Tahun Baru",
      startDate: "2027-01-01",
      endDate: "2027-01-02",
      used: 1,
      capacity: 2,
    },
    {
      id: 4,
      title: "Event Sedang Berlangsung",
      startDate: "2026-12-06",
      endDate: "2026-12-10",
      used: 1,
      capacity: 2,
    },
    {
      id: 5,
      title: "Event Selesai Tepat Hari Ini",
      startDate: "2026-12-08",
      endDate: "2026-12-08",
      used: 1,
      capacity: 2,
    },
    {
      id: 6,
      title: "Event Mendatang Dekat",
      startDate: "2026-12-12",
      endDate: "2026-12-12",
      used: 1,
      capacity: 2,
    },
  ];

  const upcoming = filterUpcomingDefinitions(definitions, todayStr);
  assert.deepEqual(
    upcoming.map((d) => d.title),
    [
      "Event Sedang Berlangsung",
      "Event Selesai Tepat Hari Ini",
      "Event Mendatang Dekat",
      "Event Tahun Baru",
    ]
  );

  const dateMap = buildUpcomingDateMap(definitions, todayStr, CAPACITY);
  const displayList = buildEventDisplayList(definitions, dateMap, todayStr);

  // Event multi-hari tetap 1 baris (tidak dipecah per hari)
  assert.equal(displayList.length, 4);
  assert.equal(displayList[0].title, "Event Sedang Berlangsung");
  assert.match(displayList[0].dateLabel, /6 Des 2026.*10 Des 2026/);

  // Pagination tetap 3 item per halaman setelah filter
  const totalPages = Math.ceil(displayList.length / ITEMS_PER_PAGE);
  assert.equal(totalPages, 2);
  assert.equal(displayList.slice(0, ITEMS_PER_PAGE).length, 3);
  assert.equal(displayList.slice(ITEMS_PER_PAGE, ITEMS_PER_PAGE * 2).length, 1);

  // Event masa lalu tidak mengurangi kapasitas tanggal mendatang
  assert.equal(dateMap.has("2026-08-01"), false);
  assert.equal(dateMap.has("2026-12-07"), false);
});

test("4 & 5: perhitungan kapasitas rentang multi-hari dan dua event di tanggal sama (contoh 8-10 Des & 9 Des)", () => {
  const todayStr = "2026-12-08";

  const definitions = [
    // Event lampau selesai 7 Des tidak boleh memengaruhi 8 Des ke depan
    {
      id: 99,
      title: "Event Lampau",
      startDate: "2026-12-05",
      endDate: "2026-12-07",
      used: 2,
      capacity: 2,
    },
    {
      id: 10,
      title: "Event A",
      startDate: "2026-12-08",
      endDate: "2026-12-10",
      used: 1,
      capacity: 2,
    },
    {
      id: 11,
      title: "Event B",
      startDate: "2026-12-09",
      endDate: "2026-12-09",
      used: 1,
      capacity: 2,
    },
  ];

  const dateMap = buildUpcomingDateMap(definitions, todayStr, CAPACITY);

  // 8 Desember: 1/2 terpakai -> limited (Terbatas)
  const dec8 = dateMap.get("2026-12-08");
  assert.ok(dec8);
  assert.equal(dec8.used, 1);
  assert.equal(dec8.capacity, 2);
  assert.equal(getStatus(dec8), "limited");

  // 9 Desember: 2/2 terpakai -> fullyBooked (Penuh)
  const dec9 = dateMap.get("2026-12-09");
  assert.ok(dec9);
  assert.equal(dec9.used, 2);
  assert.equal(dec9.capacity, 2);
  assert.equal(getStatus(dec9), "fullyBooked");

  // 10 Desember: 1/2 terpakai -> limited (Terbatas)
  const dec10 = dateMap.get("2026-12-10");
  assert.ok(dec10);
  assert.equal(dec10.used, 1);
  assert.equal(dec10.capacity, 2);
  assert.equal(getStatus(dec10), "limited");

  // 11 Desember: tidak dihitung -> available (Tersedia)
  assert.equal(dateMap.get("2026-12-11"), undefined);

  // Daftar event menampilkan masing-masing 1 card dengan status akurat
  const displayList = buildEventDisplayList(definitions, dateMap, todayStr);
  assert.equal(displayList.length, 2);
  assert.equal(displayList[0].title, "Event A");
  assert.equal(displayList[0].used, 1);
  assert.equal(displayList[0].status, "fullyBooked"); // karena 9 Des penuh
  assert.equal(displayList[1].title, "Event B");
  assert.equal(displayList[1].used, 1);
  assert.equal(displayList[1].status, "fullyBooked");
});

test("7: perpindahan bulan dan tahun kalender serta resolusi tanggal hari ini di Asia/Jakarta", () => {
  // 2026-12-08 18:30 UTC adalah 2026-12-09 01:30 WIB
  const utcDate = new Date("2026-12-08T18:30:00Z");
  assert.equal(getJakartaTodayYYYYMMDD(utcDate), "2026-12-09");

  const startMonth = new Date(2026, 11, 1); // Desember 2026
  const endMonth = addMonthsNormalized(startMonth, 24); // Desember 2028

  // Pindah ke bulan berikutnya lintas tahun: Desember 2026 -> Januari 2027
  const jan2027 = addMonthsNormalized(startMonth, 1);
  assert.equal(jan2027.getFullYear(), 2027);
  assert.equal(jan2027.getMonth(), 0);
  assert.ok(yearMonthIndex(jan2027) > yearMonthIndex(startMonth));

  // Kembali ke bulan sebelumnya lintas tahun: Januari 2027 -> Desember 2026
  const backDec2026 = addMonthsNormalized(jan2027, -1);
  assert.equal(backDec2026.getFullYear(), 2026);
  assert.equal(backDec2026.getMonth(), 11);

  // Clamping mencegah berpindah ke bulan sebelum startMonth atau sesudah endMonth
  const clampedPast = clampMonth(new Date(2026, 10, 1), startMonth, endMonth);
  assert.equal(clampedPast.getFullYear(), 2026);
  assert.equal(clampedPast.getMonth(), 11);

  const clampedFuture = clampMonth(new Date(2029, 2, 1), startMonth, endMonth);
  assert.equal(clampedFuture.getFullYear(), 2028);
  assert.equal(clampedFuture.getMonth(), 11);

  // parseYYYYMMDD mempertahankan tanggal lokal tepat
  const parsed = parseYYYYMMDD("2026-12-09");
  assert.equal(parsed.getFullYear(), 2026);
  assert.equal(parsed.getMonth(), 11);
  assert.equal(parsed.getDate(), 9);
});
