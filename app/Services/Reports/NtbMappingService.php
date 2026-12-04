<?php

declare(strict_types=1);

namespace App\Services\Reports;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Newly opened accounts whose RM or segment mapping is wrong or missing
 * (reports:email-ntb-mapping).
 *
 * Two windows, both ending $asOf: the last 7 days, and month to date. Each account opened
 * in either window is checked against its RM (acc_ofcr → relationship_managers) and its MIS
 * code (etibiseg2 → sub_segment_mappings), and against the customer's segment (CifSegment,
 * so the manual CIF overrides apply). Only accounts with at least one issue are returned.
 */
final class NtbMappingService
{
    public const ISSUES = [
        'no_cif'           => 'No CIF',
        'no_rm'            => 'No RM code',
        'rm_unknown'       => 'RM code not in RM list',
        'rm_no_segment'    => 'RM has no recognised segment',
        'rm_mismatch'      => 'RM segment differs from customer segment',
        'no_mis'           => 'No MIS code',
        'mis_unmapped'     => 'MIS code not mapped',
        'no_segment'       => 'No segment',
        'account_mismatch' => 'Account segment differs from customer segment',
    ];

    /**
     * Columns of the branch compliance table (key => heading). 'other' counts accounts with any
     * issue not listed separately (No CIF, RM has no recognised segment, MIS code not mapped,
     * account segment differs). An account can appear in several columns, but it counts once
     * towards 'problems' and the % non-compliant.
     */
    public const BRANCH_COLUMNS = [
        'no_rm'       => 'No RM code',
        'rm_unknown'  => 'RM code not in RM list',
        'rm_mismatch' => 'RM segment differs from customer segment',
        'no_mis'      => 'No MIS code',
        'no_segment'  => 'No segment',
        'other'       => 'Other',
    ];

    /** % non-compliant bands: below GREEN_BELOW is green, up to AMBER_UPTO is amber, above is red. */
    public const GREEN_BELOW = 10;
    public const AMBER_UPTO  = 30;

    public const SEGMENT_NAMES = [
        'CB' => 'Corporate',
        'CM' => 'Commercial',
        'CS' => 'Consumer',
        'OT' => 'Other',
    ];

    /**
     * @return array{
     *     asOf: string, weekStart: string, mtdStart: string,
     *     totals: array{week: array{opened: int, problems: int}, mtd: array{opened: int, problems: int}},
     *     issueCounts: array{week: array<string, int>, mtd: array<string, int>},
     *     branches: array{week: array{rows: array, total: array}, mtd: array{rows: array, total: array}},
     *     week: Collection, mtd: Collection,
     *     unrecognisedRmSegments: array<int, string>
     * }
     */
    public function build(string $asOf): array
    {
        $asOfDate  = Carbon::parse($asOf)->startOfDay();
        $weekStart = $asOfDate->copy()->subDays(6)->toDateString();   // rolling 7 days, so no day is ever skipped between runs
        $mtdStart  = $asOfDate->copy()->startOfMonth()->toDateString();
        $asOf      = $asOfDate->toDateString();
        $from      = min($weekStart, $mtdStart);

        $keywords  = config('reports.ntb_mapping.rm_segment_keywords', []);
        $overrides = WeeklySegmentReportService::CIF_SEGMENT_OVERRIDES;

        $unrecognised = [];

        $accounts = $this->fetch($from, $asOf)->map(function ($a) use ($from, $keywords, $overrides, &$unrecognised) {
            $a->account_segment = $this->accountSegment($a->sm_business, $a->mis_code);
            $a->rm_segment_code = $this->rmSegment($a->rm_segment, $keywords);
            $a->customer_type   = $a->cif === null ? 'No CIF' : ($a->first_opened >= $from ? 'NTB' : 'Existing');

            if ($a->rm_id !== null && $a->rm_segment_code === null && trim((string) $a->rm_segment) !== '') {
                $unrecognised[trim((string) $a->rm_segment)] = true;
            }

            $a->issues = $this->issues($a, isset($overrides[$a->cif]));

            return $a;
        });

        $week = $accounts->filter(fn ($a) => $a->date_opened >= $weekStart)->values();
        $mtd  = $accounts->filter(fn ($a) => $a->date_opened >= $mtdStart)->values();

        $weekProblems = $week->filter(fn ($a) => $a->issues !== [])->values();
        $mtdProblems  = $mtd->filter(fn ($a) => $a->issues !== [])->values();

        $countIssues = function (Collection $rows): array {
            $counts = array_fill_keys(array_keys(self::ISSUES), 0);
            foreach ($rows as $r) {
                foreach ($r->issues as $key) {
                    $counts[$key]++;
                }
            }
            return $counts;
        };

        $sort = fn (Collection $rows) => $rows
            ->sortBy([['date_opened', 'desc'], ['branch', 'asc'], ['customer_name', 'asc']])
            ->values();

        return [
            'asOf'      => $asOf,
            'weekStart' => $weekStart,
            'mtdStart'  => $mtdStart,
            'totals'    => [
                'week' => ['opened' => $week->count(), 'problems' => $weekProblems->count()],
                'mtd'  => ['opened' => $mtd->count(),  'problems' => $mtdProblems->count()],
            ],
            'issueCounts' => [
                'week' => $countIssues($weekProblems),
                'mtd'  => $countIssues($mtdProblems),
            ],
            'branches' => [
                'week' => $this->byBranch($week),
                'mtd'  => $this->byBranch($mtd),
            ],
            'week' => $sort($weekProblems),
            'mtd'  => $sort($mtdProblems),
            'unrecognisedRmSegments' => array_keys($unrecognised),
        ];
    }

