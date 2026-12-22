<?php

namespace App\Console\Commands;

use App\Helpers\TrainingStatus;
use App\Models\Rating;
use App\Models\Training;
use App\Models\VatssaArchivedExamResult;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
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

    /** The old-exam import and the backfill never run at the same time (Sourcery, PR 70). */
    public const LOCK = 'vatssa-theory-old-results';

    public function handle(): int
    {
        // Six hours: far longer than either run takes (minutes), and a crashed run still frees it (Sourcery, PR 75).
        $lock = Cache::lock(self::LOCK, 6 * 3600);
        if (! $lock->get()) {
            $this->error('An old-exam import or the backfill is already running. Nothing was changed; run this again when it ends.');

            return self::FAILURE;
        }
        try {
            return $this->work();
        } finally {
            $lock->release();
        }
    }

    private function work(): int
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

        /** @var array{rows: int, 'not a CID': int, 'not finished': int, 'no grade': int, 'bad date': int, attempts: int, passes: int, new: int} $count */
        $count = ['rows' => 0, 'not a CID' => 0, 'not finished' => 0, 'no grade' => 0, 'bad date' => 0, 'attempts' => 0, 'passes' => 0, 'new' => 0];
        /** @var list<array{user_id: int, rating_id: int, exam: string, finished_at: Carbon, seq: int, grade: float, max_grade: float, score_percent: float, passed: bool}> $results */
        $results = [];
        /** @var array<string, int> $seen attempts so far per member and minute, for `seq` */
        $seen = [];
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
                // Moodle writes "23 November 2022  1:28 PM", and some exports "23 November 2022, 1:28 PM" (Sourcery, PR 70).
                $text = preg_replace('/\s+/', ' ', str_replace(',', ' ', trim((string) $row[$done])));
                $at = Carbon::createFromFormat('j F Y g:i A', $text, $tz)->utc();
            } catch (Throwable) {
                $count['bad date']++;

                continue;
            }
            $grade = round((float) $gradeText, 2); // as stored (DECIMAL 6,2), so the key and seq agree (Sourcery, PR 76)
            $passed = $grade >= $max * VatssaArchivedExamResult::PASS_SHARE - 0.00001;
            $count['attempts']++;
            $count['passes'] += $passed ? 1 : 0;
            // Two attempts in one minute stay apart (PR 70). The key holds the grade too, and `seq` only counts identical
            // attempts (same member, minute and grade), so a later export in another order or with fewer rows can never
            // overwrite a different attempt (Sourcery, PR 75).
            $minute = $cid . '|' . $at->format('Y-m-d H:i') . '|' . $grade;
            $seq = $seen[$minute] = isset($seen[$minute]) ? $seen[$minute] + 1 : 0;
            $results[] = ['user_id' => (int) $cid, 'rating_id' => $rating->id, 'exam' => $exam, 'finished_at' => $at, 'seq' => $seq,
                'grade' => $grade, 'max_grade' => $max, 'score_percent' => round(min(100, $grade / $max * 100), 2), 'passed' => $passed];
        }
        fclose($handle);

        $cids = collect($results)->pluck('user_id')->unique();
        $passCids = collect($results)->where('passed', true)->pluck('user_id')->unique();
        $open = Training::whereIn('user_id', $passCids)->where('status', '>=', TrainingStatus::IN_QUEUE->value)
            ->whereHas('ratings', fn ($q) => $q->where('ratings.id', $rating->id))->distinct()->count('user_id');

        // New rows: those whose key is not stored yet, counted for a dry run too (Sourcery, PR 70).
        $key = fn ($userId, $finished, $grade, $seq) => $userId . '|' . Carbon::parse($finished)->utc()->format('Y-m-d H:i:s') . '|' . number_format((float) $grade, 2, '.', '') . '|' . $seq;
        $stored = VatssaArchivedExamResult::where('rating_id', $rating->id)->where('exam', $exam)->whereIn('user_id', $cids)
            ->get(['user_id', 'finished_at', 'grade', 'seq'])->map(fn ($r) => $key($r->user_id, $r->finished_at, $r->grade, $r->seq))->flip();
        $count['new'] = collect($results)->reject(fn ($r) => isset($stored[$key($r['user_id'], $r['finished_at'], $r['grade'], $r['seq'])]))->count();

        if (! $this->option('dry-run')) {
            // One statement per chunk on the unique key: a second import running at the same time cannot make this
            // one fail and roll back (Sourcery, PR 70).
            $now = now();
            foreach (array_chunk($results, 200) as $chunk) {
                VatssaArchivedExamResult::upsert(array_map(fn ($r) => $r + ['created_at' => $now, 'updated_at' => $now], $chunk),
                    ['user_id', 'rating_id', 'exam', 'finished_at', 'grade', 'seq'], ['max_grade', 'score_percent', 'passed', 'updated_at']);
            }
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
            [$this->option('dry-run') ? 'Would be new rows' : 'New rows stored', $count['new']],
        ]);

        return $count['bad date'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
