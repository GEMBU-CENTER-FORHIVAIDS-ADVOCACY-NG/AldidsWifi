<?php

use App\Enums\TeamRole;
use App\Jobs\GeneratePrintPdfJob;
use App\Models\Plan;
use App\Models\PrintPdfJob;
use App\Models\User;
use App\Models\Voucher;
use App\Support\TenantContext;
use App\Support\VoucherPrintCards;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function pdfJobVouchers($team, int $count): array
{
    $plan = Plan::factory()->for($team)->create();

    return collect(range(1, $count))
        ->map(fn ($i) => Voucher::factory()->for($team)->for($plan)->create([
            'code' => sprintf('BIGPDF%04d', $i),
        ]))->all();
}

test('queueing a large PDF records the job and dispatches the generator', function () {
    [$team, $owner] = tenantWithUser();
    $vouchers = pdfJobVouchers($team, 3);
    Queue::fake();

    $this->actingAs($owner)
        ->post("/{$team->slug}/vouchers/pdf-jobs", [
            'ids' => collect($vouchers)->pluck('id')->implode(','),
        ])
        ->assertRedirect()
        ->assertSessionHas('success', fn ($v) => str_contains((string) $v, 'Large PDF queued for 3'));

    $job = PrintPdfJob::query()->where('team_id', $team->id)->first();
    expect($job)->not->toBeNull()
        ->and($job->status)->toBe(PrintPdfJob::STATUS_PENDING)
        ->and($job->total)->toBe(3)
        ->and($job->voucher_ids)->toHaveCount(3);

    Queue::assertPushed(GeneratePrintPdfJob::class, fn ($queued) => $queued->printPdfJobId === $job->id);

    // Not marked printed until generation completes.
    expect($vouchers[0]->fresh()->print_count)->toBe(0);
});

test('generator renders chunked part PDFs into a zip and marks vouchers printed', function () {
    Storage::fake('local');
    [$team, $owner] = tenantWithUser();
    app(TenantContext::class)->set($team);
    $vouchers = pdfJobVouchers($team, 5);

    $job = PrintPdfJob::factory()->for($team)->for($owner, 'user')->create([
        'voucher_ids' => collect($vouchers)->pluck('id')->all(),
        'total' => 5,
        'selection_label' => 'Selected vouchers',
    ]);

    (new GeneratePrintPdfJob($job->id, chunkSize: 2))->handle(app(VoucherPrintCards::class), app(TenantContext::class));

    $job->refresh();
    expect($job->status)->toBe(PrintPdfJob::STATUS_READY)
        ->and($job->processed)->toBe(5)
        ->and($job->file_path)->not->toBeNull();

    $disk = Storage::disk('local');
    expect($disk->exists($job->file_path))->toBeTrue();

    $tmp = tempnam(sys_get_temp_dir(), 'pdfzip-');
    file_put_contents($tmp, $disk->get($job->file_path));
    $zip = new ZipArchive;
    expect($zip->open($tmp))->toBeTrue();
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    $manifest = $zip->getFromName('manifest.txt');
    $partOne = $zip->getFromName('part-001.pdf');
    $zip->close();
    unlink($tmp);

    expect($names)->toContain('part-001.pdf', 'part-002.pdf', 'part-003.pdf', 'manifest.txt')
        ->and($manifest)->toContain('BIGPDF0001')
        ->and(substr((string) $partOne, 0, 4))->toBe('%PDF');

    foreach ($vouchers as $voucher) {
        expect($voucher->fresh()->print_count)->toBe(1);
    }

    $this->assertDatabaseHas('print_jobs', [
        'team_id' => $team->id,
        'voucher_count' => 5,
        'user_id' => $owner->id,
    ]);
    $this->assertDatabaseHas('activity_logs', [
        'team_id' => $team->id,
        'action' => 'voucher.pdf_job.completed',
        'subject_id' => $job->id,
    ]);
});

test('generator marks the job failed when no selected vouchers exist', function () {
    Storage::fake('local');
    [$team, $owner] = tenantWithUser();
    app(TenantContext::class)->set($team);

    $job = PrintPdfJob::factory()->for($team)->for($owner, 'user')->create([
        'voucher_ids' => [999999],
        'total' => 1,
    ]);

    try {
        (new GeneratePrintPdfJob($job->id))->handle(app(VoucherPrintCards::class), app(TenantContext::class));
        $this->fail('Expected the generator to throw.');
    } catch (RuntimeException) {
        // expected
    }

    expect($job->fresh()->status)->toBe(PrintPdfJob::STATUS_FAILED)
        ->and($job->fresh()->error)->toContain('None of the selected vouchers');
});

test('status and download are restricted to the creator or managers', function () {
    Storage::fake('local');
    [$team, $owner] = tenantWithUser();
    Storage::disk('local')->put("tenants/{$team->id}/print-pdfs/job-1.zip", 'zip-bytes');

    $job = PrintPdfJob::factory()->for($team)->for($owner, 'user')->ready()->create([
        'file_path' => "tenants/{$team->id}/print-pdfs/job-1.zip",
        'total' => 2, 'processed' => 2,
    ]);

    $this->actingAs($owner)
        ->getJson("/{$team->slug}/vouchers/pdf-jobs/{$job->id}/status")
        ->assertOk()
        ->assertJsonPath('status', 'ready')
        ->assertJsonPath('canDownload', true);

    $this->actingAs($owner)
        ->get("/{$team->slug}/vouchers/pdf-jobs/{$job->id}/download")
        ->assertOk();

    $cashier = User::factory()->create();
    $team->members()->attach($cashier, ['role' => TeamRole::Cashier->value]);

    $this->actingAs($cashier)
        ->getJson("/{$team->slug}/vouchers/pdf-jobs/{$job->id}/status")
        ->assertForbidden();

    $this->actingAs($cashier)
        ->get("/{$team->slug}/vouchers/pdf-jobs/{$job->id}/download")
        ->assertForbidden();

    [$otherTeam, $otherOwner] = tenantWithUser();
    $foreign = PrintPdfJob::factory()->for($otherTeam)->ready()->create();

    $this->actingAs($otherOwner)
        ->getJson("/{$team->slug}/vouchers/pdf-jobs/{$foreign->id}/status")
        ->assertNotFound();
});

test('vouchers page lists recent pdf jobs', function () {
    [$team, $owner] = tenantWithUser();
    PrintPdfJob::factory()->for($team)->for($owner, 'user')->create([
        'selection_label' => 'Range 1–50',
        'total' => 50, 'processed' => 25, 'status' => PrintPdfJob::STATUS_PROCESSING,
    ]);

    $this->actingAs($owner)
        ->get("/{$team->slug}/vouchers")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('pdfJobs', 1)
            ->where('pdfJobs.0.label', 'Range 1–50')
            ->where('pdfJobs.0.processed', 25)
            ->where('pdfJobs.0.status', 'processing')
        );
});
