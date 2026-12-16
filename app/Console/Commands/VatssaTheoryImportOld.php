<?php

namespace App\Console\Commands;

use App\Helpers\TrainingStatus;
use App\Models\Rating;
use App\Models\Training;
use App\Models\VatssaArchivedExamResult;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * VATSSA: import one old exam's results from Moodle's quiz results export (CSV), as a record only
 * (Daniël, 4 Dec). Username is the CID; only Finished attempts with a grade count; a pass is 80% of
 * the maximum in the Grade/N column. Run it before vatssa:theory-backfill, which gives students with an
 * open training Pass by override with their old pass date. Running it again changes nothing.
 * Prints counts only, never names.
 */
class VatssaTheoryImportOld extends Command
{
    protected $signature = 'vatssa:theory-import-old {file : Moodle quiz results export (CSV)}
        {--rating= : The rating the exam was for, e.g. S2}
        {--exam= : The exam name to store; default the start of the file name}
        {--timezone=Africa/Johannesburg : The timezone the export was made in (the exporter\'s Moodle profile)}
        {--dry-run : Read and count, store nothing}';

    protected $description = 'Import an old Moodle exam\'s results (CSV) as a record, never as a pass';

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        $rating = Rating::where('name', strtoupper(trim((string) $this->option('rating'))))->first();
        if (! $rating) {
            $this->error('Unknown rating "' . $this->option('rating') . '". Pass --rating=S1, S2, S3 or C1.');

            return self::FAILURE;
        }
        if (! is_readable($file)) {
            $this->error('Cannot read ' . $file . '.');

            return self::FAILURE;
        }
        $exam = trim((string) ($this->option('exam') ?: explode('-', basename($file, '-grades.csv'))[0]));
        $tz = (string) $this->option('timezone');

        $handle = fopen($file, 'r');
        $header = fgetcsv($handle, null, ',', '"', '');
        if (! $header) {
            $this->error('The file is empty.');

            return self::FAILURE;
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $col = fn (string $name) => array_search($name, $header, true);
        $user = $col('Username');
        $status = $col('Status') !== false ? $col('Status') : $col('State');
        $done = $col('Completed');
        $gradeCol = null;
        $max = null;
        foreach ($header as $i => $name) {
            if (preg_match('#^Grade/([0-9]+(?:[.,][0-9]+)?)$#', (string) $name, $m)) {
                [$gradeCol, $max] = [$i, (float) str_replace(',', '.', $m[1])];
            }
        }
        if ($user === false || $status === false || $done === false || $gradeCol === null || $max <= 0) {
            $this->error('Not a Moodle quiz results export: it needs Username, Status, Completed and Grade/N columns.');

            return self::FAILURE;
        }

        $count = ['rows' => 0, 'not a CID' => 0, 'not finished' => 0, 'no grade' => 0, 'bad date' => 0, 'attempts' => 0, 'passes' => 0, 'new' => 0];
        $results = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $count['rows']++;
            $cid = trim((string) ($row[$user] ?? ''));
            if (! ctype_digit($cid)) {
                $count['not a CID']++; // the "Overall average" line, or a local account

                continue;
            }
            if (trim((string) ($row[$status] ?? '')) !== 'Finished') {
                $count['not finished']++;

                continue;
            }
            $gradeText = str_replace(',', '.', trim((string) ($row[$gradeCol] ?? '')));
            if (! is_numeric($gradeText)) {
                $count['no grade']++;

                continue;
            }
            try {
                $at = Carbon::createFromFormat('j F Y g:i A', preg_replace('/\s+/', ' ', trim((string) $row[$done])), $tz)->utc();
            } catch (Throwable) {
                $count['bad date']++;

                continue;
            }
            $grade = (float) $gradeText;
            $passed = $grade >= $max * VatssaArchivedExamResult::PASS_SHARE - 0.00001;
            $count['attempts']++;
            $count['passes'] += $passed ? 1 : 0;
            $results[] = ['user_id' => (int) $cid, 'rating_id' => $rating->id, 'exam' => $exam, 'finished_at' => $at,
                'grade' => $grade, 'max_grade' => $max, 'score_percent' => round(min(100, $grade / $max * 100), 2), 'passed' => $passed];
        }
        fclose($handle);

        $cids = collect($results)->pluck('user_id')->unique();
        $passCids = collect($results)->where('passed', true)->pluck('user_id')->unique();
        $open = Training::whereIn('user_id', $passCids)->where('status', '>=', TrainingStatus::IN_QUEUE->value)
            ->whereHas('ratings', fn ($q) => $q->where('ratings.id', $rating->id))->distinct()->count('user_id');

        if (! $this->option('dry-run')) {
            DB::transaction(function () use ($results, &$count) {
                foreach ($results as $r) {
                    $row = VatssaArchivedExamResult::firstOrNew(['user_id' => $r['user_id'], 'rating_id' => $r['rating_id'],
                        'exam' => $r['exam'], 'finished_at' => $r['finished_at']]);
                    $count['new'] += $row->exists ? 0 : 1;
                    $row->fill($r)->save();
                }
            });
        }

        $this->info($exam . ' for ' . $rating->name . ', pass at ' . ($max * VatssaArchivedExamResult::PASS_SHARE) . '/' . $max . ', times read as ' . $tz . '.');
        $this->table(['What', 'Count'], [
            ['Lines read', $count['rows']],
            ['Skipped: username not a CID', $count['not a CID']],
            ['Skipped: not finished', $count['not finished']],
            ['Skipped: no grade', $count['no grade']],
            ['Skipped: date not readable', $count['bad date']],
            ['Attempts kept', $count['attempts']],
            ['  of which passes', $count['passes']],
            ['Members', $cids->count()],
            ['Members with a pass', $passCids->count()],
            ['  with an open ' . $rating->name . ' training now (backfill gives Pass by override)', $open],
            [$this->option('dry-run') ? 'Would be new rows' : 'New rows stored', $this->option('dry-run') ? '(dry run)' : $count['new']],
        ]);

        return $count['bad date'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
