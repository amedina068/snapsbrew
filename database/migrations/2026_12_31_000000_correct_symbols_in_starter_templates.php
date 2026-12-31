<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The files of the onboarding templates had each symbol as `\\u2726`. MySQL
 * reads `\\` in a string as one backslash, and SQLite does not. So on SQLite
 * the template shows the text "\u2726" and not the symbol.
 *
 * The files are correct now. This migration corrects the rows that an install
 * already has: the public templates with their versions, and the copies that a
 * person made. It replaces a text only if it is equal to the original text, so
 * a text that a person changed stays. It does not change a version that a
 * person published, because a version is history.
 */
return new class extends Migration
{
    private const TEXTS = [
        '\u2726' => '✦',
        'A Snapsbrew field guide \u00b7 5 min read' => 'A Snapsbrew field guide · 5 min read',
        'BLOG \u00b7 OG' => 'BLOG · OG',
        'that sell \u2014 built before your coffee.' => 'that sell — built before your coffee.',
    ];

    public function up(): void
    {
        // Each layer of an onboarding template, and of its copies, has an id
        // that starts with "id-onb-".
        DB::table('templates')->where('layers', 'like', '%id-onb-%')->select('id', 'layers', 'editor_document')
            ->chunkById(100, function ($templates) {
                foreach ($templates as $template) {
                    $changes = array_filter([
                        'layers' => $this->correct($template->layers),
                        'editor_document' => $this->correct($template->editor_document),
                    ]);

                    // A client that read the old document must read it again.
                    if (isset($changes['editor_document'])) {
                        $changes['editor_revision'] = DB::raw('editor_revision + 1');
                    }

                    if ($changes) {
                        DB::table('templates')->where('id', $template->id)->update($changes);
                    }
                }
            });

        $public = DB::table('templates')->whereNull('user_id')->where('layers', 'like', '%id-onb-%')->pluck('id');

        foreach (DB::table('template_versions')->whereIn('template_id', $public)->get(['id', 'layers']) as $version) {
            if ($layers = $this->correct($version->layers)) {
                DB::table('template_versions')->where('id', $version->id)->update(['layers' => $layers]);
            }
        }
    }

    public function down(): void
    {
        // The old text was a fault, so there is nothing to restore.
    }

    /**
     * Returns the corrected JSON, or null if the JSON has no original text. It
     * compares a complete JSON string with its quotes, so the text must be equal.
     */
    private function correct(?string $json): ?string
    {
        $pairs = [];
        foreach (self::TEXTS as $wrong => $right) {
            $pairs[json_encode($wrong)] = json_encode($right);
        }
        $corrected = strtr((string) $json, $pairs);

        return $corrected === (string) $json ? null : $corrected;
    }
};
