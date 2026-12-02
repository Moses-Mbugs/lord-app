<?php

declare(strict_types=1);

namespace App\Mail;

use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class NtbMappingReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array $report   NtbMappingService::build()
     * @param int   $topLimit problem accounts (last 7 days) to list in the body; the attachment has all
     */
    public function __construct(
        public array $report,
        public int $topLimit = 40
    ) {}

    public function build()
    {
        $asOf = Carbon::parse($this->report['asOf'])->format('d M Y');

        return $this->subject("NTB Account Mapping Check — week ending {$asOf}")
            ->view('emails.finance.ntb_mapping_report')
            ->with([
                'report'   => $this->report,
                'topLimit' => $this->topLimit,
            ]);
    }
}
