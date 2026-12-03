<?php

namespace Tests\Unit;

use App\Models\SavedPaper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SavedPaperPdfStatusMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_pdf_columns_exist_after_migrate(): void
    {
        $this->assertTrue(Schema::hasColumns('saved_papers', [
            'pdf_status',
            'mendeley_file_id',
            'pdf_filehash',
        ]));
        $this->assertSame('varchar', Schema::getColumnType('saved_papers', 'pdf_status'));
        $this->assertSame('varchar', Schema::getColumnType('saved_papers', 'mendeley_file_id'));
        $this->assertSame('varchar', Schema::getColumnType('saved_papers', 'pdf_filehash'));
    }

    public function test_pdf_columns_default_to_null_on_existing_rows(): void
    {
        $saved = SavedPaper::factory()->create();

        $this->assertNull($saved->pdf_status);
        $this->assertNull($saved->mendeley_file_id);
        $this->assertNull($saved->pdf_filehash);
    }

    public function test_pdf_columns_are_mass_assignable(): void
    {
        $saved = SavedPaper::factory()->create([
            'pdf_status' => 'uploaded',
            'mendeley_file_id' => 'file-1',
            'pdf_filehash' => 'abc123',
        ]);

        $this->assertSame('uploaded', $saved->fresh()->pdf_status);
        $this->assertSame('file-1', $saved->fresh()->mendeley_file_id);
        $this->assertSame('abc123', $saved->fresh()->pdf_filehash);
    }

    public function test_migration_down_and_up_round_trip(): void
    {
        $migration = require database_path(
            'migrations/2026_12_03_000018_add_pdf_status_to_saved_papers_table.php'
        );

        $migration->down();

        $this->assertFalse(Schema::hasColumns('saved_papers', [
            'pdf_status',
            'mendeley_file_id',
            'pdf_filehash',
        ]));

        $migration->up();

        $this->assertTrue(Schema::hasColumns('saved_papers', [
            'pdf_status',
            'mendeley_file_id',
            'pdf_filehash',
        ]));
    }
}
