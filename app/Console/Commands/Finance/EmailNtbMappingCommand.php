<?php

declare(strict_types=1);

namespace App\Console\Commands\Finance;

use App\Exports\Finance\NtbMappingWorkbookExport;
use App\Mail\NtbMappingReportMail;
use App\Services\Reports\NtbMappingService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;

class EmailNtbMappingCommand extends Command
{
    protected $signature = 'reports:email-ntb-mapping
        {date? : As-at date YYYY-MM-DD (defaults to yesterday — accounts sync overnight, so today has none yet)}
        {--to= : Override TO recipients (comma/semicolon/space separated)}
        {--cc= : Override CC recipients (comma/semicolon/space separated)}
        {--top=40 : Problem accounts (last 7 days) to list in the email body}
        {--dry-run : Print the numbers to the console instead of sending}
    ';

    protected $description = 'Email new accounts (last 7 days + MTD) whose RM or segment mapping is missing or wrong, with an Excel attachment.';

    public function handle(NtbMappingService $service): int
    {
        $asOf   = Carbon::parse((string) ($this->argument('date') ?: today()->subDay()->toDateString()))->toDateString();
        $report = $service->build($asOf);

        if ($report['unrecognisedRmSegments'] !== []) {
            $this->warn('RM segment values not recognised (add them to reports.ntb_mapping.rm_segment_keywords): '
                . implode(', ', $report['unrecognisedRmSegments']));
        }

        if ($this->option('dry-run')) {
            $this->printReport($report);
            return self::SUCCESS;
        }

        $to = $this->parseEmails($this->option('to') ?: config('reports.ntb_mapping.to', []));
        $cc = $this->parseEmails($this->option('cc') ?: config('reports.ntb_mapping.cc', []));

        if (empty($to)) {
            $this->error('No TO recipients configured. Set reports.ntb_mapping.to or pass --to=');
            return self::FAILURE;
        }

        $mailable = new NtbMappingReportMail($report, max(1, (int) $this->option('top')));
        $mailable->attachData(
            Excel::raw(new NtbMappingWorkbookExport($report), ExcelWriter::XLSX),
            "NTB_Mapping_Check_{$asOf}.xlsx",
            ['mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );

        Mail::to($to)->cc($cc)->send($mailable);

        $this->info('NTB mapping email sent (with Excel attachment).');
        $this->line('TO: ' . implode(', ', $to));
        $this->line('CC: ' . (empty($cc) ? '(none)' : implode(', ', $cc)));
        $this->printTotals($report);

        return self::SUCCESS;
    }

    private function printTotals(array $report): void
    {
        $t = $report['totals'];
        $this->line("As at {$report['asOf']} | Last 7 days (from {$report['weekStart']}): {$t['week']['problems']} of {$t['week']['opened']} with problems"
            . " | MTD (from {$report['mtdStart']}): {$t['mtd']['problems']} of {$t['mtd']['opened']} with problems");
    }

    private function printReport(array $report): void
    {
        $this->printTotals($report);
        $this->newLine();

        foreach (['week' => 'Branch compliance, last 7 days', 'mtd' => 'Branch compliance, MTD'] as $period => $title) {
            $b = $report['branches'][$period];
            $this->info($title);
            $this->table(
                ['Code', 'Branch', 'Opened', ...array_values(NtbMappingService::BRANCH_COLUMNS), 'With issues', '% Non-compliant'],
                collect([...$b['rows'], $b['total']])->map(fn ($r) => [
                    $r['code'], $r['name'], $r['opened'], ...array_values($r['counts']), $r['problems'],
                    $r['pct'] === null ? '—' : $r['pct'] . '% (' . $r['band'] . ')',
                ])->all()
            );
        }

        $this->table(
            ['Issue', 'Last 7 days', 'MTD'],
            collect(NtbMappingService::ISSUES)->map(fn ($label, $key) => [
                $label, $report['issueCounts']['week'][$key], $report['issueCounts']['mtd'][$key],
            ])->values()->all()
        );

        if ($report['week']->isNotEmpty()) {
            $this->table(
                ['Opened', 'Type', 'Customer', 'CIF', 'Account', 'Branch', 'RM', 'Issues'],
                $report['week']->map(fn ($a) => [
                    $a->date_opened, $a->customer_type, mb_strimwidth((string) $a->customer_name, 0, 30, '…'),
                    $a->cif, $a->account_no, $a->branch, $a->rm_code,
                    implode('; ', array_map(fn ($k) => NtbMappingService::ISSUES[$k], $a->issues)),
                ])->all()
            );
        }
    }

    private function parseEmails(array|string|null $input): array
    {
        $emails = is_array($input) ? $input : (preg_split('/[,\s;]+/', trim((string) $input)) ?: []);
        $emails = array_map(fn ($e) => strtolower(trim((string) $e)), $emails);

        return array_values(array_unique(array_filter($emails, fn ($e) => $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL))));
    }
}
