<?php

declare(strict_types=1);

namespace App\Exports\Finance;

use App\Services\Reports\NtbMappingService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

/**
 * NTB mapping check workbook: a branch compliance summary (last 7 days + MTD), then the problem
 * accounts for each window. $report is NtbMappingService::build().
 */
class NtbMappingWorkbookExport implements Export, WithMultipleSheets
{
    public function __construct(private readonly array $report)
    {
    }

    public function sheets(): array
    {
        $r   = $this->report;
        $fmt = fn (string $d) => Carbon::parse($d)->format('d M Y');

        return [
            new NtbBranchSummarySheet($r, [
                'week' => "Last 7 days — accounts opened {$fmt($r['weekStart'])} – {$fmt($r['asOf'])}",
                'mtd'  => "Month to date — accounts opened {$fmt($r['mtdStart'])} – {$fmt($r['asOf'])}",
            ]),
            new NtbMappingSheet('Last 7 Days', "Problem accounts opened {$fmt($r['weekStart'])} – {$fmt($r['asOf'])}", $r['week'],
                "{$r['totals']['week']['problems']} of {$r['totals']['week']['opened']} accounts opened have at least one issue"),
            new NtbMappingSheet('Month to Date', "Problem accounts opened {$fmt($r['mtdStart'])} – {$fmt($r['asOf'])}", $r['mtd'],
                "{$r['totals']['mtd']['problems']} of {$r['totals']['mtd']['opened']} accounts opened have at least one issue"),
        ];
    }
}

/**
 * Branch compliance: one table per window, worst % first, each branch row tinted by its band
 * (green / amber / red) so the badly-off branches stand out.
 *
 * Columns: A Code, B Branch, C Opened, D–I issue counts, J Accounts with issues, K % non-compliant.
 */
class NtbBranchSummarySheet implements FromArray, WithTitle, WithEvents
{
    private const BRAND = '005B82';
    private const FONT  = 'Sniglet';

    /** band => [row tint, % cell fill, % cell text] */
    private const BANDS = [
        'green' => ['F1F9E8', 'C6E9A7', '3F6212'],
        'amber' => ['FFF9E6', 'FDE68A', '92400E'],
        'red'   => ['FFF1F0', 'FCA5A5', '7F1D1D'],
    ];

    /** Row numbers filled in by array(), used for styling in AfterSheet. */
    private array $titleRows  = [];
    private array $headerRows = [];
    private array $totalRows  = [];
    private array $bandRows   = [];
    private array $emptyRows  = [];

    /** @param array<string, string> $titles window key => table title */
    public function __construct(
        private readonly array $report,
        private readonly array $titles
    ) {
    }

    public function title(): string
    {
        return 'Branch Summary';
    }

    private function lastCol(): string
    {
        return Coordinate::stringFromColumnIndex(5 + count(NtbMappingService::BRANCH_COLUMNS));
    }

    public function array(): array
    {
        $cols  = NtbMappingService::BRANCH_COLUMNS;
        $width = 5 + count($cols);
        $pad   = fn (array $r) => array_pad($r, $width, '');

        $rows = [
            $pad(['NTB Account Mapping — Branch Compliance']),
            $pad(['% Non-compliant = accounts opened with at least one issue ÷ accounts opened. '
                . 'Green under ' . NtbMappingService::GREEN_BELOW . '%, amber ' . NtbMappingService::GREEN_BELOW . '–' . NtbMappingService::AMBER_UPTO
                . '%, red over ' . NtbMappingService::AMBER_UPTO . '%. An account can fall under more than one issue column.']),
            $pad(['Other = No CIF, RM has no recognised segment, MIS code not mapped, or account segment differs from customer segment.']),
        ];

        foreach ($this->titles as $period => $title) {
            $b = $this->report['branches'][$period];

            $rows[] = $pad(['']);
            $rows[] = $pad([$title]);
            $this->titleRows[] = count($rows);

            $rows[] = ['Branch Code', 'Branch Name', 'Accounts Opened', ...array_values($cols), 'Accounts with Issues', '% Non-compliant'];
            $this->headerRows[] = count($rows);

            if ($b['total']['opened'] === 0) {
                $rows[] = $pad(['No accounts opened in this period.']);
                $this->emptyRows[] = count($rows);
                continue;
            }

            foreach ([...$b['rows'], $b['total']] as $row) {
                $isTotal = $row['code'] === 'ALL';
                $rows[]  = [
                    $isTotal ? '' : $row['code'],
                    $isTotal ? 'BANK TOTAL' : $row['name'],
                    $row['opened'],
                    ...array_map(fn ($k) => $row['counts'][$k], array_keys($cols)),
                    $row['problems'],
                    $row['pct'] === null ? '' : $row['pct'] / 100,
                ];
                $this->bandRows[count($rows)] = $row['band'];
                if ($isTotal) {
                    $this->totalRows[] = count($rows);
                }
            }
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $last  = $this->lastCol();
                $pct   = $last;                                                     // K
                $issuesLast = Coordinate::stringFromColumnIndex(4 + count(NtbMappingService::BRANCH_COLUMNS)); // J

                $sheet->setShowGridlines(false);
                $sheet->getParent()->getDefaultStyle()->getFont()->setName(self::FONT)->setBold(false);

                // Title + notes
                $sheet->mergeCells("A1:{$last}1");
                $sheet->getRowDimension(1)->setRowHeight(28);
                $sheet->getStyle("A1:{$last}1")->applyFromArray([
                    'font'      => ['size' => 15, 'color' => ['rgb' => 'FFFFFF']],
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::BRAND]],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
                ]);
                foreach ([2, 3] as $r) {
                    $sheet->mergeCells("A{$r}:{$last}{$r}");
                    $sheet->getStyle("A{$r}")->applyFromArray([
                        'font'      => ['size' => 10, 'color' => ['rgb' => '646464']],
                        'alignment' => ['indent' => 1, 'wrapText' => true, 'vertical' => Alignment::VERTICAL_CENTER],
                    ]);
                    $sheet->getRowDimension($r)->setRowHeight(28);
                }

