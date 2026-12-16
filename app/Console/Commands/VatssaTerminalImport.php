<?php

namespace App\Console\Commands;

use App\Models\VatssaTerminalComment;
use App\Models\VatssaTerminalQuery;
use App\Services\VatssaTerminal;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

// VATSSA: brings the old Terminal Management and Transfer In sheets into the Terminal log, from the
// file made out of them and Daniel's review (16 Dec 2026). Each entry has a key (QL:244, TI:55), so
// running it twice adds nothing. --dry-run does everything inside a transaction and rolls it back.
class VatssaTerminalImport extends Command
{
    protected $signature = 'vatssa:terminal-import {file : The import file (JSON)} {--dry-run : Show what would be imported, change nothing}';

    protected $description = 'Import the old terminal sheets into the Terminal log';

    /** How far from the sheet's date a passed exam in CC may be to date a rating change. */
    private const CC_DATE_WINDOW_DAYS = 60;

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        if (! is_readable($path)) {
            $this->error("Cannot read {$path}.");

            return self::FAILURE;
        }
        $bundle = json_decode((string) file_get_contents($path), true);
        if (! is_array($bundle) || ! is_array($bundle['entries'] ?? null)) {
            $this->error('Not an import file: no entries.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $codes = VatssaTerminalComment::pluck('code')->flip();
        $counts = ['created' => 0, 'already there' => 0];
        $byReason = [];
        $ccDates = [];

        try {
            DB::beginTransaction();
            foreach ($bundle['entries'] as $i => $entry) {
                $this->check($entry, $i);
                if (VatssaTerminalQuery::where('import_key', $entry['key'])->exists()) {
                    $counts['already there']++;

                    continue;
                }
                $openedAt = Carbon::parse($entry['opened_at'])->setTime(12, 0);
                if (! empty($entry['date_from_cc'])) {
                    [$openedAt, $ccDates[]] = $this->ccDate((int) $entry['cid'], $openedAt, $entry['key']);
                }
                $query = VatssaTerminalQuery::create([
                    'cid' => (int) $entry['cid'],
                    'member_name' => $entry['member_name'] ?? null,
                    'reason' => $entry['reason'],
                    'reason_other' => $entry['reason_other'] ?? null,
                    'decision' => $entry['decision'] ?? null,
                    'deny_reason' => $entry['deny_reason'] ?? null,
                    'deny_other' => $entry['deny_other'] ?? null,
                    'previous_region' => $entry['previous_region'] ?? null,
                    'previous_division' => $entry['previous_division'] ?? null,
                    'previous_subdivision' => $entry['previous_subdivision'] ?? null,
                    'check_disciplinary' => $entry['check_disciplinary'] ?? null,
                    'check_email' => $entry['check_email'] ?? null,
                    'notes' => $entry['notes'] ?? null,
                    'opened_by' => (int) $entry['opened_by'],
                    'opened_at' => $openedAt,
                    'source' => 'import',
                    'import_key' => $entry['key'],
                ]);
                foreach ($entry['actions'] ?? [] as $action) {
                    // A preset code this CC does not have is kept as its text.
                    if (($action['type'] ?? '') === 'comment' && ! empty($action['comment_code']) && ! $codes->has($action['comment_code'])) {
                        $action['comment_text'] = $action['comment_code'];
                        $action['comment_code'] = null;
                    }
                    $query->actions()->create(array_intersect_key($action, array_flip(['type', 'from_value', 'to_value', 'comment_code', 'comment_text', 'fast_track', 'requested_by', 'note'])));
                }
                $counts['created']++;
                $byReason[$entry['reason']] = ($byReason[$entry['reason']] ?? 0) + 1;
            }
            $dry ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(($dry ? 'DRY RUN, nothing saved. ' : '') . "{$counts['created']} entries " . ($dry ? 'would be ' : '') . "imported, {$counts['already there']} already there.");
        $this->table(['Reason', 'Entries'], collect($byReason)->map(fn ($n, $r) => [VatssaTerminal::REASONS[$r] ?? $r, $n])->values()->all());
        if ($ccDates) {
            $this->table(['Entry', 'Date used'], $ccDates);
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function check(array $entry, int $i): void
    {
        $where = 'Entry ' . ($entry['key'] ?? "#{$i}");
        foreach (['key', 'cid', 'reason', 'opened_at', 'opened_by'] as $field) {
            if (empty($entry[$field])) {
                throw new RuntimeException("{$where}: {$field} is missing. Nothing was imported.");
            }
        }
        if (! array_key_exists($entry['reason'], VatssaTerminal::REASONS)) {
            throw new RuntimeException("{$where}: unknown reason {$entry['reason']}. Nothing was imported.");
        }
        foreach ($entry['actions'] ?? [] as $action) {
            if (! array_key_exists($action['type'] ?? '', VatssaTerminal::ACTIONS)) {
                throw new RuntimeException("{$where}: unknown action " . ($action['type'] ?? '?') . '. Nothing was imported.');
            }
        }
    }

    /**
     * The date of the member's passed exam in CC nearest the sheet's date, or the sheet's date.
     *
     * @return array{0: Carbon, 1: array{0: string, 1: string}}
     */
    private function ccDate(int $cid, Carbon $sheetDate, string $key): array
    {
        $exam = DB::table('training_examinations as e')->join('trainings as t', 't.id', '=', 'e.training_id')
            ->where('t.user_id', $cid)->where('e.result', 'PASSED')->pluck('e.examination_date')
            ->map(fn ($d) => Carbon::parse($d))
            ->filter(fn (Carbon $d) => abs($d->diffInDays($sheetDate)) <= self::CC_DATE_WINDOW_DAYS)
            ->sortBy(fn (Carbon $d) => abs($d->diffInDays($sheetDate)))->first();

        return $exam
            ? [$exam->copy()->setTime(12, 0), [$key, $exam->toDateString() . ' (exam in CC)']]
            : [$sheetDate, [$key, $sheetDate->toDateString() . ' (no passed exam in CC; sheet date kept)']];
    }
}
