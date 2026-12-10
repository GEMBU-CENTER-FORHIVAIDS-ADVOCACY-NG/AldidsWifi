<?php

namespace App\Jobs;

use App\Models\PrintJob;
use App\Models\PrintPdfJob;
use App\Models\Team;
use App\Models\User;
use App\Models\Voucher;
use App\Support\ActivityLogger;
use App\Support\TenantContext;
use App\Support\VoucherPrintCards;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Renders a large voucher selection as chunked A4 part-PDFs zipped
 * together with a code manifest. Progress is written back to the
 * PrintPdfJob row per chunk; vouchers are marked printed (and a
 * PrintJob recorded) only when the whole export succeeds.
 */
class GeneratePrintPdfJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public int $printPdfJobId,
        public int $chunkSize = 96,
    ) {}

    public function handle(VoucherPrintCards $cards, TenantContext $context): void
    {
        $job = PrintPdfJob::query()
            ->withoutGlobalScope('tenant')
            ->whereKey($this->printPdfJobId)
            ->first();

        if (! $job) {
            return;
        }

        $team = Team::find($job->team_id);

        if (! $team) {
            $job->update([
                'status' => PrintPdfJob::STATUS_FAILED,
                'error' => 'Tenant not found.',
                'finished_at' => now(),
            ]);

            return;
        }

        try {
            $context->run($team, function () use ($job, $cards) {
                $this->generate($job, $cards);
            });
        } catch (Throwable $e) {
            $job->refresh();
            if ($job->status !== PrintPdfJob::STATUS_READY) {
                $job->update([
                    'status' => PrintPdfJob::STATUS_FAILED,
                    'error' => $e->getMessage(),
                    'finished_at' => now(),
                ]);
            }

            throw $e;
        }
    }

    public function failed(Throwable $exception): void
    {
        $job = PrintPdfJob::query()
            ->withoutGlobalScope('tenant')
            ->whereKey($this->printPdfJobId)
            ->first();

        if ($job && $job->status !== PrintPdfJob::STATUS_READY) {
            $job->update([
                'status' => PrintPdfJob::STATUS_FAILED,
                'error' => $exception->getMessage(),
                'finished_at' => now(),
            ]);
        }
    }

    protected function generate(PrintPdfJob $job, VoucherPrintCards $cards): void
    {
        $job->update([
            'status' => PrintPdfJob::STATUS_PROCESSING,
            'error' => null,
            'processed' => 0,
            'started_at' => now(),
            'finished_at' => null,
        ]);

        $team = Team::findOrFail($job->team_id);
        $printContext = $cards->context($team, $job->template_id);
        $layout = $printContext['layout'];

        $ids = array_values(array_map('intval', $job->voucher_ids ?? []));
        $totalExisting = Voucher::query()
            ->where('team_id', $team->id)
            ->whereIn('id', $ids)
            ->count();

        if ($totalExisting === 0) {
            throw new RuntimeException('None of the selected vouchers exist anymore.');
        }

        $dir = $team->storagePath('print-pdfs/job-'.$job->id);
        $disk = Storage::disk('local');
        $disk->makeDirectory($dir);

        $partPaths = [];
        $manifestLines = [
            'AldidsWifi voucher PDF export',
            'Selection: '.$job->selection_label,
            'Template: '.($printContext['template'] ? $printContext['template']->name : 'Built-in A4 grid'),
            'Generated: '.now()->toDateTimeString(),
            '',
            'id,code',
        ];
        $processed = 0;
        $part = 0;
        $firstBatchId = null;

        Voucher::query()
            ->where('team_id', $team->id)
            ->whereIn('id', $ids)
            ->with('plan')
            ->orderBy('id')
            ->chunk($this->chunkSize, function ($chunk) use ($job, $team, $cards, $printContext, $layout, $dir, $disk, &$partPaths, &$manifestLines, &$processed, &$part, &$firstBatchId) {
                $part++;
                $relativePath = $dir.'/part-'.str_pad((string) $part, 3, '0', STR_PAD_LEFT).'.pdf';

                Pdf::loadView('vouchers.pdf', $cards->pdfViewData(
                    $team,
                    $layout,
                    $chunk,
                    $printContext['hotspotBase'],
                    $printContext['ssid'],
                    $printContext['portalUrl'],
                ))->setPaper('a4', 'portrait')
                    ->save($disk->path($relativePath));

                $partPaths[] = $relativePath;
                $firstBatchId ??= $chunk->first()?->batch_id;

                foreach ($chunk as $voucher) {
                    $manifestLines[] = $voucher->id.','.$voucher->code;
                }

                $processed += $chunk->count();
                $job->update(['processed' => $processed]);
            });

        $manifestPath = $dir.'/manifest.txt';
        $disk->put($manifestPath, implode("\n", $manifestLines)."\n");
        $partPaths[] = $manifestPath;

        $zipRelativePath = $team->storagePath('print-pdfs/job-'.$job->id.'.zip');
        $zipFullPath = $disk->path($zipRelativePath);
        @mkdir(dirname($zipFullPath), 0775, true);

        $zip = new \ZipArchive;
        if ($zip->open($zipFullPath, \ZipArchive::OVERWRITE | \ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Could not create the PDF archive.');
        }
        foreach ($partPaths as $path) {
            $zip->addFile($disk->path($path), basename($path));
        }
        $zip->close();

        $chunkIds = array_chunk($ids, 500);
        DB::transaction(function () use ($job, $team, $chunkIds, $firstBatchId, $totalExisting) {
            foreach ($chunkIds as $chunkIdList) {
                Voucher::query()
                    ->where('team_id', $team->id)
                    ->whereIn('id', $chunkIdList)
                    ->update([
                        'printed_at' => now(),
                        'print_count' => DB::raw('print_count + 1'),
                    ]);
            }

            PrintJob::create([
                'team_id' => $team->id,
                'batch_id' => $firstBatchId,
                'sale_id' => null,
                'template_id' => $job->template_id,
                'user_id' => $job->user_id,
                'voucher_count' => $totalExisting,
                'printed_at' => now(),
            ]);
        });

        $activity = app(ActivityLogger::class);
        $activity->log('voucher.pdf_job.completed', $team, $job->user_id ? User::find($job->user_id) : null, $job, [
            'count' => $totalExisting,
            'parts' => $part,
            'format' => 'queued_pdf_zip',
        ]);

        $disk->delete($partPaths);

        $job->update([
            'status' => PrintPdfJob::STATUS_READY,
            'processed' => $totalExisting,
            'total' => $totalExisting,
            'file_path' => $zipRelativePath,
            'finished_at' => now(),
        ]);
    }
}