    /** 'green' | 'amber' | 'red' for a % non-compliant (null when nothing was opened). */
    public static function band(?float $pct): ?string
    {
        return match (true) {
            $pct === null                => null,
            $pct < self::GREEN_BELOW     => 'green',
            $pct <= self::AMBER_UPTO     => 'amber',
            default                      => 'red',
        };
    }

    /**
     * One row per branch for the accounts opened in a window, worst % first, plus a bank total.
     *
     * @return array{rows: array<int, array>, total: array}
     */
    private function byBranch(Collection $accounts): array
    {
        $listed = array_diff(array_keys(self::BRANCH_COLUMNS), ['other']);

        $row = function (string $code, string $name, Collection $group) use ($listed): array {
            $counts = array_fill_keys(array_keys(self::BRANCH_COLUMNS), 0);

            foreach ($group as $a) {
                foreach ($listed as $key) {
                    if (in_array($key, $a->issues, true)) {
                        $counts[$key]++;
                    }
                }
                if (array_diff($a->issues, $listed) !== []) {
                    $counts['other']++;
                }
            }

            $opened   = $group->count();
            $problems = $group->filter(fn ($a) => $a->issues !== [])->count();
            $pct      = $opened > 0 ? round($problems / $opened * 100, 1) : null;

            return [
                'code'     => $code,
                'name'     => $name,
                'opened'   => $opened,
                'counts'   => $counts,
                'problems' => $problems,
                'pct'      => $pct,
                'band'     => self::band($pct),
            ];
        };

        $rows = $accounts
            ->groupBy(fn ($a) => BranchNames::code($a->branch))
            ->map(fn (Collection $group, $code) => $row((string) $code, BranchNames::name((string) $code), $group))
            ->sortBy([['pct', 'desc'], ['opened', 'desc'], ['code', 'asc']])
            ->values()
            ->all();

        return [
            'rows'  => $rows,
            'total' => $row('ALL', 'Bank total', $accounts),
        ];
    }

