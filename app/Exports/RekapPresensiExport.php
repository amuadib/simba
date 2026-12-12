<?php

namespace App\Exports;

use App\Models\Jurnal;
use App\Models\Presensi;
use App\Models\Pembelajaran;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\{
    FromCollection,
    WithHeadings,
    WithMapping,
    ShouldAutoSize
};

class RekapPresensiExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize
{
    protected $pembelajaranId;
    protected $bulan;
    protected $periode;
    protected $tanggalAwal;
    protected $tanggalAkhir;
    protected $dates;
    protected $presensiGrouped;

    public function __construct($pembelajaranId, $bulan = null, $periode = 'bulan', $tanggalAwal = null, $tanggalAkhir = null)
    {
        $this->pembelajaranId = $pembelajaranId;
        $this->bulan = $bulan ?? date('Y-m');
        $this->periode = $periode ?? 'bulan';
        $this->tanggalAwal = $tanggalAwal;
        $this->tanggalAkhir = $tanggalAkhir;

        $this->dates = $this->resolveDates();
    }

    protected function resolveDates()
    {
        if ($this->periode === 'tahun_ajaran') {
            $presensiDates = Presensi::where('pembelajaran_id', $this->pembelajaranId)
                ->pluck('tanggal')
                ->map(fn($t) => Carbon::parse($t)->format('Y-m-d'));

            $jurnalDates = Jurnal::where('pembelajaran_id', $this->pembelajaranId)
                ->pluck('tanggal')
                ->map(fn($t) => Carbon::parse($t)->format('Y-m-d'));

            return $presensiDates->merge($jurnalDates)->unique()->sort()->values();
        }

        if ($this->periode === 'tanggal' && $this->tanggalAwal && $this->tanggalAkhir) {
            $start = Carbon::parse($this->tanggalAwal)->format('Y-m-d');
            $end = Carbon::parse($this->tanggalAkhir)->format('Y-m-d');
            $diffDays = Carbon::parse($start)->diffInDays(Carbon::parse($end));

            if ($diffDays <= 62) {
                $dates = collect();
                $period = new \DatePeriod(new \DateTime($start), new \DateInterval('P1D'), (new \DateTime($end))->modify('+1 day'));
                foreach ($period as $d) {
                    $dates->push($d->format('Y-m-d'));
                }
                return $dates;
            }

            $presensiDates = Presensi::where('pembelajaran_id', $this->pembelajaranId)
                ->whereBetween('tanggal', [$start, $end])
                ->pluck('tanggal')
                ->map(fn($t) => Carbon::parse($t)->format('Y-m-d'));

            $jurnalDates = Jurnal::where('pembelajaran_id', $this->pembelajaranId)
                ->whereBetween('tanggal', [$start, $end])
                ->pluck('tanggal')
                ->map(fn($t) => Carbon::parse($t)->format('Y-m-d'));

            return $presensiDates->merge($jurnalDates)->unique()->sort()->values();
        }

        // Default: bulanan
        $start = "{$this->bulan}-01";
        $daysInMonth = (int) date('t', strtotime($start));
        return collect(range(1, $daysInMonth))
            ->map(fn($d) => date(sprintf('%s-%02d', $this->bulan, $d)));
    }

    public function collection()
    {
        $pembelajaran = Pembelajaran::with(['anggota' => function ($q) {
            $q->whereHas('siswa', fn($sq) => $sq->where('status', 1))
              ->with('siswa');
        }])->findOrFail($this->pembelajaranId);

        $members = $pembelajaran->anggota
            ->filter(fn($a) => $a->siswa !== null)
            ->sortBy(fn($a) => $a->siswa->nama ?? '', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $presensiQuery = Presensi::where('pembelajaran_id', $this->pembelajaranId);
        if ($this->periode === 'bulan') {
            $presensiQuery->whereMonth('tanggal', substr($this->bulan, 5, 2))
                ->whereYear('tanggal', substr($this->bulan, 0, 4));
        } elseif ($this->periode === 'tanggal' && $this->tanggalAwal && $this->tanggalAkhir) {
            $presensiQuery->whereBetween('tanggal', [$this->tanggalAwal, $this->tanggalAkhir]);
        }

        $presensi = $presensiQuery->get()
            ->map(function ($item) {
                $item->tanggal_key = Carbon::parse($item->tanggal)->format('Y-m-d');
                return $item;
            })
            ->groupBy('siswa_id');

        return $members->map(function ($anggota, $index) use ($presensi) {
            $siswaId = $anggota->siswa->id;
            $siswaPresensi = $presensi->get($siswaId, collect());

            $row = [
                'no' => $index + 1,
                'nama' => $anggota->siswa->nama,
            ];

            $countH = 0;
            $countI = 0;
            $countS = 0;
            $countA = 0;

            foreach ($this->dates as $tanggal) {
                $status = $siswaPresensi->firstWhere('tanggal_key', $tanggal)->status ?? '-';

                $row[$tanggal] = $status;

                switch ($status) {
                    case 'H':
                        $countH++;
                        break;
                    case 'I':
                        $countI++;
                        break;
                    case 'S':
                        $countS++;
                        break;
                    case 'A':
                        $countA++;
                        break;
                }
            }

            return array_merge($row, [
                'H' => $countH,
                'I' => $countI,
                'S' => $countS,
                'A' => $countA,
            ]);
        });
    }

    public function headings(): array
    {
        $dateHeadings = $this->dates->map(function ($date) {
            return $this->periode === 'bulan'
                ? Carbon::parse($date)->format('d')
                : Carbon::parse($date)->format('d/m/Y');
        })->toArray();

        return array_merge(
            ['No', 'Nama'],
            $dateHeadings,
            ['H', 'I', 'S', 'A']
        );
    }

    public function map($row): array
    {
        return array_values($row);
    }
}
