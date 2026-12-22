<?php

namespace Tests\Feature;

use App\Models\Area;
use App\Models\File;
use App\Models\Training;
use App\Models\TrainingObjectAttachment;
use App\Models\TrainingReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

// VATSSA: attachment storage owned by the web server, and the attachment-key repair.
class VatssaAttachmentStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
    }

    #[Test]
    public function the_image_hands_storage_to_the_web_server_after_creating_the_files_folder(): void
    {
        $dockerfile = file_get_contents(base_path('Dockerfile'));

        $mkdir = strpos($dockerfile, 'mkdir -p /app/storage/app/public/files');
        $chown = strpos($dockerfile, 'chown -R www-data:www-data /app/storage');
        $this->assertNotFalse($mkdir, 'upstream no longer creates the files folder here; re-check the patch');
        $this->assertNotFalse($chown, 'storage is not handed to www-data: uploads will fail silently');
        $this->assertGreaterThan($mkdir, $chown, 'the chown must come after the folder is created');
    }

    #[Test]
    public function the_repair_migration_leaves_a_correct_table_alone(): void
    {
        $columnsBefore = Schema::getColumnListing('training_object_attachments');
        $migration = require database_path('migrations-vatssa/2026_09_16_100000_vatssa_repair_attachment_uuid_pk.php');

        $migration->up();

        $this->assertSame($columnsBefore, Schema::getColumnListing('training_object_attachments'));
    }

    private static function onePixelPng(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    }

    private function report(): TrainingReport
    {
        $report = TrainingReport::factory()->create([
            'training_id' => Training::factory()->create(['user_id' => User::factory()->create(['id' => 10000005])->id])->id,
            'written_by_id' => User::factory()->create(['id' => 10000001])->id,
        ]);
        $report->author->roleAssignments()->create(['role' => 'mentor', 'area_id' => $report->training->area->id]);
        $report->training->mentors()->attach($report->author, ['expire_at' => now()->addYear()]);

        return $report;
    }

    private function storeUrl(TrainingReport $report): string
    {
        return route('training.object.attachment.store', ['trainingObjectType' => 'report', 'trainingObject' => $report]);
    }

    #[Test]
    public function only_the_validated_field_is_saved(): void
    {
        $report = $this->report();

        $this->actingAs($report->author)->post($this->storeUrl($report), [
            'file' => UploadedFile::fake()->createWithContent('ok.png', self::onePixelPng()),
            'evil' => UploadedFile::fake()->createWithContent('evil.html', '<script>alert(1)</script>'),
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(1, $report->attachments()->count());
        $this->assertSame(0, File::where('name', 'evil.html')->count());
    }

    #[Test]
    public function a_lone_file_in_the_files_field_is_refused(): void
    {
        $report = $this->report();

        $this->actingAs($report->author)
            ->post(route('training.report.store', $report->training), ['files' => UploadedFile::fake()->createWithContent('evil.html', '<script></script>')])
            ->assertSessionHasErrors('files');
    }

    #[Test]
    public function the_upload_permission_does_not_reach_someone_elses_training(): void
    {
        $report = $this->report();
        $outsider = User::factory()->create(['id' => 10000009]);
        $otherArea = Area::where('id', '!=', $report->training->area_id)->first() ?? Area::factory()->create();
        $outsider->roleAssignments()->create(['role' => 'mentor', 'area_id' => $otherArea->id]);
        $this->assertTrue($outsider->can('create', TrainingObjectAttachment::class));

        $this->actingAs($outsider)->postJson($this->storeUrl($report), ['file' => UploadedFile::fake()->createWithContent('x.png', self::onePixelPng())])->assertForbidden();
        $this->assertSame(0, $report->attachments()->count());
    }

    #[Test]
    public function html_downloads_and_images_render(): void
    {
        $user = User::factory()->create(['id' => 10000002]);
        Storage::put('public/files/a.html', '<!doctype html><html><script>alert(1)</script></html>');
        Storage::put('public/files/b.png', self::onePixelPng());
        File::create(['id' => 'html-file', 'name' => 'a.html', 'path' => 'a.html', 'uploaded_by' => $user->id]);
        File::create(['id' => 'png-file', 'name' => 'b.png', 'path' => 'b.png', 'uploaded_by' => $user->id]);

        $response = $this->actingAs($user)->get(route('file.get', ['file' => 'html-file']));
        $response->assertOk();
        $this->assertStringStartsWith('attachment', $response->headers->get('Content-Disposition'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        $response = $this->actingAs($user)->get(route('file.get', ['file' => 'png-file']));
        $response->assertHeader('Content-Disposition', 'inline');
    }

    /** The script's command lines: no comments, no echo lines, so text that only mentions a command never counts. */
    private function commands(string $path): array
    {
        return array_values(array_filter(array_map('trim', file(base_path($path))),
            fn ($line) => $line !== '' && ! str_starts_with($line, '#') && ! str_starts_with($line, 'echo ')));
    }

    private function firstIndex(array $lines, string $pattern): ?int
    {
        foreach ($lines as $i => $line) {
            if (preg_match($pattern, $line)) {
                return $i;
            }
        }

        return null;
    }

    /** Runs storage-owner.sh with chown replaced by echo, so it prints what it would hand over. */
    private function storageOwner(string $dir, string $user): string
    {
        $cmd = 'CHOWN="echo chown" sh ' . escapeshellarg(base_path('container/storage-owner.sh')) . ' ' . escapeshellarg($dir) . ' ' . escapeshellarg($user) . ' 2>&1';

        return (string) shell_exec($cmd);
    }

    private function volume(): string
    {
        $dir = sys_get_temp_dir() . '/vatssa-storage-' . uniqid();
        foreach (['framework/cache/data/ab/cd', 'logs', 'app/public/files/2026/12/deep'] as $sub) {
            mkdir($dir . '/' . $sub, 0777, true);
        }
        touch($dir . '/framework/cache/data/ab/cd/key');
        touch($dir . '/app/public/files/2026/12/deep/upload.png');

        return $dir;
    }

    #[Test]
    public function the_storage_script_hands_over_cache_and_logs_and_leaves_owned_storage_alone(): void
    {
        if (! function_exists('posix_geteuid') || PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs a POSIX shell and file owners (runs in CI).');
        }
        $dir = $this->volume();
        $me = posix_getpwuid(posix_geteuid())['name'] ?? null;

        // Everything already belongs to the user: nothing to do.
        $this->assertSame('', trim($this->storageOwner($dir, $me)));

        // Owned by someone else: cache, sessions and logs are handed over in full, the top of the tree too,
        // but the deep uploads are never walked (a large volume must not stall a start or a deploy).
        $out = $this->storageOwner($dir, 'nobody');
        $this->assertStringContainsString("chown -R nobody:nobody {$dir}/framework", $out);
        $this->assertStringContainsString("chown -R nobody:nobody {$dir}/logs", $out);
        $this->assertStringContainsString("{$dir}/app/public", $out);
        $this->assertStringNotContainsString('upload.png', $out);
        $this->assertStringNotContainsString('2026/12/deep', $out);
    }

    #[Test]
    public function the_entrypoint_runs_the_storage_script_before_starting_apache(): void
    {
        $lines = $this->commands('container/entrypoint.sh');
        $owner = $this->firstIndex($lines, '#^sh "\$CONTROL_CENTER_ROOT/container/storage-owner\.sh" "\$CONTROL_CENTER_ROOT/storage" www-data$#');
        $this->assertNotNull($owner, 'the entrypoint must run storage-owner.sh as a command, not mention it');
        $this->assertLessThan($this->firstIndex($lines, '#^exec docker-php-entrypoint#'), $owner);
        $this->assertNull($this->firstIndex($lines, '#chown -R www-data:www-data "\$STORAGE_DIR"#'), 'no whole-tree chown on every start');
    }

    #[Test]
    public function every_artisan_call_in_the_deploy_goes_through_run_as_www_data(): void
    {
        $lines = $this->commands('deploy/deploy-cc.sh');
        $this->assertContains('run() { docker compose exec -T -u www-data "$SERVICE" "$@"; }', $lines);
        $artisan = array_filter($lines, fn ($line) => str_contains($line, 'artisan'));
        $this->assertNotEmpty($artisan);
        foreach ($artisan as $line) {
            $this->assertMatchesRegularExpression('/^run php artisan /', $line, "artisan outside run(): {$line}");
        }
    }

    #[Test]
    public function the_deploy_hands_storage_back_before_the_first_artisan_command(): void
    {
        $lines = $this->commands('deploy/deploy-cc.sh');
        $owner = $this->firstIndex($lines, '#^docker compose exec -T "\$SERVICE" sh /app/container/storage-owner\.sh /app/storage www-data$#');
        $this->assertNotNull($owner, 'the hand-back must be a command, not an echo or a comment');
        $this->assertLessThan($this->firstIndex($lines, '#^run php artisan #'), $owner);
    }

    #[Test]
    public function the_manual_migrate_script_runs_artisan_as_www_data(): void
    {
        $lines = $this->commands('container/migrate.sh');
        $this->assertContains("su -s /bin/sh www-data -c 'exec php artisan \"\$@\"' sh \"\$@\"", $lines);
        $calls = array_filter($lines, fn ($line) => preg_match('/^(php )?artisan [a-z]/', $line));
        $this->assertCount(4, $calls);
        foreach ($calls as $line) {
            $this->assertStringStartsWith('artisan ', $line, "artisan as root: {$line}");
        }
    }

    #[Test]
    public function the_documented_artisan_commands_run_as_www_data(): void
    {
        foreach (['docs/configuration/system.md', 'docs/getting-started.md'] as $doc) {
            foreach (file(base_path($doc)) as $line) {
                if (preg_match('/docker (compose )?exec .*php artisan/', $line)) {
                    $this->assertMatchesRegularExpression('/(--user|-u) www-data/', $line, "{$doc}: {$line}");
                }
            }
        }
    }
}
