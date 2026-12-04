<?php

declare(strict_types=1);

namespace App\Services\Reports;

/**
 * Branch code → branch name. There is no branches table, so this is the one list to update
 * when a branch opens or is renamed. (BranchMoversWorkbookExport still has its own copies.)
 */
final class BranchNames
{
    public const NAMES = [
        'P01' => 'TOWERS',
        'P02' => 'MOMBASA MOI AVENUE',
        'P03' => 'PLAZA',
        'P04' => 'WESTMINSTER',
        'P06' => 'THIKA',
        'P07' => 'ELDORET',
        'P08' => 'KISUMU',
        'P09' => 'KISII',
        'P11' => 'INDUSTRIAL AREA',
        'P12' => 'KARATINA',
        'P13' => 'WESTLANDS',
        'P15' => 'NAKURU',
        'P17' => 'NYERI',
        'P22' => 'UPPER HILL',
        'P23' => 'VALLEY ARCADE',
        'P24' => 'KAREN',
        'P25' => 'NYALI',
        'P30' => 'FORTIS OFFICE PARK',
        'P50' => 'HEAD OFFICE',
        '834' => 'Express Accounts',
        '950' => 'Fingo Accounts',
    ];

    /** "p1", " P01 " → "P01"; anything else is trimmed and upper-cased. */
    public static function code(?string $branchCode): string
    {
        $b = strtoupper(trim((string) $branchCode));

        if (preg_match('/^P(\d{1,2})$/', $b, $m)) {
            $b = 'P' . str_pad($m[1], 2, '0', STR_PAD_LEFT);
        }

        return $b;
    }

    /** Name only, e.g. "TOWERS" (falls back to the code). */
    public static function name(?string $branchCode): string
    {
        $code = self::code($branchCode);

        return self::NAMES[$code] ?? $code;
    }

    /** Code + name as the branch movers reports show it, e.g. "P01-TOWERS"; ALL → "TOTAL". */
    public static function label(?string $branchCode): string
    {
        $code = self::code($branchCode);

        if ($code === 'ALL') {
            return 'TOTAL';
        }

        if (! isset(self::NAMES[$code])) {
            return $code;
        }

        return str_starts_with($code, 'P') ? "{$code}-" . self::NAMES[$code] : self::NAMES[$code];
    }
}