                // Column widths: code, name, opened, 6 issues, with issues, %
                $widths = [11, 28, 11, 11, 13, 16, 11, 11, 11, 13, 14];
                foreach ($widths as $i => $w) {
                    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($w);
                }

                foreach ($this->titleRows as $r) {
                    $sheet->mergeCells("A{$r}:{$last}{$r}");
                    $sheet->getRowDimension($r)->setRowHeight(22);
                    $sheet->getStyle("A{$r}")->getFont()->setSize(13)->getColor()->setRGB(self::BRAND);
                }

                foreach ($this->headerRows as $r) {
                    $sheet->getRowDimension($r)->setRowHeight(42);
                    $sheet->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
                        'font'      => ['color' => ['rgb' => 'FFFFFF']],
                        'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::BRAND]],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    ]);
                }

                foreach ($this->emptyRows as $r) {
                    $sheet->mergeCells("A{$r}:{$last}{$r}");
                    $sheet->getStyle("A{$r}")->getFont()->getColor()->setRGB('646464');
                }

                // Data rows: tint the whole row by band, stronger fill on the % cell
                foreach ($this->bandRows as $r => $band) {
                    $isTotal = in_array($r, $this->totalRows, true);
                    [$tint, $fill, $text] = self::BANDS[$band] ?? ['FFFFFF', 'F5F5F5', '979797'];

                    $sheet->getStyle("C{$r}:{$issuesLast}{$r}")->getNumberFormat()->setFormatCode('#,##0');
                    $sheet->getStyle("{$pct}{$r}")->getNumberFormat()->setFormatCode('0.0%');
                    $sheet->getStyle("A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

                    $sheet->getStyle("A{$r}:{$last}{$r}")->applyFromArray([
                        'fill'    => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $isTotal ? 'E8F4FB' : $tint]],
                        'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E0E0E0']]],
                    ]);
                    $sheet->getStyle("{$pct}{$r}")->applyFromArray([
                        'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fill]],
                        'font'      => ['size' => 12, 'color' => ['rgb' => $text]],
                        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                    ]);

                    // Zero issue counts in grey so the real problems stand out
                    for ($c = 4; $c <= 4 + count(NtbMappingService::BRANCH_COLUMNS); $c++) {
                        $coord = Coordinate::stringFromColumnIndex($c) . $r;
                        if ((int) $sheet->getCell($coord)->getValue() === 0) {
                            $sheet->getStyle($coord)->getFont()->getColor()->setRGB('BDBDBD');
                        }
                    }

                    if ($isTotal) {
                        $sheet->getStyle("A{$r}:{$last}{$r}")->getBorders()->getTop()
                            ->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB(self::BRAND);
                        $sheet->getStyle("A{$r}:{$issuesLast}{$r}")->getFont()->setSize(12)->getColor()->setRGB(self::BRAND);
                    }
                }

                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);
            },
        ];
    }
}

class NtbMappingSheet extends DefaultValueBinder implements FromArray, WithTitle, WithEvents, WithCustomValueBinder
{
    private const HEADER_ROW = 4;
    private const BRAND      = '005B82';
    private const FONT       = 'Sniglet';

