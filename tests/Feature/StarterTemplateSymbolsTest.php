<?php

namespace Tests\Feature;

use App\Actions\Templates\DuplicateTemplate;
use App\Models\Template;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StarterTemplateSymbolsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_31_000000_correct_symbols_in_starter_templates.php';

    public function test_a_new_install_has_the_symbols_and_not_their_codes()
    {
        $templates = Template::query()->public()->with('publishedVersion')->where('layers', 'like', '%id-onb-%')->get();

        $this->assertCount(6, $templates);
        foreach ($templates as $template) {
            foreach ([$template->layers, $template->publishedVersion->layers] as $layers) {
                $this->assertContains('✦', $this->texts($layers), $template->title);
                $this->assertStringNotContainsString('\u', implode(' ', $this->texts($layers)), $template->title);
            }
        }
    }

    public function test_the_migration_corrects_only_the_original_text()
    {
        $public = $this->breakSymbols(Template::query()->public()->where('title', 'like', '%Open Graph Card')->firstOrFail());
        $user = User::factory()->create();
        $copy = app(DuplicateTemplate::class)->execute($public, $user);
        $changed = app(DuplicateTemplate::class)->execute($public, $user);
        $changed->forceFill(['layers' => str_replace('A Snapsbrew field guide', 'My guide', $changed->layers)])->save();
        $version = $copy->versions()->create(['version_number' => 1, 'layers' => $copy->layers, 'published' => true]);
        $other = Template::factory()->create(['user_id' => $user->id, 'layers' => json_encode([['id' => 'mine', 'properties' => [['name' => 'textContent', 'value' => '\u2726']]]])])->refresh();

        $this->runMigration();

        foreach ([$public->fresh()->layers, $public->publishedVersion->fresh()->layers, $copy->fresh()->layers] as $layers) {
            $this->assertContains('✦', $this->texts($layers));
            $this->assertContains('A Snapsbrew field guide · 5 min read', $this->texts($layers));
        }
        // The star is the original text. The text of the person stays.
        $this->assertContains('✦', $this->texts($changed->fresh()->layers));
        $this->assertContains('My guide \u00b7 5 min read', $this->texts($changed->fresh()->layers));
        $this->assertSame($version->layers, $version->fresh()->layers);
        $this->assertSame($other->layers, $other->fresh()->layers);
    }

    public function test_the_migration_corrects_the_document_of_a_copy_and_moves_its_revision()
    {
        $public = $this->breakSymbols(Template::query()->public()->where('title', 'like', '%Promo Banner')->firstOrFail());
        $copy = app(DuplicateTemplate::class)->execute($public, User::factory()->create());
        $document = ['schema_version' => 2, 'layers' => json_decode($copy->layers, true), 'groups' => []];
        $copy->forceFill(['editor_document' => $document, 'editor_schema_version' => 2, 'editor_revision' => 4])->save();

        $this->runMigration();
        $this->runMigration();

        $this->assertContains('✦', $this->texts(json_encode($copy->fresh()->editor_document['layers'])));
        $this->assertSame(5, $copy->fresh()->editor_revision);
    }

    /** Writes the codes that an install on SQLite has from version 0.1.0. */
    private function breakSymbols(Template $template): Template
    {
        $wrong = fn (string $layers) => preg_replace('/\\\\u(2726|00b7|2014)/', '\\\\\\\\u$1', json_encode(json_decode($layers, true)));
        $template->forceFill(['layers' => $wrong($template->layers)])->save();
        $template->publishedVersion->forceFill(['layers' => $template->layers])->save();
        $this->assertContains('\u2726', $this->texts($template->layers));

        return $template;
    }

    private function runMigration(): void
    {
        (require database_path(self::MIGRATION))->up();
    }

    /** @return list<string> */
    private function texts(string $layers): array
    {
        return collect(json_decode($layers, true, 512, JSON_THROW_ON_ERROR))
            ->flatMap(fn (array $layer) => $layer['properties'])
            ->where('name', 'textContent')
            ->pluck('value')
            ->values()
            ->all();
    }
}
