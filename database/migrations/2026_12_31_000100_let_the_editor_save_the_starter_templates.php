<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The installer gave each starter template a v2 editor document, and the
 * browser editor cannot save a template that has one. This migration removes
 * the document from the starter templates that nobody changed. `layers` and
 * `groups` hold the same design, so the images do not change.
 *
 * Each write of a document increases `editor_revision`, and the installer wrote
 * revision 1. So a template with a higher revision has changes from the API or
 * from an agent, and it stays the same. For it, the editor offers a copy.
 */
return new class extends Migration
{
    private const NO_DOCUMENT = ['editor_document' => null, 'editor_schema_version' => null, 'editor_revision' => null];

    public function up(): void
    {
        DB::table('templates')
            ->where('title', 'like', 'Starter: %')
            // MySQL stores a space after the colon of `"id"`, and SQLite does not.
            ->where('layers', 'like', '%"starter-%')
            ->where('editor_revision', 1)
            ->select('id', 'published_version_id')
            ->chunkById(100, function ($templates) {
                DB::table('templates')->whereIn('id', $templates->pluck('id'))->update(self::NO_DOCUMENT);

                // The template page compares the draft with the published
                // version. The two must agree, or it shows unpublished changes.
                DB::table('template_versions')
                    ->whereIn('id', $templates->pluck('published_version_id')->filter())
                    ->where('editor_revision', 1)
                    ->update(self::NO_DOCUMENT);
            });
    }

    public function down(): void
    {
        // The API can write a document again, so there is nothing to restore.
    }
};