    /** [heading, width, keep-as-text] */
    private const COLUMNS = [
        ['Customer Type', 11, false],
        ['Customer Name', 34, false],
        ['CIF', 13, true],
        ['Account No', 17, true],
        ['Branch', 8, false],
        ['Opened', 12, false],
        ['Status', 8, false],
        ['Account Segment', 13, false],
        ['Customer Segment', 13, false],
        ['Subsegment', 22, false],
        ['MIS Code', 13, true],
        ['RM Code', 10, true],
        ['RM Name', 26, false],
        ['RM Segment', 16, false],
        ['RM Subsegment', 16, false],
        ['Issues', 60, false],
    ];

    public function __construct(
        private readonly string $sheetTitle,
        private readonly string $heading,
        private readonly Collection $accounts,
        private readonly string $subtitle
    ) {
    }

    public function title(): string
    {
        return $this->sheetTitle;
    }

    public function array(): array
    {
        $seg    = fn (?string $c) => NtbMappingService::SEGMENT_NAMES[$c] ?? '';
        $issues = NtbMappingService::ISSUES;

        $rows = $this->accounts->map(fn ($a) => [
            $a->customer_type,
            $a->customer_name,
            $a->cif,
            $a->account_no,
            $a->branch,
            $a->date_opened ? ExcelDate::stringToExcel($a->date_opened) : '',
            $a->record_stat,
            $seg($a->account_segment),
            $seg($a->customer_segment),
            $a->subsegment,
            $a->mis_code,
            $a->rm_code,
            $a->rm_name,
            $a->rm_segment,
            $a->rm_subsegment,
            implode('; ', array_map(fn ($k) => $issues[$k], $a->issues)),
        ])->all();

        return [
            [$this->heading],
            [$this->subtitle],
            [''],
            array_column(self::COLUMNS, 0),
            ...($rows ?: [['No problem accounts in this period.']]),
        ];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        $isText = self::COLUMNS[Coordinate::columnIndexFromString($cell->getColumn()) - 1][2] ?? false;

        if ($cell->getRow() > self::HEADER_ROW && $isText && $value !== null && $value !== '') {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet   = $event->sheet->getDelegate();
                $h       = self::HEADER_ROW;
                $last    = Coordinate::stringFromColumnIndex(count(self::COLUMNS));
                $lastRow = $sheet->getHighestRow();

                $sheet->setShowGridlines(false);
                $sheet->getParent()->getDefaultStyle()->getFont()->setName(self::FONT)->setBold(false);

                $sheet->mergeCells("A1:{$last}1");
                $sheet->mergeCells("A2:{$last}2");
                $sheet->getRowDimension(1)->setRowHeight(28);
                $sheet->getStyle("A1:{$last}1")->applyFromArray([
                    'font'      => ['size' => 15, 'color' => ['rgb' => 'FFFFFF']],
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::BRAND]],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
                ]);
                $sheet->getStyle("A2:{$last}2")->applyFromArray([
                    'font'      => ['size' => 10, 'color' => ['rgb' => '646464']],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'indent' => 1],
                ]);

                foreach (self::COLUMNS as $i => [, $width]) {
                    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth($width);
                }

                $sheet->getRowDimension($h)->setRowHeight(30);
                $sheet->getStyle("A{$h}:{$last}{$h}")->applyFromArray([
                    'font'      => ['color' => ['rgb' => 'FFFFFF']],
                    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::BRAND]],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
                ]);

                $first = $h + 1;

                if ($this->accounts->isEmpty()) {
                    $sheet->mergeCells("A{$first}:{$last}{$first}");
                    $sheet->getStyle("A{$first}")->getFont()->getColor()->setRGB('646464');
                    return;
                }

                $sheet->getStyle("F{$first}:F{$lastRow}")->getNumberFormat()->setFormatCode('dd-mmm-yy');
                $sheet->getStyle("E{$first}:G{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("P{$first}:P{$lastRow}")->getFont()->getColor()->setRGB('9A3412');

                $sheet->getStyle("A{$h}:{$last}{$lastRow}")->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('E0E0E0');

                for ($row = $first; $row <= $lastRow; $row++) {
                    if (($row - $first) % 2 === 1) {
                        $sheet->getStyle("A{$row}:{$last}{$row}")->getFill()
                            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F5F8FA');
                    }
                }

                $sheet->freezePane('C' . $first);
                $sheet->setAutoFilter("A{$h}:{$last}{$lastRow}");
                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0)
                    ->setRowsToRepeatAtTopByStartAndEnd($h, $h);
            },
        ];
    }
}