    /** Every account opened between $from and $to (inclusive), with its RM, mapping and customer context. */
    private function fetch(string $from, string $to): Collection
    {
        $open      = AccountOpenDate::sql('cai');
        $openInner = AccountOpenDate::sql('x');
        $cifSeg    = CifSegment::subquerySql();

        return collect(DB::select("
            SELECT
                NULLIF(TRIM(cai.f12_cif), '')         AS cif,
                cai.cust_ac_no                        AS account_no,
                TRIM(cai.ac_desc)                     AS customer_name,
                cai.branch_code                       AS branch,
                cai.record_stat                       AS record_stat,
                NULLIF(TRIM(cai.etibiseg2), '')       AS mis_code,
                sm.id                                 AS sm_id,
                sm.business                           AS sm_business,
                COALESCE(sm.business_segment_name, NULLIF(TRIM(cai.etibiseg2), '')) AS subsegment,
                {$open}                               AS date_opened,
                NULLIF(UPPER(TRIM(cai.acc_ofcr)), '') AS rm_code,
                rm.id                                 AS rm_id,
                rm.name                               AS rm_name,
                rm.segment                            AS rm_segment,
                rm.subsegment                         AS rm_subsegment,
                cs.segment_code                       AS customer_segment,
                fo.first_opened                       AS first_opened
            FROM customer_accounts_imports cai
            LEFT JOIN sub_segment_mappings sm
                   ON UPPER(TRIM(sm.mis_code)) = UPPER(TRIM(cai.etibiseg2))
                  AND sm.is_active = 1
            LEFT JOIN relationship_managers rm
                   ON rm.rm_code = UPPER(TRIM(cai.acc_ofcr))
            LEFT JOIN ({$cifSeg}) cs
                   ON cs.cif = cai.f12_cif
            LEFT JOIN (
                SELECT x.f12_cif AS cif, MIN({$openInner}) AS first_opened
                FROM customer_accounts_imports x
                WHERE x.f12_cif IS NOT NULL
                GROUP BY x.f12_cif
            ) fo ON fo.cif = cai.f12_cif
            WHERE {$open} BETWEEN ? AND ?
        ", [$from, $to]));
    }

    /** Same rule as CifSegment, for one account: the mapped business first, then the MIS code prefix. */
    private function accountSegment(?string $business, ?string $misCode): ?string
    {
        $business = strtoupper(trim((string) $business));
        $mis      = strtoupper(trim((string) $misCode));

        return match (true) {
            $business === 'CORPORATE BANKING'  => 'CB',
            $business === 'COMMERCIAL BANKING' => 'CM',
            $business === 'CONSUMER BANKING'   => 'CS',
            str_starts_with($mis, 'CB')        => 'CB',
            str_starts_with($mis, 'CM')        => 'CM',
            str_starts_with($mis, 'CS')        => 'CS',
            default                            => null,
        };
    }

    /**
     * relationship_managers.segment is free text typed on the RM screen; it's matched to a
     * segment code using reports.ntb_mapping.rm_segment_keywords (keyword => code).
     */
    private function rmSegment(?string $segment, array $keywords): ?string
    {
        $value = strtoupper(trim((string) $segment));
        if ($value === '') {
            return null;
        }

        if (isset(self::SEGMENT_NAMES[$value]) && $value !== 'OT') {
            return $value;
        }

        foreach ($keywords as $keyword => $code) {
            if (str_contains($value, strtoupper((string) $keyword))) {
                return $code;
            }
        }

        return null;
    }

    /** @return array<int, string> keys of self::ISSUES */
    private function issues(object $a, bool $isOverrideCif): array
    {
        $issues = [];
        // OT means none of the customer's accounts could be classified: nothing to compare against.
        $customerSeg = in_array($a->customer_segment, ['CB', 'CM', 'CS'], true) ? $a->customer_segment : null;

        if ($a->cif === null) {
            $issues[] = 'no_cif';
        }

        if ($a->rm_code === null) {
            $issues[] = 'no_rm';
        } elseif ($a->rm_id === null) {
            $issues[] = 'rm_unknown';
        } elseif ($a->rm_segment_code === null) {
            $issues[] = 'rm_no_segment';
        } elseif ($customerSeg !== null && $a->rm_segment_code !== $customerSeg) {
            $issues[] = 'rm_mismatch';
        }

        if ($a->mis_code === null) {
            $issues[] = 'no_mis';
        } elseif ($a->sm_id === null) {
            $issues[] = 'mis_unmapped';
        }

        if ($a->account_segment === null) {
            $issues[] = 'no_segment';
        } elseif ($customerSeg !== null && $a->account_segment !== $customerSeg && ! $isOverrideCif) {
            // Override CIFs are deliberately reclassified, so their accounts are expected to differ.
            $issues[] = 'account_mismatch';
        }

        return $issues;
    }
}
