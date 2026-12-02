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

/** NTB mapping check workbook: problem accounts for the last 7 days and MTD. $report is NtbMappingService::build(). */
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
            new NtbMappingSheet('Last 7 Days', "Problem accounts opened {$fmt($r['weekStart'])} – {$fmt($r['asOf'])}", $r['week'],
                "{$r['totals']['week']['problems']} of {$r['totals']['week']['opened']} accounts opened have at least one issue"),
            new NtbMappingSheet('Month to Date', "Problem accounts opened {$fmt($r['mtdStart'])} – {$fmt($r['asOf'])}", $r['mtd'],
                "{$r['totals']['mtd']['problems']} of {$r['totals']['mtd']['opened']} accounts opened have at least one issue"),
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
